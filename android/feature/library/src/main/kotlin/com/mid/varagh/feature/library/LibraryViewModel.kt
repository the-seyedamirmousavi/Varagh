package com.mid.varagh.feature.library

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.domain.usecase.GetYearReviewOfferUseCase
import com.mid.varagh.core.domain.usecase.ImportBookUseCase
import com.mid.varagh.core.domain.usecase.ImportResult
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.LibraryQuery
import com.mid.varagh.core.model.LibrarySort
import com.mid.varagh.core.model.ReadingStatus
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.onStart
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class LibraryUiState(
    val loading: Boolean = true,
    val books: List<BookWithProgress> = emptyList(),
    val pageBooks: List<BookWithProgress> = books,
    val catalogIds: Map<Long, String> = emptyMap(),
    /** True when there are no books at all (not just none matching the filter). */
    val libraryEmpty: Boolean = false,
    val search: String = "",
    val searchActive: Boolean = false,
    val statusFilter: ReadingStatus? = null,
    val sort: LibrarySort = LibrarySort.LAST_OPENED,
    val grid: Boolean = true,
    val importing: Boolean = false,
    /** The book last opened and not finished: «ادامه» at the top of the shelf takes the reader straight back into it. */
    val continueReading: BookWithProgress? = null,
    val recentReading: List<BookWithProgress> = emptyList(),
    val coreadingBooks: List<BookWithProgress> = emptyList(),
)

sealed interface LibraryMessage {
    data class Added(val title: String) : LibraryMessage
    data class Duplicate(val title: String) : LibraryMessage
    data class Failed(val error: Throwable) : LibraryMessage
}

@HiltViewModel
class LibraryViewModel @Inject constructor(
    private val books: BookRepository,
    private val preferences: UserPreferencesRepository,
    private val importBook: ImportBookUseCase,
    /** What this build offers, for «با ورق چه می‌توانید بکنید؟» on an empty shelf. */
    val featureFlags: FeatureFlags = FeatureFlags.Offline,
    private val store: com.mid.varagh.core.domain.repository.StoreRepository? = null,
    private val auth: com.mid.varagh.core.domain.repository.AuthRepository? = null,
    private val social: com.mid.varagh.core.domain.repository.SocialRepository? = null,
    private val purchased: PurchasedContentRepository? = null,
) : ViewModel() {

    val preparations = auth?.authState?.flatMapLatest { identity ->
        kotlinx.coroutines.flow.flow {
            emit(emptyList<LibraryPreparation>())
            if (identity is com.mid.varagh.core.model.AuthState.SignedIn && store != null) {
                while (true) {
                    try {
                        val requests = store.preparations()
                            .groupBy { it.bookId to it.language }.values
                            .mapNotNull { it.maxByOrNull(LibraryPreparation::targetEdition) }
                        emit(requests.filterNot { request ->
                            val language = if (request.originalLanguage) PurchasedContentRepository.ORIGINAL else request.language
                            request.status == "READY" && purchased?.downloadedBookId(request.bookId, language) != null
                        })
                    } catch (e: kotlinx.coroutines.CancellationException) {
                        throw e
                    } catch (_: com.mid.varagh.core.domain.VaraghException) {
                        // Keep the last shelf and retry transient API failures.
                    }
                    kotlinx.coroutines.delay(15000)
                }
            }
        }
    } ?: kotlinx.coroutines.flow.flowOf(emptyList())

    private val sharedBookIds = MutableStateFlow<Set<String>>(emptySet())
    private val search = MutableStateFlow("")
    private val searchActive = MutableStateFlow(false)
    private val statusFilter = MutableStateFlow<ReadingStatus?>(null)
    private val importing = MutableStateFlow(false)
    private val messages = Channel<LibraryMessage>(Channel.BUFFERED)

    val events: Flow<LibraryMessage> = messages.receiveAsFlow()

    private val prefs = preferences.preferences
        .map { it.libraryGrid to it.librarySort }
        .distinctUntilChanged()

    @OptIn(kotlinx.coroutines.FlowPreview::class)
    private val query: Flow<LibraryQuery> = combine(
        search.debounce(SEARCH_DEBOUNCE_MS).onStart { emit(search.value) }.distinctUntilChanged(),
        prefs,
    ) { text, (_, sort) -> LibraryQuery(search = text, sort = sort) }
        .distinctUntilChanged()

    private val filtered = combine(
        query.flatMapLatest { books.observeLibrary(it) },
        purchased?.observeDownloadCatalogIds() ?: kotlinx.coroutines.flow.flowOf(emptyMap()),
    ) { matches, catalogIds -> matches to catalogIds }
    private val all = books.observeLibrary(LibraryQuery())
    private val total = all.map { it.size }.distinctUntilChanged()
    private val lastOpened = all.map { list ->
        list.filter { it.book.lastOpenedAt != null && it.book.status != ReadingStatus.FINISHED }
            .sortedByDescending { it.book.lastOpenedAt }
            .take(2)
    }.distinctUntilChanged()

    val uiState: StateFlow<LibraryUiState> = combine(
        combine(filtered, total, prefs) { list, count, layout -> Triple(list, count, layout) },
        combine(search, lastOpened, all, sharedBookIds) { text, last, books, shared ->
            Triple(text, last, books.filter { it.book.remoteId in shared })
        },
        searchActive,
        statusFilter,
        importing,
    ) { (shelf, count, layout), (text, last, shared), active, status, busy ->
        val (list, catalogIds) = shelf
        LibraryUiState(
            loading = false,
            books = if (status == null) list else list.filter { it.book.status == status },
            pageBooks = list,
            catalogIds = catalogIds,
            libraryEmpty = count == 0,
            search = text,
            searchActive = active,
            statusFilter = status,
            sort = layout.second,
            grid = layout.first,
            importing = busy,
            continueReading = last.firstOrNull(),
            recentReading = last,
            coreadingBooks = shared,
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), LibraryUiState())

    fun refreshCoreading() {
        if (!featureFlags.isSocialEnabled || social == null) return
        viewModelScope.launch {
            try {
                sharedBookIds.value = social.myCoreadingBooks().toSet()
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (_: com.mid.varagh.core.domain.VaraghException) {
                sharedBookIds.value = emptySet()
            }
        }
    }

    fun onSearchChange(text: String) = search.update { text }

    fun onSearchActiveChange(active: Boolean) {
        searchActive.value = active
        if (!active) search.value = ""
    }

    fun onStatusFilter(status: ReadingStatus?) = statusFilter.update { status }

    fun onSortChange(sort: LibrarySort) = viewModelScope.launch {
        preferences.update { it.copy(librarySort = sort) }
    }

    fun onToggleLayout() = viewModelScope.launch {
        preferences.update { it.copy(libraryGrid = !it.libraryGrid) }
    }

    fun onImport(uris: List<String>) {
        if (uris.isEmpty()) return
        viewModelScope.launch {
            importing.value = true
            try {
                for (uri in uris) {
                    val message = runCatching { importBook(uri) }.fold(
                        onSuccess = { result ->
                            when (result) {
                                is ImportResult.Added -> LibraryMessage.Added(result.title)
                                is ImportResult.Duplicate -> LibraryMessage.Duplicate(result.existing.title)
                            }
                        },
                        onFailure = { LibraryMessage.Failed(it) },
                    )
                    messages.send(message)
                }
            } finally {
                importing.value = false
            }
        }
    }

    private companion object {
        const val SEARCH_DEBOUNCE_MS = 250L
        const val STOP_TIMEOUT_MS = 5_000L
    }
}

/** The Solar Hijri year whose «سالِ ورقیِ من» card the library shows (15 Esfand to 15 Farvardin, enough data), or null. */
@HiltViewModel
class YearReviewOfferViewModel @Inject constructor(offer: GetYearReviewOfferUseCase) : ViewModel() {
    val year: StateFlow<Int?> = flow { emit(runCatching { offer() }.getOrNull()) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), null)
}
