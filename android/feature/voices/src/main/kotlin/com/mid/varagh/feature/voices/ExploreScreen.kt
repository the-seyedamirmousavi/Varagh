package com.mid.varagh.feature.voices

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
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
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextField
import androidx.compose.material3.TextFieldDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.CatalogSkeleton
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.ExplorePage
import com.mid.varagh.core.model.SuggestedCreator
import com.mid.varagh.core.model.VoiceSearchResult
import com.mid.varagh.core.model.VoiceSummary
import kotlinx.coroutines.flow.Flow
import com.mid.varagh.core.designsystem.R as DesignR

/** Shows what a voices screen tells once: errors and confirmations in a snackbar; a page to open; asking to sign in. */
@Composable
internal fun VoicesEvents(events: Flow<VoicesEvent>, snackbar: SnackbarHostState, onSignIn: () -> Unit) {
    val context = LocalContext.current
    LaunchedEffect(events) {
        events.collect { event ->
            when (event) {
                is VoicesEvent.Failed -> snackbar.showSnackbar(voicesErrorText(event.error) ?: context.getString(voicesErrorRes(event.error)))
                is VoicesEvent.Done -> snackbar.showSnackbar(context.getString(event.message))
                is VoicesEvent.OpenUrl -> runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(event.url)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
                VoicesEvent.NeedSignIn -> onSignIn()
            }
        }
    }
}

/** The server's own words where they say more than ours: what a creator still needs before a recording can be gold. */
internal fun voicesErrorText(error: Throwable): String? =
    (error as? com.mid.varagh.core.domain.VaraghException.Forbidden)?.takeIf { it.errorCode == "GOLD_NOT_ELIGIBLE" }?.serverMessage

/** Our own words for the server's codes that a reader can do something about. */
internal fun voicesErrorRes(error: Throwable): Int {
    val code = (error as? com.mid.varagh.core.domain.VaraghException.Rejected)?.errorCode
        ?: (error as? com.mid.varagh.core.domain.VaraghException.Forbidden)?.errorCode
        ?: (error as? com.mid.varagh.core.domain.VaraghException.NotFound)?.errorCode
    return when (code) {
        "GOLD_ONLY" -> R.string.voices_error_gold_only
        "BUSINESS_REQUIRED" -> R.string.business_error_required
        "INVALID_IBAN" -> R.string.business_error_iban
        "INVALID_NAME" -> R.string.business_error_name
        "INVALID_WEBSITE" -> R.string.business_error_website
        "INVALID_HANDLE" -> R.string.business_error_handle
        "INVALID_EMAIL" -> R.string.business_error_email
        "CODE_NOT_FOUND" -> R.string.referral_error_not_found
        "OWN_CODE" -> R.string.referral_error_own
        "ALREADY_INVITED" -> R.string.referral_error_already
        "TOO_LATE" -> R.string.referral_error_too_late
        "RIGHTS_NOT_CONFIRMED" -> R.string.studio_error_rights
        "NO_CHAPTERS" -> R.string.studio_error_no_chapters
        "WORK_REMOVED", "UNDER_REVIEW" -> R.string.studio_error_removed
        "FILE_TOO_LARGE" -> R.string.studio_error_too_large
        else -> errorMessageRes(error)
    }
}

@Composable
internal fun ExploreScreenRoute(
    onOpen: (String) -> Unit,
    onCreator: (String) -> Unit,
    onCategory: (String) -> Unit,
    onInvite: (() -> Unit)?,
    onSignIn: () -> Unit,
    viewModel: ExploreViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val signedIn by viewModel.signedIn.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    ExploreScreen(
        state = state, snackbar = snackbar,
        onQuery = viewModel::onQuery, onRetry = viewModel::refresh, onOpen = onOpen, onCreator = onCreator, onCategory = onCategory,
        onFollow = viewModel::follow,
        onInvite = onInvite?.let { invite -> { if (signedIn) invite() else onSignIn() } },
    )
}

@Composable
internal fun ExploreScreen(
    state: ExploreUiState,
    snackbar: SnackbarHostState,
    onQuery: (String) -> Unit,
    onRetry: () -> Unit,
    onOpen: (String) -> Unit,
    onCreator: (String) -> Unit,
    onCategory: (String) -> Unit,
    onFollow: (String) -> Unit,
    onInvite: (() -> Unit)?,
) {
    // Listening only: a new recording starts from the profile («ضبط صوت تازه»), where the creator's page is.
    Scaffold(snackbarHost = { SnackbarHost(snackbar) }) { padding ->
        LazyColumn(
            Modifier.fillMaxSize().padding(bottom = padding.calculateBottomPadding()).testTag("explore_list"),
            contentPadding = PaddingValues(bottom = 96.dp),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large),
        ) {
            item(key = "header") { Header(state.query, onQuery, onInvite) }
            val result = state.result
            if (state.query.trim().length >= 2) {
                searchResults(result, state.searching, onOpen, onCreator)
                return@LazyColumn
            }
            val page = state.page
            when {
                state.loading -> item { CatalogSkeleton(Modifier.fillParentMaxHeight(), audio = true, banner = true) }
                page == null && state.error is com.mid.varagh.core.domain.VaraghException.Network -> item { VaraghConnectionError(onRetry) }
                page == null -> item {
                    VaraghEmptyState(
                        icon = VaraghIcons.Offline,
                        title = stringResource(state.error?.let(::errorMessageRes) ?: R.string.voices_empty_title),
                        actionLabel = stringResource(DesignR.string.common_retry),
                        onAction = onRetry,
                    )
                }
                else -> explore(page, onOpen, onCreator, onCategory, onFollow)
            }
        }
    }
}

@Composable
private fun Header(query: String, onQuery: (String) -> Unit, onInvite: (() -> Unit)?) {
    Column(
        Modifier
            .fillMaxWidth()
            .background(Brush.verticalGradient(listOf(VoiceColors.Night, VoiceColors.Charcoal, MaterialTheme.colorScheme.background)))
            .statusBarsPadding()
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Large),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(stringResource(R.string.voices_title), style = MaterialTheme.typography.headlineMedium, fontWeight = FontWeight.Black, color = Color.White)
                Text(stringResource(R.string.voices_subtitle), style = MaterialTheme.typography.bodyMedium, color = Color.White.copy(alpha = 0.72f))
            }
            if (onInvite != null) HeaderPill(onClick = onInvite, tag = "explore_invite") {
                Text("🤝", style = MaterialTheme.typography.titleSmall)
                Spacer(Modifier.width(6.dp))
                Text(stringResource(R.string.voices_invite), color = Color.White, fontWeight = FontWeight.Bold)
            }
        }
        TextField(
            value = query,
            onValueChange = onQuery,
            singleLine = true,
            placeholder = { Text(stringResource(R.string.voices_search_hint)) },
            leadingIcon = { Icon(VaraghIcons.Search, contentDescription = null) },
            shape = RoundedCornerShape(50),
            colors = TextFieldDefaults.colors(
                focusedContainerColor = Color.White.copy(alpha = 0.14f), unfocusedContainerColor = Color.White.copy(alpha = 0.1f),
                focusedTextColor = Color.White, unfocusedTextColor = Color.White, focusedPlaceholderColor = Color.White.copy(alpha = 0.6f),
                unfocusedPlaceholderColor = Color.White.copy(alpha = 0.6f), focusedLeadingIconColor = Color.White, unfocusedLeadingIconColor = Color.White.copy(alpha = 0.7f),
                focusedIndicatorColor = Color.Transparent, unfocusedIndicatorColor = Color.Transparent, cursorColor = Color.White,
            ),
            modifier = Modifier.fillMaxWidth().testTag("voices_search"),
        )
    }
}

@Composable
private fun HeaderPill(onClick: () -> Unit, tag: String, content: @Composable () -> Unit) {
    Row(
        Modifier.clip(RoundedCornerShape(50)).background(Color.White.copy(alpha = 0.12f)).border(1.dp, Color.White.copy(alpha = 0.18f), RoundedCornerShape(50))
            .clickable(onClick = onClick).padding(horizontal = 12.dp, vertical = 8.dp).testTag(tag),
        verticalAlignment = Alignment.CenterVertically,
    ) { content() }
}

private fun androidx.compose.foundation.lazy.LazyListScope.explore(
    page: ExplorePage,
    onOpen: (String) -> Unit,
    onCreator: (String) -> Unit,
    onCategory: (String) -> Unit,
    onFollow: (String) -> Unit,
) {
    val empty = page.forYou.isEmpty() && page.trending.isEmpty()
    page.spotlight?.let { item(key = "spotlight") { Spotlight(it, onOpen) } }
    if (page.categories.isNotEmpty()) {
        item(key = "categories") {
            LazyRow(contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                items(page.categories, key = { it.slug }) { c ->
                    Row(
                        Modifier.clip(RoundedCornerShape(50)).background(MaterialTheme.colorScheme.surfaceVariant).clickable { onCategory(c.slug) }
                            .padding(horizontal = 14.dp, vertical = 9.dp).testTag("category_${c.slug}"),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(6.dp),
                    ) {
                        Text(c.emoji)
                        Text(c.name, style = MaterialTheme.typography.labelLarge)
                    }
                }
            }
        }
    }
    if (empty) {
        item(key = "empty") { FirstVoice() }
        return
    }
    if (page.weeklyCreators.isNotEmpty()) {
        item(key = "weekly_creators") { WeeklyCreators(page.weeklyCreators, onCreator) }
    }
    shelf("forYou", R.string.voices_for_you, page.forYou, onOpen)
    if (page.trending.isNotEmpty()) {
        item(key = "trending_title") { SectionTitle(stringResource(R.string.voices_trending)) }
        itemsIndexed(page.trending.take(5), key = { _, w -> "trending_${w.id}" }) { i, w -> VoiceRow(w, onOpen, rank = i + 1) }
    }
    shelf("new", R.string.voices_new, page.newVoices, onOpen)
    shelf("top", R.string.voices_top_rated, page.topRated, onOpen)
    if (page.creators.isNotEmpty()) {
        item(key = "creators") { Creators(page.creators, onCreator, onFollow) }
    }
}

private fun androidx.compose.foundation.lazy.LazyListScope.shelf(key: String, title: Int, works: List<VoiceSummary>, onOpen: (String) -> Unit) {
    if (works.isEmpty()) return
    item(key = "shelf_$key") {
        Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            SectionTitle(stringResource(title))
            LazyRow(contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter), horizontalArrangement = Arrangement.spacedBy(14.dp)) {
                items(works, key = { it.id }) { VoiceCard(it, onOpen) }
            }
        }
    }
}

/** The voice of the week: a big card with its cover. */
@Composable
private fun Spotlight(work: VoiceSummary, onOpen: (String) -> Unit) {
    val colors = VoiceColors.cover(work.id)
    Box(
        Modifier.padding(horizontal = VaraghSpacing.ScreenGutter).fillMaxWidth().clip(RoundedCornerShape(28.dp))
            .background(Brush.linearGradient(listOf(colors[0], colors[1]))).clickable { onOpen(work.id) }.testTag("spotlight"),
    ) {
        SoundWave(Modifier.fillMaxWidth().height(140.dp).align(Alignment.Center), Color.White.copy(alpha = 0.08f), work.id)
        Row(Modifier.padding(VaraghSpacing.Large), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
            VoiceCover(work.coverUrl, work.title, work.id, Modifier.width(118.dp), corner = 20.dp, showTitle = false)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(
                    stringResource(R.string.voices_spotlight), color = VoiceColors.Night, style = MaterialTheme.typography.labelMedium, fontWeight = FontWeight.Bold,
                    modifier = Modifier.clip(RoundedCornerShape(50)).background(VoiceColors.amber).padding(horizontal = 10.dp, vertical = 3.dp),
                )
                Text(work.title, color = Color.White, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Black, maxLines = 2, overflow = TextOverflow.Ellipsis)
                Text(work.creator?.displayName.orEmpty(), color = Color.White.copy(alpha = 0.8f), style = MaterialTheme.typography.bodyMedium)
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp), verticalAlignment = Alignment.CenterVertically) {
                    Icon(VaraghIcons.Headphones, contentDescription = null, tint = Color.White, modifier = Modifier.size(16.dp))
                    Text(durationText(work.durationMs), color = Color.White, style = MaterialTheme.typography.labelLarge)
                    work.rating?.let { Text("★ " + String.format(currentLocale(), "%.1f", it), color = VoiceColors.Amber, style = MaterialTheme.typography.labelLarge) }
                }
            }
        }
    }
}

/** «صداهای پرانرژی این هفته»: the creators listeners played, liked and talked about most in the last 7 days. */
@Composable
private fun WeeklyCreators(creators: List<com.mid.varagh.core.model.WeeklyCreator>, onCreator: (String) -> Unit) {
    val locale = currentLocale()
    Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), modifier = Modifier.testTag("weekly_creators")) {
        SectionTitle(stringResource(R.string.voices_weekly_creators))
        LazyRow(contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            itemsIndexed(creators, key = { _, w -> "weekly_${w.creator.id}" }) { i, w ->
                Column(
                    Modifier.width(128.dp).clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
                        .clickable { onCreator(w.creator.username) }.padding(VaraghSpacing.Medium),
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(5.dp),
                ) {
                    Box {
                        Avatar(w.creator, 60.dp)
                        Text(
                            formatNumber((i + 1).toLong(), locale), style = MaterialTheme.typography.labelMedium, fontWeight = FontWeight.Black,
                            color = MaterialTheme.colorScheme.onPrimary,
                            modifier = Modifier.align(Alignment.TopEnd).clip(CircleShape).background(MaterialTheme.colorScheme.primary).padding(horizontal = 7.dp, vertical = 1.dp),
                        )
                    }
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(w.creator.displayName, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        GoldMemberCheck(w.creator.goldUntil)
                    }
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                        Icon(VaraghIcons.Headphones, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.size(12.dp))
                        Text(formatNumber(w.listeners.toLong(), locale), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                        LikeCount(w.likes)
                    }
                }
            }
        }
    }
}

@Composable
private fun Creators(creators: List<SuggestedCreator>, onCreator: (String) -> Unit, onFollow: (String) -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        SectionTitle(stringResource(R.string.voices_creators))
        LazyRow(contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            items(creators, key = { it.creator.id }) { s ->
                Column(
                    Modifier.width(132.dp).clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
                        .clickable { onCreator(s.creator.username) }.padding(VaraghSpacing.Medium),
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(6.dp),
                ) {
                    Avatar(s.creator, 64.dp)
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(s.creator.displayName, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        GoldMemberCheck(s.creator.goldUntil)
                    }
                    Text(stringResource(R.string.voices_works_count, formatNumber(s.workCount.toLong(), currentLocale())), style = MaterialTheme.typography.labelSmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant)
                    OutlinedButton(onClick = { onFollow(s.creator.id) }, contentPadding = PaddingValues(horizontal = 14.dp), modifier = Modifier.height(34.dp).testTag("follow_${s.creator.id}")) {
                        Text(stringResource(R.string.voices_follow), style = MaterialTheme.typography.labelLarge)
                    }
                }
            }
        }
    }
}

@Composable
private fun FirstVoice() {
    Column(
        Modifier.padding(horizontal = VaraghSpacing.ScreenGutter).fillMaxWidth().clip(RoundedCornerShape(28.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f)).padding(VaraghSpacing.Large),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Box(Modifier.size(72.dp).clip(CircleShape).background(MaterialTheme.colorScheme.primary), contentAlignment = Alignment.Center) {
            Icon(VaraghIcons.Mic, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimary, modifier = Modifier.size(36.dp))
        }
        Text(stringResource(R.string.voices_empty_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(stringResource(R.string.voices_empty_body), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Text(stringResource(R.string.voices_record_from_profile), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

private fun androidx.compose.foundation.lazy.LazyListScope.searchResults(result: VoiceSearchResult?, searching: Boolean, onOpen: (String) -> Unit, onCreator: (String) -> Unit) {
    if (result == null) {
        if (searching) item { CatalogSkeleton(Modifier.fillParentMaxHeight(), audio = true) }
        return
    }
    if (result.works.isEmpty() && result.creators.isEmpty()) {
        item { Text(stringResource(R.string.voices_search_nothing), modifier = Modifier.padding(horizontal = VaraghSpacing.ScreenGutter), color = MaterialTheme.colorScheme.onSurfaceVariant) }
        return
    }
    if (result.creators.isNotEmpty()) {
        item {
            LazyRow(contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                items(result.creators, key = { it.id }) { c -> CreatorChip(c, onClick = { onCreator(c.username) }) }
            }
        }
    }
    items(result.works, key = { "found_${it.id}" }) { VoiceRow(it, onOpen) }
}

// ---------------------------------------------------------------- one category

@Composable
internal fun VoiceCategoryScreenRoute(onBack: () -> Unit, onOpen: (String) -> Unit, viewModel: VoiceCategoryViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    Scaffold(topBar = {
        VaraghTopAppBar(
            title = state.category?.let { "${it.emoji}  ${it.name}" } ?: "",
            onBack = onBack,
            backContentDescription = stringResource(DesignR.string.common_back),
        )
    }) { padding ->
        when {
            state.loading -> CatalogSkeleton(Modifier.padding(padding), audio = true)
            state.works.isEmpty() -> VaraghEmptyState(
                icon = VaraghIcons.Headphones, title = stringResource(R.string.voices_category_empty), modifier = Modifier.padding(padding),
            )
            else -> LazyColumn(Modifier.padding(padding), contentPadding = PaddingValues(vertical = VaraghSpacing.Small)) {
                items(state.works, key = { it.id }) { VoiceRow(it, onOpen) }
            }
        }
    }
}
