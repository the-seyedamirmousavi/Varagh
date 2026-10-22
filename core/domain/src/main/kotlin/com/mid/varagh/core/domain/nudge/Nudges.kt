package com.mid.varagh.core.domain.nudge

import com.mid.varagh.core.model.DefaultPdfStatus
import com.mid.varagh.core.model.NudgeState
import com.mid.varagh.core.model.ReadingEvent
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow

/** Remembered suggestion state (DataStore in :core:data). */
interface NudgeRepository {
    fun observe(): Flow<NudgeState>
    suspend fun markDefaultPdfPromptShown(atMillis: Long)
    suspend fun setDefaultPdfNeverAsk()
    suspend fun markStreakCelebrated(days: Int)
    suspend fun markAppStarted()
    suspend fun markInitialPdfStatusReported()
}

/** [ReadingEvent]s from the use cases to the app shell (a process-wide hot flow in :core:data). */
interface ReadingEvents {
    val events: Flow<ReadingEvent>
    fun emit(event: ReadingEvent)

    /** For tests and previews: drops everything. */
    object None : ReadingEvents {
        override val events: Flow<ReadingEvent> = emptyFlow()
        override fun emit(event: ReadingEvent) = Unit
    }
}

/** The app that would open a PDF tapped in another app, as the system reports it. */
data class PdfHandler(val packageName: String, val activityName: String, val label: String)

/** Asks the system which app opens PDFs (PackageManager behind an interface so the checker is testable). */
fun interface PdfHandlerSource {
    /** The activity Android would start for a PDF without asking, the system chooser, or null if nothing can. */
    fun defaultHandler(): PdfHandler?
}

/** Reads the current [DefaultPdfStatus] (the Android implementation lives in :core:data). */
fun interface DefaultPdfStatusSource {
    fun current(): DefaultPdfStatus
}

/**
 * Turns the system's answer into a [DefaultPdfStatus]. When there is no default, Android resolves to its own
 * chooser ("ResolverActivity"); its package is "android" on stock Android but differs between manufacturers,
 * so several shapes are recognised.
 */
class DefaultPdfAppChecker(private val ownPackage: String, private val source: PdfHandlerSource) : DefaultPdfStatusSource {

    override fun current(): DefaultPdfStatus = classify(source.defaultHandler())

    fun classify(handler: PdfHandler?): DefaultPdfStatus = when {
        handler == null -> DefaultPdfStatus.NoDefault
        isSystemChooser(handler) -> DefaultPdfStatus.NoDefault
        handler.packageName == ownPackage -> DefaultPdfStatus.VaraghIsDefault
        else -> DefaultPdfStatus.OtherDefault(handler.packageName, handler.label)
    }

    companion object {
        private val CHOOSER_PACKAGES = setOf("android", "com.android.internal.app", "com.huawei.android.internal.app")
        private val CHOOSER_ACTIVITY_HINTS = listOf("ResolverActivity", "ChooserActivity")

        fun isSystemChooser(handler: PdfHandler): Boolean =
            handler.packageName in CHOOSER_PACKAGES ||
                handler.packageName.contains("intentresolver", ignoreCase = true) ||
                CHOOSER_ACTIVITY_HINTS.any { handler.activityName.contains(it, ignoreCase = true) }
    }
}

/** When to suggest making Varagh the default PDF app: never on first run, at most 3 times, a week apart, never after "never ask". */
object DefaultPdfPromptPolicy {
    const val MAX_PROMPTS = 3
    const val MIN_GAP_MILLIS = 7L * 24 * 60 * 60 * 1000
    const val MIN_SESSION_MILLIS = 2L * 60 * 1000
    const val MIN_APP_STARTS = 2

    fun mayPrompt(state: NudgeState, status: DefaultPdfStatus, nowMillis: Long): Boolean = when {
        status is DefaultPdfStatus.VaraghIsDefault -> false
        state.appStarts < MIN_APP_STARTS -> false
        state.defaultPdfNeverAsk -> false
        state.defaultPdfPromptCount >= MAX_PROMPTS -> false
        else -> state.defaultPdfLastPromptAt.let { last -> last == null || nowMillis - last >= MIN_GAP_MILLIS }
    }

    /** A reading session long enough to count as real reading (the first trigger). */
    fun isRealSession(durationMillis: Long): Boolean = durationMillis >= MIN_SESSION_MILLIS
}

/** Streak lengths worth a celebration, each offered once. */
object StreakMilestones {
    val DAYS = listOf(7, 30, 100)

    /** The milestone [streakDays] has just reached and that was not celebrated yet, or null. */
    fun toCelebrate(streakDays: Int, celebrated: Set<Int>): Int? = streakDays.takeIf { it in DAYS && it !in celebrated }
}
