package com.mid.varagh.feature.store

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
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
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
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.COVER_ASPECT_RATIO
import com.mid.varagh.core.designsystem.component.VaraghAccentChip
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghTextField
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.Money
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreDiscount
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
    // Scrolling down to see more books folds the search and filters away; scrolling back up leaves them as they are.
    val foldFilters = remember {
        object : NestedScrollConnection {
            override fun onPreScroll(available: Offset, source: NestedScrollSource): Offset {
                if (filtersOpen && available.y < 0f) filtersOpen = false
                return Offset.Zero
            }
        }
    }
    Column(Modifier.fillMaxSize().nestedScroll(foldFilters)) {
        VaraghTopAppBar(title = stringResource(R.string.store_title))
        val activeFilters = listOf(state.format != StoreFormat.ALL, state.author != null, state.category != null).count { it }
        FiltersToggle(
            open = filtersOpen,
            query = state.query,
            activeFilters = activeFilters,
            onToggle = {
                filtersOpen = !filtersOpen
                viewModel.onFiltersToggled(filtersOpen)
            },
        )
        AnimatedVisibility(visible = filtersOpen) {
        Column(
            Modifier.padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Medium),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        ) {
            VaraghTextField(
                value = state.query,
                onValueChange = viewModel::onQueryChange,
                label = stringResource(R.string.store_search_label),
                placeholder = stringResource(R.string.store_search_placeholder),
            )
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
            if (state.categories.isNotEmpty()) {
                LazyRow(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    item {
                        FilterChip(
                            selected = state.category == null,
                            onClick = { viewModel.onCategoryChange(null) },
                            label = { Text(stringResource(R.string.store_filter_genre_all)) },
                        )
                    }
                    items(state.categories, key = { it.slug }) { category ->
                        FilterChip(
                            selected = state.category == category.slug,
                            onClick = { viewModel.onCategoryChange(category.slug) },
                            label = { Text(category.name) },
                        )
                    }
                }
            }
        }
        }
        when {
            state.loading -> VaraghLoading()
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
                items(state.items, key = { it.id }) { book ->
                    StoreBookRow(book, onClick = { onOpenBook(book.id) })
                }
                item {
                    if (state.hasMore) LaunchedEffect(state.page) { viewModel.loadMore() }
                }
            }
        }
    }
}

/** One slim row that opens and closes the search box and the filters, so the book list gets the screen. */
@Composable
private fun FiltersToggle(open: Boolean, query: String, activeFilters: Int, onToggle: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(onClick = onToggle)
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Medium)
            .testTag("store_filters_toggle"),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Icon(VaraghIcons.Search, contentDescription = null)
        Text(
            text = query.ifBlank { stringResource(R.string.store_search_and_filters) },
            style = MaterialTheme.typography.bodyLarge,
            color = if (query.isBlank()) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f),
        )
        if (activeFilters > 0) VaraghAccentChip(stringResource(R.string.store_active_filters, activeFilters))
        Icon(
            VaraghIcons.Chevron,
            contentDescription = stringResource(if (open) R.string.store_hide_filters else R.string.store_show_filters),
            modifier = Modifier.rotate(if (open) 90f else -90f),
        )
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
private fun StoreBookRow(book: StoreBook, onClick: () -> Unit) {
    VaraghCard(onClick = onClick) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
            RemoteCover(book.coverUrl, book.title, Modifier.width(72.dp))
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                Text(book.title, style = MaterialTheme.typography.titleMedium, maxLines = 2, overflow = TextOverflow.Ellipsis)
                book.author?.let {
                    Text(
                        stringResource(R.string.store_by_author, it),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis,
                    )
                }
                Spacer(Modifier.height(VaraghSpacing.XSmall))
                Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
                    if (book.owned == true) {
                        VaraghAccentChip(stringResource(R.string.store_owned), icon = VaraghIcons.Check)
                    } else {
                        DiscountedPrice(book.price, book.originalPrice)
                    }
                    if (book.hasAudiobook) {
                        Text(stringResource(R.string.store_has_audio), style = MaterialTheme.typography.bodySmall)
                    }
                }
                if (book.owned != true) book.discount?.let { DiscountChip(it) }
            }
        }
    }
}

@Composable
internal fun RemoteCover(url: String?, title: String, modifier: Modifier = Modifier) {
    Box(
        modifier = modifier
            .aspectRatio(COVER_ASPECT_RATIO)
            .clip(MaterialTheme.shapes.small)
            .background(MaterialTheme.colorScheme.surfaceVariant),
        contentAlignment = Alignment.Center,
    ) {
        Text(
            title.trim().take(24),
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.padding(VaraghSpacing.Small),
            maxLines = 4,
            overflow = TextOverflow.Ellipsis,
        )
        if (url != null) {
            AsyncImage(model = url, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
        }
    }
}

/** The price to pay; with a discount, the catalog price struck through before it. */
@Composable
private fun DiscountedPrice(price: Money, original: Money?) {
    if (original != null && original.amount > price.amount) {
        Text(
            formatPrice(original),
            style = MaterialTheme.typography.bodySmall.copy(textDecoration = androidx.compose.ui.text.style.TextDecoration.LineThrough),
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    Text(formatPrice(price), style = MaterialTheme.typography.titleSmall)
}

/** "۵۰٪ تخفیف · شب یلدا" (or "رایگان برای شما · ..." for 100%), with the end date when [showEnd]. */
@Composable
private fun DiscountChip(discount: StoreDiscount, showEnd: Boolean = false) {
    val dates = com.mid.varagh.core.designsystem.component.rememberDateFormatter()
    val what = if (discount.percent >= 100) stringResource(R.string.store_discount_free)
    else stringResource(R.string.store_discount_percent, NumberFormat.getInstance(java.util.Locale.getDefault()).format(discount.percent))
    val label = listOfNotNull(what, discount.occasion ?: discount.name.takeIf { it.isNotBlank() }).joinToString(" · ")
    val end = discount.endsAt?.takeIf { showEnd }?.let { stringResource(R.string.store_discount_until, dates.date(it)) }
    VaraghAccentChip(if (end == null) label else "$label · $end")
}

@Composable
internal fun formatPrice(price: Money): String {
    if (price.isFree) return stringResource(R.string.store_free)
    val number = NumberFormat.getInstance(java.util.Locale.getDefault()).format(price.amount)
    val currency = if (price.currency == "IRR") stringResource(R.string.store_price_irr) else price.currency
    return "$number $currency"
}

// ---------------------------------------------------------------------------------------------
// Book screen
// ---------------------------------------------------------------------------------------------

@Composable
fun StoreBookScreenRoute(
    onBack: () -> Unit,
    onOpenReader: (Long) -> Unit,
    onSignIn: () -> Unit,
    viewModel: StoreBookViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val context = LocalContext.current

    LaunchedEffect(viewModel) {
        viewModel.eventFlow.collect { event ->
            when (event) {
                is StoreBookEvent.OpenReader -> onOpenReader(event.localBookId)
                is StoreBookEvent.OpenPayment -> openInBrowser(context, event.url)
                StoreBookEvent.SignIn -> onSignIn()
            }
        }
    }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.onResume() }

    Column(Modifier.fillMaxSize()) {
        VaraghTopAppBar(
            title = state.detail?.title ?: stringResource(R.string.store_title),
            centered = false,
            onBack = onBack,
            backContentDescription = stringResource(R.string.store_back),
        )
        val detail = state.detail
        when {
            state.loading && detail == null -> VaraghLoading()
            detail == null -> VaraghEmptyState(
                icon = VaraghIcons.Offline,
                title = stringResource(errorMessageRes(state.error)),
                actionLabel = stringResource(com.mid.varagh.core.designsystem.R.string.common_retry),
                onAction = viewModel::load,
            )
            else -> Column(
                Modifier
                    .fillMaxSize()
                    .verticalScroll(rememberScrollState())
                    .padding(VaraghSpacing.ScreenGutter),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
            ) {
                VaraghCard {
                    Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
                        RemoteCover(detail.coverUrl, detail.title, Modifier.width(112.dp))
                        Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                            Text(detail.title, style = MaterialTheme.typography.titleLarge)
                            detail.author?.let {
                                Text(
                                    stringResource(R.string.store_by_author, it),
                                    style = MaterialTheme.typography.bodyLarge,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                            detail.pageCount?.let { Text(stringResource(R.string.store_pages, it.toString()), style = MaterialTheme.typography.bodyMedium) }
                            if (detail.categories.isNotEmpty()) {
                                Text(detail.categories.joinToString(" · "), style = MaterialTheme.typography.bodyMedium)
                            }
                            if (detail.hasAudiobook) {
                                VaraghAccentChip(stringResource(R.string.store_has_audio))
                            }
                        }
                    }
                }
                detail.description?.let {
                    VaraghCard { Text(it, style = MaterialTheme.typography.bodyLarge) }
                }

                if (state.owned.not()) detail.discount?.let { d ->
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                        DiscountChip(d, showEnd = true)
                        DiscountedPrice(detail.price, detail.originalPrice)
                    }
                }
                val primaryLabel = when (val busy = state.busy) {
                    is Busy.Downloading -> stringResource(R.string.store_downloading, busy.percent)
                    Busy.Ordering -> stringResource(R.string.store_working)
                    else -> when {
                        state.owned -> stringResource(R.string.store_read)
                        state.canGetWithoutAccount -> stringResource(R.string.store_get_free)
                        state.comingSoon -> stringResource(R.string.store_coming_soon)
                        !state.signedIn -> stringResource(R.string.store_sign_in_to_get)
                        detail.price.isFree -> stringResource(R.string.store_get_free)
                        else -> stringResource(R.string.store_buy, formatPrice(detail.price))
                    }
                }
                (state.busy as? Busy.Downloading)?.let {
                    LinearProgressIndicator(progress = { it.percent / 100f }, modifier = Modifier.fillMaxWidth())
                }
                VaraghPrimaryButton(
                    text = primaryLabel,
                    onClick = viewModel::onPrimaryAction,
                    enabled = !state.comingSoon && (state.busy == Busy.None || state.busy == Busy.AwaitingPayment),
                    modifier = Modifier.fillMaxWidth(),
                )
                if (state.busy == Busy.AwaitingPayment) {
                    Text(stringResource(R.string.store_awaiting_payment), style = MaterialTheme.typography.bodyMedium)
                }
                state.paymentMessage?.let {
                    Text(
                        stringResource(if (it == PaymentMessage.FAILED) R.string.store_payment_failed else R.string.store_payment_pending),
                        color = MaterialTheme.colorScheme.error,
                    )
                }
                state.actionError?.let { Text(stringResource(actionErrorRes(it)), color = MaterialTheme.colorScheme.error) }
            }
        }
    }
}

@StringRes
private fun actionErrorRes(error: Throwable): Int = when (error) {
    is VaraghException.Forbidden -> R.string.store_error_not_owned
    is VaraghException.NotFound -> R.string.store_error_unavailable
    is VaraghException.CorruptDownload -> R.string.store_error_corrupt
    else -> errorMessageRes(error)
}

private fun openInBrowser(context: Context, url: String) {
    val intent = Intent(Intent.ACTION_VIEW, Uri.parse(url)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
    runCatching { context.startActivity(intent) }
}
