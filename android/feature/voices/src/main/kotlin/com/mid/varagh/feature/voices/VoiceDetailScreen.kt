package com.mid.varagh.feature.voices

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.designsystem.component.CommentReplyButton
import com.mid.varagh.core.designsystem.component.ViewAllButton
import com.mid.varagh.core.designsystem.component.CommentsPage
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.ui.draw.clipToBounds
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.CoverLoading
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.rememberDateFormatter
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.ReportReason
import com.mid.varagh.core.model.VoiceComment
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.designsystem.R as DesignR

/** What the screen asks the reader in a dialog. */
private sealed interface Ask {
    data object Review : Ask
    data class Report(val targetType: String, val targetId: String) : Ask
    data class Reply(val parentId: String) : Ask
}

@Composable
internal fun VoiceDetailScreenRoute(
    feedback: Boolean = false,
    onBack: () -> Unit,
    onCreator: (String) -> Unit,
    onListen: (String, String, String?, String?) -> Unit,
    onGetGold: () -> Unit,
    onEdit: (String) -> Unit,
    onSignIn: () -> Unit,
    onSuggestion: (String) -> Unit,
    viewModel: VoiceDetailViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    VoiceDetailScreen(
        feedback = feedback, state = state, snackbar = snackbar, onBack = onBack, onRetry = viewModel::load, onCreator = onCreator,
        onListen = { d -> onListen("voice:" + d.summary.id, d.summary.title, d.summary.creator?.displayName, d.summary.coverUrl) },
        onGetGold = onGetGold, onEdit = { onEdit(viewModel.id) },
        onReview = viewModel::review, onReply = viewModel::reply, onDeleteComment = viewModel::deleteComment,
        onReport = viewModel::report, onLike = viewModel::toggleLike, onSuggestion = onSuggestion,
    )
}

@Composable
internal fun VoiceDetailScreen(
    state: VoiceDetailUiState,
    snackbar: SnackbarHostState,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onCreator: (String) -> Unit,
    onListen: (VoiceDetail) -> Unit,
    onGetGold: () -> Unit,
    onEdit: () -> Unit,
    onReview: (Int, String) -> Unit,
    onReply: (String, String) -> Unit,
    onDeleteComment: (String) -> Unit,
    onReport: (String, String, ReportReason, String?) -> Unit,
    feedback: Boolean = false,
    onLike: () -> Unit = {},
    onSuggestion: (String) -> Unit = {},
) {
    val hasMoreComments = state.comments.sumOf { 1 + it.replies.size } > 3
    var showComments by rememberSaveable { mutableStateOf(false) }
    var ask by remember { mutableStateOf<Ask?>(null) }
    Scaffold(snackbarHost = { SnackbarHost(snackbar) }) { padding ->
        val d = state.detail
        when {
            state.loading -> VoiceDetailSkeleton(Modifier.padding(bottom = padding.calculateBottomPadding()), onBack)
            d == null && state.error is com.mid.varagh.core.domain.VaraghException.Network -> VaraghConnectionError(onRetry, Modifier.padding(padding))
            d == null -> VaraghEmptyState(
                icon = VaraghIcons.Offline, title = stringResource(state.error?.let(::errorMessageRes) ?: R.string.voices_not_found),
                actionLabel = stringResource(DesignR.string.common_retry), onAction = onRetry, modifier = Modifier.padding(padding),
            )
            else -> LazyColumn(state = androidx.compose.foundation.lazy.rememberLazyListState(initialFirstVisibleItemIndex = if (feedback) 3 + d.chapters.size + (if (d.description != null) 1 else 0) else 0), modifier = Modifier.fillMaxSize().padding(bottom = padding.calculateBottomPadding()).testTag("voice_detail"), contentPadding = PaddingValues(bottom = 48.dp)) {
                item(key = "hero") { Hero(d, onBack, onCreator, onMore = { ask = Ask.Report("WORK", d.summary.id) }) }
                item(key = "actions") {
                    Actions(d, onListen = { onListen(d) }, onGetGold, onEdit, onReview = { ask = Ask.Review }, onLike = onLike)
                }
                d.description?.let { item(key = "about") { About(it) } }
                item(key = "chapters_title") { SectionTitle(stringResource(R.string.voice_chapters, formatNumber(d.chapters.size.toLong(), currentLocale())), Modifier.padding(top = VaraghSpacing.Large)) }
                itemsIndexed(d.chapters, key = { _, c -> c.id }) { i, c ->
                    Row(
                        Modifier.fillMaxWidth().clickable(enabled = d.canListen) { onListen(d) }.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = 10.dp),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                    ) {
                        Box(Modifier.size(36.dp).clip(CircleShape).background(if (d.canListen) MaterialTheme.colorScheme.primary.copy(alpha = 0.14f) else MaterialTheme.colorScheme.surfaceVariant), contentAlignment = Alignment.Center) {
                            if (d.canListen) Icon(VaraghIcons.Play, contentDescription = null, tint = MaterialTheme.colorScheme.primary, modifier = Modifier.size(20.dp))
                            else Text(formatNumber((i + 1).toLong(), currentLocale()), style = MaterialTheme.typography.labelLarge)
                        }
                        Text(c.title, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.weight(1f))
                        Text(durationText(c.durationMs), style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                }
                item(key = "reviews_title") { Reviews(d, onWrite = { ask = Ask.Review }) }
                items(state.comments.take(3), key = { it.id }) { c ->
                    CommentItem(c, canModerate = d.mine, onReply = { ask = Ask.Reply(c.id) },
                        onDelete = onDeleteComment, onReport = { ask = Ask.Report("COMMENT", it) },
                        onAuthor = onCreator, showReplies = !hasMoreComments)
                }
                if (hasMoreComments) {
                    item(key = "all_comments") {
                        ViewAllButton(stringResource(R.string.voice_all_comments), onClick = { showComments = true })
                    }
                }
                if (state.suggestions.isNotEmpty()) {
                    item(key = "suggested_voices") {
                        Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                            SectionTitle(
                                stringResource(R.string.voice_suggestions),
                                Modifier.padding(top = VaraghSpacing.XLarge),
                            )
                            LazyRow(
                                contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter),
                                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                            ) {
                                items(state.suggestions, key = { it.id }) { voice ->
                                    VoiceCard(voice, onSuggestion)
                                }
                            }
                        }
                    }
                }
            }
        }
    }
    if (showComments) {
        CommentsPage(stringResource(R.string.voice_all_comments), onBack = { showComments = false }) {
            items(state.comments, key = { it.id }) { c ->
                CommentItem(c, canModerate = state.detail?.mine == true, onReply = { ask = Ask.Reply(c.id) },
                    onDelete = onDeleteComment, onReport = { ask = Ask.Report("COMMENT", it) },
                    onAuthor = { showComments = false; onCreator(it) })
            }
        }
    }
    when (val a = ask) {
        Ask.Review -> ReviewDialog(state.detail?.myStars ?: 0, onDismiss = { ask = null }) { stars, body -> ask = null; onReview(stars, body) }
        is Ask.Report -> ReportDialog(onDismiss = { ask = null }) { reason, details -> ask = null; onReport(a.targetType, a.targetId, reason, details) }
        is Ask.Reply -> TextDialog(stringResource(R.string.voice_reply), onDismiss = { ask = null }) { body -> ask = null; onReply(a.parentId, body) }
        null -> Unit
    }
}

@Composable
private fun VoiceDetailSkeleton(modifier: Modifier, onBack: () -> Unit) {
    Column(modifier.fillMaxSize().clipToBounds().wrapContentHeight(Alignment.Top, unbounded = true)) {
        Column(
            Modifier.fillMaxWidth().statusBarsPadding().padding(bottom = VaraghSpacing.Large),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Row(Modifier.fillMaxWidth().padding(horizontal = 4.dp)) {
                IconButton(onClick = onBack) {
                    Icon(VaraghIcons.Back, contentDescription = stringResource(DesignR.string.common_back))
                }
            }
            CoverLoading(Modifier.size(196.dp).clip(RoundedCornerShape(26.dp)))
            Spacer(Modifier.height(VaraghSpacing.Large))
            VoicePlaceholder(Modifier.fillMaxWidth(.65f).height(34.dp))
            Spacer(Modifier.height(6.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                VoicePlaceholder(Modifier.width(104.dp).height(26.dp))
                VoicePlaceholder(Modifier.width(52.dp).height(24.dp))
            }
            Spacer(Modifier.height(VaraghSpacing.Medium))
            Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
                repeat(4) {
                    Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        VoicePlaceholder(Modifier.width(52.dp).height(23.dp))
                        VoicePlaceholder(Modifier.width(34.dp).height(16.dp))
                    }
                }
            }
        }
        Column(
            Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Medium),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            VoicePlaceholder(Modifier.fillMaxWidth().height(52.dp))
            VoicePlaceholder(Modifier.fillMaxWidth().height(44.dp))
            VoicePlaceholder(Modifier.width(110.dp).height(28.dp))
            VoicePlaceholder(Modifier.fillMaxWidth().height(18.dp))
            VoicePlaceholder(Modifier.fillMaxWidth(.8f).height(18.dp))
            VoicePlaceholder(Modifier.width(84.dp).height(28.dp))
            repeat(2) {
                Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
                    CoverLoading(Modifier.size(36.dp).clip(CircleShape))
                    VoicePlaceholder(Modifier.weight(1f).height(18.dp))
                    VoicePlaceholder(Modifier.width(64.dp).height(15.dp))
                }
            }
            VoicePlaceholder(Modifier.width(96.dp).height(28.dp))
            repeat(2) {
                Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                    CoverLoading(Modifier.size(38.dp).clip(CircleShape))
                    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        VoicePlaceholder(Modifier.width(128.dp).height(17.dp))
                        VoicePlaceholder(Modifier.fillMaxWidth(.8f).height(16.dp))
                    }
                }
            }
            VoicePlaceholder(Modifier.width(150.dp).height(28.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                repeat(2) { VoicePlaceholder(Modifier.weight(1f).aspectRatio(1f)) }
            }
        }
    }
}

@Composable
private fun VoicePlaceholder(modifier: Modifier) {
    CoverLoading(modifier.clip(MaterialTheme.shapes.small))
}

@Composable
private fun Hero(d: VoiceDetail, onBack: () -> Unit, onCreator: (String) -> Unit, onMore: () -> Unit) {
    val colors = VoiceColors.cover(d.summary.id)
    val locale = currentLocale()
    Box(Modifier.fillMaxWidth().background(Brush.verticalGradient(listOf(colors[0], colors[1].copy(alpha = 0.7f), MaterialTheme.colorScheme.background)))) {
        SoundWave(Modifier.fillMaxWidth().height(180.dp).align(Alignment.TopCenter).padding(top = 60.dp), Color.White.copy(alpha = 0.08f), d.summary.id)
        Column(Modifier.fillMaxWidth().statusBarsPadding().padding(bottom = VaraghSpacing.Large), horizontalAlignment = Alignment.CenterHorizontally) {
            Row(Modifier.fillMaxWidth().padding(horizontal = 4.dp)) {
                IconButton(onClick = onBack) { Icon(VaraghIcons.Back, contentDescription = stringResource(DesignR.string.common_back), tint = Color.White) }
                Spacer(Modifier.weight(1f))
                if (!d.mine) IconButton(onClick = onMore, modifier = Modifier.testTag("voice_report")) {
                    Icon(VaraghIcons.Report, contentDescription = stringResource(R.string.voice_report), tint = Color.White)
                }
            }
            VoiceCover(d.summary.coverUrl, d.summary.title, d.summary.id, Modifier.width(196.dp), corner = 26.dp)
            Spacer(Modifier.height(VaraghSpacing.Large))
            Text(d.summary.title, style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Black, textAlign = TextAlign.Center,
                modifier = Modifier.padding(horizontal = VaraghSpacing.ScreenGutter))
            Spacer(Modifier.height(6.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                CreatorChip(d.summary.creator, onClick = { d.summary.creator?.let { onCreator(it.username) } })
                AccessBadge(d.summary.access)
            }
            Spacer(Modifier.height(VaraghSpacing.Medium))
            Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large), verticalAlignment = Alignment.CenterVertically) {
                Stat(formatNumber(d.summary.listeners.toLong(), locale), stringResource(R.string.voice_listeners))
                Stat(formatNumber(d.likeCount.toLong(), locale), stringResource(R.string.voice_likes))
                Stat(durationText(d.summary.durationMs), stringResource(R.string.voice_length))
                Stat(d.summary.rating?.let { String.format(locale, "%.1f ★", it) } ?: "—", stringResource(R.string.voice_rating))
            }
        }
    }
}

@Composable
private fun Stat(value: String, label: String) {
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Text(value, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
        Text(label, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun Actions(
    d: VoiceDetail,
    onListen: () -> Unit,
    onGetGold: () -> Unit,
    onEdit: () -> Unit,
    onReview: () -> Unit,
    feedback: Boolean = false,
    onLike: () -> Unit = {},
) {
    Column(Modifier.padding(horizontal = VaraghSpacing.ScreenGutter), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        val big = Modifier.fillMaxWidth().height(56.dp)
        when {
            d.canListen -> Button(onClick = onListen, colors = ButtonDefaults.buttonColors(), modifier = big.testTag("voice_listen")) {
                Icon(VaraghIcons.Play, contentDescription = null)
                Spacer(Modifier.width(8.dp))
                Text(stringResource(if (d.progress != null && !d.progress!!.completed) R.string.voice_continue else R.string.voice_listen), fontWeight = FontWeight.Bold)
            }
            else -> GoldOnly(onGetGold)
        }
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            if (d.mine) {
                OutlinedButton(onClick = onEdit, modifier = Modifier.weight(1f)) {
                    Icon(VaraghIcons.Edit, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text(stringResource(R.string.voice_edit))
                }
            } else {
                // the heart: a listener's thanks, which reaches the creator
                OutlinedButton(onClick = onLike, modifier = Modifier.testTag("voice_like")) {
                    Icon(
                        if (d.likedByMe) VaraghIcons.Like else VaraghIcons.LikeOutlined,
                        contentDescription = stringResource(if (d.likedByMe) R.string.voice_unlike else R.string.voice_like),
                        tint = if (d.likedByMe) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurface,
                        modifier = Modifier.size(18.dp),
                    )
                    Spacer(Modifier.width(6.dp))
                    Text(formatNumber(d.likeCount.toLong(), currentLocale()))
                }
                if (d.canListen) OutlinedButton(onClick = onReview, modifier = Modifier.weight(1f).testTag("voice_review")) {
                    Icon(VaraghIcons.Star, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text(stringResource(R.string.voice_write_review))
                }
            }
        }
    }
}

/** A gold recording for someone who is not a member: what it is and how to become one (invite friends). */
@Composable
private fun GoldOnly(onGetGold: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(24.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
            .padding(VaraghSpacing.Large).testTag("voice_gold_only"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        AccessBadge(com.mid.varagh.core.model.VoiceAccess.GOLD)
        Text(stringResource(R.string.voice_gold_only_title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Black)
        Text(stringResource(R.string.voice_gold_only_body), color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodyMedium)
        Button(
            onClick = onGetGold,
            colors = ButtonDefaults.buttonColors(),
            modifier = Modifier.fillMaxWidth().height(52.dp).testTag("voice_get_gold"),
        ) {
            Text("🤝  " + stringResource(R.string.voice_get_gold), fontWeight = FontWeight.Bold)
        }
    }
}

@Composable
private fun About(text: String) {
    Column(Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Large), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        Text(stringResource(R.string.voice_about), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(text, style = MaterialTheme.typography.bodyLarge)
    }
}

@Composable
private fun Reviews(d: VoiceDetail, onWrite: () -> Unit) {
    val locale = currentLocale()
    Row(Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter).padding(top = VaraghSpacing.Large, bottom = VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f)) {
            Text(stringResource(R.string.voice_reviews), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
            Text(
                d.summary.rating?.let { stringResource(R.string.voice_reviews_summary, String.format(locale, "%.1f", it), formatNumber(d.summary.ratingCount.toLong(), locale)) }
                    ?: stringResource(R.string.voice_no_reviews),
                style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (d.canListen && !d.mine) TextButton(onClick = onWrite) { Text(stringResource(if (d.myStars != null) R.string.voice_edit_review else R.string.voice_write_review)) }
    }
}

@Composable
private fun CommentItem(c: VoiceComment, canModerate: Boolean, onReply: () -> Unit, onDelete: (String) -> Unit, onReport: (String) -> Unit, onAuthor: (String) -> Unit, showReplies: Boolean = true, reply: Boolean = false) {
    val dates = rememberDateFormatter()
    var menu by remember { mutableStateOf(false) }
    val username = c.author?.username.orEmpty()
    val authorClick = if (username.isBlank()) Modifier else Modifier.clickable { onAuthor(username) }
    Column(Modifier.padding(start = if (reply) 32.dp else 0.dp)) {
        Row(Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter, vertical = 4.dp), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            Avatar(c.author, if (reply) 30.dp else 38.dp, authorClick)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(c.author?.displayName ?: "—", modifier = authorClick, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
                    GoldMemberCheck(c.author?.goldUntil)
                    if (c.byCreator) Text(stringResource(R.string.voice_by_creator), style = MaterialTheme.typography.labelSmall, color = Color(0xFF07552D),
                        modifier = Modifier.clip(RoundedCornerShape(50)).background(Color(0xFFD3F4DF)).padding(horizontal = 6.dp, vertical = 1.dp))
                    Text(dates.date(c.createdAt), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                c.stars?.let { Text("★".repeat(it) + "☆".repeat(5 - it), color = VoiceColors.Amber, style = MaterialTheme.typography.labelLarge) }
                Text(c.body, style = MaterialTheme.typography.bodyMedium)
                if (!reply && !c.hidden) {
                    CommentReplyButton(stringResource(R.string.voice_reply), onClick = onReply)
                }
                if (c.hidden) Text(stringResource(R.string.voice_comment_hidden), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.error)
            }
            Box {
                IconButton(onClick = { menu = true }, modifier = Modifier.size(32.dp)) { Icon(VaraghIcons.More, contentDescription = null, modifier = Modifier.size(18.dp)) }
                DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                    if (c.mine || canModerate) DropdownMenuItem(text = { Text(stringResource(R.string.voice_delete_comment)) }, onClick = { menu = false; onDelete(c.id) })
                    if (!c.mine) DropdownMenuItem(text = { Text(stringResource(R.string.voice_report)) }, onClick = { menu = false; onReport(c.id) })
                }
            }
        }
        if (showReplies) c.replies.forEach { CommentItem(it, canModerate, onReply, onDelete, onReport, onAuthor, reply = true) }
    }
}

// ---------------------------------------------------------------- dialogs

@Composable
private fun ReviewDialog(initialStars: Int, onDismiss: () -> Unit, onSave: (Int, String) -> Unit) {
    var stars by rememberSaveable { mutableIntStateOf(initialStars) }
    var body by rememberSaveable { mutableStateOf("") }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.voice_write_review)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.Center) {
                    (1..5).forEach { n ->
                        Icon(
                            if (n <= stars) VaraghIcons.Star else VaraghIcons.StarOutline, contentDescription = "$n",
                            tint = VoiceColors.Amber, modifier = Modifier.size(42.dp).clip(CircleShape).clickable { stars = n }.padding(4.dp).testTag("star_$n"),
                        )
                    }
                }
                OutlinedTextField(body, { body = it.take(1000) }, placeholder = { Text(stringResource(R.string.voice_review_hint)) }, minLines = 3,
                    modifier = Modifier.fillMaxWidth().testTag("review_body"))
            }
        },
        confirmButton = { TextButton(onClick = { onSave(stars, body) }, enabled = stars in 1..5 && body.isNotBlank(), modifier = Modifier.testTag("review_save")) { Text(stringResource(R.string.voice_send)) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.voice_cancel)) } },
    )
}

@Composable
private fun ReportDialog(onDismiss: () -> Unit, onSend: (ReportReason, String?) -> Unit) {
    var reason by rememberSaveable { mutableStateOf(ReportReason.COPYRIGHT) }
    var details by rememberSaveable { mutableStateOf("") }
    AlertDialog(
        onDismissRequest = onDismiss,
        icon = { Icon(VaraghIcons.Report, contentDescription = null) },
        title = { Text(stringResource(R.string.voice_report_title)) },
        text = {
            Column {
                ReportReason.entries.forEach { r ->
                    Row(
                        Modifier.fillMaxWidth().selectable(selected = reason == r, onClick = { reason = r }, role = Role.RadioButton).padding(vertical = 4.dp),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        RadioButton(selected = reason == r, onClick = null)
                        Spacer(Modifier.width(8.dp))
                        Text(stringResource(reasonName(r)))
                    }
                }
                OutlinedTextField(details, { details = it.take(500) }, placeholder = { Text(stringResource(R.string.voice_report_details)) }, minLines = 2,
                    modifier = Modifier.fillMaxWidth().padding(top = 8.dp))
            }
        },
        confirmButton = { TextButton(onClick = { onSend(reason, details) }, modifier = Modifier.testTag("report_send")) { Text(stringResource(R.string.voice_send)) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.voice_cancel)) } },
    )
}

private fun reasonName(r: ReportReason): Int = when (r) {
    ReportReason.COPYRIGHT -> R.string.report_copyright
    ReportReason.INAPPROPRIATE -> R.string.report_inappropriate
    ReportReason.SPAM -> R.string.report_spam
    ReportReason.OTHER -> R.string.report_other
}

@Composable
internal fun TextDialog(title: String, initial: String = "", onDismiss: () -> Unit, onSave: (String) -> Unit) {
    var text by rememberSaveable { mutableStateOf(initial) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = { OutlinedTextField(text, { text = it.take(1000) }, modifier = Modifier.fillMaxWidth().testTag("text_dialog_field")) },
        confirmButton = { TextButton(onClick = { onSave(text) }, enabled = text.isNotBlank(), modifier = Modifier.testTag("text_dialog_save")) { Text(stringResource(R.string.voice_send)) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.voice_cancel)) } },
    )
}
