package com.mid.varagh.feature.audio

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.designsystem.component.CoverImage
import android.os.Build
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBackIos
import androidx.compose.material.icons.automirrored.rounded.QueueMusic
import androidx.compose.material.icons.rounded.Bedtime
import androidx.compose.material.icons.rounded.Forward30
import androidx.compose.material.icons.rounded.GraphicEq
import androidx.compose.material.icons.rounded.Pause
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.Replay10
import androidx.compose.material.icons.rounded.SkipNext
import androidx.compose.material.icons.rounded.SkipPrevious
import androidx.compose.material.icons.rounded.Speed
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.Slider
import androidx.compose.material3.SliderDefaults
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.blur
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.BrandColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import java.text.NumberFormat
import java.util.Locale

@Composable
internal fun AudioPlayerScreenRoute(onBack: () -> Unit, viewModel: AudioPlayerViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    AudioPlayerScreen(
        state = state,
        onBack = onBack,
        onRetry = viewModel::load,
        onSave = viewModel::saveOffline,
        onPlayPause = viewModel::playPause,
        onNext = viewModel::nextChapter,
        onPrevious = viewModel::previousChapter,
        onSkipBack = viewModel::skipBack,
        onSkipForward = viewModel::skipForward,
        onSeek = viewModel::seekInChapter,
        onSpeed = viewModel::cycleSpeed,
        onSleep = viewModel::setSleepTimer,
        onChapter = viewModel::jumpTo,
    )
}

/** The audiobook player: the cover, the chapter, a seek bar and big, simple controls. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun AudioPlayerScreen(
    state: AudioPlayerUiState,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onPlayPause: () -> Unit,
    onNext: () -> Unit,
    onPrevious: () -> Unit,
    onSkipBack: () -> Unit,
    onSkipForward: () -> Unit,
    onSeek: (Float) -> Unit,
    onSpeed: () -> Unit,
    onSleep: (Int?) -> Unit,
    onChapter: (Int) -> Unit,
    onSave: () -> Unit = {},
) {
    var showChapters by remember { mutableStateOf(false) }
    Box(
        Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .testTag("audio_player"),
    ) {
        Backdrop(state.coverUrl)
        Column(
            Modifier
                .fillMaxSize()
                .statusBarsPadding()
                .navigationBarsPadding()
                .padding(horizontal = VaraghSpacing.XXLarge),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            TopRow(onBack = onBack, onChapters = { showChapters = true }, chaptersEnabled = state.chapters.isNotEmpty())
            if (state.chapters.isNotEmpty()) {
                androidx.compose.material3.TextButton(onClick = onSave, enabled = !state.saved && !state.saving) {
                    if (state.saving) {
                        Text(stringResource(R.string.offline_download_percent,
                            formatNumber(state.downloadPercent.toLong(), currentLocale())))
                    } else Text(stringResource(when {
                        state.saved -> R.string.offline_saved
                        state.saveFailed -> R.string.offline_retry
                        else -> R.string.offline_save
                    }))
                }
            }
            when {
                state.error is com.mid.varagh.core.domain.VaraghException.Network && state.chapters.isEmpty() -> Box(Modifier.weight(1f)) {
                    VaraghConnectionError(onRetry)
                }
                state.error != null && state.chapters.isEmpty() -> Box(Modifier.weight(1f), contentAlignment = Alignment.Center) {
                    VaraghEmptyState(
                        icon = VaraghIcons.Offline,
                        title = stringResource(errorMessageRes(state.error)),
                        actionLabel = stringResource(com.mid.varagh.core.designsystem.R.string.common_retry),
                        onAction = onRetry,
                    )
                }
                else -> PlayerBody(state, onPlayPause, onNext, onPrevious, onSkipBack, onSkipForward, onSeek, onSpeed, onSleep) { showChapters = true }
            }
        }
    }
    if (showChapters) {
        ModalBottomSheet(onDismissRequest = { showChapters = false }, sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = false)) {
            ChapterList(state) {
                onChapter(it)
                showChapters = false
            }
        }
    }
}

/** The cover, blurred into soft colour behind everything (Android 12+), fading into the page. */
@Composable
private fun Backdrop(coverUrl: String?) {
    val background = MaterialTheme.colorScheme.background
    if (coverUrl != null) {
        val blurs = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S
        CoverImage(
            model = coverUrl,
            contentDescription = null,
            contentScale = ContentScale.Crop,
            modifier = Modifier
                .fillMaxSize()
                .then(if (blurs) Modifier.blur(70.dp) else Modifier)
                .graphicsLayer { alpha = if (blurs) 0.7f else 0.18f },
        )
    }
    Box(
        Modifier
            .fillMaxSize()
            .background(Brush.verticalGradient(0f to background.copy(alpha = 0.15f), 0.6f to background.copy(alpha = 0.6f), 1f to background)),
    )
}

@Composable
private fun TopRow(onBack: () -> Unit, onChapters: () -> Unit, chaptersEnabled: Boolean) {
    Row(Modifier.fillMaxWidth().padding(vertical = VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
        RoundButton(Icons.AutoMirrored.Rounded.ArrowBackIos, stringResource(R.string.audio_back), onBack)
        Text(
            stringResource(R.string.audio_now_playing),
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
            modifier = Modifier.weight(1f),
        )
        RoundButton(Icons.AutoMirrored.Rounded.QueueMusic, stringResource(R.string.audio_chapters), onChapters, enabled = chaptersEnabled)
    }
}

@Composable
private fun RoundButton(icon: ImageVector, description: String, onClick: () -> Unit, enabled: Boolean = true) {
    Surface(shape = CircleShape, color = MaterialTheme.colorScheme.surface.copy(alpha = 0.7f), modifier = Modifier.size(44.dp)) {
        IconButton(onClick = onClick, enabled = enabled) { Icon(icon, contentDescription = description) }
    }
}

@Composable
private fun androidx.compose.foundation.layout.ColumnScope.PlayerBody(
    state: AudioPlayerUiState,
    onPlayPause: () -> Unit,
    onNext: () -> Unit,
    onPrevious: () -> Unit,
    onSkipBack: () -> Unit,
    onSkipForward: () -> Unit,
    onSeek: (Float) -> Unit,
    onSpeed: () -> Unit,
    onSleep: (Int?) -> Unit,
    onChapters: () -> Unit,
) {
    val locale = currentLocale()
    Spacer(Modifier.weight(0.6f))
    // The cover breathes a little: full size while playing, settled back while paused.
    val scale by animateFloatAsState(if (state.isPlaying) 1f else 0.9f, spring(dampingRatio = 0.6f, stiffness = 120f), label = "cover")
    val shape = RoundedCornerShape(26.dp)
    Box(
        Modifier
            .fillMaxWidth(0.66f)
            .widthIn(max = 300.dp)
            .aspectRatio(0.72f)
            .graphicsLayer {
                scaleX = scale
                scaleY = scale
            }
            .shadow(30.dp, shape, ambientColor = Color.Black.copy(alpha = 0.4f), spotColor = Color.Black.copy(alpha = 0.4f))
            .clip(shape)
            .background(Brush.linearGradient(listOf(Color(BrandColors.Charcoal), Color(0xFF151515)))),
        contentAlignment = Alignment.Center,
    ) {
        Text(state.title, color = Color.White, style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center, modifier = Modifier.padding(24.dp))
        state.coverUrl?.let { CoverImage(model = it, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize()) }
    }
    Spacer(Modifier.weight(0.5f))

    Text(state.title, style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold, textAlign = TextAlign.Center, maxLines = 2, overflow = TextOverflow.Ellipsis)
    state.author?.let { Text(it, style = MaterialTheme.typography.bodyLarge, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center) }
    Spacer(Modifier.height(VaraghSpacing.Medium))
    state.chapter?.let { chapter ->
        Surface(shape = RoundedCornerShape(50), color = Color(BrandColors.Green).copy(alpha = 0.12f), onClick = onChapters) {
            Text(
                stringResource(R.string.audio_chapter_of, formatNumber(state.currentChapter + 1L, locale), formatNumber(state.chapters.size.toLong(), locale)) + " · " + chapter.title,
                style = MaterialTheme.typography.labelLarge,
                color = MaterialTheme.colorScheme.onSurface,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.padding(horizontal = VaraghSpacing.Large, vertical = 6.dp),
            )
        }
    }
    Spacer(Modifier.height(VaraghSpacing.Large))

    SeekBar(state, onSeek)
    Spacer(Modifier.height(VaraghSpacing.Medium))

    // Media controls keep their usual left-to-right order even in Persian, as on every phone's own player.
    CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceEvenly, verticalAlignment = Alignment.CenterVertically) {
            ControlButton(Icons.Rounded.SkipPrevious, stringResource(R.string.audio_previous), onPrevious, size = 34, enabled = state.hasPrevious)
            ControlButton(Icons.Rounded.Replay10, stringResource(R.string.audio_back10), onSkipBack, size = 30)
            PlayButton(state, onPlayPause)
            ControlButton(Icons.Rounded.Forward30, stringResource(R.string.audio_forward30), onSkipForward, size = 30)
            ControlButton(Icons.Rounded.SkipNext, stringResource(R.string.audio_next), onNext, size = 34, enabled = state.hasNext)
        }
    }
    if (state.playbackError) {
        Text(
            stringResource(R.string.audio_error),
            color = MaterialTheme.colorScheme.error,
            style = MaterialTheme.typography.bodyMedium,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(top = VaraghSpacing.Small),
        )
    }
    Spacer(Modifier.height(VaraghSpacing.XLarge))

    Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
        Chip(Icons.Rounded.Speed, speedLabel(state.speed, locale), stringResource(R.string.audio_speed), onSpeed)
        SleepChip(state, onSleep)
        Chip(Icons.AutoMirrored.Rounded.QueueMusic, stringResource(R.string.audio_chapters), stringResource(R.string.audio_chapters), onChapters)
    }
    Spacer(Modifier.weight(0.6f))
}

@Composable
private fun SeekBar(state: AudioPlayerUiState, onSeek: (Float) -> Unit) {
    val locale = currentLocale()
    var dragging by remember { mutableStateOf<Float?>(null) }
    val fraction = if (state.chapterDurationMs > 0) state.chapterPositionMs.toFloat() / state.chapterDurationMs else 0f
    val shown = dragging ?: fraction
    val green = Color(BrandColors.Green)
    Slider(
        value = shown.coerceIn(0f, 1f),
        onValueChange = { dragging = it },
        onValueChangeFinished = {
            dragging?.let(onSeek)
            dragging = null
        },
        colors = SliderDefaults.colors(thumbColor = green, activeTrackColor = green, inactiveTrackColor = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.12f)),
        modifier = Modifier.fillMaxWidth().testTag("audio_seek"),
    )
    val position = (shown * state.chapterDurationMs).toLong()
    Row(Modifier.fillMaxWidth()) {
        Text(formatTime(position, locale), style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1)
        Text(
            stringResource(R.string.audio_book_progress, formatNumber((state.bookProgress * 100).toLong(), locale)),
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
            modifier = Modifier.weight(1f),
        )
        // An isolated left-to-right run, so the minus stays in front of the time in Persian too.
        Text(
            "⁦−" + formatTime((state.chapterDurationMs - position).coerceAtLeast(0), locale) + "⁩",
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            softWrap = false,
        )
    }
}

@Composable
private fun PlayButton(state: AudioPlayerUiState, onClick: () -> Unit) {
    val press by animateFloatAsState(if (state.isPlaying) 1f else 1.04f, tween(250), label = "play")
    Box(
        Modifier
            .size(84.dp)
            .graphicsLayer {
                scaleX = press
                scaleY = press
            }
            .shadow(16.dp, CircleShape)
            .clip(CircleShape)
            .background(MaterialTheme.colorScheme.primary)
            .clickable(onClick = onClick)
            .semantics { contentDescription = "play_pause" }
            .testTag("audio_play"),
        contentAlignment = Alignment.Center,
    ) {
        if (state.loading || (state.buffering && !state.playbackError)) {
            CircularProgressIndicator(color = MaterialTheme.colorScheme.onPrimary, strokeWidth = 3.dp, modifier = Modifier.size(40.dp))
        } else {
            Icon(
                if (state.isPlaying) Icons.Rounded.Pause else Icons.Rounded.PlayArrow,
                contentDescription = stringResource(if (state.isPlaying) R.string.audio_pause else R.string.audio_play),
                tint = MaterialTheme.colorScheme.onPrimary,
                modifier = Modifier.size(46.dp),
            )
        }
    }
}

@Composable
private fun ControlButton(icon: ImageVector, description: String, onClick: () -> Unit, size: Int, enabled: Boolean = true) {
    IconButton(onClick = onClick, enabled = enabled, modifier = Modifier.size((size + 22).dp)) {
        Icon(icon, contentDescription = description, modifier = Modifier.size(size.dp))
    }
}

@Composable
private fun Chip(icon: ImageVector, label: String, description: String, onClick: () -> Unit) {
    Surface(shape = RoundedCornerShape(50), color = MaterialTheme.colorScheme.surface.copy(alpha = 0.75f), onClick = onClick) {
        Row(Modifier.padding(horizontal = VaraghSpacing.Medium, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            Icon(icon, contentDescription = description, modifier = Modifier.size(18.dp))
            Text(label, style = MaterialTheme.typography.labelLarge)
        }
    }
}

@Composable
private fun SleepChip(state: AudioPlayerUiState, onSleep: (Int?) -> Unit) {
    val locale = currentLocale()
    var open by remember { mutableStateOf(false) }
    val label = when (state.sleepTimer) {
        null -> stringResource(R.string.audio_sleep)
        SleepTimer.EndOfChapter -> stringResource(R.string.audio_sleep_end_of_chapter)
        is SleepTimer.Minutes -> stringResource(R.string.audio_minutes, formatNumber((state.sleepMinutesLeft ?: 0).toLong(), locale))
    }
    Box {
        Chip(Icons.Rounded.Bedtime, label, stringResource(R.string.audio_sleep), onClick = { open = true })
        DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            listOf(15, 30, 45, 60).forEach { minutes ->
                DropdownMenuItem(text = { Text(stringResource(R.string.audio_minutes, formatNumber(minutes.toLong(), locale))) }, onClick = {
                    onSleep(minutes)
                    open = false
                })
            }
            DropdownMenuItem(text = { Text(stringResource(R.string.audio_sleep_end_of_chapter)) }, onClick = {
                onSleep(0)
                open = false
            })
            if (state.sleepTimer != null) {
                DropdownMenuItem(text = { Text(stringResource(R.string.audio_sleep_off)) }, onClick = {
                    onSleep(null)
                    open = false
                })
            }
        }
    }
}

@Composable
private fun ChapterList(state: AudioPlayerUiState, onPick: (Int) -> Unit) {
    val locale = currentLocale()
    val list = rememberLazyListState()
    LaunchedEffect(Unit) { if (state.currentChapter > 2) list.scrollToItem(state.currentChapter - 2) }
    Column(Modifier.fillMaxWidth()) {
        Text(
            stringResource(R.string.audio_chapters),
            style = MaterialTheme.typography.titleLarge,
            fontWeight = FontWeight.Bold,
            modifier = Modifier.padding(horizontal = VaraghSpacing.XLarge, vertical = VaraghSpacing.Small),
        )
        LazyColumn(state = list, contentPadding = PaddingValues(bottom = VaraghSpacing.XXXLarge), modifier = Modifier.testTag("audio_chapter_list")) {
            itemsIndexed(state.chapters) { index, chapter ->
                val current = index == state.currentChapter
                val green = Color(BrandColors.Green)
                Row(
                    Modifier
                        .fillMaxWidth()
                        .clickable { onPick(index) }
                        .background(if (current) green.copy(alpha = 0.10f) else Color.Transparent)
                        .padding(horizontal = VaraghSpacing.XLarge, vertical = VaraghSpacing.Medium),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                ) {
                    Box(
                        Modifier
                            .size(36.dp)
                            .clip(CircleShape)
                            .background(if (current) green else MaterialTheme.colorScheme.surfaceVariant),
                        contentAlignment = Alignment.Center,
                    ) {
                        if (current) Icon(Icons.Rounded.GraphicEq, contentDescription = null, tint = Color.White, modifier = Modifier.size(20.dp))
                        else Text(formatNumber(index + 1L, locale), style = MaterialTheme.typography.labelLarge)
                    }
                    Text(
                        chapter.title,
                        style = MaterialTheme.typography.bodyLarge,
                        fontWeight = if (current) FontWeight.Bold else FontWeight.Normal,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                        modifier = Modifier.weight(1f),
                    )
                    Text(formatTime(chapter.durationMs, locale), style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
    }
}

/** "1:05:09" / "۴:۰۷", in the UI language's digits. */
internal fun formatTime(ms: Long, locale: Locale): String {
    val total = (ms / 1000).coerceAtLeast(0)
    val two = NumberFormat.getIntegerInstance(locale).apply {
        minimumIntegerDigits = 2
        isGroupingUsed = false
    }
    val one = NumberFormat.getIntegerInstance(locale).apply { isGroupingUsed = false }
    val h = total / 3600
    val m = (total % 3600) / 60
    val s = total % 60
    return if (h > 0) "${one.format(h)}:${two.format(m)}:${two.format(s)}" else "${one.format(m)}:${two.format(s)}"
}

private fun speedLabel(speed: Float, locale: Locale): String {
    val f = NumberFormat.getNumberInstance(locale).apply { maximumFractionDigits = 2 }
    return f.format(speed) + "×"
}
