package com.mid.varagh.feature.store

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.annotation.StringRes
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.remember
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.nestedscroll.NestedScrollConnection
import androidx.compose.ui.input.nestedscroll.NestedScrollSource
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghAccentChip
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.BookCover
import com.mid.varagh.core.designsystem.component.CatalogSkeleton
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTextField
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreFormat
import java.text.NumberFormat

// ---------------------------------------------------------------------------------------------
// Store list
// ---------------------------------------------------------------------------------------------

@Composable
fun StoreScreenRoute(
    onOpenBook: (String) -> Unit,
    viewModel: StoreViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    ObserveStorePreparations(viewModel, viewModel::watchPreparations)
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.onResume() }
    var showAuthors by rememberSaveable { mutableStateOf(false) }
    if (showAuthors) {
        AuthorPickerDialog(
            authors = state.authors,
            selected = state.author,
            onPick = { viewModel.onAuthorChange(it); showAuthors = false },
            onDismiss = { showAuthors = false },
        )
    }
    var filtersOpen by rememberSaveable { mutableStateOf(false) }
    var searchFocused by remember { mutableStateOf(false) }
    var genresVisible by rememberSaveable { mutableStateOf(true) }
    val foldFilters = remember {
        object : NestedScrollConnection {
            override fun onPreScroll(available: Offset, source: NestedScrollSource): Offset {
                if (source == NestedScrollSource.UserInput && available.y > 0f && available.y > kotlin.math.abs(available.x)) {
                    genresVisible = true
                }
                return Offset.Zero
            }

            override fun onPostScroll(consumed: Offset, available: Offset, source: NestedScrollSource): Offset {
                if (source == NestedScrollSource.UserInput && consumed.y < 0f && -consumed.y > kotlin.math.abs(consumed.x)) {
                    genresVisible = false
                    filtersOpen = false
                }
                return Offset.Zero
            }
        }
    }
    Column(Modifier.fillMaxSize().nestedScroll(foldFilters)) {
        VaraghTopAppBar(title = stringResource(R.string.store_title))
        val selectedGenres = state.category?.split(',').orEmpty().toSet()
        val activeFilters = listOf(state.format != StoreFormat.ALL, state.author != null).count { it } + selectedGenres.size
        Row(
            Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            VaraghTextField(
                value = state.query,
                onValueChange = viewModel::onQueryChange,
                label = stringResource(R.string.store_search_label),
                placeholder = stringResource(if (searchFocused) R.string.store_search_placeholder else R.string.store_search_label),
                showLabel = false,
                onFocusChanged = { focused ->
                    searchFocused = focused
                    if (focused) genresVisible = true
                },
                modifier = Modifier.weight(1f).testTag("store_search_field"),
            )
            androidx.compose.material3.IconButton(
                onClick = {
                    filtersOpen = !filtersOpen
                    viewModel.onFiltersToggled(filtersOpen)
                },
                modifier = Modifier.testTag("store_filters_toggle"),
            ) {
                Icon(VaraghIcons.Chevron, stringResource(if (filtersOpen) R.string.store_hide_filters else R.string.store_show_filters),
                    modifier = Modifier.rotate(if (filtersOpen) 90f else -90f))
            }
            if (activeFilters > 0) VaraghAccentChip(stringResource(R.string.store_active_filters, activeFilters))
        }
        AnimatedVisibility(visible = filtersOpen) {
        Column(
            Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Medium),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
                FormatChip(R.string.store_filter_all, state.format == StoreFormat.ALL) { viewModel.onFormatChange(StoreFormat.ALL) }
                FormatChip(R.string.store_filter_pdf, state.format == StoreFormat.PDF) { viewModel.onFormatChange(StoreFormat.PDF) }
                FormatChip(R.string.store_filter_audio, state.format == StoreFormat.AUDIO) { viewModel.onFormatChange(StoreFormat.AUDIO) }
                if (state.authors.isNotEmpty()) {
                    FilterChip(
                        selected = state.author != null,
                        onClick = { showAuthors = true },
                        label = { Text(state.author ?: stringResource(R.string.store_filter_author), maxLines = 1, overflow = TextOverflow.Ellipsis) },
                    )
                }
            }
        }
        }
        AnimatedVisibility(visible = genresVisible && state.categories.isNotEmpty()) {
            GenrePicker(state.categories, selectedGenres, viewModel::applyGenres)
        }
        when {
            state.loading -> CatalogSkeleton(banner = state.showBanners)
            state.error is com.mid.varagh.core.domain.VaraghException.Network && state.items.isEmpty() -> VaraghConnectionError(viewModel::retry)
            state.error != null && state.items.isEmpty() -> VaraghEmptyState(
                icon = VaraghIcons.Offline,
                title = stringResource(errorMessageRes(state.error)),
                actionLabel = stringResource(com.mid.varagh.core.designsystem.R.string.common_retry),
                onAction = viewModel::retry,
            )
            state.items.isEmpty() -> VaraghEmptyState(
                icon = VaraghIcons.Library,
                title = stringResource(R.string.store_empty_title),
                message = stringResource(R.string.store_empty_message),
            )
            else -> LazyColumn(
                contentPadding = androidx.compose.foundation.layout.PaddingValues(
                    horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small,
                ),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
            ) {
                if (state.showBanners) {
                    item(key = "banners") {
                        StoreBanner(state.banners, preparingBooks = state.preparations.keys, onOpen = { book ->
                            viewModel.onBannerOpened(book)
                            onOpenBook(book.id)
                        })
                    }
                }
                items(state.items, key = { it.id }) { book ->
                    StoreBookRow(book, query = state.query, preparationStatus = state.preparations[book.id]?.status,
                        onClick = { onOpenBook(book.id) })
                }
                item {
                    if (state.hasMore) LaunchedEffect(state.page) { viewModel.loadMore() }
                }
            }
        }
    }
}

@Composable
private fun AuthorPickerDialog(
    authors: List<StoreAuthor>,
    selected: String?,
    onPick: (String?) -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.store_authors_title)) },
        text = {
            LazyColumn {
                item {
                    TextButton(onClick = { onPick(null) }, modifier = Modifier.fillMaxWidth()) {
                        Text(stringResource(R.string.store_filter_author_all), fontWeight = if (selected == null) FontWeight.Bold else null)
                    }
                }
                items(authors, key = { it.name }) { author ->
                    TextButton(onClick = { onPick(author.name) }, modifier = Modifier.fillMaxWidth()) {
                        Text(
                            "${author.name} (${author.bookCount})",
                            fontWeight = if (selected == author.name) FontWeight.Bold else null,
                        )
                    }
                }
            }
        },
        confirmButton = {},
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.store_back)) } },
    )
}

@Composable
private fun FormatChip(@StringRes label: Int, selected: Boolean, onClick: () -> Unit) {
    FilterChip(selected = selected, onClick = onClick, label = { Text(stringResource(label)) })
}

@Composable
internal fun StoreBookRow(book: StoreBook, query: String = "", preparationStatus: String? = null, onClick: () -> Unit) {
    VaraghCard(onClick = onClick) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
            RemoteCover(book.coverUrl, book.title, Modifier.width(72.dp), downloading = preparationStatus != null)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                Text(markStoreMatches(book.title, query), style = MaterialTheme.typography.titleMedium, maxLines = 2, overflow = TextOverflow.Ellipsis)
                book.author?.let {
                    Text(
                        markStoreMatches(stringResource(R.string.store_by_author, it), query),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis,
                    )
                }
                Spacer(Modifier.height(VaraghSpacing.XSmall))
                if (preparationStatus != null) {
                    Text(stringResource(preparationStatusLabel(preparationStatus)),
                        style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.primary)
                }
                Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
                    StoreAccessBadge(book.access)
                    if (book.hasAudiobook) {
                        Text(stringResource(R.string.store_has_audio), style = MaterialTheme.typography.bodySmall)
                    }
                    if (book.languages.size > 1) {
                        val locale = com.mid.varagh.core.designsystem.component.currentLocale()
                        Text(
                            "🌐 " + stringResource(R.string.store_languages_count, com.mid.varagh.core.designsystem.component.formatNumber(book.languages.size.toLong(), locale)),
                            style = MaterialTheme.typography.bodySmall,
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun markStoreMatches(text: String, query: String): androidx.compose.ui.text.AnnotatedString {
    fun normalize(value: String) = value.map { it.lowercaseChar() }.joinToString("").replace('ي', 'ی').replace('ك', 'ک').replace('‌', ' ')
    val normalized = normalize(text)
    val terms = normalize(query).split(Regex("\\s+")).filter { it.isNotBlank() }.distinct()
    val background = MaterialTheme.colorScheme.primaryContainer
    val foreground = MaterialTheme.colorScheme.onPrimaryContainer
    return androidx.compose.ui.text.buildAnnotatedString {
        append(text)
        terms.forEach { term ->
            var start = normalized.indexOf(term)
            while (start >= 0) {
                if (start + term.length <= text.length) {
                    addStyle(androidx.compose.ui.text.SpanStyle(background = background, color = foreground),
                        start, start + term.length)
                }
                start = normalized.indexOf(term, start + term.length)
            }
        }
    }
}

@Composable
internal fun RemoteCover(
    url: String?,
    title: String,
    modifier: Modifier = Modifier,
    downloading: Boolean = false,
    onError: () -> Unit = {},
) {
    BookCover(
        coverPath = null,
        title = title,
        modifier = modifier,
        remoteArtwork = url,
        preparing = downloading,
        showRemoteLoading = true,
        onRemoteError = onError,
    )
}

/**
 * Who may read the book: "رایگان" in green for everyone, or the small gold "👑 طلایی" pill for gold members only
 * (gold marks only gold content and members, nothing else in the app).
 */
@Composable
internal fun StoreAccessBadge(access: BookAccessLevel, modifier: Modifier = Modifier, large: Boolean = false) {
    val style = if (large) MaterialTheme.typography.titleSmall else MaterialTheme.typography.labelLarge
    if (access == BookAccessLevel.PAID) {
        Text(stringResource(R.string.store_paid_book), modifier = modifier, style = style)
        return
    }
    if (access == BookAccessLevel.FREE) {
        Text(
            stringResource(R.string.store_free),
            style = style,
            fontWeight = FontWeight.Bold,
            color = androidx.compose.ui.graphics.Color(com.mid.varagh.core.designsystem.theme.BrandColors.Green),
            maxLines = 1,
            modifier = modifier.testTag("store_free_badge"),
        )
        return
    }
    Text(
        "👑 " + stringResource(R.string.store_gold),
        style = style,
        fontWeight = FontWeight.Bold,
        color = com.mid.varagh.core.designsystem.theme.GoldColors.Night,
        maxLines = 1,
        softWrap = false,
        modifier = modifier
            .clip(androidx.compose.foundation.shape.RoundedCornerShape(50))
            .background(com.mid.varagh.core.designsystem.theme.GoldColors.gold)
            .padding(horizontal = 8.dp, vertical = 1.dp)
            .testTag("store_gold_badge"),
    )
}

@StringRes
internal fun actionErrorRes(error: Throwable): Int = when (error) {
    is VaraghException.Forbidden -> if (error.errorCode == "GOLD_ONLY") R.string.store_error_gold_only else R.string.store_error_not_owned
    is VaraghException.NotFound -> R.string.store_error_unavailable
    is VaraghException.CorruptDownload -> R.string.store_error_corrupt
    else -> errorMessageRes(error)
}

