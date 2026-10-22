package com.mid.varagh.core.data.nudge

import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.icu.util.Calendar
import android.icu.util.TimeZone
import android.icu.util.ULocale
import android.net.Uri
import android.os.Build
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.intPreferencesKey
import androidx.datastore.preferences.core.longPreferencesKey
import androidx.datastore.preferences.core.stringSetPreferencesKey
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.nudge.NudgeRepository
import com.mid.varagh.core.domain.nudge.PdfHandler
import com.mid.varagh.core.domain.nudge.PdfHandlerSource
import com.mid.varagh.core.domain.nudge.ReadingEvents
import com.mid.varagh.core.domain.nudge.SolarCalendar
import com.mid.varagh.core.model.NudgeState
import com.mid.varagh.core.model.ReadingEvent
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.channels.BufferOverflow
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.map
import javax.inject.Inject
import javax.inject.Singleton

/** The Solar Hijri calendar from android.icu, the same one VaraghDateFormatter uses for Persian dates. */
class IcuSolarCalendar @Inject constructor(private val time: TimeProvider) : SolarCalendar {

    private fun calendar(): Calendar = Calendar.getInstance(TimeZone.getTimeZone(time.zone().id), ULocale("fa_IR@calendar=persian"))

    override fun yearBounds(year: Int): LongRange {
        val c = calendar()
        c.clear()
        c.set(year, 0, 1, 0, 0, 0)
        val start = c.timeInMillis
        c.set(year + 1, 0, 1, 0, 0, 0)
        return start until c.timeInMillis
    }

    override fun yearOf(epochMillis: Long): Int = calendar().apply { timeInMillis = epochMillis }.get(Calendar.YEAR)

    override fun monthOf(epochMillis: Long): Int = calendar().apply { timeInMillis = epochMillis }.get(Calendar.MONTH) + 1

    override fun dayOfMonth(epochMillis: Long): Int = calendar().apply { timeInMillis = epochMillis }.get(Calendar.DAY_OF_MONTH)
}

/**
 * Asks Android which activity would open a PDF without asking (MATCH_DEFAULT_ONLY). Needs the <queries> entry for
 * ACTION_VIEW application/pdf in the app manifest, or Android 11+ hides the other apps.
 */
class PackageManagerPdfHandlerSource @Inject constructor(@ApplicationContext private val context: Context) : PdfHandlerSource {
    override fun defaultHandler(): PdfHandler? {
        val pm = context.packageManager
        val intent = Intent(Intent.ACTION_VIEW)
            .setDataAndType(Uri.parse("content://${context.packageName}.share/guide/varagh-guide.pdf"), "application/pdf")
            .addCategory(Intent.CATEGORY_DEFAULT)
        val info = runCatching {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                pm.resolveActivity(intent, PackageManager.ResolveInfoFlags.of(PackageManager.MATCH_DEFAULT_ONLY.toLong()))
            } else {
                @Suppress("DEPRECATION")
                pm.resolveActivity(intent, PackageManager.MATCH_DEFAULT_ONLY)
            }
        }.getOrNull()?.activityInfo ?: return null
        val label = runCatching { info.applicationInfo.loadLabel(pm).toString() }.getOrDefault(info.packageName)
        return PdfHandler(info.packageName, info.name, label)
    }
}

/** Suggestion counters and "never ask", kept in the app's preferences DataStore. */
class DataStoreNudgeRepository @Inject constructor(private val store: DataStore<Preferences>) : NudgeRepository {

    override fun observe(): Flow<NudgeState> = store.data.map { p ->
        NudgeState(
            defaultPdfPromptCount = p[PROMPT_COUNT] ?: 0,
            defaultPdfLastPromptAt = p[LAST_PROMPT_AT],
            defaultPdfNeverAsk = p[NEVER_ASK] ?: false,
            celebratedStreaks = p[CELEBRATED]?.mapNotNull { it.toIntOrNull() }?.toSet().orEmpty(),
            appStarts = p[APP_STARTS] ?: 0,
            initialPdfStatusReported = p[INITIAL_REPORTED] ?: false,
        )
    }

    override suspend fun markDefaultPdfPromptShown(atMillis: Long) {
        store.edit {
            it[PROMPT_COUNT] = (it[PROMPT_COUNT] ?: 0) + 1
            it[LAST_PROMPT_AT] = atMillis
        }
    }

    override suspend fun setDefaultPdfNeverAsk() {
        store.edit { it[NEVER_ASK] = true }
    }

    override suspend fun markStreakCelebrated(days: Int) {
        store.edit { it[CELEBRATED] = (it[CELEBRATED].orEmpty() + days.toString()) }
    }

    override suspend fun markAppStarted() {
        store.edit { it[APP_STARTS] = (it[APP_STARTS] ?: 0) + 1 }
    }

    override suspend fun markInitialPdfStatusReported() {
        store.edit { it[INITIAL_REPORTED] = true }
    }

    private companion object {
        val APP_STARTS = intPreferencesKey("nudge_app_starts")
        val INITIAL_REPORTED = booleanPreferencesKey("nudge_default_pdf_initial_reported")
        val PROMPT_COUNT = intPreferencesKey("nudge_default_pdf_count")
        val LAST_PROMPT_AT = longPreferencesKey("nudge_default_pdf_last_at")
        val NEVER_ASK = booleanPreferencesKey("nudge_default_pdf_never_ask")
        val CELEBRATED = stringSetPreferencesKey("nudge_celebrated_streaks")
    }
}

/** Process-wide [ReadingEvent] stream: use cases emit, the app shell listens while it is on screen. */
@Singleton
class SharedReadingEvents @Inject constructor() : ReadingEvents {
    private val flow = MutableSharedFlow<ReadingEvent>(extraBufferCapacity = 16, onBufferOverflow = BufferOverflow.DROP_OLDEST)
    override val events: Flow<ReadingEvent> = flow.asSharedFlow()
    override fun emit(event: ReadingEvent) {
        flow.tryEmit(event)
    }
}
