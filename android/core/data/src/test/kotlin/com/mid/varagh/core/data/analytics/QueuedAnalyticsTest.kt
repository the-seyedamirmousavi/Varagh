package com.mid.varagh.core.data.analytics

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import androidx.datastore.preferences.core.Preferences
import androidx.test.core.app.ApplicationProvider
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.di.NetworkModule
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory
import java.io.File
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger

@RunWith(RobolectricTestRunner::class)
class QueuedAnalyticsTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private val server = MockWebServer()
    private val json: Json = NetworkModule.provideJson()
    private val context: Context = ApplicationProvider.getApplicationContext()
    private val storeScope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private lateinit var store: DataStore<Preferences>
    private lateinit var api: VaraghApi

    /** What the fake server answers to POST /analytics/events: the status codes are consumed one per request. */
    private val postStatuses = CopyOnWriteArrayList<Int>()
    private val posts = CopyOnWriteArrayList<JsonObject>()
    private val deletes = CopyOnWriteArrayList<String>()
    private val postCount = AtomicInteger()

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.url.encodedPath
                return when {
                    request.method == "POST" && path.endsWith("/analytics/events") -> {
                        postCount.incrementAndGet()
                        val status = if (postStatuses.isEmpty()) 200 else postStatuses.removeAt(0)
                        if (status == 200) {
                            val body = json.parseToJsonElement(request.body!!.utf8()).jsonObject
                            posts += body
                            MockResponse.Builder().code(200).addHeader("Content-Type", "application/json")
                                .body("""{"accepted":${body["events"]!!.jsonArray.size},"duplicates":0}""").build()
                        } else {
                            MockResponse.Builder().code(status).addHeader("Content-Type", "application/json")
                                .body("""{"message":"x","code":"ANALYTICS_DISABLED"}""").build()
                        }
                    }
                    request.method == "DELETE" && path.contains("/analytics/installs/") -> {
                        deletes += path.substringAfterLast('/')
                        MockResponse.Builder().code(204).build()
                    }
                    else -> MockResponse.Builder().code(404).build()
                }
            }
        }
        server.start()
        store = PreferenceDataStoreFactory.create(scope = storeScope) { tmp.newFile("analytics.preferences_pb") }
        api = Retrofit.Builder()
            .baseUrl(server.url("/v1/"))
            .client(OkHttpClient())
            .addConverterFactory(json.asConverterFactory("application/json".toMediaType()))
            .build()
            .create(VaraghApi::class.java)
        File(context.filesDir, "analytics").deleteRecursively()
    }

    @After
    fun tearDown() = server.close()

    private fun analytics() = QueuedAnalytics(context, api, store, json)

    private fun <T> eventually(timeoutMs: Long = 5_000, block: () -> T?): T = runBlocking {
        withTimeout(timeoutMs) {
            var result = block()
            while (result == null) {
                delay(25)
                result = block()
            }
            result
        }
    }

    private fun events(batch: JsonObject): JsonArray = batch["events"]!!.jsonArray

    private fun names(batch: JsonObject) = events(batch).map { it.jsonObject["name"]!!.jsonPrimitive.content }

    @Test
    fun aLaunchIsCountedAndReportedWithTheFirstOpenFlag() {
        val a = analytics()
        a.onAppLaunch()
        a.track(AnalyticsEvents.SCREEN_VIEW, screen = "library")
        a.track(AnalyticsEvents.BOOK_ADDED, "library", mapOf("title" to "بوف کور", "pages" to 120, "source" to "device"))
        eventually { runBlocking { a.flushAndGet() } }

        val batch = eventually { posts.firstOrNull { names(it).contains(AnalyticsEvents.BOOK_ADDED) } }
        assertEquals("android", batch["platform"]!!.jsonPrimitive.content)
        assertTrue(batch["installId"]!!.jsonPrimitive.content.isNotBlank())
        // The launch may have been delivered in an earlier batch than the later events.
        val all = posts.flatMap { events(it) }.map { it.jsonObject }
        val open = all.first { it["name"]!!.jsonPrimitive.content == AnalyticsEvents.APP_OPEN }
        assertEquals(1, open["openIndex"]!!.jsonPrimitive.int)
        assertTrue(open["props"]!!.jsonObject["first_open"]!!.jsonPrimitive.boolean)
        val added = all.first { it["name"]!!.jsonPrimitive.content == AnalyticsEvents.BOOK_ADDED }
        assertEquals(1, added["openIndex"]!!.jsonPrimitive.int)
        assertEquals("بوف کور", added["props"]!!.jsonObject["title"]!!.jsonPrimitive.content)
        assertEquals(120, added["props"]!!.jsonObject["pages"]!!.jsonPrimitive.int)
        // every event has its own id, which is what makes a retried batch harmless
        assertEquals(all.size, all.map { it["eventId"]!!.jsonPrimitive.content }.toSet().size)
    }

    @Test
    fun theLaunchCounterSurvivesRestartsAndTheInstallIdStaysTheSame() {
        analytics().apply { onAppLaunch() }
        val first = eventually { posts.firstOrNull() }
        analytics().apply { onAppLaunch() }
        val second = eventually { posts.takeIf { it.size >= 2 }?.get(1) }
        val secondOpen = events(second).map { it.jsonObject }.first { it["name"]!!.jsonPrimitive.content == AnalyticsEvents.APP_OPEN }
        assertEquals(2, secondOpen["openIndex"]!!.jsonPrimitive.int)
        assertFalse(secondOpen["props"]!!.jsonObject["first_open"]!!.jsonPrimitive.boolean)
        assertEquals(first["installId"]!!.jsonPrimitive.content, second["installId"]!!.jsonPrimitive.content)
    }

    @Test
    fun aFailedDeliveryKeepsTheEventsForTheNextTry() {
        postStatuses += 503
        val a = analytics()
        a.onAppLaunch()
        a.track(AnalyticsEvents.STORE_SEARCH, "store", mapOf("query" to "حافظ"))
        eventually { postCount.get().takeIf { it >= 1 } }
        assertTrue(posts.isEmpty())
        runBlocking { a.flush() }
        val batch = eventually { posts.firstOrNull() }
        assertEquals(listOf(AnalyticsEvents.APP_OPEN, AnalyticsEvents.STORE_SEARCH), names(batch))
    }

    @Test
    fun whenTheServerSwitchesAnalyticsOffTheQueueIsForgotten() {
        postStatuses += 404
        val a = analytics()
        a.onAppLaunch()
        eventually { postCount.get().takeIf { it >= 1 } }
        a.track(AnalyticsEvents.SCREEN_VIEW, screen = "store")
        runBlocking { a.flush() }
        runBlocking { delay(300) }
        assertEquals(1, postCount.get())
        assertTrue(posts.isEmpty())
    }

    @Test
    fun switchingReportingOffErasesTheInstallationAndStopsTracking() {
        val a = analytics()
        a.onAppLaunch()
        val installId = eventually { posts.firstOrNull() }["installId"]!!.jsonPrimitive.content

        runBlocking { a.setEnabled(false) }
        assertEquals(listOf(installId), deletes.toList())
        assertFalse(runBlocking { a.enabled.first() })

        val before = postCount.get()
        a.track(AnalyticsEvents.SCREEN_VIEW, screen = "library")
        a.onAppLaunch()
        runBlocking { a.flush() }
        runBlocking { delay(300) }
        assertEquals(before, postCount.get())

        // Switching it on again starts a new, unrelated installation.
        runBlocking { a.setEnabled(true) }
        a.track(AnalyticsEvents.SCREEN_VIEW, screen = "library")
        runBlocking { a.flush() }
        val fresh = eventually { posts.firstOrNull { it["installId"]!!.jsonPrimitive.content != installId } }
        assertNotEquals(installId, fresh["installId"]!!.jsonPrimitive.content)
        assertNull(fresh["events"]!!.jsonArray.firstOrNull { it.jsonObject["name"]!!.jsonPrimitive.content == AnalyticsEvents.APP_OPEN })
    }

    @Test
    fun propsAreFlatAndShort() {
        val a = analytics()
        a.track(
            AnalyticsEvents.BOOK_ADDED, "library",
            mapOf("Title With Spaces!" to "x".repeat(500), "pages" to 3, "nothing" to null, "nested" to mapOf("a" to 1)),
        )
        runBlocking { a.flush() }
        val props = events(eventually { posts.firstOrNull() }).first().jsonObject["props"]!!.jsonObject
        assertEquals(200, props["titlewithspaces"]!!.jsonPrimitive.content.length)
        assertEquals(3, props["pages"]!!.jsonPrimitive.int)
        assertFalse(props.containsKey("nothing"))
    }

    /** flush() and report whether anything was posted yet (for use with [eventually]). */
    private suspend fun QueuedAnalytics.flushAndGet(): Boolean? {
        flush()
        return true.takeIf { posts.isNotEmpty() }
    }
}
