package com.mid.varagh.feature.library

import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.runtime.rememberCoroutineScope
import kotlinx.coroutines.launch
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.expandVertically
import androidx.compose.animation.shrinkVertically
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.gestures.ScrollableState
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.nestedscroll.NestedScrollConnection
import androidx.compose.ui.input.nestedscroll.NestedScrollSource
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextField
import androidx.compose.material3.TextFieldDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.background
import androidx.compose.material.icons.rounded.Download
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.BookCover
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghFeatureRow
import com.mid.varagh.core.designsystem.component.VaraghHeroCard
import com.mid.varagh.core.designsystem.component.CatalogSkeleton
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghProgressBar
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.formatYear
import com.mid.varagh.core.designsystem.component.labelRes
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.illustration.BookStackIllustration
import com.mid.varagh.core.designsystem.motion.AppearAnimated
import com.mid.varagh.core.designsystem.theme.VaraghPillShape
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.LibrarySort
import com.mid.varagh.core.model.ReadingStatus
import kotlin.math.roundToInt

@Composable
internal fun LibraryScreenRoute(
    onOpenBook: (bookId: Long) -> Unit,
    onOpenDetails: (bookId: Long) -> Unit,
    onOpenYearReview: (year: Int) -> Unit = {},
    onOpenStore: (() -> Unit)? = null,
    onOpenPreparation: ((String) -> Unit)? = null,
    podcasts: @Composable () -> List<LibraryPodcast> = { emptyList() },
    audioShortcut: @Composable () -> (@Composable () -> Unit)? = { null },
    viewModel: LibraryViewModel = hiltViewModel(),
    yearOffer: YearReviewOfferViewModel = hiltViewModel(),
    artwork: LibraryArtworkViewModel = hiltViewModel(),
) {
    androidx.lifecycle.compose.LifecycleEventEffect(androidx.lifecycle.Lifecycle.Event.ON_RESUME) {
        viewModel.refreshCoreading()
    }
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val preparations by viewModel.preparations.collectAsStateWithLifecycle(emptyList())
    val offeredYear by yearOffer.year.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { uris ->
        viewModel.onImport(uris.map { it.toString() })
    }
    LaunchedEffect(viewModel) {
        viewModel.events.collect { message ->
            val text = when (message) {
                is LibraryMessage.Added -> context.getString(R.string.library_added, message.title)
                is LibraryMessage.Duplicate -> context.getString(R.string.library_duplicate, message.title)
                is LibraryMessage.Failed -> context.getString(errorMessageRes(message.error))
            }
            snackbar.showSnackbar(text)
        }
    }
    androidx.compose.runtime.CompositionLocalProvider(LocalLibraryArtwork provides artwork) {
        LibraryScreen(
            state = state,
            preparations = preparations,
            onOpenPreparation = onOpenPreparation,
            snackbarHostState = snackbar,
            onOpenStore = onOpenStore,
            onAddBook = { picker.launch(arrayOf(PDF_MIME)) },
            onOpenBook = onOpenBook,
            onOpenDetails = onOpenDetails,
            onSearchChange = viewModel::onSearchChange,
            onSearchActiveChange = viewModel::onSearchActiveChange,
            onStatusFilter = viewModel::onStatusFilter,
            onSortChange = viewModel::onSortChange,
            onToggleLayout = viewModel::onToggleLayout,
            yearReviewOffer = offeredYear,
            onOpenYearReview = onOpenYearReview,
            featureFlags = viewModel.featureFlags,
            audioShortcut = audioShortcut,
            podcasts = podcasts,
        )
    }
}

@Composable
internal fun LibraryScreen(
    preparations: List<LibraryPreparation> = emptyList(),
    state: LibraryUiState,
    snackbarHostState: SnackbarHostState,
    onAddBook: () -> Unit,
    onOpenStore: (() -> Unit)? = null,
    onOpenPreparation: ((String) -> Unit)? = null,
    podcasts: @Composable () -> List<LibraryPodcast> = { emptyList() },
    audioShortcut: @Composable () -> (@Composable () -> Unit)? = { null },
    onOpenBook: (Long) -> Unit,
    onOpenDetails: (Long) -> Unit,
    onSearchChange: (String) -> Unit,
    onSearchActiveChange: (Boolean) -> Unit,
    onStatusFilter: (ReadingStatus?) -> Unit,
    onSortChange: (LibrarySort) -> Unit,
    onToggleLayout: () -> Unit,
    modifier: Modifier = Modifier,
    yearReviewOffer: Int? = null,
    onOpenYearReview: (Int) -> Unit = {},
    featureFlags: FeatureFlags = FeatureFlags.Offline,
) {
    val libraryEmpty = state.libraryEmpty && preparations.isEmpty()
    val podcastItems = podcasts()
    val hasPodcastTab = featureFlags.isVoicesEnabled
    val tabs = LibraryTab.entries.filter { hasPodcastTab || it != LibraryTab.PODCASTS }
    Scaffold(
        modifier = modifier,
        topBar = {
            VaraghTopAppBar(
                title = stringResource(R.string.library_title),
                actions = {
                    if (!libraryEmpty || hasPodcastTab) {
                        IconButton(onClick = { onSearchActiveChange(!state.searchActive) }) {
                            Icon(
                                if (state.searchActive) VaraghIcons.Close else VaraghIcons.Search,
                                contentDescription = stringResource(R.string.library_search),
                            )
                        }
                        SortMenu(current = state.sort, onSortChange = onSortChange)
                        IconButton(onClick = onToggleLayout, modifier = Modifier.testTag("layout_toggle")) {
                            Icon(
                                if (state.grid) VaraghIcons.List else VaraghIcons.Grid,
                                contentDescription = stringResource(
                                    if (state.grid) R.string.library_show_list else R.string.library_show_grid,
                                ),
                            )
                        }
                    }
                },
            )
        },
        floatingActionButton = {
            if (!libraryEmpty || hasPodcastTab) {
                ExtendedFloatingActionButton(
                    onClick = onAddBook,
                    icon = { Icon(VaraghIcons.Add, contentDescription = null) },
                    text = { Text(stringResource(R.string.library_add_book)) },
                    shape = VaraghPillShape,
                    containerColor = MaterialTheme.colorScheme.primary,
                    contentColor = MaterialTheme.colorScheme.onPrimary,
                    modifier = Modifier.testTag("add_book_fab"),
                )
            }
        },
        snackbarHost = { SnackbarHost(snackbarHostState) },
    ) { padding ->
        Column(
            Modifier
                .fillMaxSize()
                .padding(padding),
        ) {
            val audio = audioShortcut()
            var continueCollapsed by rememberSaveable { mutableStateOf(false) }
            val continueBooks = (state.recentReading + listOfNotNull(state.continueReading) + state.coreadingBooks)
                .distinctBy { it.book.id }.take(2)
            if (!state.searchActive && (continueBooks.isNotEmpty() || audio != null)) {
                AnimatedVisibility(
                    visible = !continueCollapsed,
                    enter = expandVertically(expandFrom = Alignment.Top) + fadeIn(),
                    exit = shrinkVertically(shrinkTowards = Alignment.Top) + fadeOut(),
                ) {
                    ContinueShelf(continueBooks, audio, onOpenBook, onOpenDetails)
                }
            }
            if (state.importing) {
                LinearProgressIndicator(Modifier.fillMaxWidth().testTag("importing"))
            }
            when {
                state.loading -> CatalogSkeleton(grid = state.grid)
                libraryEmpty && !hasPodcastTab -> LibraryEmptyContent(onAddBook = onAddBook, highlights = varaghHighlights(featureFlags), onOpenStore = onOpenStore)
                else -> {
                    AnimatedVisibility(visible = state.searchActive) {
                        SearchField(value = state.search, onValueChange = onSearchChange)
                    }
                    if (yearReviewOffer != null && !state.searchActive) YearReviewCard(yearReviewOffer, onOpenYearReview)
                    val pager = rememberPagerState(initialPage = tabs.indexOfFirst { it.status == state.statusFilter }.coerceAtLeast(0)) { tabs.size }
                    val scope = rememberCoroutineScope()
                    LaunchedEffect(pager.settledPage) { onStatusFilter(tabs[pager.settledPage].status) }
                    StatusFilterRow(tabs, selected = tabs[pager.currentPage], onSelect = { tab ->
                        onStatusFilter(tab.status)
                        scope.launch { pager.animateScrollToPage(tabs.indexOf(tab)) }
                    })
                    HorizontalPager(state = pager, modifier = Modifier.fillMaxSize(), verticalAlignment = Alignment.Top) { page ->
                        val tab = tabs[page]
                        val status = tab.status
                        val isPodcastTab = tab == LibraryTab.PODCASTS
                        val shownPodcasts = when (tab) {
                            LibraryTab.ALL, LibraryTab.PODCASTS -> podcastItems
                            LibraryTab.FINISHED -> podcastItems.filter { it.completed }
                            else -> emptyList()
                        }.filter { it.title.contains(state.search, ignoreCase = true) }
                        val books = remember(state.pageBooks, status) {
                            if (isPodcastTab) emptyList() else if (status == null) state.pageBooks else state.pageBooks.filter { it.book.status == status }
                        }
                        val shelf = remember(books, preparations, state.search, state.sort, state.catalogIds, tab) {
                            val waiting = if (tab == LibraryTab.ALL) preparations.filter {
                                it.title.contains(state.search, ignoreCase = true) ||
                                    it.author.orEmpty().contains(state.search, ignoreCase = true)
                            } else emptyList()
                            libraryShelf(books, waiting, state.sort, state.catalogIds)
                        }
                        val onContinueCollapse: (Boolean) -> Unit = { collapsed ->
                            if (page == pager.settledPage) continueCollapsed = collapsed
                        }
                        if (tab == LibraryTab.ALL && libraryEmpty && podcastItems.isEmpty() && state.search.isBlank()) {
                            LibraryEmptyContent(onAddBook = onAddBook, highlights = varaghHighlights(featureFlags), onOpenStore = onOpenStore)
                        } else if (shelf.isEmpty() && shownPodcasts.isEmpty()) {
                            val emptyScroll = rememberScrollState()
                            Box(Modifier.fillMaxSize()
                                .collapseContinueCard(emptyScroll, onContinueCollapse)
                                .verticalScroll(emptyScroll)) {
                                VaraghEmptyState(
                                    icon = VaraghIcons.Search,
                                    title = stringResource(if (isPodcastTab) R.string.library_no_podcasts else R.string.library_no_results_title),
                                    message = stringResource(R.string.library_no_results_message),
                                )
                            }
                        } else if (state.grid) {
                            BookGrid(shelf, onOpenBook, onOpenDetails, onOpenPreparation, onContinueCollapse, shownPodcasts)
                        } else {
                            BookList(shelf, onOpenBook, onOpenDetails, onOpenPreparation, onContinueCollapse, shownPodcasts)
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun ContinueShelf(
    books: List<BookWithProgress>,
    audio: (@Composable () -> Unit)?,
    onOpen: (Long) -> Unit,
    onDetails: (Long) -> Unit,
) {
    val count = books.size + if (audio != null) 1 else 0
    if (count == 1) {
        books.firstOrNull()?.let { ContinueReadingCard(it, onOpen, onDetails) } ?: audio?.invoke()
        return
    }
    val pager = rememberPagerState { count }
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        HorizontalPager(state = pager, key = { index -> books.getOrNull(index)?.book?.id ?: "recent_audio" }) { index ->
            books.getOrNull(index)?.let { ContinueReadingCard(it, onOpen, onDetails) } ?: audio?.invoke()
        }
        Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            repeat(count) { index ->
                Box(Modifier.size(6.dp).background(
                    if (index == pager.currentPage) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.outlineVariant, shape = androidx.compose.foundation.shape.CircleShape,
                ))
            }
        }
    }
}

/** «ادامهٔ خواندن»: the book last opened, where the reader left it, and the button that opens it there. */
@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun ContinueReadingCard(item: BookWithProgress, onOpen: (Long) -> Unit, onDetails: (Long) -> Unit) {
    val locale = currentLocale()
    val book = item.book
    val percent = ((item.progress?.percent ?: 0f) * 100).roundToInt()
    VaraghCard(
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small)
            .testTag("continue_reading"),
        contentPadding = PaddingValues(VaraghSpacing.Medium),
    ) {
        Row(
            Modifier.combinedClickable(onClick = { onOpen(book.id) }, onLongClick = { onDetails(book.id) }),
            horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            LibraryBookArtwork(book, Modifier.width(52.dp))
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text(stringResource(R.string.library_continue_title), style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Text(book.title, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                VaraghProgressBar(item.progress?.percent ?: 0f)
                Text(
                    stringResource(R.string.library_continue_progress, formatNumber(percent.toLong(), locale)),
                    style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            VaraghPrimaryButton(
                text = stringResource(R.string.library_continue_action),
                onClick = { onOpen(book.id) },
                leadingIcon = VaraghIcons.Pages,
                modifier = Modifier.testTag("continue_reading_button"),
            )
        }
    }
}

/** «سالِ ورقیِ تو آماده است ✨», only between 15 Esfand and 15 Farvardin and only with something to show. */
@Composable
private fun YearReviewCard(year: Int, onOpen: (Int) -> Unit) {
    val locale = currentLocale()
    VaraghCard(
        onClick = { onOpen(year) },
        containerColor = MaterialTheme.colorScheme.inverseSurface,
        contentColor = MaterialTheme.colorScheme.inverseOnSurface,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small)
            .testTag("year_review_card"),
    ) {
        Text(stringResource(R.string.library_year_review_title), style = MaterialTheme.typography.titleMedium)
        Text(
            stringResource(R.string.library_year_review_body, formatYear(year, locale)),
            style = MaterialTheme.typography.bodyMedium,
        )
    }
}

@Composable
private fun SearchField(value: String, onValueChange: (String) -> Unit) {
    val focus = remember { FocusRequester() }
    LaunchedEffect(Unit) { focus.requestFocus() }
    TextField(
        value = value,
        onValueChange = onValueChange,
        singleLine = true,
        placeholder = { Text(stringResource(R.string.library_search_hint)) },
        leadingIcon = { Icon(VaraghIcons.Search, contentDescription = null) },
        trailingIcon = {
            if (value.isNotEmpty()) {
                IconButton(onClick = { onValueChange("") }) {
                    Icon(VaraghIcons.Close, contentDescription = stringResource(R.string.library_clear_search))
                }
            }
        },
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
        keyboardActions = KeyboardActions(),
        shape = VaraghPillShape,
        colors = TextFieldDefaults.colors(
            focusedContainerColor = MaterialTheme.colorScheme.surface,
            unfocusedContainerColor = MaterialTheme.colorScheme.surface,
            focusedIndicatorColor = Color.Transparent,
            unfocusedIndicatorColor = Color.Transparent,
        ),
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small)
            .focusRequester(focus)
            .testTag("search_field"),
    )
}

private enum class LibraryTab(val status: ReadingStatus?, val label: Int) {
    ALL(null, R.string.library_filter_all),
    READING(ReadingStatus.READING, ReadingStatus.READING.labelRes()),
    PODCASTS(null, R.string.library_podcasts),
    FINISHED(ReadingStatus.FINISHED, R.string.library_finished_tab),
}

@Composable
private fun StatusFilterRow(tabs: List<LibraryTab>, selected: LibraryTab, onSelect: (LibraryTab) -> Unit) {
    val listState = rememberLazyListState()
    LaunchedEffect(selected) {
        val index = tabs.indexOf(selected)
        if (listState.layoutInfo.visibleItemsInfo.none { it.index == index && it.offset >= 0 && it.offset + it.size <= listState.layoutInfo.viewportEndOffset }) listState.animateScrollToItem(index)
    }
    LazyRow(
        state = listState,
        contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small),
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        items(tabs) { tab ->
            val isSelected = tab == selected
            FilterChip(
                selected = isSelected,
                onClick = { onSelect(tab) },
                label = { Text(stringResource(tab.label)) },
                leadingIcon = if (isSelected) {
                    { Icon(VaraghIcons.Check, contentDescription = null) }
                } else {
                    null
                },
                shape = VaraghPillShape,
                colors = FilterChipDefaults.filterChipColors(
                    containerColor = MaterialTheme.colorScheme.surface,
                    selectedContainerColor = MaterialTheme.colorScheme.primary,
                    selectedLabelColor = MaterialTheme.colorScheme.onPrimary,
                    selectedLeadingIconColor = MaterialTheme.colorScheme.onPrimary,
                ),
                border = null,
                modifier = Modifier.testTag("filter_${tab.status?.name ?: tab.name}"),
            )
        }
    }
}

@Composable
private fun SortMenu(current: LibrarySort, onSortChange: (LibrarySort) -> Unit) {
    var open by remember { mutableStateOf(false) }
    Box {
        IconButton(onClick = { open = true }) {
            Icon(VaraghIcons.Sort, contentDescription = stringResource(R.string.library_sort))
        }
        DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            LibrarySort.entries.forEach { sort ->
                DropdownMenuItem(
                    text = { Text(stringResource(sort.labelRes())) },
                    onClick = {
                        open = false
                        onSortChange(sort)
                    },
                    trailingIcon = if (sort == current) {
                        { Icon(VaraghIcons.Check, contentDescription = null) }
                    } else {
                        null
                    },
                )
            }
        }
    }
}

private fun LibrarySort.labelRes(): Int = when (this) {
    LibrarySort.LAST_OPENED -> R.string.library_sort_last_opened
    LibrarySort.TITLE -> R.string.library_sort_title
    LibrarySort.DATE_ADDED -> R.string.library_sort_added
}

@Composable
private fun Modifier.collapseContinueCard(scroll: ScrollableState, onCollapse: (Boolean) -> Unit): Modifier {
    val update by rememberUpdatedState(onCollapse)
    val connection = remember(scroll) {
        object : NestedScrollConnection {
            override fun onPostScroll(consumed: Offset, available: Offset, source: NestedScrollSource): Offset {
                if (consumed.y < 0f) {
                    update(true)
                } else if (!scroll.canScrollBackward && (consumed.y > 0f || available.y > 0f)) {
                    update(false)
                }
                return Offset.Zero
            }
        }
    }
    return nestedScroll(connection)
}

/** Extra space under the last row so the floating action button never covers a book. */
private val ListBottomPadding = 96.dp

@Composable
private fun BookGrid(
    books: List<ShelfBook>,
    onOpen: (Long) -> Unit,
    onDetails: (Long) -> Unit,
    onOpenPreparation: ((String) -> Unit)?,
    onCollapse: (Boolean) -> Unit,
    podcasts: List<LibraryPodcast> = emptyList(),
) {
    val scroll = rememberLazyGridState()
    LazyVerticalGrid(
        state = scroll,
        columns = GridCells.Adaptive(minSize = 108.dp),
        contentPadding = PaddingValues(
            start = VaraghSpacing.ScreenGutter,
            end = VaraghSpacing.ScreenGutter,
            top = VaraghSpacing.Small,
            bottom = ListBottomPadding,
        ),
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large),
        modifier = Modifier.collapseContinueCard(scroll, onCollapse).testTag("book_grid"),
    ) {
        items(podcasts, key = { it.id }) { PodcastLibraryTile(it) }
        items(books, key = { it.key }) { item ->
            when (item) {
                is ShelfBook.Download -> BookGridItem(item, onOpen, onDetails, onOpenPreparation)
                is ShelfBook.Preparation -> PreparationShelfItem(item, onOpenPreparation, grid = true)
            }
        }
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun BookGridItem(
    entry: ShelfBook.Download,
    onOpen: (Long) -> Unit,
    onDetails: (Long) -> Unit,
    onOpenPreparation: ((String) -> Unit)?,
) {
    val item = entry.value
    val book = item.book
    val openLabel = stringResource(R.string.library_open_book, book.title)
    val detailsLabel = stringResource(R.string.library_book_details)
    Column(
        modifier = Modifier
            .combinedClickable(
                onClickLabel = openLabel,
                onLongClickLabel = detailsLabel,
                onLongClick = { onDetails(book.id) },
                onClick = { onOpen(book.id) },
            )
            .testTag("book_${book.id}"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
    ) {
        LibraryBookArtwork(book, Modifier.fillMaxWidth(), preparing = entry.requests.any { it.status != "READY" })
        item.progress?.let { VaraghProgressBar(it.percent) }
        Text(
            text = book.title,
            style = MaterialTheme.typography.titleSmall,
            maxLines = 2,
            overflow = TextOverflow.Ellipsis,
        )
        book.author?.let {
            Text(
                text = it,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
            )
        }
        ShelfEditionActions(entry, onOpenPreparation)
    }
}

@Composable
private fun BookList(
    books: List<ShelfBook>,
    onOpen: (Long) -> Unit,
    onDetails: (Long) -> Unit,
    onOpenPreparation: ((String) -> Unit)?,
    onCollapse: (Boolean) -> Unit,
    podcasts: List<LibraryPodcast> = emptyList(),
) {
    val scroll = rememberLazyListState()
    LazyColumn(
        state = scroll,
        contentPadding = PaddingValues(
            start = VaraghSpacing.ScreenGutter,
            end = VaraghSpacing.ScreenGutter,
            top = VaraghSpacing.Small,
            bottom = ListBottomPadding,
        ),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
        modifier = Modifier.collapseContinueCard(scroll, onCollapse).testTag("book_list"),
    ) {
        items(podcasts, key = { it.id }) { PodcastLibraryRow(it) }
        items(books, key = { it.key }) { item ->
            when (item) {
                is ShelfBook.Download -> BookListItem(item, onOpen, onDetails, onOpenPreparation)
                is ShelfBook.Preparation -> PreparationShelfItem(item, onOpenPreparation, grid = false)
            }
        }
    }
}

@Composable
private fun BookListItem(
    entry: ShelfBook.Download,
    onOpen: (Long) -> Unit,
    onDetails: (Long) -> Unit,
    onOpenPreparation: ((String) -> Unit)?,
) {
    val item = entry.value
    val book = item.book
    val locale = currentLocale()
    val percent = ((item.progress?.percent ?: 0f) * 100).roundToInt()
    VaraghCard(
        onClick = { onOpen(book.id) },
        contentPadding = PaddingValues(VaraghSpacing.Medium),
        modifier = Modifier.testTag("book_${book.id}"),
    ) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
            LibraryBookArtwork(book, Modifier.width(56.dp), preparing = entry.requests.any { it.status != "READY" })
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                Text(book.title, style = MaterialTheme.typography.titleMedium, maxLines = 2, overflow = TextOverflow.Ellipsis)
                book.author?.let {
                    Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1)
                }
                Text(
                    text = stringResource(book.status.labelRes()) + " · " +
                        stringResource(R.string.library_percent, formatNumber(percent.toLong(), locale)),
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                VaraghProgressBar(item.progress?.percent ?: 0f)
                ShelfEditionActions(entry, onOpenPreparation)
            }
            IconButton(onClick = { onDetails(book.id) }) {
                Icon(VaraghIcons.More, contentDescription = stringResource(R.string.library_book_details))
            }
        }
    }
}

@Composable
private fun ShelfEditionActions(entry: ShelfBook.Download, onOpen: ((String) -> Unit)?) {
    val id = entry.catalogId
    val open = if (id == null || onOpen == null) null else ({ onOpen(id) })
    PreparationLabels(entry.requests, open)
    if (entry.localEditionCount > 1 && open != null) {
        Text(
            text = stringResource(R.string.library_book_languages),
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier.clickable(onClick = open),
        )
    }
}

/** First-run library: a hero with the main call to action, then what the app can do. */
@Composable
private fun LibraryEmptyContent(
    onAddBook: () -> Unit,
    highlights: List<VaraghHighlight>,
    onOpenStore: (() -> Unit)?,
    modifier: Modifier = Modifier,
) {
    Column(
        modifier = modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(VaraghSpacing.ScreenGutter),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
    ) {
        AppearAnimated(index = 0) {
            VaraghHeroCard(
                title = stringResource(R.string.library_empty_title),
                message = stringResource(R.string.library_empty_message),
                illustration = { BookStackIllustration() },
                actionLabel = stringResource(R.string.library_add_first_book),
                actionIcon = VaraghIcons.Add,
                onAction = onAddBook,
                modifier = Modifier.testTag("library_hero"),
            )
        }
        AppearAnimated(index = 1) {
            VaraghCard(title = stringResource(R.string.library_tips_title), modifier = Modifier.testTag("library_tips")) {
                Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XLarge)) {
                    highlights.forEachIndexed { i, h ->
                        VaraghFeatureRow(
                            icon = h.icon,
                            title = stringResource(h.title),
                            description = stringResource(h.body),
                            highlight = i == 0,
                            modifier = if (onOpenStore == null) Modifier else Modifier.clickable(onClick = onOpenStore),
                        )
                    }
                }
            }
        }
    }
}

private const val PDF_MIME = "application/pdf"

data class LibraryPodcast(
    val id: String,
    val title: String,
    val cover: String?,
    val completed: Boolean,
    val downloaded: Boolean,
    val downloadPercent: Int?,
    val failed: Boolean,
    val action: () -> Unit,
)

@Composable
private fun PodcastLibraryRow(podcast: LibraryPodcast) {
    VaraghCard(onClick = podcast.action.takeUnless { (podcast.downloadPercent != null) }) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small), verticalAlignment = Alignment.CenterVertically) {
            LibraryPodcastArtwork(podcast, Modifier.width(56.dp))
            Column(Modifier.weight(1f)) {
                Text(podcast.title, style = MaterialTheme.typography.titleMedium, maxLines = 2, overflow = TextOverflow.Ellipsis)
                if (podcast.failed) Text(stringResource(R.string.library_podcast_retry), style = MaterialTheme.typography.labelSmall)
            }
            if (podcast.downloadPercent != null) {
                PodcastDownloadProgress(requireNotNull(podcast.downloadPercent), Modifier.width(56.dp))
            } else {
                val label = stringResource(if (podcast.downloaded) R.string.library_podcast_play else R.string.library_podcast_download)
                IconButton(onClick = podcast.action) {
                    Icon(
                        if (podcast.downloaded) VaraghIcons.Play else androidx.compose.material.icons.Icons.Rounded.Download,
                        label,
                    )
                }
            }
        }
    }
}

@Composable
private fun PodcastLibraryTile(podcast: LibraryPodcast) {
    val label = stringResource(if (podcast.downloaded) R.string.library_podcast_play else R.string.library_podcast_download)
    Column(
        Modifier.then(if (podcast.downloadPercent != null) Modifier else Modifier.clickable(onClickLabel = label, onClick = podcast.action)),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
    ) {
        LibraryPodcastArtwork(podcast, Modifier.fillMaxWidth())
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(podcast.title, Modifier.weight(1f), style = MaterialTheme.typography.titleSmall, maxLines = 2, overflow = TextOverflow.Ellipsis)
            if (!podcast.downloaded && podcast.downloadPercent == null) Icon(androidx.compose.material.icons.Icons.Rounded.Download, label)
        }
        podcast.downloadPercent?.let { PodcastDownloadProgress(it, Modifier.fillMaxWidth()) }
        if (podcast.failed) Text(stringResource(R.string.library_podcast_retry), style = MaterialTheme.typography.labelSmall)
    }
}

@Composable
private fun PodcastDownloadProgress(percent: Int, modifier: Modifier) {
    Column(modifier, horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Text(stringResource(R.string.library_download_percent, formatNumber(percent.toLong(), currentLocale())),
            style = MaterialTheme.typography.labelSmall)
        VaraghProgressBar(percent / 100f)
    }
}
