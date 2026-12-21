package com.mid.varagh.feature.voices.page

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.CreatorActivity
import com.mid.varagh.core.model.CreatorActivityPage
import com.mid.varagh.core.model.CreatorStats
import com.mid.varagh.feature.voices.Avatar
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.SectionTitle

/**
 * What keeps a creator going: this week's listeners, likes and comments against last week, and the newest things
 * listeners did (a like, a review, a milestone). Shown on the creator's own page, above their recordings.
 */
@Composable
internal fun CreatorPulse(
    stats: CreatorStats?,
    activity: CreatorActivityPage?,
    onOpenWork: (String) -> Unit,
    onMarkRead: (Long?) -> Unit,
) {
    if (stats == null && activity == null) return
    val locale = currentLocale()
    Column(Modifier.fillMaxWidth().testTag("creator_pulse"), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
        stats?.let { s ->
            Column(
                Modifier.padding(horizontal = VaraghSpacing.ScreenGutter).fillMaxWidth().clip(RoundedCornerShape(22.dp))
                    .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f)).padding(VaraghSpacing.Large),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
            ) {
                Text(stringResource(R.string.creator_stats_title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                    WeekNumber(s.thisWeek.listeners, s.lastWeek.listeners, stringResource(R.string.creator_stats_listeners))
                    WeekNumber(s.thisWeek.likes, s.lastWeek.likes, stringResource(R.string.creator_stats_likes))
                    WeekNumber(s.thisWeek.comments, s.lastWeek.comments, stringResource(R.string.creator_stats_comments))
                }
                Text(
                    stringResource(
                        R.string.creator_stats_totals, formatNumber(s.listeners.toLong(), locale), formatNumber(s.likes.toLong(), locale),
                        formatNumber((s.listenedMinutes / 60).toLong(), locale),
                    ),
                    style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                s.bestThisWeek?.let { best ->
                    Text(
                        stringResource(R.string.creator_stats_best, best.title), style = MaterialTheme.typography.bodyMedium,
                        modifier = Modifier.clickable { onOpenWork(best.id) },
                    )
                }
                if (s.thisWeek.listeners + s.thisWeek.likes + s.thisWeek.comments == 0 && s.works > 0) {
                    Text(stringResource(R.string.creator_stats_nudge), style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
        activity?.let { a ->
            SectionTitle(stringResource(R.string.creator_activity_title)) {
                if (a.unread > 0) {
                    TextButton(onClick = { onMarkRead(null) }) {
                        Text(stringResource(R.string.creator_activity_unread, formatNumber(a.unread.toLong(), locale)) + " · " + stringResource(R.string.creator_activity_more))
                    }
                }
            }
            if (a.items.isEmpty()) {
                Text(
                    stringResource(R.string.creator_activity_empty), style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(horizontal = VaraghSpacing.ScreenGutter),
                )
            }
            a.items.take(8).forEach { item -> ActivityRow(item) { work -> if (item.unread) onMarkRead(item.id); onOpenWork(work) } }
        }
    }
}

@Composable
private fun WeekNumber(now: Int, before: Int, label: String) {
    val locale = currentLocale()
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Text(formatNumber(now.toLong(), locale), style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Black)
        Text(label, style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        val diff = now - before
        if (before > 0 || now > 0) {
            Text(
                stringResource(R.string.creator_stats_change, (if (diff > 0) "▲ +" else if (diff < 0) "▼ " else "") + formatNumber(diff.toLong(), locale)),
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

@Composable
private fun ActivityRow(item: CreatorActivity, onOpenWork: (String) -> Unit) {
    val locale = currentLocale()
    val who = item.actor?.displayName ?: stringResource(R.string.creator_activity_someone)
    val work = item.workTitle.orEmpty()
    val text = when (item.kind) {
        "LIKE" -> stringResource(R.string.creator_activity_like, who, work)
        "REVIEW" -> stringResource(R.string.creator_activity_review, who, work)
        "REPLY" -> stringResource(R.string.creator_activity_reply, who, work)
        "MILESTONE" -> {
            val (what, n) = item.detail.orEmpty().split(':').let { it.getOrNull(0) to (it.getOrNull(1)?.toLongOrNull() ?: 0L) }
            stringResource(if (what == "likes") R.string.creator_activity_likes else R.string.creator_activity_listeners, work, formatNumber(n, locale))
        }
        else -> stringResource(R.string.creator_activity_comment, who, work)
    }
    Row(
        Modifier.fillMaxWidth().clickable(enabled = item.workId != null) { item.workId?.let(onOpenWork) }
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        if (item.kind == "MILESTONE") {
            Icon(VaraghIcons.Trophy, contentDescription = null, modifier = Modifier.size(36.dp).padding(6.dp))
        } else {
            Avatar(item.actor, 36.dp)
        }
        Column(Modifier.weight(1f)) {
            Text(text, style = MaterialTheme.typography.bodyMedium, fontWeight = if (item.unread) FontWeight.Bold else FontWeight.Normal, maxLines = 2, overflow = TextOverflow.Ellipsis)
            if (item.kind != "LIKE" && item.kind != "MILESTONE" && !item.detail.isNullOrBlank()) {
                Text("«${item.detail}»", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 2, overflow = TextOverflow.Ellipsis)
            }
        }
        if (item.kind == "LIKE") Icon(VaraghIcons.Like, contentDescription = null, tint = MaterialTheme.colorScheme.primary, modifier = Modifier.size(16.dp))
        if (item.unread) {
            androidx.compose.foundation.layout.Box(Modifier.size(8.dp).clip(CircleShape).background(MaterialTheme.colorScheme.primary))
        }
    }
}
