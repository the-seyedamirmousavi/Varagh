package com.mid.varagh.core.sharing

import android.net.Uri
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.spring
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.Text
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghTextButton
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import kotlinx.coroutines.launch

/**
 * A bottom sheet that previews a share image and sends it: Instagram story, any app, or the gallery; with a choice
 * between the square card and the 9:16 story. Always has "Later" and never insists.
 *
 * [render] draws the card in a format (off the main thread) and returns its content:// uri. [onShown] and [onShared]
 * report to analytics (format key, target key).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ShareCardSheet(
    title: String,
    subtitle: String?,
    celebrate: Boolean,
    facebookAppId: String,
    render: suspend (ShareFormat) -> Uri,
    onShown: (format: String) -> Unit,
    onShared: (format: String, target: String) -> Unit,
    onDismiss: () -> Unit,
    initialFormat: ShareFormat = ShareFormat.Story,
) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val sheet = rememberModalBottomSheetState(skipPartiallyExpanded = true)
    var format by rememberSaveable { mutableStateOf(initialFormat) }
    var image by remember { mutableStateOf<Uri?>(null) }
    var message by remember { mutableStateOf<String?>(null) }
    val saved = stringResource(R.string.share_saved_to_gallery)
    val saveFailed = stringResource(R.string.share_save_failed)
    val chooserTitle = stringResource(R.string.share_chooser_title)

    LaunchedEffect(format) {
        image = null
        image = render(format)
        onShown(format.key)
    }

    ModalBottomSheet(onDismissRequest = onDismiss, sheetState = sheet) {
        Column(
            Modifier
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = VaraghSpacing.ScreenGutter)
                .navigationBarsPadding()
                .testTag("share_sheet"),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            val pop = remember { Animatable(if (celebrate) 0.6f else 1f) }
            LaunchedEffect(Unit) { pop.animateTo(1f, spring(dampingRatio = Spring.DampingRatioMediumBouncy)) }
            if (celebrate) Text("🎉", style = MaterialTheme.typography.displaySmall, modifier = Modifier.scale(pop.value))
            Text(title, style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center)
            subtitle?.let { Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center) }

            Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                FilterChip(selected = format == ShareFormat.Story, onClick = { format = ShareFormat.Story }, label = { Text(stringResource(R.string.share_format_story)) })
                FilterChip(selected = format == ShareFormat.Square, onClick = { format = ShareFormat.Square }, label = { Text(stringResource(R.string.share_format_square)) })
            }
            Box(
                Modifier
                    .height(if (format == ShareFormat.Story) 360.dp else 280.dp)
                    .width(if (format == ShareFormat.Story) 202.dp else 224.dp)
                    .clip(MaterialTheme.shapes.medium)
                    .scale(pop.value),
                contentAlignment = Alignment.Center,
            ) {
                val current = image
                if (current == null) {
                    CircularProgressIndicator()
                } else {
                    // Fit: the whole card is always visible in the preview, whatever its shape.
                    AsyncImage(
                        model = current,
                        contentDescription = stringResource(R.string.share_preview),
                        contentScale = ContentScale.Fit,
                        modifier = Modifier.fillMaxSize(),
                    )
                }
            }
            message?.let { Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.primary) }

            val ready = image != null
            VaraghPrimaryButton(
                text = stringResource(R.string.share_to_instagram_story),
                enabled = ready,
                onClick = {
                    val shown = image ?: return@VaraghPrimaryButton
                    scope.launch {
                        // A story is always 9:16: Instagram fills the screen with its background image and would crop
                        // the sides of the square card, so the story always gets the 9:16 version of the same card.
                        val uri = if (format == ShareFormat.Story) shown else render(ShareFormat.Story)
                        val sent = ShareFormat.Story.key
                        // Instagram's own story intent; if it is not installed or refuses, the normal share sheet.
                        if (ShareTargets.toInstagramStory(context, uri, facebookAppId)) {
                            onShared(sent, ShareTarget.Instagram.key)
                        } else {
                            ShareTargets.share(context, uri, chooserTitle)
                            onShared(sent, ShareTarget.Share.key)
                        }
                    }
                },
                modifier = Modifier.fillMaxWidth(),
            )
            VaraghTextButton(text = stringResource(R.string.share_other_apps), onClick = {
                val uri = image ?: return@VaraghTextButton
                ShareTargets.share(context, uri, chooserTitle)
                onShared(format.key, ShareTarget.Share.key)
            })
            if (ShareTargets.canSaveToGallery) {
                VaraghTextButton(text = stringResource(R.string.share_save_to_gallery), onClick = {
                    val uri = image ?: return@VaraghTextButton
                    scope.launch {
                        val ok = ShareTargets.saveToGallery(context, uri, "varagh-${System.currentTimeMillis()}.png")
                        message = if (ok) saved else saveFailed
                        if (ok) onShared(format.key, ShareTarget.Gallery.key)
                    }
                })
            }
            VaraghTextButton(text = stringResource(R.string.share_later), onClick = onDismiss)
            Box(Modifier.height(VaraghSpacing.Medium))
        }
    }
}
