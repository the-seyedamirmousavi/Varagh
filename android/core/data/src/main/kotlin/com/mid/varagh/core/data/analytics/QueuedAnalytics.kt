package com.mid.varagh.core.data.analytics

import android.content.Context
import android.os.Build
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.intPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.AnalyticsBatchDto
import com.mid.varagh.core.network.model.AnalyticsEventDto
import dagger.hilt.android.qualifiers.ApplicationContext
import com.mid.varagh.core.network.InstallIdSource
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import retrofit2.HttpException
import java.io.File
import java.io.IOException
import java.util.Locale
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Usage analytics, queued on the device. Every event is appended to a small file (so nothing is lost
 * when the app is killed or offline) and sent to `POST /v1/analytics/events` in batches of up to 100:
 * when 20 events are waiting, at launch and whenever the app goes to the background.
 *
 * - One consumer coroutine handles launches and events in order, so a launch is always counted before
 *   the events that follow it.
 * - Events carry a random id, so a batch that was delivered but not acknowledged is simply ignored the
 *   second time. The identity is a random installation id, not a device or account identifier.
 * - Turning reporting off ([setEnabled]) drops the queue and asks the server to erase the installation.
 * - The queue holds at most [MAX_QUEUED] events; the oldest are dropped first.
 */
@Singleton
class QueuedAnalytics @Inject constructor(
    @ApplicationContext private val context: Context,
    private val api: VaraghApi,
    private val store: DataStore<Preferences>,
    private val json: Json,
) : Analytics, InstallIdSource {

    private sealed interface Pending {
        data object Launch : Pending
        class Event(val name: String, val screen: String?, val props: Map<String, Any?>, val time: Long) : Pending
    }

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val inbox = Channel<Pending>(Channel.UNLIMITED)
    private val fileLock = Mutex()
    private val flushLock = Mutex()
    private val sessionId = UUID.randomUUID().toString()
    private val queue: File get() = File(context.filesDir, "analytics/queue.jsonl")

    @Volatile private var openIndex = 0

    @Volatile private var serverRefuses = false

    private var waiting = 0

    override val enabled: Flow<Boolean> = store.data.map { it[ENABLED] ?: true }.distinctUntilChanged()

    init {
        scope.launch { for (item in inbox) runCatching { handle(item) } }
    }

    override fun onAppLaunch() {
        inbox.trySend(Pending.Launch)
    }

    override fun track(name: String, screen: String?, props: Map<String, Any?>) {
        inbox.trySend(Pending.Event(name, screen, props, System.currentTimeMillis()))
    }

    override suspend fun flush() {
        flushLock.withLock { runCatching { sendQueued() } }
    }

    override suspend fun persistCrash(id: String, time: Long, screen: String?, props: Map<String, Any?>): Boolean {
        if (!isEnabled() || serverRefuses) return true
        append(AnalyticsEventDto(
            eventId = id,
            name = AnalyticsEvents.APP_CRASH,
            screen = screen,
            clientTime = time,
            props = props(props),
        ))
        return true
    }

    override suspend fun flushPending(): Boolean = flushLock.withLock {
        sendQueued()
        serverRefuses || !isEnabled() || fileLock.withLock { !queue.isFile || queue.length() == 0L }
    }

    override suspend fun setEnabled(enabled: Boolean) {
        if (enabled) {
            store.edit {
                it[ENABLED] = true
                it[LAUNCH_COUNT] = 0
            }
            serverRefuses = false
            openIndex = 0
            return
        }
        val installId = store.data.first()[INSTALL_ID]
        store.edit {
            it[ENABLED] = false
            it.remove(INSTALL_ID)
            if (installId != null) it[ERASE_PENDING] = installId
        }
        fileLock.withLock { queue.delete() }
        waiting = 0
        eraseIfPending()
    }

    // ------------------------------------------------------------------ consumer

    private suspend fun handle(item: Pending) {
        if (!isEnabled()) return
        when (item) {
            Pending.Launch -> {
                var count = 0
                store.edit {
                    count = (it[LAUNCH_COUNT] ?: 0) + 1
                    it[LAUNCH_COUNT] = count
                }
                openIndex = count
                append(
                    AnalyticsEventDto(
                        eventId = UUID.randomUUID().toString(),
                        name = AnalyticsEvents.APP_OPEN,
                        openIndex = count,
                        clientTime = System.currentTimeMillis(),
                        props = props(mapOf("first_open" to (count == 1), "launch_count" to count)),
                    ),
                )
                eraseIfPending()
                scope.launch { flush() }
            }
            is Pending.Event -> append(
                AnalyticsEventDto(
                    eventId = UUID.randomUUID().toString(),
                    name = item.name,
                    screen = item.screen,
                    openIndex = openIndex.takeIf { it > 0 },
                    clientTime = item.time,
                    props = props(item.props),
                ),
            )
        }
    }

    private suspend fun isEnabled(): Boolean = store.data.first()[ENABLED] ?: true

    private suspend fun append(event: AnalyticsEventDto) {
        fileLock.withLock {
            val file = queue
            file.parentFile?.mkdirs()
            file.appendText(json.encodeToString(AnalyticsEventDto.serializer(), event) + "\n")
            waiting++
            if (waiting % TRIM_EVERY == 0) trim(file)
        }
        if (waiting >= FLUSH_AT) scope.launch { flush() }
    }

    private fun trim(file: File) {
        val lines = file.readLines()
        if (lines.size > MAX_QUEUED) file.writeText(lines.takeLast(MAX_QUEUED).joinToString("\n", postfix = "\n"))
    }

    // ------------------------------------------------------------------ delivery

    private suspend fun sendQueued() {
        if (serverRefuses || !isEnabled()) return
        repeat(MAX_BATCHES_PER_FLUSH) {
            val lines = fileLock.withLock { queue.takeIf { it.isFile }?.readLines()?.take(BATCH).orEmpty() }
            if (lines.isEmpty()) return
            val events = lines.mapNotNull { runCatching { json.decodeFromString(AnalyticsEventDto.serializer(), it) }.getOrNull() }
            val installId = installId()
            val batch = AnalyticsBatchDto(
                installId = installId,
                sessionId = sessionId,
                platform = "android",
                appVersion = appVersion(),
                osVersion = Build.VERSION.RELEASE,
                deviceModel = Build.MODEL,
                locale = Locale.getDefault().toLanguageTag(),
                events = events,
            )
            val delivered = try {
                if (events.isNotEmpty()) api.sendAnalytics(batch)
                true
            } catch (e: HttpException) {
                when (e.code()) {
                    404 -> { // the server has analytics switched off: forget everything
                        serverRefuses = true
                        fileLock.withLock { queue.delete() }
                        waiting = 0
                        return
                    }
                    400, 422 -> true // a batch the server will never accept must not block the queue
                    else -> return
                }
            } catch (e: IOException) {
                return
            }
            if (delivered) {
                fileLock.withLock {
                    val file = queue
                    if (file.isFile) {
                        val rest = file.readLines().drop(lines.size)
                        if (rest.isEmpty()) file.delete() else file.writeText(rest.joinToString("\n", postfix = "\n"))
                    }
                }
                waiting = maxOf(0, waiting - lines.size)
            }
        }
    }

    private suspend fun installId(): String {
        store.data.first()[INSTALL_ID]?.let { return it.also { cachedInstallId = it } }
        val id = UUID.randomUUID().toString()
        store.edit { it[INSTALL_ID] = id }
        cachedInstallId = id
        return id
    }

    @Volatile
    private var cachedInstallId: String? = null

    /** For the X-Install-Id header (OkHttp threads): read once from storage, created if the app has none yet. */
    override fun currentInstallId(): String? = cachedInstallId ?: runCatching { runBlocking { installId() } }.getOrNull()

    private suspend fun eraseIfPending() {
        val pending = store.data.first()[ERASE_PENDING] ?: return
        val done = try {
            api.eraseAnalytics(pending)
            true
        } catch (e: HttpException) {
            e.code() == 404 // unknown or disabled: nothing left to erase
        } catch (e: IOException) {
            false
        }
        if (done) store.edit { it.remove(ERASE_PENDING) }
    }

    private fun appVersion(): String? =
        runCatching { context.packageManager.getPackageInfo(context.packageName, 0).versionName }.getOrNull()

    /** Flat scalar values under tidy keys; anything else is dropped (the server does the same). */
    private fun props(values: Map<String, Any?>): JsonObject? {
        val clean = values.mapNotNull { (key, value) ->
            val k = key.lowercase().filter { it.isLetterOrDigit() || it == '_' }.take(32)
            if (k.isEmpty()) return@mapNotNull null
            val element = when (value) {
                null -> return@mapNotNull null
                is Boolean -> JsonPrimitive(value)
                is Number -> JsonPrimitive(value)
                else -> JsonPrimitive(value.toString().take(MAX_VALUE))
            }
            k to element
        }.take(MAX_PROPS).toMap()
        return clean.takeIf { it.isNotEmpty() }?.let(::JsonObject)
    }

    private companion object {
        val ENABLED = booleanPreferencesKey("analytics_enabled")
        val INSTALL_ID = stringPreferencesKey("analytics_install_id")
        val LAUNCH_COUNT = intPreferencesKey("analytics_launch_count")
        val ERASE_PENDING = stringPreferencesKey("analytics_erase_pending")
        const val FLUSH_AT = 20
        const val BATCH = 100
        const val MAX_BATCHES_PER_FLUSH = 10
        const val MAX_QUEUED = 2_000
        const val TRIM_EVERY = 50
        const val MAX_PROPS = 12
        const val MAX_VALUE = 200
    }
}
