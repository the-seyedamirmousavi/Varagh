package com.mid.varagh.feature.voices.business

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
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
import com.mid.varagh.core.model.BusinessKind
import com.mid.varagh.core.model.BusinessProfile
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.VoiceColors
import com.mid.varagh.feature.voices.VoicesEvents
import com.mid.varagh.core.designsystem.R as DesignR

@Composable
internal fun BusinessScreenRoute(onBack: () -> Unit, onSignIn: () -> Unit, editDetails: Boolean, onEditDetails: () -> Unit, viewModel: BusinessViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    LifecycleResumeEffect(viewModel) {
        viewModel.refresh()
        onPauseOrDispose {}
    }
    BusinessScreen(
        state = state, snackbar = snackbar, onBack = onBack, onRetry = viewModel::refresh,
        onEdit = viewModel::edit, onSave = viewModel::save, onDashboard = viewModel::openDashboard, onSignIn = onSignIn,
        onEditDetails = onEditDetails, editDetails = editDetails,
    )
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun BusinessScreen(
    state: BusinessUiState,
    snackbar: SnackbarHostState,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onEdit: ((BusinessForm) -> BusinessForm) -> Unit,
    onSave: () -> Unit,
    onDashboard: () -> Unit,
    onSignIn: () -> Unit = {},
    onEditDetails: () -> Unit = {},
    editDetails: Boolean = false,
) {
    Scaffold(
        topBar = { VaraghTopAppBar(title = stringResource(if (editDetails) R.string.business_edit_details else R.string.business_title), onBack = onBack, backContentDescription = stringResource(DesignR.string.common_back)) },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        val b = state.profile
        when {
            state.loading -> VaraghLoading(Modifier.padding(padding))
            b == null && state.error is VaraghException.Unauthorized -> VaraghEmptyState(
                icon = VaraghIcons.Profile, title = stringResource(R.string.voices_sign_in_title),
                message = stringResource(R.string.business_sign_in_message),
                actionLabel = stringResource(R.string.voices_sign_in), onAction = onSignIn, modifier = Modifier.padding(padding),
            )
            b == null -> VaraghEmptyState(
                icon = VaraghIcons.Offline, title = stringResource(state.error?.let(::errorMessageRes) ?: R.string.voices_empty_title),
                actionLabel = stringResource(DesignR.string.common_retry), onAction = onRetry, modifier = Modifier.padding(padding),
            )
            else -> Column(
                Modifier.fillMaxSize().padding(padding).imePadding().verticalScroll(rememberScrollState()).padding(VaraghSpacing.ScreenGutter).testTag("business"),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            ) {
                if (!editDetails) {
                    Hero(b)
                    if (b.enabled) {
                        androidx.compose.material3.OutlinedButton(
                            onClick = onEditDetails,
                            enabled = !state.busy,
                            modifier = Modifier.fillMaxWidth().height(52.dp).testTag("business_edit_details"),
                        ) { Text(stringResource(R.string.business_edit_details)) }
                    }
                }
                if (editDetails && b.enabled) {
                    Completeness(b)
                    Form(state.form, state.categories, onEdit)
                    Button(
                        onClick = onSave, enabled = !state.busy && state.form.dirty,
                        colors = ButtonDefaults.buttonColors(),
                        modifier = Modifier.fillMaxWidth().height(52.dp).testTag("business_save"),
                    ) { Text(stringResource(R.string.business_save), fontWeight = FontWeight.Bold) }
                    MoneyOnTheWebsite(enabled = !state.busy, onOpen = onDashboard)
                } else if (editDetails) {
                    Text(stringResource(R.string.business_off), color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
    }
}

/** What business mode is, and the switch. */
@Composable
private fun Hero(b: BusinessProfile) {
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(26.dp)).background(VoiceColors.nightBrush).padding(VaraghSpacing.Large),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text("🎙 " + stringResource(R.string.business_mode), color = VoiceColors.OnCharcoal, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Black)
        Text(
            stringResource(if (b.enabled) R.string.business_on else R.string.business_off),
            color = Color.White.copy(alpha = 0.7f), style = MaterialTheme.typography.labelLarge,
        )
        if (!b.enabled) {
            listOf(R.string.business_perk_record, R.string.business_perk_page, R.string.business_perk_profile).forEach {
                Text("✦ " + stringResource(it), color = Color.White.copy(alpha = 0.85f), style = MaterialTheme.typography.bodyMedium)
            }
        }
    }
}

@Composable
private fun Completeness(b: BusinessProfile) {
    val names = mapOf(
        "avatar" to R.string.business_check_avatar, "categories" to R.string.business_check_categories,
        "contact" to R.string.business_check_contact, "payout" to R.string.business_check_payout,
    )
    val completeness = 100 * names.keys.count { b.checklist[it] == true } / names.size
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.5f)).padding(VaraghSpacing.Large)
            .testTag("business_completeness"),
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Row {
            Text(stringResource(R.string.business_complete), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
            Text(formatNumber(completeness.toLong(), currentLocale()) + "٪", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.primary)
        }
        LinearProgressIndicator(progress = { completeness / 100f }, color = MaterialTheme.colorScheme.primary, modifier = Modifier.fillMaxWidth().height(8.dp).clip(RoundedCornerShape(4.dp)))
        names.keys.filter { b.checklist[it] != true }.mapNotNull(names::get).forEach {
            Text("○ " + stringResource(it), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Form(f: BusinessForm, categories: List<VoiceCategory>, onEdit: ((BusinessForm) -> BusinessForm) -> Unit) {
    Section(R.string.business_section_profile)
    Text(stringResource(R.string.business_kind), style = MaterialTheme.typography.labelLarge)
    FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        BusinessKind.entries.forEach { k ->
            FilterChip(selected = f.kind == k, onClick = { onEdit { it.copy(kind = k) } }, label = { Text(stringResource(kindName(k))) }, modifier = Modifier.testTag("kind_${k.name}"))
        }
    }
    Text(stringResource(R.string.business_categories), style = MaterialTheme.typography.labelLarge)
    FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        categories.forEach { c ->
            val on = c.slug in f.categories
            FilterChip(
                selected = on,
                onClick = { onEdit { it.copy(categories = if (on) it.categories - c.slug else (it.categories + c.slug).take(5)) } },
                label = { Text(c.emoji + " " + c.name) },
            )
        }
    }
    Section(R.string.business_section_contact)
    Field(f.city, R.string.business_city, "business_city") { v -> onEdit { it.copy(city = v.take(60)) } }
    Field(f.website, R.string.business_website, "business_website", ltr = true, keyboard = KeyboardType.Uri) { v -> onEdit { it.copy(website = v.trim()) } }
    Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        Field(f.instagram, R.string.business_instagram, "business_instagram", Modifier.weight(1f), ltr = true) { v -> onEdit { it.copy(instagram = v.trim()) } }
        Field(f.telegram, R.string.business_telegram, "business_telegram", Modifier.weight(1f), ltr = true) { v -> onEdit { it.copy(telegram = v.trim()) } }
    }
    Field(f.youtube, R.string.business_youtube, "business_youtube", ltr = true) { v -> onEdit { it.copy(youtube = v.trim()) } }
    Field(f.contactEmail, R.string.business_email, "business_email", ltr = true, keyboard = KeyboardType.Email) { v -> onEdit { it.copy(contactEmail = v.trim()) } }
}

/** The only word about money in the app: it is followed on the website. */
@Composable
private fun MoneyOnTheWebsite(enabled: Boolean, onOpen: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.5f)).padding(VaraghSpacing.Large)
            .testTag("business_money_web"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text(stringResource(R.string.business_money_title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
        Text(stringResource(R.string.business_money_body), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        androidx.compose.material3.OutlinedButton(
            onClick = onOpen, enabled = enabled,
            colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.onSurface),
            border = androidx.compose.foundation.BorderStroke(1.dp, MaterialTheme.colorScheme.onSurface.copy(alpha = 0.35f)),
            modifier = Modifier.fillMaxWidth().height(48.dp).testTag("business_dashboard"),
        ) {
            Text(stringResource(R.string.business_money_open))
        }
    }
}

@Composable
private fun Section(text: Int) {
    Spacer(Modifier.height(4.dp))
    Text(stringResource(text), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
}

@Composable
private fun Field(
    value: String,
    label: Int,
    tag: String,
    modifier: Modifier = Modifier.fillMaxWidth(),
    singleLine: Boolean = true,
    ltr: Boolean = false,
    keyboard: KeyboardType = KeyboardType.Text,
    onChange: (String) -> Unit,
) {
    OutlinedTextField(
        value = value, onValueChange = onChange, label = { Text(stringResource(label)) }, singleLine = singleLine, minLines = if (singleLine) 1 else 3,
        textStyle = if (ltr) MaterialTheme.typography.bodyLarge.copy(textDirection = TextDirection.Ltr) else MaterialTheme.typography.bodyLarge,
        keyboardOptions = KeyboardOptions(keyboardType = keyboard), modifier = modifier.testTag(tag),
    )
}

internal fun kindName(kind: BusinessKind): Int = when (kind) {
    BusinessKind.NARRATOR -> R.string.business_kind_narrator
    BusinessKind.PODCASTER -> R.string.business_kind_podcaster
    BusinessKind.AUTHOR -> R.string.business_kind_author
    BusinessKind.PUBLISHER -> R.string.business_kind_publisher
    BusinessKind.TEACHER -> R.string.business_kind_teacher
    BusinessKind.OTHER -> R.string.business_kind_other
}

/** Shown instead of the studio while business mode is off. */
@Composable
internal fun BusinessGate(onBusiness: () -> Unit, modifier: Modifier = Modifier) {
    Column(
        modifier.fillMaxWidth().padding(VaraghSpacing.ScreenGutter).clip(RoundedCornerShape(26.dp)).background(VoiceColors.nightBrush).padding(VaraghSpacing.Large)
            .testTag("business_gate"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text("🎙 " + stringResource(R.string.business_gate_title), color = VoiceColors.OnCharcoal, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Black)
        Text(stringResource(R.string.business_gate_body), color = Color.White.copy(alpha = 0.8f), style = MaterialTheme.typography.bodyMedium)
        Button(
            onClick = onBusiness, colors = ButtonDefaults.buttonColors(),
            modifier = Modifier.fillMaxWidth().height(52.dp).testTag("business_gate_open"),
        ) { Text(stringResource(R.string.business_gate_open), fontWeight = FontWeight.Bold) }
    }
}
