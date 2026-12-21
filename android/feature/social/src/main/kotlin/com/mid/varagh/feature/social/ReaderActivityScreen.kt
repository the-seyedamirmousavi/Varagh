package com.mid.varagh.feature.social

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.domain.VaraghException
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.ProfileHighlight
import com.mid.varagh.core.model.PublicReader
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.launch

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun ProfileActivityTabs(activity: Boolean, onSelect: (Boolean) -> Unit) {
    SecondaryTabRow(
        selectedTabIndex = if (activity) 1 else 0,
        containerColor = MaterialTheme.colorScheme.surface,
        divider = {},
    ) {
        Tab(selected = !activity, onClick = { onSelect(false) }, text = { Text(stringResource(R.string.social_profile_tab)) })
        Tab(selected = activity, onClick = { onSelect(true) }, text = { Text(stringResource(R.string.social_profile_interactions_tab)) })
    }
}

@Composable
internal fun ReaderActivityContent(
    reader: PublicReader,
    model: PublicProfileViewModel,
    onBook: ((String) -> Unit)?,
    onRead: ((Long, Int) -> Unit)?,
    showLikes: Boolean = false,
) {
    if (reader.highlights.isNotEmpty()) {
        Text(stringResource(R.string.public_highlights), style = MaterialTheme.typography.titleMedium)
        reader.highlights.forEach { note ->
            key(note.id ?: note) { HighlightActivityCard(note, model, onBook, onRead, showLikes) }
        }
    }
    if (reader.bookReviews.isNotEmpty()) {
        Text(stringResource(R.string.social_book_opinions), style = MaterialTheme.typography.titleMedium)
        reader.bookReviews.forEach { review ->
            VaraghCard(onClick = onBook?.let { open -> { open(review.bookId) } }) {
                Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    ActivityAvatar(reader.displayName, reader.avatarUrl)
                    Column {
                        Text(reader.displayName, style = MaterialTheme.typography.labelMedium)
                        Text(review.title, style = MaterialTheme.typography.titleSmall)
                    }
                }
                Spacer(Modifier.height(VaraghSpacing.XSmall))
                Text(review.body, style = MaterialTheme.typography.bodyMedium)
            }
        }
    }
}

@Composable
private fun HighlightActivityCard(note: ProfileHighlight, model: PublicProfileViewModel, onBook: ((String) -> Unit)?, onRead: ((Long, Int) -> Unit)?, showLikes: Boolean) {
    var likedOverride by rememberSaveable { mutableStateOf<Boolean?>(null) }
    var countOverride by rememberSaveable { mutableStateOf<Int?>(null) }
    val liked = likedOverride ?: note.liked
    val count = countOverride ?: note.likes
    var busy by remember { mutableStateOf(false) }
    var failure by remember { mutableStateOf<Throwable?>(null) }
    val scope = rememberCoroutineScope()
    fun action(work: suspend () -> Unit) {
        if (busy) return
        busy = true
        failure = null
        scope.launch {
            try {
                work()
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                failure = error
            } finally {
                busy = false
            }
        }
    }

    val bookId = note.bookId
    val openBook: (() -> Unit)? = if (bookId != null && onBook != null) {
        {
            action {
                val localBookId = if (onRead == null) null else model.downloadedActivityBook(note)
                if (localBookId != null && onRead != null) onRead(localBookId, note.page)
                else onBook(bookId)
            }
        }
    } else null
    VaraghCard(onClick = openBook) {
        Text(note.title, style = MaterialTheme.typography.titleSmall)
        Text(stringResource(R.string.public_highlights_page, note.page + 1),
            color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.labelSmall)
        Spacer(Modifier.height(VaraghSpacing.Small))
        Text(note.body, style = MaterialTheme.typography.bodyMedium)
        if (showLikes && note.id != null) {
            Row(verticalAlignment = androidx.compose.ui.Alignment.CenterVertically) {
                androidx.compose.material3.IconToggleButton(
                    checked = liked,
                    enabled = !busy,
                    onCheckedChange = { checked ->
                        action { countOverride = model.likeActivity(requireNotNull(note.id), checked); likedOverride = checked }
                    },
                ) {
                    androidx.compose.material3.Icon(
                        if (liked) VaraghIcons.Like else VaraghIcons.LikeOutlined,
                        contentDescription = stringResource(R.string.social_highlight_likes, formatNumber(count.toLong(), currentLocale())),
                        tint = if (liked) androidx.compose.ui.graphics.Color(0xFFED4956) else MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                if (count > 0) Text(formatNumber(count.toLong(), currentLocale()), style = MaterialTheme.typography.labelMedium)
            }
        }
        failure?.let { Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error) }
    }
}

@HiltViewModel
class ActivityAccountViewModel @Inject constructor(
    auth: AuthRepository,
    private val social: com.mid.varagh.core.domain.repository.SocialRepository,
) : ViewModel() {
    val account = auth.authState

    data class CachedActivity(
        val items: List<com.mid.varagh.core.model.ReceivedActivity>,
        val next: Int?,
        val savedAt: Long = android.os.SystemClock.elapsedRealtime(),
    )

    private var cachedAccount: String? = null
    private var cachedActivity: CachedActivity? = null

    fun cached(userId: String): CachedActivity? = cachedActivity.takeIf { cachedAccount == userId }

    fun rememberActivity(userId: String, value: CachedActivity) {
        cachedAccount = userId
        cachedActivity = value
    }

    suspend fun receivedActivity(offset: Int) = social.receivedActivity(offset)

    suspend fun respond(bookId: String, groupId: String, accepted: Boolean) {
        social.changeCoreading(bookId, if (accepted) "accept" else "decline", groupId)
    }
}

@Composable
fun InteractionsScreen(
    onCoreadingBook: (String) -> Unit,
    onSignIn: () -> Unit,
    onBook: (String) -> Unit,
    onVoice: (String) -> Unit,
    onReader: (String) -> Unit,
    onRead: ((Long, Int) -> Unit)? = null,
    account: ActivityAccountViewModel = hiltViewModel(),
    profile: PublicProfileViewModel = hiltViewModel(key = "activity-profile"),
) {
    val auth by account.account.collectAsStateWithLifecycle(initialValue = null)
    val user = auth as? AuthState.SignedIn
    val username = user?.username.orEmpty()
    val reader by profile.reader.collectAsStateWithLifecycle()
    androidx.lifecycle.compose.LifecycleResumeEffect(username) {
        if (username.isNotBlank()) profile.loadOwnProfile(username)
        onPauseOrDispose {}
    }
    Scaffold(topBar = {
        com.mid.varagh.core.designsystem.component.VaraghTopAppBar(title = stringResource(R.string.social_activity_tab))
    }) { padding ->
        Column(Modifier.padding(padding).fillMaxSize().verticalScroll(rememberScrollState()).padding(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap)) {
            if (user != null && username.isNotBlank()) {
                key(user.userId) { ReceivedActivityList(account, user.userId, onCoreadingBook, onBook, onVoice, onReader) }
            }
            when {
                auth == null -> ActivityRowsPlaceholder(3)
                username.isBlank() -> SignInPrompt(onSignIn)
                else -> when (val result = reader) {
                    Remote.Loading -> Unit
                    is Remote.Failed -> if (result.error !is VaraghException.Network) {
                        Text(stringResource(errorMessageRes(result.error)))
                    }
                    is Remote.Loaded -> if (result.value.username.equals(username, ignoreCase = true)) {
                        ReaderActivityContent(result.value, profile, onBook, onRead, showLikes = true)
                    }
                }
            }
        }
    }
}


@Composable
private fun ReceivedActivityList(
    model: ActivityAccountViewModel,
    userId: String,
    onCoreadingBook: (String) -> Unit,
    onBook: (String) -> Unit,
    onVoice: (String) -> Unit,
    onReader: (String) -> Unit,
) {
    val cached = remember { model.cached(userId) }
    var items by remember { mutableStateOf(cached?.items.orEmpty()) }
    var offset by remember { mutableStateOf(if (cached == null) 0 else cached.next) }
    var requested by remember { mutableIntStateOf(0) }
    var retries by remember { mutableIntStateOf(0) }
    var loading by remember { mutableStateOf(cached == null) }
    var error by remember { mutableStateOf<Throwable?>(null) }
    var responding by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()
    fun respond(event: com.mid.varagh.core.model.ReceivedActivity, accepted: Boolean) {
        val bookId = event.targetId ?: return
        val groupId = event.id.split(':').getOrNull(1) ?: return
        responding = event.id
        scope.launch {
            try {
                model.respond(bookId, groupId, accepted)
                items = if (accepted) items.map { if (it.id == event.id) it.copy(kind = "INVITE_ACCEPTED") else it }
                    else items.filterNot { it.id == event.id }
                if (!accepted) offset = offset?.minus(1)?.coerceAtLeast(0)
                model.rememberActivity(userId, ActivityAccountViewModel.CachedActivity(items, offset))
            } catch (error: CancellationException) {
                throw error
            } catch (failure: Exception) {
                error = failure
            } finally {
                responding = null
            }
        }
    }
    val date = com.mid.varagh.core.designsystem.component.rememberDateFormatter()
    LaunchedEffect(requested, retries) {
        val refresh = requested == 0
        if (refresh && cached != null && android.os.SystemClock.elapsedRealtime() - cached.savedAt < 60_000) return@LaunchedEffect
        val next = if (refresh) 0 else offset ?: return@LaunchedEffect
        loading = true
        error = null
        try {
            val page = model.receivedActivity(next)
            items = if (refresh) page.items else (items + page.items).distinctBy { it.id }
            offset = page.nextOffset
            model.rememberActivity(userId, ActivityAccountViewModel.CachedActivity(items, offset))
        } catch (cancelled: CancellationException) {
            throw cancelled
        } catch (failure: Exception) {
            error = failure
        } finally {
            loading = false
        }
    }
    Text(stringResource(R.string.social_received_activity), style = MaterialTheme.typography.titleLarge)
    if (items.isEmpty() && !loading && error == null) {
        Text(stringResource(R.string.social_no_received_activity), color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    if (items.isNotEmpty()) {
        VaraghCard {
            items.forEachIndexed { index, event ->
                val voice = event.kind.startsWith("VOICE_")
                val label = when (event.kind) {
                    "LIKE", "VOICE_LIKE" -> R.string.social_activity_like
                    "REPLY", "VOICE_COMMENT" -> R.string.social_activity_comment
                    "INVITE", "INVITE_ACCEPTED" -> R.string.social_activity_invite
                    else -> R.string.social_activity_follow
                }
                val open: (() -> Unit)? = event.targetId?.let { id ->
                    when (event.kind) {
                        "INVITE" -> null
                        "INVITE_ACCEPTED" -> { { onCoreadingBook(id) } }
                        else -> { { if (voice) onVoice(id) else onBook(id) } }
                    }
                }
                if (index != 0) HorizontalDivider()
                ListItem(
                    leadingContent = {
                        ActivityAvatar(event.actor, event.actorAvatar, event.actorUsername?.let { { onReader(it) } })
                    },
                    headlineContent = { Text(listOfNotNull(event.actor, stringResource(label)).joinToString(" · ")) },
                    supportingContent = {
                        Column {
                            event.title?.let { Text(it, style = MaterialTheme.typography.labelLarge) }
                            event.body?.takeIf(String::isNotBlank)?.let { Text(it, maxLines = 3) }
                            event.createdAt?.let { Text(date.date(it), style = MaterialTheme.typography.labelSmall) }
                            if (event.kind == "INVITE") {
                                Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                                    FilledTonalButton(onClick = { respond(event, true) }, enabled = responding == null && !loading) {
                                        Text(stringResource(R.string.coreading_accept))
                                    }
                                    TextButton(onClick = { respond(event, false) }, enabled = responding == null && !loading) {
                                        Text(stringResource(R.string.coreading_decline))
                                    }
                                }
                            } else if (event.kind == "INVITE_ACCEPTED") {
                                Text(stringResource(R.string.social_invite_accepted), style = MaterialTheme.typography.labelMedium)
                            }
                        }
                    },
                    modifier = if (open == null) Modifier else Modifier.clickable(onClick = open),
                )
            }
        }
    }
    val failure = error
    if (failure is VaraghException.Network) {
        VaraghConnectionError(onRetry = { requested = if (items.isEmpty()) 0 else requested + 1; retries++ })
        return
    }
    failure?.let { Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error) }
    if (loading) {
        ActivityRowsPlaceholder(if (items.isEmpty()) 5 else 1)
    } else if (offset != null) {
        com.mid.varagh.core.designsystem.component.ViewAllButton(
            stringResource(if (error == null) R.string.social_activity_older else R.string.social_activity_retry),
        ) { requested++ }
    }
}

@Composable
internal fun ActivityAvatar(name: String?, url: String?, onClick: (() -> Unit)? = null) {
    Surface(
        modifier = Modifier.size(36.dp).then(if (onClick == null) Modifier else Modifier.clickable(onClick = onClick)),
        shape = androidx.compose.foundation.shape.CircleShape,
        color = MaterialTheme.colorScheme.surfaceVariant,
    ) {
        Box(contentAlignment = androidx.compose.ui.Alignment.Center) {
            Text(name?.trim()?.take(1).orEmpty().ifBlank { "•" }, style = MaterialTheme.typography.labelMedium)
            if (url != null) {
                coil3.compose.AsyncImage(url, contentDescription = name, modifier = Modifier.fillMaxSize(),
                    contentScale = androidx.compose.ui.layout.ContentScale.Crop)
            }
        }
    }
}


@Composable
private fun ActivityRowsPlaceholder(rows: Int) {
    VaraghCard {
        repeat(rows) { index ->
            if (index > 0) HorizontalDivider()
            Row(
                Modifier.fillMaxWidth().padding(vertical = 12.dp),
                horizontalArrangement = Arrangement.spacedBy(12.dp),
                verticalAlignment = androidx.compose.ui.Alignment.CenterVertically,
            ) {
                Surface(Modifier.size(36.dp), shape = androidx.compose.foundation.shape.CircleShape,
                    color = MaterialTheme.colorScheme.surfaceVariant) {}
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    Surface(Modifier.fillMaxWidth(.55f).height(15.dp), shape = MaterialTheme.shapes.small,
                        color = MaterialTheme.colorScheme.surfaceVariant) {}
                    Surface(Modifier.fillMaxWidth(.75f).height(12.dp), shape = MaterialTheme.shapes.small,
                        color = MaterialTheme.colorScheme.surfaceVariant) {}
                }
            }
        }
    }
}
