package com.mid.varagh.feature.voices

import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import com.mid.varagh.core.designsystem.component.CoverImage
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.GoldColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.VoiceAccess
import com.mid.varagh.core.model.VoiceCreator
import com.mid.varagh.core.model.VoiceSummary
import kotlin.math.abs
import kotlin.math.sin

/**
 * The voices' colours, in Varagh's theme: charcoal cards with white text (like the logo), buttons from the theme.
 * Coral is only the red of recording; covers without an image get one of the gradients below.
 */
internal object VoiceColors {
    val Night = Color(0xFF151515)
    val Charcoal = Color(0xFF2B2B2B)
    val Coral = Color(0xFFFF7A6B)
    val Mint = Color(0xFF3FD3B5)
    val Amber = Color(0xFFF5B83D)
    val AmberDeep = Color(0xFFC98A12)
    /** Text on the charcoal cards. */
    val OnCharcoal = Color(0xFFF4F4F4)

    /** Dark cards of the voices (invitations, the business switch): charcoal, never gold. */
    val nightBrush = Brush.linearGradient(listOf(Charcoal, Night))
    val ring = Brush.sweepGradient(listOf(OnCharcoal, Color.White, OnCharcoal))

    private val covers = listOf(
        listOf(Color(0xFF3A1C71), Color(0xFFD76D77), Color(0xFFFFAF7B)),
        listOf(Color(0xFF0F2027), Color(0xFF2C5364), Color(0xFF3FD3B5)),
        listOf(Color(0xFF232526), Color(0xFF6C4BF4), Color(0xFFB8A6FF)),
        listOf(Color(0xFF42275A), Color(0xFF734B6D), Color(0xFFFFC371)),
        listOf(Color(0xFF16222A), Color(0xFF3A6073), Color(0xFF9FD8E8)),
        listOf(Color(0xFF4B134F), Color(0xFFC94B4B), Color(0xFFFFB199)),
        listOf(Color(0xFF1F1C2C), Color(0xFF928DAB), Color(0xFFE8E2FF)),
        listOf(Color(0xFF0B486B), Color(0xFFF56217), Color(0xFFFFD27A)),
    )

    fun cover(seed: String): List<Color> = covers[abs(seed.hashCode()) % covers.size]

    val amber = Brush.linearGradient(listOf(Color(0xFFFFE08A), Amber, AmberDeep))
}

/** The cover of a recording: its image, or a gradient of its own with a sound wave and the title. */
@Composable
internal fun VoiceCover(url: String?, title: String, seed: String, modifier: Modifier = Modifier, corner: Dp = 18.dp, showTitle: Boolean = true) {
    val colors = VoiceColors.cover(seed)
    Box(
        modifier
            .aspectRatio(1f)
            .clip(RoundedCornerShape(corner))
            .background(Brush.linearGradient(colors)),
        contentAlignment = Alignment.Center,
    ) {
        if (url == null) {
            SoundWave(Modifier.fillMaxWidth(0.62f).aspectRatio(2.4f).align(Alignment.Center), Color.White.copy(alpha = 0.55f), seed)
            if (showTitle) {
                Text(
                    title,
                    color = Color.White,
                    style = MaterialTheme.typography.labelLarge,
                    fontWeight = FontWeight.Bold,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.align(Alignment.BottomCenter).padding(10.dp),
                )
            }
        } else {
            CoverImage(model = url, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
        }
    }
}

/** A row of bars like a recording's waveform, drawn from [seed] so each cover has its own. */
@Composable
internal fun SoundWave(modifier: Modifier, color: Color, seed: String = "", levels: List<Float>? = null) {
    Canvas(modifier) {
        val bars = levels ?: List(24) { i -> (0.25f + 0.75f * abs(sin((i + 1) * 0.7f + seed.hashCode() % 7))) }
        val step = size.width / bars.size
        val stroke = step * 0.55f
        bars.forEachIndexed { i, level ->
            val h = (size.height * level.coerceIn(0.06f, 1f))
            val x = step * i + step / 2
            drawLine(color, Offset(x, (size.height - h) / 2), Offset(x, (size.height + h) / 2), strokeWidth = stroke, cap = StrokeCap.Round)
        }
    }
}

/** "رایگان" in mint, or a small gold "👑 طلایی" pill for recordings only gold members hear. */
@Composable
internal fun AccessBadge(access: VoiceAccess, modifier: Modifier = Modifier, large: Boolean = false) {
    val style = if (large) MaterialTheme.typography.titleSmall else MaterialTheme.typography.labelMedium
    if (access == VoiceAccess.FREE) {
        Text(stringResource(R.string.voices_free), style = style, fontWeight = FontWeight.Bold, color = Color(0xFF07552D), modifier = modifier.clip(CircleShape).background(Color(0xFFD3F4DF)).padding(horizontal = 8.dp, vertical = 2.dp), maxLines = 1, softWrap = false)
        return
    }
    Text(
        "👑 " + stringResource(R.string.voices_gold),
        style = style,
        fontWeight = FontWeight.Bold,
        color = GoldColors.Night,
        maxLines = 1,
        softWrap = false,
        modifier = modifier.clip(RoundedCornerShape(50)).background(GoldColors.gold).padding(horizontal = 8.dp, vertical = 1.dp).testTag("gold_badge"),
    )
}

/** ★ 4.6 (12) */
@Composable
internal fun RatingLine(rating: Double?, count: Int, modifier: Modifier = Modifier) {
    if (rating == null) return
    val locale = currentLocale()
    Row(modifier, verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(3.dp)) {
        Icon(VaraghIcons.Star, contentDescription = null, tint = VoiceColors.Amber, modifier = Modifier.size(15.dp))
        Text(String.format(locale, "%.1f", rating), style = MaterialTheme.typography.labelMedium, fontWeight = FontWeight.Bold, maxLines = 1, softWrap = false)
        Text("(${formatNumber(count.toLong(), locale)})", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, softWrap = false)
    }
}

/** "۱ ساعت و ۲۰ دقیقه" / "۴۵ دقیقه" / "۳۰ ثانیه". */
@Composable
internal fun durationText(ms: Long): String {
    val locale = currentLocale()
    val minutes = ms / 60_000
    return when {
        minutes >= 60 -> stringResource(R.string.voices_hours_minutes, formatNumber(minutes / 60, locale), formatNumber(minutes % 60, locale))
        minutes >= 1 -> stringResource(R.string.voices_minutes, formatNumber(minutes, locale))
        else -> stringResource(R.string.voices_seconds, formatNumber((ms / 1000).coerceAtLeast(1), locale))
    }
}

/** 03:07 (always left to right). */
internal fun clock(ms: Long): String {
    val s = (ms / 1000).coerceAtLeast(0)
    return if (s >= 3600) "%d:%02d:%02d".format(s / 3600, s % 3600 / 60, s % 60) else "%02d:%02d".format(s / 60, s % 60)
}

@Composable
internal fun Avatar(creator: VoiceCreator?, size: Dp, modifier: Modifier = Modifier) {
    val seed = creator?.id ?: "?"
    Box(
        modifier.size(size).clip(CircleShape).background(Brush.linearGradient(VoiceColors.cover(seed))),
        contentAlignment = Alignment.Center,
    ) {
        Text(
            (creator?.displayName?.trim()?.firstOrNull() ?: '؟').toString(),
            color = Color.White,
            style = if (size >= 56.dp) MaterialTheme.typography.headlineSmall else MaterialTheme.typography.titleSmall,
            fontWeight = FontWeight.Bold,
        )
        creator?.avatarUrl?.let { AsyncImage(model = it, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize()) }
    }
}

@Composable
internal fun CreatorChip(creator: VoiceCreator?, onClick: (() -> Unit)?, modifier: Modifier = Modifier) {
    if (creator == null) return
    Row(
        modifier.clip(RoundedCornerShape(50)).then(if (onClick != null) Modifier.clickable(onClick = onClick) else Modifier).padding(end = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Avatar(creator, 26.dp)
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(creator.displayName, style = MaterialTheme.typography.labelLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
            GoldMemberCheck(creator.goldUntil)
        }
    }
}

@Composable
internal fun SectionTitle(text: String, modifier: Modifier = Modifier, action: (@Composable () -> Unit)? = null) {
    Row(modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter), verticalAlignment = Alignment.CenterVertically) {
        Text(text, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
        action?.invoke()
    }
}

/** A square card of a recording for horizontal rows. */
@Composable
internal fun VoiceCard(work: VoiceSummary, onOpen: (String) -> Unit, modifier: Modifier = Modifier, width: Dp = 156.dp) {
    Column(
        modifier.width(width).clip(RoundedCornerShape(20.dp)).clickable { onOpen(work.id) },
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Box {
            VoiceCover(work.coverUrl, work.title, work.id, Modifier.fillMaxWidth(), showTitle = false) // the title is right below
            Row(
                Modifier.align(Alignment.BottomStart).padding(8.dp).clip(RoundedCornerShape(50)).background(Color.Black.copy(alpha = 0.45f))
                    .padding(horizontal = 8.dp, vertical = 3.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(4.dp),
            ) {
                Icon(VaraghIcons.Headphones, contentDescription = null, tint = Color.White, modifier = Modifier.size(13.dp))
                Text(formatNumber(work.listeners.toLong(), currentLocale()), color = Color.White, style = MaterialTheme.typography.labelSmall)
            }
        }
        Text(work.title, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(work.creator?.displayName.orEmpty(), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1)
            GoldMemberCheck(work.creator?.goldUntil)
        }
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            AccessBadge(work.access)
            RatingLine(work.rating, work.ratingCount)
            LikeCount(work.likeCount)
        }
    }
}

/** "♥ 12" under a recording; nothing while nobody has liked it. */
@Composable
internal fun LikeCount(count: Int, modifier: Modifier = Modifier) {
    if (count <= 0) return
    Row(modifier, verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(3.dp)) {
        Icon(VaraghIcons.Like, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.size(12.dp))
        Text(formatNumber(count.toLong(), currentLocale()), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** A full-width row of a recording for vertical lists. */
@Composable
internal fun VoiceRow(work: VoiceSummary, onOpen: (String) -> Unit, modifier: Modifier = Modifier, rank: Int? = null, trailing: (@Composable () -> Unit)? = null) {
    Row(
        modifier.fillMaxWidth().clip(RoundedCornerShape(18.dp)).clickable { onOpen(work.id) }.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        rank?.let {
            Text(formatNumber(it.toLong(), currentLocale()), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Black,
                color = MaterialTheme.colorScheme.onSurfaceVariant.copy(alpha = 0.6f), modifier = Modifier.width(26.dp), textAlign = TextAlign.Center)
        }
        VoiceCover(work.coverUrl, work.title, work.id, Modifier.size(68.dp), corner = 14.dp, showTitle = false)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
            Text(work.title, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(
                listOfNotNull(work.creator?.displayName, durationText(work.durationMs)).joinToString(" · "),
                style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1,
            )
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                AccessBadge(work.access)
                RatingLine(work.rating, work.ratingCount)
                LikeCount(work.likeCount)
            }
        }
        trailing?.invoke()
    }
}
