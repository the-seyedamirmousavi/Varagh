package com.mid.varagh.feature.voices.referral

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.runtime.CompositionLocalProvider
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.ReferralState
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.ReferralUiState
import com.mid.varagh.feature.voices.ReferralViewModel
import com.mid.varagh.feature.voices.VoiceColors
import com.mid.varagh.feature.voices.VoicesEvents
import kotlinx.coroutines.launch
import com.mid.varagh.core.designsystem.R as DesignR

@Composable
internal fun ReferralScreenRoute(onBack: () -> Unit, onSignIn: () -> Unit, viewModel: ReferralViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val copied = stringResource(R.string.referral_copied)
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    LifecycleResumeEffect(viewModel) {
        viewModel.refresh()
        onPauseOrDispose {}
    }
    ReferralScreen(
        state = state, snackbar = snackbar, onBack = onBack, onRetry = viewModel::refresh, onCode = viewModel::onCode, onRedeem = viewModel::redeem,
        onSignIn = onSignIn,
        onCopy = { code ->
            (context.getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager).setPrimaryClip(ClipData.newPlainText("Varagh", code))
            scope.launch { snackbar.showSnackbar(copied) }
        },
        onShare = { text ->
            viewModel.shared()
            runCatching {
                context.startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text), null)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            }
        },
    )
}

@Composable
internal fun ReferralScreen(
    state: ReferralUiState,
    snackbar: SnackbarHostState,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onCode: (String) -> Unit,
    onRedeem: () -> Unit,
    onCopy: (String) -> Unit,
    onShare: (String) -> Unit,
    onSignIn: () -> Unit = {},
) {
    Scaffold(
        topBar = { VaraghTopAppBar(title = stringResource(R.string.referral_title), onBack = onBack, backContentDescription = stringResource(DesignR.string.common_back)) },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        val r = state.referral
        when {
            state.loading -> VaraghLoading(Modifier.padding(padding))
            r == null && state.error is VaraghException.Unauthorized -> VaraghEmptyState(
                icon = VaraghIcons.Profile, title = stringResource(R.string.voices_sign_in_title),
                message = stringResource(R.string.referral_sign_in_message),
                actionLabel = stringResource(R.string.voices_sign_in), onAction = onSignIn, modifier = Modifier.padding(padding),
            )
            r == null -> VaraghEmptyState(
                icon = VaraghIcons.Offline, title = stringResource(state.error?.let(::errorMessageRes) ?: R.string.voices_empty_title),
                actionLabel = stringResource(DesignR.string.common_retry), onAction = onRetry, modifier = Modifier.padding(padding),
            )
            else -> {
                val shareText = stringResource(R.string.referral_share_text, r.code, r.link)
                LazyColumn(
                    Modifier.fillMaxSize().padding(padding).testTag("referral"),
                    contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
                    verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                ) {
                    item { Hero(r) }
                    item { CodeCard(r, onCopy = { onCopy(r.code) }, onShare = { onShare(shareText) }) }
                    item { Steps(r.minMinutes) }
                    r.invitedBy?.let { item { Text(stringResource(R.string.referral_invited_by, it), style = MaterialTheme.typography.titleSmall, modifier = Modifier.testTag("referral_invited_by")) } }
                    if (r.canRedeem) item { RedeemCard(state.code, state.busy, onCode, onRedeem) }
                    item { Text(stringResource(R.string.referral_body, formatNumber(r.minMinutes.toLong(), currentLocale())), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
                }
            }
        }
    }
}

/** White on charcoal, like the logo: a ring that fills friend by friend towards the next three months of gold. */
@Composable
private fun Hero(r: ReferralState) {
    val locale = currentLocale()
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(30.dp)).background(VoiceColors.nightBrush).padding(VaraghSpacing.Large),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Box(Modifier.size(168.dp).testTag("referral_ring"), contentAlignment = Alignment.Center) {
            ProgressRing(r.progress.toFloat() / r.every.coerceAtLeast(1))
            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                Text(formatNumber(r.progress.toLong(), locale), color = VoiceColors.OnCharcoal, fontSize = 48.sp, fontWeight = FontWeight.Black)
                Text(stringResource(R.string.referral_progress, formatNumber(r.progress.toLong(), locale), formatNumber(r.every.toLong(), locale)),
                    color = Color.White.copy(alpha = 0.7f), style = MaterialTheme.typography.labelMedium)
            }
        }
        Text(
            "👑 " + stringResource(R.string.referral_hero, formatNumber(r.every.toLong(), locale), formatNumber(r.rewardDays.toLong(), locale)),
            color = VoiceColors.OnCharcoal, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Black, textAlign = TextAlign.Center,
        )
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
            Text(stringResource(R.string.referral_qualified, formatNumber(r.qualified.toLong(), locale)), color = Color.White.copy(alpha = 0.8f), style = MaterialTheme.typography.labelLarge)
            if (r.pending > 0) Text(stringResource(R.string.referral_pending, formatNumber(r.pending.toLong(), locale)), color = Color.White.copy(alpha = 0.6f), style = MaterialTheme.typography.labelLarge)
        }
        if (r.rewards > 0) Text(stringResource(R.string.referral_rewards, formatNumber(r.rewards.toLong(), locale)), color = VoiceColors.OnCharcoal, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
    }
}

@Composable
private fun ProgressRing(fraction: Float) {
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    Canvas(Modifier.fillMaxSize()) {
        val stroke = 14.dp.toPx()
        val inset = stroke / 2
        val arc = Size(size.width - stroke, size.height - stroke)
        drawArc(Color.White.copy(alpha = 0.1f), 0f, 360f, false, Offset(inset, inset), arc, style = Stroke(stroke))
        val sweep = 360f * fraction.coerceIn(0f, 1f)
        if (sweep > 0f) {
            drawArc(VoiceColors.ring, -90f, if (rtl) -sweep else sweep, false, Offset(inset, inset), arc, style = Stroke(stroke, cap = StrokeCap.Round))
        }
    }
}

@Composable
private fun CodeCard(r: ReferralState, onCopy: () -> Unit, onShare: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(24.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.5f)).padding(VaraghSpacing.Large),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text(stringResource(R.string.referral_your_code), style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.onSurfaceVariant)
        CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
            Text(r.code, fontFamily = FontFamily.Monospace, fontSize = 34.sp, fontWeight = FontWeight.Black, letterSpacing = 6.sp, modifier = Modifier.testTag("referral_code"))
        }
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            OutlinedButton(onClick = onCopy, modifier = Modifier.weight(1f).testTag("referral_copy")) { Text(stringResource(R.string.referral_copy)) }
            Button(
                onClick = onShare,
                colors = ButtonDefaults.buttonColors(),
                modifier = Modifier.weight(2f).testTag("referral_share"),
            ) { Text("🤝  " + stringResource(R.string.referral_share), fontWeight = FontWeight.Bold) }
        }
    }
}

@Composable
private fun Steps(minMinutes: Int) {
    val locale = currentLocale()
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        listOf(
            stringResource(R.string.referral_step_share),
            stringResource(R.string.referral_step_join),
            stringResource(R.string.referral_step_read, formatNumber(minMinutes.toLong(), locale)),
        ).forEachIndexed { i, text ->
            Column(
                Modifier.weight(1f).clip(RoundedCornerShape(20.dp)).background(MaterialTheme.colorScheme.primary.copy(alpha = 0.08f)).padding(VaraghSpacing.Medium),
                verticalArrangement = Arrangement.spacedBy(6.dp),
            ) {
                Box(Modifier.size(30.dp).clip(CircleShape).background(MaterialTheme.colorScheme.primary), contentAlignment = Alignment.Center) {
                    Text(formatNumber((i + 1).toLong(), locale), color = MaterialTheme.colorScheme.onPrimary, fontWeight = FontWeight.Bold)
                }
                Text(text, style = MaterialTheme.typography.labelMedium)
            }
        }
    }
}

/** A new reader enters the code of the friend who brought them. */
@Composable
private fun RedeemCard(code: String, busy: Boolean, onCode: (String) -> Unit, onRedeem: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(24.dp)).background(VoiceColors.Mint.copy(alpha = 0.1f)).padding(VaraghSpacing.Large),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text("🌱 " + stringResource(R.string.referral_have_code), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
        Row(verticalAlignment = Alignment.CenterVertically) {
            OutlinedTextField(
                value = code, onValueChange = onCode, singleLine = true, placeholder = { Text(stringResource(R.string.referral_code_hint)) },
                keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Characters),
                modifier = Modifier.weight(1f).testTag("referral_input"),
            )
            Spacer(Modifier.width(VaraghSpacing.Small))
            Button(onClick = onRedeem, enabled = code.length >= 4 && !busy, modifier = Modifier.height(56.dp).testTag("referral_redeem")) {
                Text(stringResource(R.string.referral_redeem))
            }
        }
    }
}
