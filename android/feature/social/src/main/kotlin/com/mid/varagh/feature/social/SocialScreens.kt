package com.mid.varagh.feature.social

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.designsystem.component.ViewAllButton
import com.mid.varagh.core.designsystem.component.CommentsPage
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.ui.graphics.graphicsLayer
import androidx.activity.compose.BackHandler
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.AnimationState
import androidx.compose.animation.core.animateDecay
import androidx.compose.animation.rememberSplineBasedDecay
import androidx.compose.ui.graphics.Color
import kotlin.math.roundToInt
import androidx.compose.ui.unit.constrainHeight
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.gestures.Orientation
import androidx.compose.foundation.gestures.draggable
import androidx.compose.foundation.gestures.rememberDraggableState
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.Spacer
import kotlinx.coroutines.launch
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import com.mid.varagh.core.designsystem.component.MenuActionRow
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.blur
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.input.nestedscroll.NestedScrollConnection
import androidx.compose.ui.input.nestedscroll.NestedScrollSource
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.ui.layout.layout
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.CoverImage
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghProgressBar
import com.mid.varagh.core.designsystem.component.VaraghTextButton
import com.mid.varagh.core.designsystem.component.VaraghTextField
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import kotlin.math.abs
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.FeedItem
import com.mid.varagh.core.model.FeedItemType
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.model.PublicReader
import com.mid.varagh.core.designsystem.R as DesignR

// ---------------------------------------------------------------- Feed

@Composable
internal fun FeedScreenRoute(
    onOpenReader: (String) -> Unit,
    onDiscover: () -> Unit,
    onSignIn: () -> Unit,
    viewModel: FeedViewModel = hiltViewModel(),
    onInvitations: (() -> Unit)? = null,
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    FeedScreen(state, onOpenReader, onDiscover, onSignIn, viewModel::refresh, viewModel::loadMore, onInvitations)
}

@Composable
internal fun FeedScreen(
    state: FeedUiState,
    onOpenReader: (String) -> Unit,
    onDiscover: () -> Unit,
    onSignIn: () -> Unit,
    onRetry: () -> Unit,
    onLoadMore: () -> Unit,
    onInvitations: (() -> Unit)? = null,
) {
    Scaffold(
        topBar = {
            VaraghTopAppBar(
                title = stringResource(R.string.social_title),
                actions = {
                    if (onInvitations != null) TextButton(onClick = onInvitations) { Text(stringResource(R.string.coreading_invite_inbox)) }
                    IconButton(onClick = onDiscover) {
                        Icon(VaraghIcons.Search, contentDescription = stringResource(R.string.social_discover))
                    }
                },
            )
        },
    ) { padding ->
        val modifier = Modifier.padding(padding)
        when {
            !state.signedIn -> SignInPrompt(onSignIn, modifier.testTag("feed_sign_in"))
            state.loading && state.items.isEmpty() -> VaraghLoading(modifier)
            state.error != null && state.items.isEmpty() -> ErrorState(state.error, onRetry, modifier)
            state.items.isEmpty() -> VaraghEmptyState(
                icon = VaraghIcons.SocialOutlined,
                title = stringResource(R.string.social_empty_title),
                message = stringResource(R.string.social_empty_message),
                actionLabel = stringResource(R.string.social_discover),
                onAction = onDiscover,
                modifier = modifier,
            )
            else -> {
                val listState = rememberLazyListState()
                val nearEnd by remember {
                    derivedStateOf {
                        val last = listState.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0
                        last >= listState.layoutInfo.totalItemsCount - LOAD_MORE_THRESHOLD
                    }
                }
                LaunchedEffect(nearEnd) { if (nearEnd && !state.endReached) onLoadMore() }
                LazyColumn(
                    state = listState,
                    modifier = modifier
                        .fillMaxSize()
                        .testTag("feed_list"),
                    contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
                    verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
                ) {
                    items(state.items, key = { it.id }) { FeedCard(it, onOpenReader) }
                    if (state.loadingMore) {
                        item { Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) { CircularProgressIndicator() } }
                    }
                }
            }
        }
    }
}

@Composable
private fun FeedCard(item: FeedItem, onOpenReader: (String) -> Unit) {
    val name = item.reader.displayName.ifBlank { "@" + item.reader.username }
    val action = stringResource(
        when (item.type) {
            FeedItemType.STARTED -> R.string.social_started
            FeedItemType.READING -> R.string.social_reading
            FeedItemType.FINISHED -> R.string.social_finished
        },
        name,
    )
    VaraghCard(modifier = coreadingReaderClick(item.reader.username, item.reader.isViewer) { onOpenReader(item.reader.username) }) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
            ReaderAvatar(item.reader, 44.dp)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(action, Modifier.weight(1f, fill = false), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    GoldMemberCheck(item.reader.goldUntil)
                }
                Text(item.book.title, style = MaterialTheme.typography.titleMedium)
                item.book.author?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
                item.progressPercent?.takeIf { item.type == FeedItemType.READING }?.let { VaraghProgressBar(it) }
            }
        }
    }
}

// ---------------------------------------------------------------- Discover

@Composable
internal fun DiscoverScreenRoute(
    onBack: () -> Unit,
    onOpenReader: (String) -> Unit,
    viewModel: DiscoverViewModel = hiltViewModel(),
) {
    val result by viewModel.result.collectAsStateWithLifecycle()
    var query by rememberSaveable { mutableStateOf("") }
    Scaffold(
        topBar = {
            VaraghTopAppBar(
                title = stringResource(R.string.social_discover),
                centered = false,
                onBack = onBack,
                backContentDescription = stringResource(DesignR.string.common_back),
            )
        },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .padding(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
        ) {
            VaraghTextField(
                value = query,
                onValueChange = { query = it },
                label = stringResource(R.string.social_find_by_username),
                placeholder = "@username",
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
            )
            VaraghPrimaryButton(
                text = stringResource(R.string.social_search),
                onClick = { viewModel.search(query) },
                leadingIcon = VaraghIcons.Search,
                enabled = query.trim().removePrefix("@").length >= 3,
                modifier = Modifier.fillMaxWidth(),
            )
            when (val r = result) {
                null -> Unit
                Remote.Loading -> Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                is Remote.Failed -> Text(
                    stringResource(if (r.error is VaraghException.NotFound) R.string.social_no_such_reader else errorMessageRes(r.error)),
                    color = MaterialTheme.colorScheme.error,
                )
                is Remote.Loaded -> ReaderRow(r.value, onOpenReader)
            }
        }
    }
}

@Composable
private fun ReaderRow(reader: PublicReader, onOpen: (String) -> Unit) {
    VaraghCard(modifier = coreadingReaderClick(reader.username, reader.isViewer) { onOpen(reader.username) }) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
            ReaderAvatar(reader, 48.dp)
            Column(Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(reader.displayName.ifBlank { reader.username }, style = MaterialTheme.typography.titleMedium)
                    GoldMemberCheck(reader.goldUntil)
                }
                Text(
                    "@${reader.username}",
                    style = MaterialTheme.typography.bodyMedium.copy(textDirection = TextDirection.Ltr),
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            Icon(VaraghIcons.Chevron, contentDescription = null)
        }
    }
}

// ---------------------------------------------------------------- Public profile

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PublicProfileScreenRoute(
    onBack: (() -> Unit)?,
    ownUsername: String? = null,
    onOpenGold: (() -> Unit)? = null,
    businessDetails: (@Composable (com.mid.varagh.core.model.BusinessCard) -> Unit)? = null,
    onEditProfile: (() -> Unit)? = null,
    onSettings: (() -> Unit)? = null,
    onOpenFollowers: ((String) -> Unit)? = null,
    onPublishVoice: (() -> Unit)? = null,
    onPublishBook: (() -> Unit)? = null,
    onSignIn: (() -> Unit)? = null,
    /** Opens a finished book that is in the store; null leaves the list for reading only. */
    onOpenVoice: ((String) -> Unit)? = null,
    onOpenStoreBook: ((String) -> Unit)? = null,
    onReadHighlight: ((Long, Int) -> Unit)? = null,
    viewModel: PublicProfileViewModel = hiltViewModel(),
) {
    if (ownUsername != null) {
        androidx.lifecycle.compose.LifecycleResumeEffect(ownUsername, viewModel) {
            viewModel.loadOwnProfile(ownUsername)
            onPauseOrDispose {}
        }
    }
    val profileScroll = rememberScrollState()
    val activityScroll = rememberScrollState()
    val profilePager = rememberPagerState(pageCount = { 2 })
    val pagerScope = rememberCoroutineScope()
    var showProfileMenu by rememberSaveable { mutableStateOf(false) }
    var showCoreading by rememberSaveable { mutableStateOf(false) }
    val inviting by viewModel.inviting.collectAsStateWithLifecycle()
    val reader by viewModel.reader.collectAsStateWithLifecycle()
    val busy by viewModel.followBusy.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    var showPublishMenu by rememberSaveable { mutableStateOf(false) }
    val inviteSent = stringResource(R.string.coreading_invite_sent)
    LaunchedEffect(viewModel, inviteSent) {
        viewModel.inviteSent.collect {
            showCoreading = false
            snackbar.showSnackbar(inviteSent)
        }
    }
    LaunchedEffect(viewModel) {
        viewModel.errorFlow.collect { snackbar.showSnackbar(context.getString(errorMessageRes(it))) }
    }
    LaunchedEffect(viewModel, onSignIn) {
        viewModel.signInRequests.collect {
            if (onSignIn != null) onSignIn() else snackbar.showSnackbar(context.getString(errorMessageRes(VaraghException.Unauthorized())))
        }
    }
    val locale = currentLocale()
    var previewOpen by rememberSaveable(viewModel.username) { mutableStateOf(false) }
    var avatarOrigin by remember(viewModel.username) { mutableStateOf(Offset.Zero) }
    val collapse = remember(ownUsername ?: viewModel.username) { ProfileHeaderCollapse() }
    val flingDecay = rememberSplineBasedDecay<Float>()
    val applyProfileDrag: (Float) -> Float = { delta ->
        val pageScroll = if (profilePager.currentPage == 0) profileScroll else activityScroll
        if (delta < 0f) {
            val collapsed = collapse.drag(delta)
            val content = pageScroll.dispatchRawDelta(-(delta - collapsed))
            collapsed - content
        } else {
            val content = pageScroll.dispatchRawDelta(-delta)
            val header = collapse.drag(delta + content)
            -content + header
        }
    }
    val profileHeaderDragState = rememberDraggableState { delta ->
        applyProfileDrag(delta)
    }
    val focus by animateFloatAsState(
        if (previewOpen) 1f else 0f,
        tween(if (previewOpen) 320 else 260, easing = FastOutSlowInEasing),
        label = "profileFocus",
    )
    val previewReader = (reader as? Remote.Loaded)?.value
    BackHandler(previewReader != null && (previewOpen || focus > 0f)) { previewOpen = false }
    Box(Modifier.fillMaxSize()) {
        Scaffold(
            modifier = Modifier.blur((16 * focus).dp),
            topBar = {
                androidx.compose.material3.Surface(color = MaterialTheme.colorScheme.surface) {
                    Column(
                        Modifier.fillMaxWidth().draggable(
                            state = profileHeaderDragState,
                            orientation = Orientation.Vertical,
                            onDragStopped = { velocity ->
                                if (abs(velocity) > 80f) {
                                    var lastValue = 0f
                                    AnimationState(initialValue = 0f, initialVelocity = velocity)
                                        .animateDecay(flingDecay) {
                                            val delta = value - lastValue
                                            applyProfileDrag(delta)
                                            lastValue = value
                                        }
                                }
                            },
                        ),
                    ) {
                        VaraghTopAppBar(
                            title = "@${ownUsername ?: viewModel.username}",
                            shadowElevation = 0.dp,
                            centered = false,
                            onBack = onBack,
                            backContentDescription = stringResource(DesignR.string.common_back),
                            actions = {
                                if (onSettings != null) {
                                    IconButton(onClick = onSettings) {
                                        Icon(VaraghIcons.Settings, stringResource(R.string.social_profile_settings))
                                    }
                                }
                                if (ownUsername != null && previewReader?.business != null && (onPublishBook != null || onPublishVoice != null)) {
                                    IconButton(
                                        onClick = { showPublishMenu = true },
                                        modifier = Modifier.testTag("profile_publish_actions"),
                                    ) {
                                        Icon(VaraghIcons.Add, contentDescription = stringResource(R.string.social_publish_actions))
                                    }
                                }
                                    IconButton(onClick = { showProfileMenu = true }) {
                                        Icon(VaraghIcons.More, stringResource(R.string.reader_menu_actions))
                                    }
                            },
                        )
                        previewReader?.let { p ->
                            Column(Modifier.fillMaxWidth().clipToBounds().layout { measurable, constraints ->
                                val card = measurable.measure(constraints.copy(minHeight = 0))
                                collapse.height = card.height.toFloat()
                                val hidden = collapse.hidden.coerceAtMost(collapse.height).roundToInt()
                                layout(card.width, constraints.constrainHeight(card.height - hidden)) {
                                    card.placeRelative(0, -hidden)
                                }
                            }) {
                                Column(
                                    Modifier.fillMaxWidth().padding(
                                        horizontal = VaraghSpacing.ScreenGutter,
                                        vertical = VaraghSpacing.Medium,
                                    ),
                                    horizontalAlignment = Alignment.CenterHorizontally,
                                ) {
                                    Row(
                                        Modifier.fillMaxWidth(),
                                        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                                        verticalAlignment = Alignment.CenterVertically,
                                    ) {
                                        ReaderAvatar(
                                            p,
                                            96.dp,
                                            Modifier.onGloballyPositioned { coordinates ->
                                                avatarOrigin = coordinates.localToWindow(
                                                    Offset(coordinates.size.width / 2f, coordinates.size.height / 2f),
                                                )
                                            }.graphicsLayer { alpha = if (focus > 0f) 0f else 1f }
                                                .clickable(onClickLabel = stringResource(R.string.social_expand_avatar)) { previewOpen = true },
                                        )
                                        Column(
                                            Modifier.weight(1f),
                                            verticalArrangement = Arrangement.spacedBy(4.dp),
                                        ) {
                                            Row(
                                                verticalAlignment = Alignment.CenterVertically,
                                                horizontalArrangement = Arrangement.spacedBy(6.dp),
                                            ) {
                                                val nameModifier = Modifier.weight(1f, fill = false)
                                                Text(
                                                    (if (p.isAi) p.displayName.removeSuffix(" · AI") else p.displayName)
                                                        .ifBlank { p.username },
                                                    style = MaterialTheme.typography.titleLarge,
                                                    fontWeight = androidx.compose.ui.text.font.FontWeight.Bold,
                                                    maxLines = 2,
                                                    overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
                                                    modifier = if (p.isViewer || p.readingBooks.isEmpty()) nameModifier else nameModifier.combinedClickable(
                                                        onLongClickLabel = stringResource(R.string.coreading_suggest),
                                                        onLongClick = { showCoreading = true },
                                                        onClick = {},
                                                    ),
                                                )
                                                GoldMemberCheck(p.goldUntil)
                                            }
                                            if (p.isAi) {
                                                Text(
                                                    stringResource(R.string.social_ai_profile),
                                                    modifier = Modifier
                                                        .clip(CircleShape)
                                                        .background(Color(0xFFD9F2FF))
                                                        .padding(horizontal = 8.dp, vertical = 3.dp),
                                                    style = MaterialTheme.typography.labelSmall,
                                                    color = Color(0xFF075684),
                                                )
                                            }
                                            val dates = com.mid.varagh.core.designsystem.component.rememberDateFormatter()
                                            p.joinedAt?.let {
                                                Text(stringResource(R.string.social_joined_at, dates.date(it)),
                                                    style = MaterialTheme.typography.labelMedium,
                                                    color = MaterialTheme.colorScheme.onSurfaceVariant)
                                            }
                                        }
                                    }
                                    if (p.bio.isNotBlank()) {
                                        Text(
                                            p.bio,
                                            modifier = Modifier.fillMaxWidth().padding(top = VaraghSpacing.Small),
                                            style = MaterialTheme.typography.bodyMedium,
                                            color = MaterialTheme.colorScheme.onSurface,
                                        )
                                    }
                                    p.business?.let { business ->
                                        if (businessDetails != null) {
                                            Spacer(Modifier.height(VaraghSpacing.Small))
                                            businessDetails(business)
                                        }
                                    }
                                    Spacer(Modifier.height(VaraghSpacing.Medium))
                                    Row(
                                        Modifier.fillMaxWidth().clip(MaterialTheme.shapes.large)
                                            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = .55f))
                                            .padding(vertical = VaraghSpacing.Medium),
                                        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
                                    ) {
                                        ProfileStat(p.booksFinished, stringResource(R.string.social_stat_finished), Modifier.weight(1f))
                                        p.followers?.let {
                                            ProfileStat(it, stringResource(R.string.social_stat_followers), Modifier.weight(1f).then(if (onOpenFollowers == null) Modifier else Modifier.clickable { onOpenFollowers(p.username) }))
                                        }
                                        p.readingMinutes?.let {
                                            ProfileStat(it, stringResource(R.string.social_stat_minutes), Modifier.weight(1f))
                                        }
                                    }
                                    Spacer(Modifier.height(VaraghSpacing.Medium))
                                    if (ownUsername != null || p.isViewer) {
                                        OwnProfileActions(p.goldUntil, onEditProfile, onOpenGold)
                                    } else Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
                                        val followText = stringResource(if (p.isFollowedByMe) R.string.social_unfollow else R.string.social_follow)
                                        val followColors = if (p.isFollowedByMe) {
                                            androidx.compose.material3.ButtonDefaults.filledTonalButtonColors()
                                        } else {
                                            androidx.compose.material3.ButtonDefaults.buttonColors()
                                        }
                                        androidx.compose.material3.Button(
                                            onClick = viewModel::toggleFollow,
                                            enabled = !busy,
                                            colors = followColors,
                                            modifier = Modifier.weight(1f).height(48.dp).testTag("follow_button"),
                                        ) {
                                            Text(followText, maxLines = 1, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis)
                                        }
                                        if (p.readingBooks.isNotEmpty() && !p.isViewer) {
                                            androidx.compose.material3.FilledTonalButton(onClick = { showCoreading = true }) {
                                                Text(stringResource(R.string.coreading_title))
                                            }
                                        }
                                    }
                                }
                            }
                            ProfileActivityTabs(profilePager.currentPage == 1) { activity ->
                                pagerScope.launch { profilePager.animateScrollToPage(if (activity) 1 else 0) }
                            }
                        }
                    }
                }
            },
            snackbarHost = { SnackbarHost(snackbar) },
        ) { padding ->
            when (val r = reader) {
                Remote.Loading -> PublicProfileSkeleton(Modifier.padding(padding), ownUsername != null)
                is Remote.Failed -> if (r.error is VaraghException.Unauthorized && onSignIn != null) {
                    SignInPrompt(onSignIn, Modifier.padding(padding))
                } else {
                    ErrorState(r.error, viewModel::load, Modifier.padding(padding))
                }
                is Remote.Loaded -> Column(Modifier.fillMaxSize().padding(padding)) {
                    val p = r.value
                    HorizontalPager(state = profilePager, modifier = Modifier.weight(1f).nestedScroll(collapse)) { page ->
                        Column(
                            Modifier.fillMaxSize().verticalScroll(if (page == 0) profileScroll else activityScroll)
                                .padding(VaraghSpacing.ScreenGutter),
                            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
                        ) {
                            if (page == 1) {
                                ReaderActivityContent(p, viewModel, onOpenStoreBook, onReadHighlight)
                            } else {
                                ProfileShelf(stringResource(R.string.social_currently_reading), p.readingBooks, onOpenStoreBook)
                                ProfileShelf(
                                    stringResource(R.string.social_finished_books, formatNumber(p.finishedBooks.size.toLong(), locale)),
                                    p.finishedBooks.map { it.book.copy(readingMinutes = it.readingMinutes) },
                                    onOpenStoreBook,
                                    completed = true,
                                    reviews = p.finishedBooks.mapNotNull { book -> book.review?.let { book.book.remoteId to it } }.toMap(),
                                )
                                val canPublish = ownUsername != null && p.business != null
                                ProfileShelf(
                                    stringResource(R.string.social_published_books), p.publishedBooks, onOpenStoreBook,
                                    onAdd = onPublishBook.takeIf { canPublish }, addLabel = stringResource(R.string.social_add_book),
                                )
                                ProfileShelf(
                                    stringResource(R.string.social_published_voices), p.publishedVoices, onOpenVoice, square = true,
                                    onAdd = onPublishVoice.takeIf { canPublish }, addLabel = stringResource(R.string.social_add_voice),
                                )
                                if (p.readingBooks.isEmpty() && p.finishedBooks.isEmpty() && p.publishedBooks.isEmpty() && p.publishedVoices.isEmpty()) {
                                    VaraghCard(horizontalAlignment = Alignment.CenterHorizontally) {
                                        Icon(VaraghIcons.Library, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
                                        Spacer(Modifier.height(VaraghSpacing.Small))
                                        Text(stringResource(R.string.social_empty_shelf), style = MaterialTheme.typography.titleMedium)
                                        Text(
                                            stringResource(R.string.social_empty_shelf_detail),
                                            style = MaterialTheme.typography.bodySmall,
                                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                                            textAlign = TextAlign.Center,
                                        )
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        if (showProfileMenu) {
            val copyLabel = stringResource(R.string.reader_menu_copy_username)
            ModalBottomSheet(onDismissRequest = { showProfileMenu = false }) {
                Column(Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small)) {
                    MenuActionRow(copyLabel, androidx.compose.material.icons.Icons.Outlined.ContentCopy) {
                        val clipboard = context.getSystemService(android.content.ClipboardManager::class.java)
                        clipboard.setPrimaryClip(android.content.ClipData.newPlainText(copyLabel, "@${ownUsername ?: viewModel.username}"))
                        showProfileMenu = false
                    }
                    if (onPublishBook != null) {
                        MenuActionRow(stringResource(R.string.social_publish_book), VaraghIcons.Library) {
                            showProfileMenu = false
                            onPublishBook()
                        }
                    }
                    if (ownUsername == null && previewReader?.isViewer == false && previewReader.readingBooks.isNotEmpty()) {
                        MenuActionRow(stringResource(R.string.coreading_suggest), VaraghIcons.Follow) {
                            showProfileMenu = false
                            showCoreading = true
                        }
                    }
                }
            }
        }
        if (showPublishMenu) {
            ModalBottomSheet(onDismissRequest = { showPublishMenu = false }) {
                Column(Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small)) {
                    Text(stringResource(R.string.social_publish_actions), style = MaterialTheme.typography.titleLarge)
                    onPublishBook?.let { publish ->
                        MenuActionRow(stringResource(R.string.social_publish_book), VaraghIcons.Library) {
                            showPublishMenu = false
                            publish()
                        }
                    }
                    onPublishVoice?.let { publish ->
                        MenuActionRow(stringResource(R.string.social_add_voice), VaraghIcons.Add) {
                            showPublishMenu = false
                            publish()
                        }
                    }
                }
            }
        }
        if (showCoreading && previewReader != null) {
            ModalBottomSheet(
                onDismissRequest = { showCoreading = false },
                sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true),
            ) {
                LazyColumn(contentPadding = PaddingValues(VaraghSpacing.ScreenGutter)) {
                    item { Text(stringResource(R.string.coreading_suggest), style = MaterialTheme.typography.titleLarge) }
                    items(previewReader.readingBooks, key = { it.remoteId }) { book ->
                        TextButton(
                            onClick = { viewModel.suggestCoreading(book) },
                            enabled = !inviting,
                            modifier = Modifier.fillMaxWidth(),
                        ) {
                            Text(stringResource(R.string.coreading_suggest_book, book.title))
                        }
                    }
                }
            }
        }
        if (previewReader != null) {
            ProfileAvatarPreview(previewReader, avatarOrigin, focus, previewOpen) { previewOpen = false }
        }
    }
}

private class ProfileHeaderCollapse : NestedScrollConnection {
    var height = 0f
    var hidden by androidx.compose.runtime.mutableFloatStateOf(0f)
        private set

    private fun consume(delta: Float): Offset {
        val previous = hidden.coerceAtMost(height)
        hidden = (previous - delta).coerceIn(0f, height)
        return Offset(0f, previous - hidden)
    }

    /** Applies a vertical drag that starts in the fixed profile header area. */
    fun drag(delta: Float): Float {
        val previous = hidden.coerceAtMost(height)
        hidden = (previous - delta).coerceIn(0f, height)
        return previous - hidden
    }

    override fun onPreScroll(available: Offset, source: NestedScrollSource): Offset =
        if (available.y < 0f) consume(available.y) else Offset.Zero

    override fun onPostScroll(consumed: Offset, available: Offset, source: NestedScrollSource): Offset =
        if (available.y > 0f) consume(available.y) else Offset.Zero
}

@Composable
internal fun FollowersScreen(
    onBack: () -> Unit,
    onOpenProfile: (String) -> Unit,
    model: PublicProfileViewModel = hiltViewModel(),
) {
    val reader by model.reader.collectAsStateWithLifecycle()
    Scaffold(
        topBar = {
            VaraghTopAppBar(
                title = stringResource(R.string.social_stat_followers),
                onBack = onBack,
                backContentDescription = stringResource(DesignR.string.common_back),
            )
        },
    ) { padding ->
        when (val result = reader) {
            Remote.Loading -> com.mid.varagh.core.designsystem.component.CatalogSkeleton(Modifier.padding(padding))
            is Remote.Failed -> ErrorState(result.error, model::load, Modifier.padding(padding))
            is Remote.Loaded -> {
                val followers = result.value.publicFollowers
                LazyColumn(
                    Modifier.fillMaxSize().padding(padding),
                    contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
                    verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
                ) {
                    if (followers.isEmpty()) {
                        item {
                            Text(stringResource(R.string.social_no_public_followers),
                                color = MaterialTheme.colorScheme.onSurfaceVariant)
                        }
                    }
                    items(followers, key = { it.id }) { ReaderRow(it, onOpenProfile) }
                }
            }
        }
    }
}

@Composable
private fun PublicProfileSkeleton(modifier: Modifier, ownProfile: Boolean) {
    Column(
        modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(VaraghSpacing.ScreenGutter),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
    ) {
        VaraghCard(horizontalAlignment = Alignment.CenterHorizontally) {
            Row(
                Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                ProfilePlaceholder(Modifier.size(96.dp), CircleShape)
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    ProfilePlaceholder(Modifier.fillMaxWidth(.75f).height(24.dp))
                    ProfilePlaceholder(Modifier.fillMaxWidth(.56f).height(14.dp))
                }
            }
            Spacer(Modifier.height(VaraghSpacing.Medium))
            ProfilePlaceholder(Modifier.fillMaxWidth().height(68.dp))
            Spacer(Modifier.height(VaraghSpacing.Medium))
            ProfilePlaceholder(Modifier.fillMaxWidth().height(if (ownProfile) 40.dp else 48.dp))
        }
        repeat(2) {
            VaraghCard {
                ProfilePlaceholder(Modifier.width(118.dp).height(20.dp))
                Spacer(Modifier.height(VaraghSpacing.Small))
                Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    repeat(3) { ProfilePlaceholder(Modifier.weight(1f).aspectRatio(.72f)) }
                }
            }
        }
    }
}

@Composable
private fun ProfilePlaceholder(modifier: Modifier, shape: androidx.compose.ui.graphics.Shape = MaterialTheme.shapes.small) {
    Box(modifier.clip(shape).background(MaterialTheme.colorScheme.surfaceVariant))
}

@Composable
internal fun OwnProfileActions(goldUntil: Long?, onEditProfile: (() -> Unit)?, onOpenGold: (() -> Unit)?) {
    val gold = com.mid.varagh.core.designsystem.component.isGoldMembershipActive(goldUntil)
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        if (onEditProfile != null) {
            androidx.compose.material3.FilledTonalButton(onClick = onEditProfile, modifier = Modifier.weight(1f)) {
                Text(stringResource(R.string.social_edit_profile))
            }
        }
        if (onOpenGold != null && !gold) {
            androidx.compose.material3.Button(onClick = onOpenGold, modifier = Modifier.weight(1f).testTag("gold_join")) {
                Text(stringResource(R.string.social_gold_membership))
            }
        }
    }
}

@Composable
private fun ProfileStat(value: Int, label: String, modifier: Modifier) {
    Column(modifier, horizontalAlignment = Alignment.CenterHorizontally) {
        Text(
            formatNumber(value.toLong(), currentLocale()),
            style = MaterialTheme.typography.titleLarge,
            fontWeight = androidx.compose.ui.text.font.FontWeight.Bold,
        )
        Text(
            label,
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
        )
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ProfileShelf(
    title: String,
    books: List<com.mid.varagh.core.model.BookMeta>,
    onOpen: ((String) -> Unit)?,
    completed: Boolean = false,
    square: Boolean = false,
    reviews: Map<String, String> = emptyMap(),
    onAdd: (() -> Unit)? = null,
    addLabel: String = "",
) {
    if (books.isEmpty() && onAdd == null) return
    var showAll by rememberSaveable { mutableStateOf(false) }
    val allLabel = stringResource(if (square) R.string.social_all_voices else R.string.social_all_books)
    VaraghCard {
        Text(title, style = MaterialTheme.typography.titleMedium)
        Spacer(Modifier.height(VaraghSpacing.Small))
        LazyRow(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            items(books, key = { it.remoteId }) { book ->
                ProfileShelfItem(book, Modifier.width(108.dp), completed, square, reviews[book.remoteId], onOpen?.let { open -> { open(book.remoteId) } })
            }
            if (onAdd != null) {
                item(key = "add-$title") {
                    ProfileShelfAddItem(square = square, label = addLabel, onClick = onAdd)
                }
            }
        }
        if (books.isNotEmpty()) ViewAllButton(allLabel) { showAll = true }
    }
    if (showAll) {
        ModalBottomSheet(
            onDismissRequest = { showAll = false },
            sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true),
        ) {
            androidx.compose.foundation.lazy.grid.LazyVerticalGrid(
                columns = androidx.compose.foundation.lazy.grid.GridCells.Fixed(3),
                contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            ) {
                item(span = { androidx.compose.foundation.lazy.grid.GridItemSpan(maxLineSpan) }) {
                    Text(title, style = MaterialTheme.typography.titleLarge)
                }
                items(books.size, key = { books[it].remoteId }) { index ->
                    val book = books[index]
                    ProfileShelfItem(book, Modifier.fillMaxWidth(), completed, square, reviews[book.remoteId], onOpen?.let { open ->
                        { showAll = false; open(book.remoteId) }
                    })
                }
            }
        }
    }
}

@Composable
private fun ProfileShelfAddItem(square: Boolean, label: String, onClick: () -> Unit) {
    Column(Modifier.width(108.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Box(
            Modifier.fillMaxWidth().aspectRatio(if (square) 1f else .72f)
                .clip(MaterialTheme.shapes.small)
                .background(MaterialTheme.colorScheme.surfaceVariant)
                .border(1.dp, MaterialTheme.colorScheme.outlineVariant, MaterialTheme.shapes.small)
                .clickable(onClickLabel = label, onClick = onClick)
                .testTag("published_add_${if (square) "voice" else "book"}"),
            contentAlignment = Alignment.Center,
        ) {
            Icon(VaraghIcons.Add, contentDescription = label, modifier = Modifier.size(36.dp), tint = MaterialTheme.colorScheme.primary)
        }
        Text(label, style = MaterialTheme.typography.titleSmall, minLines = 2, maxLines = 2,
            overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis)
    }
}

@Composable
private fun ProfileShelfItem(
    book: com.mid.varagh.core.model.BookMeta,
    modifier: Modifier,
    completed: Boolean,
    square: Boolean,
    review: String?,
    onOpen: (() -> Unit)?,
) {
    Column(modifier, verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Column(
            Modifier.fillMaxWidth().clip(MaterialTheme.shapes.small)
                .then(if (onOpen != null) Modifier.clickable(onClick = onOpen) else Modifier),
            verticalArrangement = Arrangement.spacedBy(4.dp),
        ) {
            Box(
                Modifier.fillMaxWidth().aspectRatio(if (square) 1f else .72f)
                    .clip(MaterialTheme.shapes.small).background(MaterialTheme.colorScheme.surfaceVariant),
                contentAlignment = Alignment.Center,
            ) {
                Icon(VaraghIcons.Library, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
                book.coverUrl?.let { CoverImage(it, contentDescription = null, modifier = Modifier.fillMaxSize()) }
            }
            Text(book.title, style = MaterialTheme.typography.titleSmall, minLines = 2,
                maxLines = 2, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis)
        }
        ProfileReadingTime(book.readingMinutes)
        if (completed) {
            Text(stringResource(R.string.social_reader_finished), style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant)
        } else {
            book.readingProgress?.coerceIn(0f, 1f)?.let { progress ->
                Text(stringResource(R.string.social_reading_progress, formatNumber((progress * 100).roundToInt().toLong(), currentLocale())),
                    style = MaterialTheme.typography.labelSmall)
                VaraghProgressBar(progress)
            }
        }
        if (!review.isNullOrBlank()) {
            var expanded by rememberSaveable(book.remoteId) { mutableStateOf(false) }
            Text(review, style = MaterialTheme.typography.bodySmall,
                maxLines = if (expanded) Int.MAX_VALUE else 2,
                overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
                modifier = Modifier.clickable { expanded = !expanded })
        }
    }
}

@Composable
private fun ProfileReadingTime(minutes: Int?) {
    if (minutes == null) return
    Text(stringResource(R.string.social_book_reading_time, formatNumber(minutes.toLong(), currentLocale())),
        style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
}

// ---------------------------------------------------------------- Login / register

@Composable
internal fun LoginScreenRoute(
    onDone: () -> Unit,
    viewModel: LoginViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val context = LocalContext.current
    LaunchedEffect(state.done) { if (state.done) onDone() }
    LaunchedEffect(Unit) {
        viewModel.eventFlow.collect { event ->
            when (event) {
                is LoginEvent.OpenBrowser -> runCatching {
                    context.startActivity(
                        android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(event.url))
                            .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK),
                    )
                }
            }
        }
    }
    val scope = rememberCoroutineScope()
    LoginScreen(
        state = state,
        onBack = onDone,
        onModeChange = viewModel::setRegistering,
        onSubmit = viewModel::submit,
        onMethodChange = viewModel::selectMethod,
        onRequestCode = viewModel::requestCode,
        onVerifyCode = viewModel::verifyCode,
        onChangeNumber = viewModel::changeNumber,
        onProviderSignIn = viewModel::signInWithProvider,
        onDemo = viewModel::signInDemo,
        onGoogle = {
            viewModel.googleRequest()?.let { request ->
                scope.launch {
                    runCatching { requestGoogleIdToken(context, request) }
                        .onSuccess { viewModel.onGoogleToken(request, it) }
                        .onFailure { if (it is kotlinx.coroutines.CancellationException) throw it else viewModel.onGoogleFailed(it) }
                }
            }
        },
    )
}

@Composable
internal fun LoginScreen(
    state: LoginUiState,
    onBack: () -> Unit,
    onModeChange: (Boolean) -> Unit,
    onSubmit: (email: String, password: String, username: String) -> Unit,
    onMethodChange: (LoginMethod) -> Unit = {},
    onRequestCode: (phone: String) -> Unit = {},
    onVerifyCode: (code: String) -> Unit = {},
    onChangeNumber: () -> Unit = {},
    onProviderSignIn: (OidcProviderInfo) -> Unit = {},
    onGoogle: () -> Unit = {},
    onDemo: (String) -> Unit = {},
) {
    val methods = state.config.loginMethods
    val phoneOffered = methods.phone
    val allProviders = if (methods.oidc) state.config.oidcProviders else emptyList()
    val google = allProviders.firstOrNull { it.isGoogle() }
    val providers = allProviders.filterNot { it.isGoogle() }
    // Accounts are made with Google or another OpenID provider; e-mail only where the server still offers it.
    val emailOffered = methods.password || (!phoneOffered && allProviders.isEmpty())
    Scaffold(
        topBar = {
            VaraghTopAppBar(
                title = stringResource(if (state.registering && state.method == LoginMethod.EMAIL) R.string.social_register else R.string.social_sign_in),
                centered = false,
                onBack = onBack,
                backContentDescription = stringResource(DesignR.string.common_back),
            )
        },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .verticalScroll(rememberScrollState())
                .padding(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
        ) {
            WelcomeHero()
            if (state.config.demoAccounts.isNotEmpty()) {
                DemoAccounts(state.config.demoAccounts, busy = state.busy, inProgress = state.providerInProgress, onDemo = onDemo)
            }
            if (google != null) {
                GoogleButton(busy = state.busy && state.providerInProgress == google.id, enabled = !state.busy, onClick = onGoogle)
                (state.error as? GoogleSignInFailed)?.let { e ->
                    Text(
                        stringResource(if (e.noAccount) R.string.social_google_no_account else R.string.social_google_failed),
                        color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.testTag("login_google_error"),
                    )
                }
            }
            if (phoneOffered || emailOffered) VaraghCard {
                Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
                    if (state.method == LoginMethod.PHONE && phoneOffered) {
                        PhoneSignIn(state, onRequestCode, onVerifyCode, onChangeNumber)
                    } else {
                        EmailSignIn(state, onModeChange, onSubmit)
                    }
                    if (phoneOffered && emailOffered) {
                        VaraghTextButton(
                            text = stringResource(if (state.method == LoginMethod.PHONE) R.string.social_use_email else R.string.social_use_phone),
                            onClick = {
                                onMethodChange(if (state.method == LoginMethod.PHONE) LoginMethod.EMAIL else LoginMethod.PHONE)
                            },
                            modifier = Modifier.testTag("login_switch_method"),
                        )
                    }
                }
            }
            if (providers.isNotEmpty()) {
                VaraghCard(title = stringResource(R.string.social_or_continue_with)) {
                    Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
                        providers.forEach { provider ->
                            androidx.compose.material3.OutlinedButton(
                                onClick = { onProviderSignIn(provider) },
                                enabled = !state.busy,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .testTag("login_provider_${provider.id}"),
                            ) {
                                Text(stringResource(R.string.social_continue_with, provider.name))
                            }
                        }
                        if (state.providerInProgress != null && state.busy && state.providerInProgress != google?.id) CircularProgressIndicator(Modifier.size(24.dp))
                    }
                }
            }
            if (!phoneOffered && !emailOffered) state.error?.let { ErrorText(it, "login_error") }
            Text(
                stringResource(R.string.social_privacy_note),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

/** A development server's sample accounts: one tap signs in (the server never offers them in production). */
@Composable
private fun DemoAccounts(accounts: List<com.mid.varagh.core.model.DemoAccount>, busy: Boolean, inProgress: String?, onDemo: (String) -> Unit) {
    VaraghCard(title = stringResource(R.string.social_demo_title)) {
        Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            Text(stringResource(R.string.social_demo_body), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            accounts.forEach { a ->
                androidx.compose.material3.OutlinedButton(
                    onClick = { onDemo(a.key) }, enabled = !busy,
                    modifier = Modifier.fillMaxWidth().testTag("login_demo_${a.key}"),
                ) {
                    Column(Modifier.weight(1f)) {
                        Text(a.name, style = MaterialTheme.typography.titleSmall)
                        Text(a.description, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    if (busy && inProgress == "demo:${a.key}") CircularProgressIndicator(Modifier.size(20.dp))
                }
            }
        }
    }
}

/** The top of the sign-in screen: the mark, a welcome and what an account brings. */
@Composable
private fun WelcomeHero() {
    Column(
        Modifier
            .fillMaxWidth()
            .clip(androidx.compose.foundation.shape.RoundedCornerShape(28.dp))
            .background(androidx.compose.ui.graphics.Brush.linearGradient(listOf(androidx.compose.ui.graphics.Color(0xFF2A2A2E), androidx.compose.ui.graphics.Color(0xFF151518))))
            .padding(horizontal = VaraghSpacing.Large, vertical = 28.dp),
        horizontalAlignment = androidx.compose.ui.Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        // the app's own logo «واو سبز», the same drawing as the launcher icon (not a letter in a font)
        androidx.compose.foundation.Image(
            painter = androidx.compose.ui.res.painterResource(DesignR.drawable.varagh_logo),
            contentDescription = null,
            // the logo's charcoal is the card's own colour: a faint edge keeps the icon's rounded square visible
            modifier = Modifier
                .size(72.dp)
                .border(1.dp, androidx.compose.ui.graphics.Color.White.copy(alpha = 0.16f), androidx.compose.foundation.shape.RoundedCornerShape(16.dp)),
        )
        Text(stringResource(R.string.social_welcome_title), style = MaterialTheme.typography.headlineSmall, color = androidx.compose.ui.graphics.Color.White)
        Text(
            stringResource(R.string.social_welcome_body),
            style = MaterialTheme.typography.bodyMedium,
            color = androidx.compose.ui.graphics.Color.White.copy(alpha = 0.75f),
            textAlign = androidx.compose.ui.text.style.TextAlign.Center,
        )
    }
}

/** "Continue with Google": white, Google's colours on the G, the way people expect it to look. */
@Composable
private fun GoogleButton(busy: Boolean, enabled: Boolean, onClick: () -> Unit) {
    androidx.compose.material3.Button(
        onClick = onClick,
        enabled = enabled,
        shape = androidx.compose.foundation.shape.RoundedCornerShape(50),
        colors = androidx.compose.material3.ButtonDefaults.buttonColors(
            containerColor = androidx.compose.ui.graphics.Color.White, contentColor = androidx.compose.ui.graphics.Color(0xFF1F1F1F),
        ),
        border = androidx.compose.foundation.BorderStroke(1.dp, androidx.compose.ui.graphics.Color(0xFFDADCE0)),
        modifier = Modifier.fillMaxWidth().height(56.dp).testTag("login_google"),
    ) {
        if (busy) {
            CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp)
        } else {
            Text("G", style = MaterialTheme.typography.titleLarge, fontWeight = androidx.compose.ui.text.font.FontWeight.Bold, color = androidx.compose.ui.graphics.Color(0xFF4285F4))
            Spacer(Modifier.width(VaraghSpacing.Medium))
            Text(stringResource(R.string.social_continue_with_google), style = MaterialTheme.typography.titleMedium)
        }
    }
}

@Composable
private fun EmailSignIn(
    state: LoginUiState,
    onModeChange: (Boolean) -> Unit,
    onSubmit: (email: String, password: String, username: String) -> Unit,
) {
    var email by rememberSaveable { mutableStateOf("") }
    var password by rememberSaveable { mutableStateOf("") }
    var username by rememberSaveable { mutableStateOf("") }
    val valid = LoginViewModel.isValid(state.registering, email, password, username)
    if (state.registering) {
        VaraghTextField(
            value = username,
            onValueChange = { username = it.lowercase().take(20) },
            label = stringResource(R.string.social_username),
            supportingText = stringResource(R.string.social_username_hint),
            modifier = Modifier.testTag("login_username"),
        )
    }
    VaraghTextField(
        value = email,
        onValueChange = { email = it },
        label = stringResource(R.string.social_email),
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email, imeAction = ImeAction.Next),
        modifier = Modifier.testTag("login_email"),
    )
    PasswordField(password, { password = it })
    state.error?.let { error -> ErrorText(error, "login_error") }
    VaraghPrimaryButton(
        text = stringResource(if (state.registering) R.string.social_register else R.string.social_sign_in),
        onClick = { onSubmit(email, password, username) },
        enabled = valid && !state.busy,
        modifier = Modifier
            .fillMaxWidth()
            .testTag("login_submit"),
    )
    VaraghTextButton(
        text = stringResource(if (state.registering) R.string.social_have_account else R.string.social_no_account),
        onClick = { onModeChange(!state.registering) },
    )
}

@Composable
private fun PhoneSignIn(
    state: LoginUiState,
    onRequestCode: (String) -> Unit,
    onVerifyCode: (String) -> Unit,
    onChangeNumber: () -> Unit,
) {
    var phone by rememberSaveable { mutableStateOf("") }
    var code by rememberSaveable { mutableStateOf("") }
    var smsRound by rememberSaveable { mutableStateOf(0) }
    // The code is read from the incoming SMS and the reader is signed in at once.
    SmsCodeAutoRead(active = state.phoneStep == PhoneStep.ENTER_CODE, round = smsRound) { found ->
        code = found
        if (!state.busy) onVerifyCode(found)
    }
    if (state.phoneStep == PhoneStep.ENTER_PHONE) {
        VaraghTextField(
            value = phone,
            onValueChange = { phone = it.take(20) },
            label = stringResource(R.string.social_phone),
            placeholder = stringResource(R.string.social_phone_example),
            supportingText = stringResource(R.string.social_phone_hint),
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone, imeAction = ImeAction.Done),
            modifier = Modifier.testTag("login_phone"),
        )
        state.error?.let { error -> ErrorText(error, "login_error") }
        VaraghPrimaryButton(
            text = stringResource(R.string.social_send_code),
            onClick = { onRequestCode(phone) },
            enabled = LoginViewModel.isValidPhone(phone) && !state.busy,
            modifier = Modifier
                .fillMaxWidth()
                .testTag("login_send_code"),
        )
    } else {
        Text(
            stringResource(R.string.social_code_sent_to, state.phone),
            style = MaterialTheme.typography.bodyLarge,
            modifier = Modifier.testTag("login_code_sent"),
        )
        VaraghTextField(
            value = code,
            onValueChange = { code = LoginViewModel.normalizeDigits(it).filter(Char::isDigit).take(8) },
            label = stringResource(R.string.social_code),
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword, imeAction = ImeAction.Done),
            modifier = Modifier.testTag("login_code"),
        )
        state.error?.let { error -> ErrorText(error, "login_error") }
        VaraghPrimaryButton(
            text = stringResource(R.string.social_sign_in),
            onClick = { onVerifyCode(code) },
            enabled = code.length >= LoginViewModel.MIN_CODE && !state.busy,
            modifier = Modifier
                .fillMaxWidth()
                .testTag("login_verify"),
        )
        VaraghTextButton(
            text = if (state.resendIn > 0) {
                stringResource(R.string.social_resend_in, state.resendIn)
            } else {
                stringResource(R.string.social_resend_code)
            },
            onClick = {
                smsRound++ // listen for the new message
                onRequestCode(state.phone)
            },
            enabled = state.resendIn == 0 && !state.busy,
            modifier = Modifier.testTag("login_resend"),
        )
        VaraghTextButton(
            text = stringResource(R.string.social_change_number),
            onClick = {
                code = ""
                onChangeNumber()
            },
            modifier = Modifier.testTag("login_change_number"),
        )
    }
}

/** Explains a failed sign-in in the reader's language where we know the cause, else the server's own words. */
@Composable
private fun ErrorText(error: Throwable, tag: String) {
    val code = (error as? VaraghException.Rejected)?.errorCode ?: (error as? VaraghException.NotFound)?.errorCode
    val resource = when {
        code == "INVALID_CODE" -> R.string.social_error_invalid_code
        code == "INVALID_PHONE" -> R.string.social_error_invalid_phone
        code == "OTP_TOO_SOON" -> R.string.social_error_too_soon
        code == "OTP_DAILY_LIMIT" -> R.string.social_error_daily_limit
        code == "OTP_TOO_MANY_ATTEMPTS" -> R.string.social_error_too_many_attempts
        code == "LOGIN_METHOD_DISABLED" -> R.string.social_error_method_disabled
        code == "INVALID_ID_TOKEN" -> R.string.social_error_provider_failed
        error is VaraghException.Server && error.code == 502 -> R.string.social_error_sms_unavailable
        error is VaraghException.Unauthorized -> R.string.social_wrong_credentials
        else -> null
    }
    val message = resource?.let { stringResource(it) }
        ?: (error as? VaraghException.Rejected)?.serverMessage
        ?: stringResource(errorMessageRes(error))
    Text(message, color = MaterialTheme.colorScheme.error, modifier = Modifier.testTag(tag))
}

@Composable
private fun PasswordField(value: String, onChange: (String) -> Unit) {
    androidx.compose.material3.OutlinedTextField(
        value = value,
        onValueChange = onChange,
        label = { Text(stringResource(R.string.social_password)) },
        supportingText = { Text(stringResource(R.string.social_password_hint, LoginViewModel.MIN_PASSWORD)) },
        visualTransformation = PasswordVisualTransformation(),
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password, imeAction = ImeAction.Done),
        keyboardActions = KeyboardActions(),
        singleLine = true,
        modifier = Modifier
            .fillMaxWidth()
            .testTag("login_password"),
    )
}

// ---------------------------------------------------------------- Readers of a book

/** "Readers of this book" section for the book details screen (remote backend only). */
@Composable
fun ReadersOfBookSection(
    remoteBookId: String,
    onOpenReader: (String) -> Unit,
    onSignIn: (() -> Unit)? = null,
    onCoreading: (() -> Unit)? = null,
    viewModel: ReadersOfBookViewModel = hiltViewModel(key = "readers-$remoteBookId"),
) {
    LaunchedEffect(remoteBookId) { viewModel.load(remoteBookId) }
    val readers by viewModel.readers.collectAsStateWithLifecycle()
    var showAll by rememberSaveable(remoteBookId) { mutableStateOf(false) }
    VaraghCard(title = stringResource(R.string.social_readers_of_book), contentPadding = PaddingValues(vertical = VaraghSpacing.Small)) {
        if (onCoreading != null) {
            TextButton(onClick = onCoreading, modifier = Modifier.padding(horizontal = VaraghSpacing.CardPadding)) {
                Text(stringResource(R.string.coreading_title))
            }
        }
        when (val r = readers) {
            Remote.Loading -> Box(Modifier.fillMaxWidth().padding(VaraghSpacing.Large), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
            is Remote.Failed -> if (r.error is VaraghException.Unauthorized && onSignIn != null) {
                Column(Modifier.padding(horizontal = VaraghSpacing.CardPadding, vertical = VaraghSpacing.Small)) {
                    Text(stringResource(R.string.social_sign_in_title), color = MaterialTheme.colorScheme.onSurfaceVariant)
                    TextButton(onClick = onSignIn, contentPadding = PaddingValues(0.dp)) { Text(stringResource(R.string.social_sign_in)) }
                }
            } else {
                Text(
                    stringResource(errorMessageRes(r.error)),
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(horizontal = VaraghSpacing.CardPadding, vertical = VaraghSpacing.Small),
                )
            }
            is Remote.Loaded -> if (r.value.isEmpty()) {
                Text(
                    stringResource(R.string.social_no_readers),
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(horizontal = VaraghSpacing.CardPadding, vertical = VaraghSpacing.Small),
                )
            } else {
                r.value.take(3).forEach { reader ->
                    BookReaderRow(reader, remoteBookId) { onOpenReader(reader.username) }
                }
                if (r.value.size > 3) {
                    ViewAllButton(stringResource(R.string.social_readers_show_all, formatNumber(r.value.size.toLong(), currentLocale())), onClick = { showAll = true })
                }
            }
        }
    }
    if (showAll) {
        val all = (readers as? Remote.Loaded)?.value.orEmpty()
        CommentsPage(stringResource(R.string.social_readers_of_book), onBack = { showAll = false }) {
            items(all, key = { it.id }) { reader ->
                BookReaderRow(reader, remoteBookId) { showAll = false; onOpenReader(reader.username) }
            }
        }
    }
}

@Composable
private fun BookReaderRow(reader: PublicReader, bookId: String, onProfile: () -> Unit) {
    val status = when (reader.bookReadingStatus) {
        "READING" -> if (reader.bookReadingRecent) R.string.social_reader_reading else R.string.social_reader_inactive
        "FINISHED" -> R.string.social_reader_finished
        "ABANDONED" -> R.string.social_reader_abandoned
        "WANT_TO_READ" -> R.string.social_reader_waiting
        else -> null
    }
    val currentBook = bookId.takeIf { reader.bookReadingStatus == "READING" }
    val rowClick = coreadingReaderClick(reader.username, reader.isViewer, currentBook, onProfile)
    Column(rowClick.fillMaxWidth().padding(horizontal = VaraghSpacing.CardPadding, vertical = VaraghSpacing.Small)) {
        Row(Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
            ReaderAvatar(reader, 36.dp)
            Column(Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(reader.displayName.ifBlank { reader.username }, Modifier.weight(1f, fill = false), maxLines = 1)
                    GoldMemberCheck(reader.goldUntil)
                }
                if (status != null) {
                    val page = reader.bookCurrentPage?.let {
                        stringResource(R.string.social_reader_page, formatNumber(it.toLong(), currentLocale()))
                    }
                    Text(listOfNotNull(stringResource(status), page).joinToString(" · "),
                        color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodySmall)
                }
            }
        }

    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun coreadingReaderClick(
    username: String,
    isViewer: Boolean,
    currentBook: String? = null,
    onProfile: () -> Unit,
): Modifier {
    if (isViewer) return Modifier.clickable(onClick = onProfile)
    var show by rememberSaveable(username) { mutableStateOf(false) }
    val currentBookLabel = stringResource(R.string.coreading_current_book)
    if (show) {
        var chooseBook by remember { mutableStateOf(false) }
        val context = LocalContext.current
        val viewProfile = stringResource(R.string.reader_menu_profile)
        val copyUsername = stringResource(R.string.reader_menu_copy_username)
        val suggest = stringResource(R.string.coreading_suggest)
        if (!chooseBook) {
            ModalBottomSheet(
                onDismissRequest = { show = false },
                sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true),
            ) {
                Column(Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter)) {
                    Text("@$username", style = MaterialTheme.typography.titleMedium,
                        modifier = Modifier.padding(VaraghSpacing.Medium))
                    androidx.compose.material3.HorizontalDivider()
                    MenuActionRow(viewProfile, VaraghIcons.Profile) {
                        show = false
                        onProfile()
                    }
                    MenuActionRow(copyUsername, androidx.compose.material.icons.Icons.Outlined.ContentCopy) {
                        val clipboard = context.getSystemService(android.content.ClipboardManager::class.java)
                        clipboard.setPrimaryClip(android.content.ClipData.newPlainText(copyUsername, "@$username"))
                        show = false
                    }
                    MenuActionRow(suggest, VaraghIcons.Follow) { chooseBook = true }
                    Spacer(Modifier.height(VaraghSpacing.Medium))
                }
            }
        } else {
            val model: ReaderCoreadingViewModel = hiltViewModel(key = "invite-${username}")
            val state by model.reader.collectAsStateWithLifecycle()
            val sending by model.sending.collectAsStateWithLifecycle()
            val feedback by model.feedback.collectAsStateWithLifecycle()
            LaunchedEffect(username) { model.load(username) }
            ModalBottomSheet(onDismissRequest = { show = false }) {
                LazyColumn(contentPadding = PaddingValues(VaraghSpacing.ScreenGutter)) {
                    item { Text(stringResource(R.string.coreading_suggest), style = MaterialTheme.typography.titleLarge) }
                    if (currentBook != null) {
                        item {
                            TextButton(
                                onClick = { model.send(username, currentBook, currentBookLabel) },
                                enabled = !sending && feedback !is Remote.Loaded,
                                modifier = Modifier.fillMaxWidth(),
                            ) { Text(currentBookLabel) }
                        }
                    }
                    when (val result = state) {
                        Remote.Loading -> item { CircularProgressIndicator() }
                        is Remote.Failed -> item { Text(stringResource(errorMessageRes(result.error))) }
                        is Remote.Loaded -> {
                            if (currentBook == null && result.value.readingBooks.isEmpty()) {
                                item { Text(stringResource(R.string.coreading_no_reading_books)) }
                            }
                            items(result.value.readingBooks.filterNot { it.remoteId == currentBook }, key = { it.remoteId }) { book ->
                                TextButton(
                                    onClick = { model.send(username, book.remoteId, book.title) },
                                    enabled = !sending && feedback !is Remote.Loaded,
                                    modifier = Modifier.fillMaxWidth(),
                                ) { Text(stringResource(R.string.coreading_suggest_book, book.title)) }
                            }
                        }
                    }
                    when (val result = feedback) {
                        is Remote.Loaded -> item { Text(stringResource(R.string.coreading_invite_sent)) }
                        is Remote.Failed -> item { Text(stringResource(errorMessageRes(result.error))) }
                        else -> Unit
                    }
                }
            }
        }
    }
    return Modifier.combinedClickable(
        onClick = onProfile,
        onLongClickLabel = stringResource(R.string.reader_menu_actions),
        onLongClick = { show = true },
    )
}

@Composable
private fun ProfileAvatarPreview(
    reader: PublicReader,
    origin: Offset,
    focus: Float,
    open: Boolean,
    onDismiss: () -> Unit,
) {
    var center by remember { mutableStateOf(Offset.Zero) }
    Box(
        Modifier.fillMaxSize().onGloballyPositioned { coordinates ->
            center = coordinates.localToWindow(
                Offset(coordinates.size.width / 2f, coordinates.size.height / 2f),
            )
        },
        contentAlignment = Alignment.Center,
    ) {
        if (open || focus > 0f) {
            Box(
                Modifier.fillMaxSize().background(Color.Black.copy(alpha = .42f * focus))
                    .clickable(interactionSource = null, indication = null, onClick = onDismiss),
            )
        }
        if (focus > 0f) {
            ReaderAvatar(reader, 224.dp, Modifier.graphicsLayer {
                val remaining = 1f - focus
                translationX = (origin.x - center.x) * remaining
                translationY = (origin.y - center.y) * remaining
                scaleX = focus + (96f / 224f) * remaining
                scaleY = scaleX
                shape = CircleShape
                shadowElevation = 12.dp.toPx() * focus
            })
        }
    }
}

// ---------------------------------------------------------------- Shared bits

@Composable
private fun ReaderAvatar(reader: PublicReader, size: Dp, modifier: Modifier = Modifier) {
    Box(
        modifier
            .size(size)
            .clip(CircleShape)
            .background(MaterialTheme.colorScheme.surfaceVariant),
        contentAlignment = Alignment.Center,
    ) {
        Text((reader.displayName.ifBlank { reader.username }).take(1).uppercase(), style = MaterialTheme.typography.titleMedium)
        reader.avatarUrl?.let { AsyncImage(model = it, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize()) }
    }
}

@Composable
private fun ErrorState(error: Throwable, onRetry: () -> Unit, modifier: Modifier = Modifier) {
    if (error is VaraghException.Network) {
        VaraghConnectionError(onRetry, modifier)
        return
    }
    VaraghEmptyState(
        icon = VaraghIcons.Error,
        title = stringResource(R.string.social_error_title),
        message = stringResource(errorMessageRes(error)),
        actionLabel = stringResource(DesignR.string.common_retry),
        onAction = onRetry,
        modifier = modifier.testTag("social_error"),
    )
}

private const val LOAD_MORE_THRESHOLD = 3
