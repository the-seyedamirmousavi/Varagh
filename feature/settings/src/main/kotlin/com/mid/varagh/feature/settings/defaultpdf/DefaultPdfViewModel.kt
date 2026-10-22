package com.mid.varagh.feature.settings.defaultpdf

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.nudge.DefaultPdfPromptPolicy
import com.mid.varagh.core.domain.nudge.DefaultPdfStatusSource
import com.mid.varagh.core.domain.nudge.NudgeRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.DefaultPdfStatus
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import javax.inject.Inject

/** Where the "make Varagh your PDF app" flow stands; each value is one sheet (or none). */
sealed interface DefaultPdfStep {
    data object Hidden : DefaultPdfStep

    /** No default yet: "in the next window choose Varagh and tap Always". */
    data object Intro : DefaultPdfStep

    /** Another app is the default: its "Open by default" settings must be cleared first. */
    data class ClearOther(val label: String, val packageName: String) : DefaultPdfStep

    /** Varagh already opens PDFs (started from Settings). */
    data object AlreadyDefault : DefaultPdfStep

    /** The guide came back to Varagh and Varagh is now the default. */
    data object Success : DefaultPdfStep

    /** The guide came back but only "Just once" was chosen. */
    data object JustOnce : DefaultPdfStep

    /** The system screen could not be opened: written steps only. */
    data class ManualOnly(val label: String?) : DefaultPdfStep
}

/** Something only the UI can do (start another activity). */
sealed interface DefaultPdfAction {
    /** ACTION_VIEW on the guide PDF, without a chooser, so Android asks "Just once / Always". */
    data object OpenGuide : DefaultPdfAction

    /** Settings.ACTION_APPLICATION_DETAILS_SETTINGS of [packageName]. */
    data class OpenAppSettings(val packageName: String) : DefaultPdfAction
}

/** The small card offered after reading; [trigger] is "reading" or "external" (a book opened from another app). */
data class DefaultPdfNudge(val trigger: String)

/**
 * The "make Varagh the default PDF app" flow. Activity-scoped: MainActivity reports the guide coming back,
 * the app shell shows the sheets and the gentle card, Settings starts it from its row.
 */
@HiltViewModel
class DefaultPdfViewModel @Inject constructor(
    private val statusSource: DefaultPdfStatusSource,
    private val nudges: NudgeRepository,
    private val analytics: Analytics,
    private val time: TimeProvider,
) : ViewModel() {

    private val statusState = MutableStateFlow<DefaultPdfStatus?>(null)

    /** Null until first read; refreshed on every resume. */
    val status: StateFlow<DefaultPdfStatus?> = statusState.asStateFlow()

    private val stepState = MutableStateFlow<DefaultPdfStep>(DefaultPdfStep.Hidden)
    val step: StateFlow<DefaultPdfStep> = stepState.asStateFlow()

    private val nudgeState = MutableStateFlow<DefaultPdfNudge?>(null)
    val nudge: StateFlow<DefaultPdfNudge?> = nudgeState.asStateFlow()

    private val actions = Channel<DefaultPdfAction>(Channel.BUFFERED)
    val actionFlow: Flow<DefaultPdfAction> = actions.receiveAsFlow()

    private var trigger = "settings"
    private var awaitingSettings = false
    private var awaitingGuide = false

    init {
        viewModelScope.launch {
            val status = refresh()
            val state = nudges.observe().first()
            if (!state.initialPdfStatusReported) {
                analytics.track(AnalyticsEvents.DEFAULT_PDF_INITIAL_STATUS, SCREEN, statusProps(status))
                nudges.markInitialPdfStatusReported()
            }
        }
    }

    /** From the Settings row: always allowed, no counting. */
    fun start(from: String = "settings") {
        trigger = from
        viewModelScope.launch {
            val status = refresh()
            if (from == "settings") analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_ACCEPTED, SCREEN, statusProps(status) + ("trigger" to from))
            stepState.value = firstStep(status)
        }
    }

    /**
     * After reading: shows the card only when [DefaultPdfPromptPolicy] allows it (not on first run, at most three
     * times, a week apart, never after "never ask", never when Varagh already opens PDFs). Returns whether it showed.
     */
    suspend fun offerNudge(from: String): Boolean {
        if (nudgeState.value != null || stepState.value != DefaultPdfStep.Hidden) return false
        val status = refresh()
        val now = time.nowMillis()
        if (!DefaultPdfPromptPolicy.mayPrompt(nudges.observe().first(), status, now)) return false
        nudges.markDefaultPdfPromptShown(now)
        nudgeState.value = DefaultPdfNudge(from)
        analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_SHOWN, SCREEN, statusProps(status) + ("trigger" to from))
        return true
    }

    fun onNudgeAccepted() {
        val from = nudgeState.value?.trigger ?: return
        nudgeState.value = null
        analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_ACCEPTED, SCREEN, mapOf("trigger" to from))
        start(from)
    }

    fun onNudgeLater() {
        val from = nudgeState.value?.trigger ?: return
        nudgeState.value = null
        analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_DISMISSED, SCREEN, mapOf("trigger" to from, "stage" to "card"))
    }

    fun onNudgeNeverAsk() {
        val from = nudgeState.value?.trigger ?: return
        nudgeState.value = null
        analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_NEVER_ASK, SCREEN, mapOf("trigger" to from))
        viewModelScope.launch { nudges.setDefaultPdfNeverAsk() }
    }

    fun onIntroContinue() {
        stepState.value = DefaultPdfStep.Hidden
        awaitingGuide = true
        actions.trySend(DefaultPdfAction.OpenGuide)
    }

    fun onClearOtherContinue() {
        val step = stepState.value as? DefaultPdfStep.ClearOther ?: return
        stepState.value = DefaultPdfStep.Hidden
        awaitingSettings = true
        actions.trySend(DefaultPdfAction.OpenAppSettings(step.packageName))
    }

    /** The guide or the settings screen could not be opened (ActivityNotFoundException): explain in words. */
    fun onLaunchFailed() {
        awaitingGuide = false
        awaitingSettings = false
        stepState.value = DefaultPdfStep.ManualOnly((statusState.value as? DefaultPdfStatus.OtherDefault)?.label)
    }

    fun onSheetDismissed() {
        val step = stepState.value
        stepState.value = DefaultPdfStep.Hidden
        if (step is DefaultPdfStep.Intro || step is DefaultPdfStep.ClearOther) {
            analytics.track(AnalyticsEvents.DEFAULT_PDF_PROMPT_DISMISSED, SCREEN, mapOf("trigger" to trigger, "stage" to stageOf(step)))
        }
    }

    /** MainActivity received the guide PDF: the reader picked Varagh in the system dialog. */
    fun onGuideOpened() {
        awaitingGuide = false
        viewModelScope.launch {
            val status = refresh()
            stepState.value = if (status is DefaultPdfStatus.VaraghIsDefault) DefaultPdfStep.Success else DefaultPdfStep.JustOnce
        }
    }

    /** On every resume: the reader may have changed the default in Settings; after clearing, go straight on. */
    fun recheck() {
        viewModelScope.launch {
            val status = refresh()
            if (!awaitingSettings) return@launch
            awaitingSettings = false
            stepState.value = when (status) {
                is DefaultPdfStatus.NoDefault -> DefaultPdfStep.Intro
                is DefaultPdfStatus.VaraghIsDefault -> DefaultPdfStep.Success
                is DefaultPdfStatus.OtherDefault -> DefaultPdfStep.ClearOther(status.label, status.packageName)
            }
        }
    }

    private fun firstStep(status: DefaultPdfStatus): DefaultPdfStep = when (status) {
        is DefaultPdfStatus.VaraghIsDefault -> DefaultPdfStep.AlreadyDefault
        is DefaultPdfStatus.NoDefault -> DefaultPdfStep.Intro
        is DefaultPdfStatus.OtherDefault -> DefaultPdfStep.ClearOther(status.label, status.packageName)
    }

    private suspend fun refresh(): DefaultPdfStatus {
        val status = withContext(Dispatchers.IO) { runCatching { statusSource.current() }.getOrDefault(DefaultPdfStatus.NoDefault) }
        val before = statusState.value
        statusState.update { status }
        if (before != null && before !is DefaultPdfStatus.VaraghIsDefault && status is DefaultPdfStatus.VaraghIsDefault) {
            analytics.track(AnalyticsEvents.DEFAULT_PDF_BECAME_DEFAULT, SCREEN, mapOf("trigger" to trigger, "from" to statusKey(before)))
        }
        return status
    }

    companion object {
        private const val SCREEN = "default_pdf"

        fun statusKey(status: DefaultPdfStatus): String = when (status) {
            is DefaultPdfStatus.VaraghIsDefault -> "varagh"
            is DefaultPdfStatus.NoDefault -> "none"
            is DefaultPdfStatus.OtherDefault -> "other"
        }

        private fun statusProps(status: DefaultPdfStatus): Map<String, Any?> =
            mapOf("status" to statusKey(status), "app" to (status as? DefaultPdfStatus.OtherDefault)?.packageName)

        private fun stageOf(step: DefaultPdfStep): String = if (step is DefaultPdfStep.ClearOther) "clear_other" else "intro"
    }
}
