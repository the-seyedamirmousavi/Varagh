package com.mid.varagh.feature.settings.defaultpdf

import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghTextButton
import com.mid.varagh.core.designsystem.theme.VaraghDimens
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.DefaultPdfStatus
import com.mid.varagh.core.sharing.GuidePdf
import com.mid.varagh.feature.settings.R

/**
 * Shows the sheets of the default-PDF flow and starts the system screens it needs. Place once, high in the
 * app (it rechecks the status every time the app comes back to the foreground).
 */
@Composable
fun DefaultPdfFlowHost(viewModel: DefaultPdfViewModel) {
    val context = LocalContext.current
    val step by viewModel.step.collectAsStateWithLifecycle()
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.recheck() }
    LaunchedEffect(viewModel) {
        viewModel.actionFlow.collect { action ->
            val ok = when (action) {
                DefaultPdfAction.OpenGuide -> openGuide(context)
                is DefaultPdfAction.OpenAppSettings -> openAppSettings(context, action.packageName)
            }
            if (!ok) viewModel.onLaunchFailed()
        }
    }
    when (val current = step) {
        DefaultPdfStep.Hidden -> Unit
        DefaultPdfStep.Intro -> FlowSheet(
            title = stringResource(R.string.default_pdf_intro_title),
            body = stringResource(R.string.default_pdf_intro_body),
            primary = stringResource(R.string.default_pdf_continue),
            onPrimary = viewModel::onIntroContinue,
            secondary = stringResource(R.string.default_pdf_later),
            onDismiss = viewModel::onSheetDismissed,
        )
        is DefaultPdfStep.ClearOther -> FlowSheet(
            title = stringResource(R.string.default_pdf_clear_title),
            body = stringResource(R.string.default_pdf_clear_body, current.label),
            primary = stringResource(R.string.default_pdf_continue),
            onPrimary = viewModel::onClearOtherContinue,
            secondary = stringResource(R.string.default_pdf_later),
            onDismiss = viewModel::onSheetDismissed,
        )
        DefaultPdfStep.AlreadyDefault, DefaultPdfStep.Success -> FlowSheet(
            title = stringResource(R.string.default_pdf_is_default),
            body = stringResource(R.string.default_pdf_is_default_body),
            primary = stringResource(R.string.default_pdf_ok),
            onPrimary = viewModel::onSheetDismissed,
            onDismiss = viewModel::onSheetDismissed,
        )
        DefaultPdfStep.JustOnce -> FlowSheet(
            title = stringResource(R.string.default_pdf_just_once_title),
            body = stringResource(R.string.default_pdf_just_once_body),
            primary = stringResource(R.string.default_pdf_try_again),
            onPrimary = viewModel::onIntroContinue,
            secondary = stringResource(R.string.default_pdf_later),
            onDismiss = viewModel::onSheetDismissed,
        )
        is DefaultPdfStep.ManualOnly -> FlowSheet(
            title = stringResource(R.string.default_pdf_manual_title),
            body = current.label?.let { stringResource(R.string.default_pdf_manual_body_other, it) }
                ?: stringResource(R.string.default_pdf_manual_body),
            primary = stringResource(R.string.default_pdf_ok),
            onPrimary = viewModel::onSheetDismissed,
            onDismiss = viewModel::onSheetDismissed,
        )
    }
}

/**
 * The gentle suggestion after reading: three choices, nothing forced. [trigger] "external" means the book came
 * from another app ("next time open PDFs straight in Varagh?").
 */
@Composable
fun DefaultPdfNudgeCard(
    nudge: DefaultPdfNudge,
    onYes: () -> Unit,
    onLater: () -> Unit,
    onNeverAsk: () -> Unit,
    modifier: Modifier = Modifier,
) {
    Surface(
        modifier = modifier.testTag("default_pdf_nudge"),
        shape = MaterialTheme.shapes.large,
        color = MaterialTheme.colorScheme.surface,
        shadowElevation = VaraghDimens.BarElevation * 2,
    ) {
        Column(Modifier.padding(VaraghSpacing.CardPadding), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            Text(
                stringResource(if (nudge.trigger == "external") R.string.default_pdf_nudge_external else R.string.default_pdf_nudge_reading),
                style = MaterialTheme.typography.titleMedium,
            )
            Text(stringResource(R.string.default_pdf_nudge_body), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                VaraghTextButton(stringResource(R.string.default_pdf_yes), onClick = onYes, modifier = Modifier.testTag("default_pdf_yes"))
                VaraghTextButton(stringResource(R.string.default_pdf_later), onClick = onLater)
                VaraghTextButton(stringResource(R.string.default_pdf_never_ask), onClick = onNeverAsk, modifier = Modifier.testTag("default_pdf_never"))
            }
        }
    }
}

/** "Varagh" / "{app}" / "Not set" for the Settings row. */
@Composable
fun defaultPdfStatusLabel(status: DefaultPdfStatus?): String = when (status) {
    null -> ""
    is DefaultPdfStatus.VaraghIsDefault -> stringResource(R.string.default_pdf_status_varagh)
    is DefaultPdfStatus.NoDefault -> stringResource(R.string.default_pdf_status_none)
    is DefaultPdfStatus.OtherDefault -> status.label
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun FlowSheet(
    title: String,
    body: String,
    primary: String,
    onPrimary: () -> Unit,
    onDismiss: () -> Unit,
    secondary: String? = null,
) {
    ModalBottomSheet(onDismissRequest = onDismiss, sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)) {
        Column(
            Modifier
                .fillMaxWidth()
                .padding(horizontal = VaraghSpacing.ScreenGutter)
                .navigationBarsPadding()
                .padding(bottom = VaraghSpacing.Large)
                .testTag("default_pdf_sheet"),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            Text(title, style = MaterialTheme.typography.titleLarge)
            Text(body, style = MaterialTheme.typography.bodyLarge, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Start)
            VaraghPrimaryButton(text = primary, onClick = onPrimary, modifier = Modifier.fillMaxWidth())
            secondary?.let { VaraghTextButton(text = it, onClick = onDismiss, modifier = Modifier.fillMaxWidth()) }
        }
    }
}

/** ACTION_VIEW on the guide, no chooser: with no default Android itself asks "Just once / Always". */
private fun openGuide(context: Context): Boolean = try {
    val uri = GuidePdf.uri(context)
    context.startActivity(
        Intent(Intent.ACTION_VIEW)
            .setDataAndType(uri, "application/pdf")
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION),
    )
    true
} catch (e: ActivityNotFoundException) {
    false
} catch (e: java.io.IOException) {
    false
}

private fun openAppSettings(context: Context, packageName: String): Boolean = try {
    context.startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))
    true
} catch (e: ActivityNotFoundException) {
    false
} catch (e: SecurityException) {
    false
}
