package com.mid.varagh.ui

import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.nudge.DefaultPdfPromptPolicy
import com.mid.varagh.core.domain.nudge.NudgeRepository
import com.mid.varagh.core.domain.nudge.ReadingEvents
import com.mid.varagh.core.domain.nudge.StreakMilestones
import com.mid.varagh.core.domain.usecase.GetFinishedBookSummaryUseCase
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.FinishedBookSummary
import com.mid.varagh.core.model.ReadingEvent
import com.mid.varagh.core.sharing.ShareCard
import com.mid.varagh.core.sharing.ShareCardRenderer
import com.mid.varagh.core.sharing.ShareFooter
import com.mid.varagh.core.sharing.ShareFormat
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import javax.inject.Inject

/** A moment worth a celebration sheet. */
sealed interface Celebration {
    val type: String

    data class Finished(val summary: FinishedBookSummary) : Celebration {
        override val type = "finished"
    }

    data class Streak(val days: Int) : Celebration {
        override val type = "streak"
    }
}

/**
 * Decides what the app shell shows after reading, one thing at a time and never over the reader:
 * celebrations first (a finished book, a streak milestone), then the default-PDF suggestion.
 * Plain logic, so the order is unit-tested.
 */
class ReadingMoments {
    private var onReader = false
    private var externalBookId: Long? = null
    private var readerHadExternalBook = false
    private val celebrations = ArrayDeque<Celebration>()
    private var pendingNudge: String? = null

    /** A PDF from another app ("Open with") was imported and is about to be shown. */
    fun onExternalBook(bookId: Long) {
        externalBookId = bookId
        if (onReader) readerHadExternalBook = true
    }

    fun onReaderVisible(visible: Boolean) {
        if (visible) {
            if (externalBookId != null) readerHadExternalBook = true
        } else if (onReader && readerHadExternalBook) {
            // Closed a book that came from another app: "next time open PDFs straight in Varagh?"
            pendingNudge = TRIGGER_EXTERNAL
            readerHadExternalBook = false
            externalBookId = null
        }
        onReader = visible
    }

    fun onSession(durationMillis: Long) {
        if (DefaultPdfPromptPolicy.isRealSession(durationMillis) && pendingNudge == null) pendingNudge = TRIGGER_READING
    }

    fun onCelebration(celebration: Celebration) {
        if (celebration !in celebrations) celebrations.addLast(celebration)
    }

    /** The next celebration to show now, or null (none waiting, or the reader is open). */
    fun nextCelebration(): Celebration? = if (onReader) null else celebrations.removeFirstOrNull()

    /** The suggestion to offer now, or null; only once no celebration is waiting. */
    fun nextNudge(): String? {
        if (onReader || celebrations.isNotEmpty()) return null
        return pendingNudge.also { pendingNudge = null }
    }

    companion object {
        const val TRIGGER_READING = "reading"
        const val TRIGGER_EXTERNAL = "external"
    }
}

/** Activity-scoped: listens to [ReadingEvents] and feeds [ReadingMoments]; renders the celebration cards. */
@HiltViewModel
class ReadingMomentsViewModel @Inject constructor(
    events: ReadingEvents,
    private val nudges: NudgeRepository,
    private val finishedSummary: GetFinishedBookSummaryUseCase,
    private val renderer: ShareCardRenderer,
    private val analytics: Analytics,
) : ViewModel() {

    private val moments = ReadingMoments()

    private val celebrationState = MutableStateFlow<Celebration?>(null)
    val celebration: StateFlow<Celebration?> = celebrationState.asStateFlow()

    private val nudgeState = MutableStateFlow<String?>(null)

    /** A default-PDF suggestion trigger to hand to the default-PDF flow (which applies its own limits). */
    val nudgeRequest: StateFlow<String?> = nudgeState.asStateFlow()

    init {
        viewModelScope.launch {
            events.events.collect { event ->
                when (event) {
                    is ReadingEvent.SessionRecorded -> moments.onSession(event.durationMillis)
                    is ReadingEvent.BookFinished -> finishedSummary(event.bookId)?.let { moments.onCelebration(Celebration.Finished(it)) }
                    is ReadingEvent.StreakReached -> {
                        val celebrated = nudges.observe().first().celebratedStreaks
                        StreakMilestones.toCelebrate(event.days, celebrated)?.let { days ->
                            nudges.markStreakCelebrated(days)
                            moments.onCelebration(Celebration.Streak(days))
                        }
                    }
                }
                deliver()
            }
        }
    }

    fun onExternalBook(bookId: Long) = moments.onExternalBook(bookId)

    fun onReaderVisible(visible: Boolean) {
        moments.onReaderVisible(visible)
        deliver()
    }

    fun onCelebrationDone() {
        celebrationState.value = null
        deliver()
    }

    fun onNudgeHandled() {
        nudgeState.value = null
    }

    suspend fun render(card: ShareCard, format: ShareFormat, footer: ShareFooter): Uri = renderer.render(card, format, footer)

    fun onShown(type: String, format: String) =
        analytics.track(AnalyticsEvents.SHARE_CARD_SHOWN, SCREEN, mapOf("type" to type, "format" to format))

    fun onShared(type: String, format: String, target: String) =
        analytics.track(AnalyticsEvents.SHARE_CARD_SHARED, SCREEN, mapOf("type" to type, "format" to format, "target" to target))

    private fun deliver() {
        if (celebrationState.value != null || nudgeState.value != null) return
        moments.nextCelebration()?.let {
            celebrationState.value = it
            return
        }
        moments.nextNudge()?.let { nudgeState.value = it }
    }

    private companion object {
        const val SCREEN = "celebration"
    }
}
