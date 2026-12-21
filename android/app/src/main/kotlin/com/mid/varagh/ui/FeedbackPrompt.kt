package com.mid.varagh.ui

import android.content.Context
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.BuildConfig
import com.mid.varagh.R
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.FeedbackRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.SurveyConfig
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/** What the feedback dialog shows now. */
data class FeedbackUiState(
    /** periodic (the survey asked) or settings (the reader asked). */
    val trigger: String,
    val question: String,
    val sending: Boolean = false,
    val sent: Boolean = false,
    val error: Throwable? = null,
)

/**
 * The reader's opinion: the survey shows itself now and then (the panel chooses after how many days of use and how
 * often), and Settings opens it at any time. Never on the first start and never over an open book.
 */
@HiltViewModel
class FeedbackViewModel @Inject constructor(
    @ApplicationContext private val context: Context,
    private val feedback: FeedbackRepository,
    private val appConfig: AppConfigRepository,
    private val analytics: Analytics,
    private val flags: FeatureFlags,
) : ViewModel() {

    private val _state = MutableStateFlow<FeedbackUiState?>(null)
    val state: StateFlow<FeedbackUiState?> = _state.asStateFlow()

    private val prefs get() = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
    private var screen: String? = null

    init {
        if (flags.isStoreEnabled) {
            val now = System.currentTimeMillis()
            if (!prefs.contains(KEY_FIRST)) prefs.edit().putLong(KEY_FIRST, now).apply()
            viewModelScope.launch {
                delay(SETTLE_MS) // not the moment the app opens: let the reader arrive first
                runCatching { appConfig.config.first().survey }.getOrNull()?.let { survey ->
                    if (isDue(survey, System.currentTimeMillis())) open("periodic", survey.question)
                }
            }
        }
    }

    /** The screen the reader is on (sent with the answer). */
    fun onScreen(name: String?) {
        screen = name
    }

    /** Settings ‹ send feedback ›. */
    fun openFromSettings() {
        viewModelScope.launch {
            val question = runCatching { appConfig.config.first().survey.question }.getOrNull().orEmpty()
            open("settings", question)
        }
    }

    private fun open(trigger: String, question: String) {
        if (_state.value != null) return
        if (trigger == "periodic") prefs.edit().putLong(KEY_LAST_SHOWN, System.currentTimeMillis()).apply()
        _state.value = FeedbackUiState(trigger, question)
        analytics.track(AnalyticsEvents.FEEDBACK_SHOWN, screen, mapOf("trigger" to trigger))
    }

    fun send(rating: Int?, category: String?, message: String) {
        val s = _state.value ?: return
        if (s.sending) return
        _state.update { it?.copy(sending = true, error = null) }
        viewModelScope.launch {
            try {
                feedback.send(rating?.takeIf { it in 1..5 }, category, message, s.trigger, BuildConfig.VERSION_NAME, screen)
                analytics.track(AnalyticsEvents.FEEDBACK_SENT, screen, mapOf("rating" to rating, "category" to category, "trigger" to s.trigger))
                _state.update { it?.copy(sending = false, sent = true) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it?.copy(sending = false, error = e) }
            }
        }
    }

    /** Closed without sending; [never] stops the periodic survey on this phone (Settings still offers it). */
    fun dismiss(never: Boolean = false) {
        val s = _state.value ?: return
        _state.value = null
        if (s.sent) return
        if (never) prefs.edit().putBoolean(KEY_NEVER, true).apply()
        analytics.track(AnalyticsEvents.FEEDBACK_DISMISSED, screen, mapOf("trigger" to s.trigger, "never" to never))
    }

    private fun isDue(survey: SurveyConfig, now: Long): Boolean = isSurveyDue(
        survey, now, firstSeen = prefs.getLong(KEY_FIRST, now), lastShown = prefs.getLong(KEY_LAST_SHOWN, 0L), never = prefs.getBoolean(KEY_NEVER, false),
    )

    companion object {
        private const val PREFS = "varagh_survey"
        private const val KEY_FIRST = "first_seen"
        private const val KEY_LAST_SHOWN = "last_shown"
        private const val KEY_NEVER = "never"
        private const val SETTLE_MS = 20_000L
        private const val DAY_MS = 24L * 60 * 60 * 1000

        /** The periodic survey is due [SurveyConfig.firstAfterDays] after the first start, then every [SurveyConfig.everyDays]. */
        fun isSurveyDue(survey: SurveyConfig, now: Long, firstSeen: Long, lastShown: Long, never: Boolean): Boolean {
            if (!survey.enabled || never) return false
            if (now - firstSeen < survey.firstAfterDays * DAY_MS) return false
            return lastShown == 0L || now - lastShown >= survey.everyDays * DAY_MS
        }
    }
}

@Composable
fun FeedbackDialog(state: FeedbackUiState, onSend: (Int?, String?, String) -> Unit, onDismiss: (never: Boolean) -> Unit) {
    if (state.sent) {
        LaunchedEffect(Unit) {
            delay(1_800)
            onDismiss(false)
        }
        AlertDialog(
            onDismissRequest = { onDismiss(false) },
            title = { Text(stringResource(R.string.feedback_thanks_title)) },
            text = { Text(stringResource(R.string.feedback_thanks_body)) },
            confirmButton = { TextButton(onClick = { onDismiss(false) }) { Text(stringResource(R.string.feedback_close)) } },
        )
        return
    }
    var message by rememberSaveable { mutableStateOf("") }
    AlertDialog(
        onDismissRequest = { onDismiss(false) },
        modifier = Modifier.testTag("feedback_dialog"),
        title = { Text(state.question.ifBlank { stringResource(R.string.feedback_default_question) }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                OutlinedTextField(
                    value = message,
                    onValueChange = { if (it.length <= 2000) message = it },
                    placeholder = { Text(stringResource(R.string.feedback_message_hint)) },
                    modifier = Modifier.fillMaxWidth().heightIn(min = 110.dp).testTag("feedback_message"),
                )
                state.error?.let { Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall) }
                if (state.trigger == "periodic") {
                    TextButton(onClick = { onDismiss(true) }) { Text(stringResource(R.string.feedback_never), style = MaterialTheme.typography.bodySmall) }
                }
            }
        },
        confirmButton = {
            VaraghPrimaryButton(
                text = stringResource(R.string.feedback_send),
                onClick = { onSend(null, null, message.trim()) },
                enabled = !state.sending && message.isNotBlank(),
                modifier = Modifier.testTag("feedback_send"),
            )
        },
        dismissButton = { TextButton(onClick = { onDismiss(false) }) { Text(stringResource(R.string.feedback_later)) } },
    )
}
