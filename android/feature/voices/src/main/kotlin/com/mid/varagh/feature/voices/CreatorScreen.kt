package com.mid.varagh.feature.voices

import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.horizontalScroll
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import androidx.compose.foundation.background
import androidx.compose.foundation.border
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
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.designsystem.R as DesignR

@Composable
internal fun CreatorScreenRoute(onBack: () -> Unit, onOpen: (String) -> Unit, onSignIn: () -> Unit, viewModel: CreatorViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    CreatorScreen(state, snackbar, onBack, onOpen, viewModel::toggleFollow, viewModel::load)
}

@Composable
internal fun CreatorScreen(state: CreatorUiState, snackbar: SnackbarHostState, onBack: () -> Unit, onOpen: (String) -> Unit, onFollow: () -> Unit, onRetry: () -> Unit) {
    Scaffold(snackbarHost = { SnackbarHost(snackbar) }) { padding ->
        val p = state.profile
        when {
            state.loading -> VaraghLoading(Modifier.padding(padding))
            p == null -> VaraghEmptyState(
                icon = VaraghIcons.Offline, title = stringResource(state.error?.let(::errorMessageRes) ?: R.string.voices_not_found),
                actionLabel = stringResource(DesignR.string.common_retry), onAction = onRetry, modifier = Modifier.padding(padding),
            )
            else -> LazyColumn(Modifier.fillMaxSize().padding(bottom = padding.calculateBottomPadding()), contentPadding = PaddingValues(bottom = 40.dp)) {
                item { Header(p, state.busy, onBack, onFollow) }
                p.business?.let { b -> item { BusinessCardView(b) } }
                item { SectionTitle(stringResource(R.string.creator_works), Modifier.padding(vertical = VaraghSpacing.Medium)) }
                if (p.works.isEmpty()) item {
                    Text(stringResource(R.string.creator_no_works), color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(horizontal = VaraghSpacing.ScreenGutter))
                }
                items(p.works, key = { it.id }) { VoiceRow(it, onOpen) }
            }
        }
    }
}

@Composable
private fun Header(p: CreatorProfile, busy: Boolean, onBack: () -> Unit, onFollow: () -> Unit) {
    val locale = currentLocale()
    val colors = VoiceColors.cover(p.creator.id)
    Box(Modifier.fillMaxWidth().background(Brush.verticalGradient(listOf(colors[0], colors[1].copy(alpha = 0.55f), MaterialTheme.colorScheme.background)))) {
        Column(Modifier.fillMaxWidth().statusBarsPadding().padding(bottom = VaraghSpacing.Large), horizontalAlignment = Alignment.CenterHorizontally) {
            Row(Modifier.fillMaxWidth().padding(horizontal = 4.dp)) {
                IconButton(onClick = onBack) { Icon(VaraghIcons.Back, contentDescription = stringResource(DesignR.string.common_back), tint = Color.White) }
            }
            Avatar(p.creator, 104.dp, Modifier.border(3.dp, Color.White.copy(alpha = 0.8f), CircleShape))
            Spacer(Modifier.height(VaraghSpacing.Medium))
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                Text(p.creator.displayName, style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Black)
                GoldMemberCheck(p.creator.goldUntil)
            }
            Text("@${p.creator.username}", style = MaterialTheme.typography.bodyMedium.copy(textDirection = TextDirection.Ltr), color = MaterialTheme.colorScheme.onSurfaceVariant)
            p.bio?.let {
                Text(it, style = MaterialTheme.typography.bodyLarge, textAlign = TextAlign.Center, modifier = Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small))
            }
            Row(Modifier.padding(vertical = VaraghSpacing.Medium), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
                Count(formatNumber(p.workCount.toLong(), locale), stringResource(R.string.creator_stat_works))
                Count(formatNumber(p.listeners.toLong(), locale), stringResource(R.string.creator_stat_listeners))
                Count(formatNumber(p.followers.toLong(), locale), stringResource(R.string.creator_stat_followers))
                Count(p.rating?.let { String.format(locale, "%.1f", it) } ?: "—", stringResource(R.string.voice_rating))
            }
            if (!p.isMe && p.followedByMe != null) {
                val following = p.followedByMe == true
                Button(
                    onClick = onFollow,
                    enabled = !busy,
                    colors = if (following) ButtonDefaults.filledTonalButtonColors() else ButtonDefaults.buttonColors(),
                    modifier = Modifier.fillMaxWidth().height(48.dp).testTag("creator_follow"),
                ) {
                    Text(stringResource(if (following) R.string.voices_following else R.string.voices_follow))
                }
            }
        }
    }
}

@Composable
private fun Count(value: String, label: String) {
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Text(value, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(label, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** Business mode: what the creator does, their headline and story, and how to reach them. */
@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
fun BusinessCardView(b: com.mid.varagh.core.model.BusinessCard, modifier: Modifier = Modifier, inProfileHeader: Boolean = false) {
    val context = androidx.compose.ui.platform.LocalContext.current
    val open = { url: String -> runCatching { context.startActivity(android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(url)).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)) }; Unit }
    Column(
        modifier.fillMaxWidth().then(
            if (inProfileHeader) Modifier else Modifier.clip(androidx.compose.foundation.shape.RoundedCornerShape(24.dp))
                .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.5f)).padding(VaraghSpacing.Large),
        ).testTag("creator_business"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
        horizontalAlignment = Alignment.Start,
    ) {
        androidx.compose.foundation.layout.FlowRow(
            horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
            itemVerticalAlignment = Alignment.CenterVertically,
        ) {
            Text(
                b.kindName.ifBlank { stringResource(com.mid.varagh.feature.voices.business.kindName(b.kind)) },
                style = MaterialTheme.typography.labelMedium,
                fontWeight = FontWeight.SemiBold,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.clip(MaterialTheme.shapes.small)
                    .background(MaterialTheme.colorScheme.surfaceVariant)
                    .padding(horizontal = 8.dp, vertical = 4.dp),
            )
            b.city?.takeIf(String::isNotBlank)?.let { city ->
                Text(city, style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            if (b.verified) {
                Text(
                    stringResource(R.string.creator_verified),
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.primary,
                )
            }
        }
        b.headline?.takeIf(String::isNotBlank)?.let {
            Text(it, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.SemiBold,
                maxLines = if (inProfileHeader) 2 else Int.MAX_VALUE, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis)
        }
        b.about?.takeIf(String::isNotBlank)?.let {
            Text(it, style = MaterialTheme.typography.bodyMedium,
                maxLines = if (inProfileHeader) 2 else Int.MAX_VALUE, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis)
        }
        val links: @Composable () -> Unit = {
            b.instagram?.let { h -> LinkChip("Instagram", "@$h") { open("https://instagram.com/$h") } }
            b.telegram?.let { h -> LinkChip("Telegram", "@$h") { open("https://t.me/$h") } }
            b.youtube?.let { h -> LinkChip("YouTube", h) { open("https://youtube.com/@$h") } }
            b.website?.let { u -> LinkChip("🌐", u.removePrefix("https://").removePrefix("http://").trimEnd('/')) { open(u) } }
            b.contactEmail?.let { m -> LinkChip("✉", m) { open("mailto:$m") } }
        }
        if (listOf(b.instagram, b.telegram, b.youtube, b.website, b.contactEmail).all { it.isNullOrBlank() }) return@Column
        if (inProfileHeader) {
            Row(
                Modifier.horizontalScroll(rememberScrollState()),
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
            ) { links() }
        } else {
            androidx.compose.foundation.layout.FlowRow(
                horizontalArrangement = Arrangement.spacedBy(8.dp),
                verticalArrangement = Arrangement.spacedBy(8.dp),
            ) { links() }
        }
    }
}

@Composable
private fun LinkChip(label: String, value: String, onClick: () -> Unit) {
    androidx.compose.material3.AssistChip(onClick = onClick, label = { Text("$label  $value", maxLines = 1) })
}
