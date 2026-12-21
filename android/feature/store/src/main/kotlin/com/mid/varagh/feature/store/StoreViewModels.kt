package com.mid.varagh.feature.store

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.trackError
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.PurchasedBook
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreBookDetail
import com.mid.varagh.core.model.StoreCategory
import com.mid.varagh.core.model.StoreFormat
import com.mid.varagh.feature.store.navigation.StoreBookRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class StoreUiState(
    val preparations: Map<String, LibraryPreparation> = emptyMap(),
    val query: String = "",
    val format: StoreFormat = StoreFormat.ALL,
    val category: String? = null,
    val author: String? = null,
    val categories: List<StoreCategory> = emptyList(),
    val authors: List<StoreAuthor> = emptyList(),
    /** The banner at the top: books with a poster in the reader's language. */
    val banners: List<StoreBook> = emptyList(),
    val items: List<StoreBook> = emptyList(),
    val page: Int = 0,
    val hasMore: Boolean = false,
    val loading: Boolean = true,
    val loadingMore: Boolean = false,
    val error: Throwable? = null,
) {
    /** The banner shows on the plain store, not over search results or a filtered list. */
    val showBanners: Boolean get() = banners.isNotEmpty() && query.isBlank() && format == StoreFormat.ALL && category == null && author == null
}

@OptIn(FlowPreview::class)
@HiltViewModel
class StoreViewModel @Inject constructor(
    private val store: StoreRepository,
    private val analytics: Analytics,
    private val auth: AuthRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(StoreUiState())
    val state: StateFlow<StoreUiState> = _state.asStateFlow()

    private val queries = MutableStateFlow("")
    private var job: Job? = null

    init {
        load(reset = true)
        loadBanners()
        // The filter lists are a convenience: failing to load them must not break browsing.
        viewModelScope.launch {
            runCatching { store.categories() }.onSuccess { list -> _state.update { it.copy(categories = list) } }
            runCatching { store.authors() }.onSuccess { list -> _state.update { it.copy(authors = list) } }
        }
        viewModelScope.launch {
            queries.drop(1).debounce(SEARCH_DEBOUNCE_MS).collect { query ->
                if (query.trim().length >= 2) analytics.track(AnalyticsEvents.STORE_SEARCH, "store", mapOf("query" to query.trim()))
                load(reset = true)
            }
        }
    }

    fun onQueryChange(query: String) {
        _state.update { it.copy(query = query) }
        queries.value = query
    }

    fun onFormatChange(format: StoreFormat) {
        if (format == _state.value.format) return
        _state.update { it.copy(format = format) }
        analytics.track(AnalyticsEvents.STORE_FILTER, "store", mapOf("format" to format.name.lowercase()))
        load(reset = true)
    }

    fun applyGenres(slugs: Set<String>) {
        val category = slugs.sorted().joinToString(",").ifEmpty { null }
        if (_state.value.category == category) return
        _state.update { it.copy(category = category) }
        slugs.forEach { analytics.track(AnalyticsEvents.STORE_FILTER, "store", mapOf("genre" to it)) }
        load(reset = true)
    }

    fun onAuthorChange(name: String?) {
        if (name == _state.value.author) return
        _state.update { it.copy(author = name) }
        name?.let { analytics.track(AnalyticsEvents.STORE_FILTER, "store", mapOf("author" to it)) }
        load(reset = true)
    }

    fun onFiltersToggled(open: Boolean) = analytics.track(AnalyticsEvents.STORE_FILTERS_TOGGLE, "store", mapOf("open" to open))

    fun retry() {
        load(reset = true)
        if (_state.value.banners.isEmpty()) loadBanners()
    }

    /**
     * The store is shown again (back from another tab or from the background): if the books could not be loaded
     * last time, try again by itself instead of leaving an empty page until the app is restarted.
     */
    fun onResume() {
        val s = _state.value
        if (!s.loading && s.items.isEmpty() && s.error != null) retry()
    }

    suspend fun watchPreparations() = watchStorePreparations(store, auth = auth) { requests ->
        val active = requests.filter { it.status != "READY" }.groupBy { it.bookId }
            .mapValues { (_, entries) -> entries.maxBy { it.updatedAt } }
        _state.update { it.copy(preparations = active) }
    }

    fun onBannerOpened(book: StoreBook) =
        analytics.track(AnalyticsEvents.STORE_BANNER_OPENED, "store", mapOf("book_id" to book.id))

    /** Like the filter lists, the banner is extra: without it the store still works. */
    private fun loadBanners() {
        viewModelScope.launch {
            runCatching { store.banners() }.onSuccess { list -> _state.update { it.copy(banners = list) } }
        }
    }

    fun loadMore() {
        val s = _state.value
        if (!s.hasMore || s.loading || s.loadingMore) return
        load(reset = false)
    }

    private fun load(reset: Boolean) {
        job?.cancel()
        job = viewModelScope.launch {
            val current = _state.value
            val page = if (reset) 0 else current.page + 1
            _state.update { if (reset) it.copy(loading = true, error = null) else it.copy(loadingMore = true, error = null) }
            runCatching { store.browse(current.query, current.format, page, current.category, current.author, orderByEdition = true) }
                .onSuccess { result ->
                    _state.update {
                        it.copy(
                            items = if (reset) result.items else (it.items + result.items).distinctBy { b -> b.id },
                            page = result.page,
                            hasMore = result.hasMore,
                            loading = false,
                            loadingMore = false,
                        )
                    }
                }
                .onFailure { e ->
                    if (e is CancellationException) throw e
                    analytics.trackError(if (reset) "store_list" else "store_list_more", e, "store")
                    _state.update { it.copy(loading = false, loadingMore = false, error = e) }
                }
        }
    }

    private companion object {
        const val SEARCH_DEBOUNCE_MS = 400L
    }
}

/** What the primary button of the book screen is busy with. */
sealed interface Busy {
    data object None : Busy
    data object Purchasing : Busy
    data object RequestingPreparation : Busy
    data class Downloading(val percent: Int) : Busy
}

internal fun otherTitles(books: List<StoreBook>, currentId: String): List<StoreBook> =
    books.filter { it.id != currentId }.distinctBy { it.id }

data class StoreBookUiState(
    val preparations: Map<String, String> = emptyMap(),
    val authorBooks: List<StoreBook> = emptyList(),
    val authorNextPage: Int? = null,
    val suggestions: List<StoreBook> = emptyList(),
    val suggestionsLoading: Boolean = true,
    val undiscovered: List<StoreBook> = emptyList(),
    val undiscoveredNextPage: Int? = null,
    val detail: StoreBookDetail? = null,
    val access: BookAccess? = null,
    val signedIn: Boolean = false,
    /** The signed-in reader is a gold member right now (the server's word). */
    val goldMember: Boolean = false,
    val loading: Boolean = true,
    val error: Throwable? = null,
    val busy: Busy = Busy.None,
    val actionError: Throwable? = null,
    /** From the server's configuration: when true every download needs an account, even free ones. */
    val loginRequired: Boolean = false,
    /** False in builds without accounts: nobody can become gold there, so a gold book only says "soon". */
    val accountsEnabled: Boolean = true,
    /** The language the reader picked; null until the book is loaded (then the best match is chosen). */
    val selectedLanguage: String? = null,
    /** Editions already in the library on this device ([PurchasedContentRepository.ORIGINAL] for the original). */
    val downloaded: Set<String> = emptySet(),
) {
    /** The server says this reader may read it now: free, given to them, or gold while they are a member. */
    val owned: Boolean get() = access?.owned == true

    val isGold: Boolean get() = detail?.isGold == true
    val isPaid: Boolean get() = detail?.access == com.mid.varagh.core.model.BookAccessLevel.PAID

    val editions: List<BookEdition>
        get() = detail?.let { book -> book.editions.filter { !it.original || book.hasPdf } }.orEmpty()

    val languages: List<String>
        get() {
            val codes = (editions.map { it.language } + detail?.requestableLanguages.orEmpty()).distinct()
            val preferred = listOf("fa", "en", "de", "fr", "es", "it", "ar", "tr")
            return preferred.filter { it in codes } + codes.filterNot { it in preferred }
        }

    val selectedEdition: BookEdition?
        get() = selectedLanguage?.let { code -> editions.firstOrNull { it.language == code } }
            ?: editions.firstOrNull { selectedLanguage == null && it.original }

    val preparationLanguage: String?
        get() = selectedLanguage?.takeIf { selectedEdition == null && it in detail?.requestableLanguages.orEmpty() }

    fun accessForLanguage(code: String?): BookAccessLevel {
        val edition = if (code == selectedLanguage) selectedEdition else editions.firstOrNull { it.language == code }
        val release = edition?.goldOnlyUntil
        return when {
            release != null -> if (release > System.currentTimeMillis()) BookAccessLevel.GOLD else BookAccessLevel.FREE
            edition == null && code != null && code in detail?.requestableLanguages.orEmpty() -> BookAccessLevel.GOLD
            else -> detail?.access ?: BookAccessLevel.FREE
        }
    }

    val selectedPreparationStatus: String? get() =
        preparations[selectedLanguage]?.takeUnless { it == "READY" && selectedEdition != null }
            ?: preparations.values.firstOrNull { it != "READY" && preparationLanguage != null }

    val preparing: Boolean get() = preparations.values.any { it != "READY" }

    fun isDownloaded(edition: BookEdition): Boolean =
        (if (edition.original) PurchasedContentRepository.ORIGINAL else edition.language) in downloaded

    /** A free book can be read by anyone, signed in or not, unless the server's switch asks for an account. */
    val canGetWithoutAccount: Boolean
        get() = !signedIn && !loginRequired && detail?.access == com.mid.varagh.core.model.BookAccessLevel.FREE && detail.pdfFile != null

    /** The button reads the book now. */
    val selectedEarlyAccess: Boolean get() = (selectedEdition?.goldOnlyUntil ?: 0L) > System.currentTimeMillis()
    val editionIsFree: Boolean get() = selectedEdition?.goldOnlyUntil != null && !selectedEarlyAccess
    val canRead: Boolean get() = when {
        selectedPreparationStatus != null -> false
        selectedEarlyAccess -> goldMember && selectedEdition?.sha256 != null
        editionIsFree -> selectedEdition?.sha256 != null && (signedIn || !loginRequired)
        else -> owned || canGetWithoutAccount
    }

    /** A gold book for someone who is not a member: the button asks them to sign in, or to become gold. */
    val goldLocked: Boolean get() = if (selectedEarlyAccess) !goldMember else isGold && !editionIsFree && !owned

    /** Gold books in a build without accounts: they can only be looked at. */
    val comingSoon: Boolean get() = goldLocked && !accountsEnabled
}

sealed interface StoreBookEvent {
    data class OpenBookDetails(val localBookId: Long) : StoreBookEvent
    data class OpenReader(val localBookId: Long) : StoreBookEvent
    data class PreparationNotice(val message: Int) : StoreBookEvent
    data class OpenPayment(val url: String) : StoreBookEvent
    data object SignIn : StoreBookEvent

    /** To the page that makes the reader gold (inviting friends). */
    data object GetGold : StoreBookEvent
}

@javax.inject.Singleton
class BrowsingPreferences @Inject constructor() {
    private val recent = LinkedHashMap<String, StoreBookDetail>()

    private var account: String? = null

    fun visit(book: StoreBookDetail, reader: String?): List<StoreBookDetail> {
        if (account != reader) recent.clear()
        account = reader
        recent.remove(book.id)
        recent[book.id] = book
        if (recent.size > 24) recent.remove(recent.keys.first())
        return recent.values.toList().asReversed()
    }
}

@HiltViewModel
class StoreBookViewModel @Inject constructor(
    private val preferences: BrowsingPreferences,
    private val savedStateHandle: SavedStateHandle,
    private val store: StoreRepository,
    private val content: PurchasedContentRepository,
    private val auth: AuthRepository,
    private val premium: PremiumRepository,
    private val appConfig: AppConfigRepository,
    private val analytics: Analytics,
    private val flags: FeatureFlags,
) : ViewModel() {

    private var undiscoveredJob: Job? = null
    private var authorJob: Job? = null

    fun loadUndiscovered(page: Int) {
        if (undiscoveredJob?.isActive == true || (page == 0 && _state.value.undiscovered.isNotEmpty())) return
        undiscoveredJob = viewModelScope.launch {
            try {
                val result = store.undiscovered(page)
                _state.update { state ->
                    state.copy(
                        undiscovered = otherTitles(state.undiscovered + result.items, bookId),
                        undiscoveredNextPage = (page + 1).takeIf { result.hasMore && result.items.isNotEmpty() },
                    )
                }
            } catch (e: CancellationException) {
                throw e
            } catch (_: Exception) {
                // The rest of the detail page stays available when this shelf fails.
            }
        }
    }
    private var loadedAuthorId: String? = null
    private var authorSearchUsesName = false

    fun loadAuthorBooks(page: Int) {
        val detail = _state.value.detail ?: return
        val authorId = detail.authorId?.takeIf { it.isNotBlank() }
        val author = detail.author?.takeIf { it.isNotBlank() }
        val authorKey = authorId ?: author ?: return
        if (authorKey != loadedAuthorId) {
            authorJob?.cancel()
            loadedAuthorId = authorKey
            authorSearchUsesName = false
            _state.update { it.copy(authorBooks = emptyList(), authorNextPage = null) }
        }
        if (authorJob?.isActive == true || (page == 0 && _state.value.authorBooks.isNotEmpty())) return
        authorJob = viewModelScope.launch {
            try {
                var requestedPage = page
                var useAuthorName = authorId == null || authorSearchUsesName
                var result = store.browse("", StoreFormat.ALL, requestedPage,
                    author = author.takeIf { useAuthorName }, orderByEdition = true, authorId = authorId.takeUnless { useAuthorName })
                if (!useAuthorName && page == 0 && !result.hasMore && otherTitles(result.items, bookId).isEmpty() && author != null) {
                    useAuthorName = true
                    result = store.browse("", StoreFormat.ALL, requestedPage, author = author, orderByEdition = true)
                }
                while (result.hasMore && result.items.isNotEmpty() && otherTitles(result.items, bookId).isEmpty()) {
                    requestedPage++
                    result = store.browse("", StoreFormat.ALL, requestedPage,
                        author = author.takeIf { useAuthorName }, orderByEdition = true, authorId = authorId.takeUnless { useAuthorName })
                }
                if (authorKey != loadedAuthorId) return@launch
                authorSearchUsesName = useAuthorName
                _state.update {
                    it.copy(
                        authorBooks = otherTitles(it.authorBooks + result.items, bookId),
                        authorNextPage = (requestedPage + 1).takeIf { result.hasMore && result.items.isNotEmpty() },
                    )
                }
            } catch (e: CancellationException) {
                throw e
            } catch (_: Exception) {
                // Optional shelf failures must not hide the book or its reviews.
            }
        }
    }

    private val bookId: String = savedStateHandle.toRoute<StoreBookRoute>().bookId

    private val _state = MutableStateFlow(StoreBookUiState(accountsEnabled = flags.isAuthEnabled))
    val state: StateFlow<StoreBookUiState> = _state.asStateFlow()

    private val events = Channel<StoreBookEvent>(Channel.BUFFERED)
    val eventFlow: Flow<StoreBookEvent> = events.receiveAsFlow()

    init {
        load()
        // Becoming gold (or no longer being gold) opens or closes gold books: ask the server again.
        viewModelScope.launch {
            premium.offer.map { it?.status?.active }.filterNotNull().distinctUntilChanged().drop(1).collect { if (!_state.value.loading) load() }
        }
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            val signedIn = isSignedIn()
            // without accounts in this version the server's switch is irrelevant: nothing here may ask for a login
            val loginRequired = flags.isAuthEnabled && appConfig.config.first().loginRequired
            runCatching {
                val detail = store.book(bookId)
                // What the reader may do needs a signed-in reader; a failed check must not hide the book.
                val access = if (signedIn) runCatching { store.access(bookId) }.getOrNull() else null
                detail to access
            }.onSuccess { (detail, access) ->
                _state.update {
                    it.copy(
                        detail = detail, access = access, signedIn = signedIn, loading = false, loginRequired = loginRequired,
                        goldMember = signedIn && premium.offer.value?.status?.active == true,
                        selectedLanguage = it.selectedLanguage?.takeIf { l -> l in detail.requestableLanguages || detail.editions.any { e -> e.language == l } }
                            ?: preferredLanguage(detail.editions.filter { e -> !e.original || detail.hasPdf })
                            ?: detail.requestableLanguages.firstOrNull { l -> l == "fa" }
                            ?: detail.requestableLanguages.firstOrNull(),
                    )
                }
                loadAuthorBooks(0)
                loadUndiscovered(0)
                val history = preferences.visit(detail, (auth.authState.first() as? AuthState.SignedIn)?.userId)
                viewModelScope.launch {
                    val categories = history.flatMap { it.categorySlugs }.distinct().take(2)
                    val candidates = (categories.ifEmpty { listOf(null) }).flatMap { category ->
                        try { store.browse("", StoreFormat.ALL, 0, category).items }
                        catch (e: CancellationException) { throw e }
                        catch (_: Exception) { emptyList() }
                    }
                    val authors = history.mapNotNull { it.author }
                    val pool = if (candidates.any { b -> history.none { it.id == b.id } }) candidates
                        else try { store.browse("", StoreFormat.ALL, 0).items } catch (e: CancellationException) { throw e } catch (_: Exception) { emptyList() }
                    val suggestions = pool.distinctBy { it.id }.filter { b -> history.none { it.id == b.id } }
                        .sortedByDescending { b -> authors.count { it == b.author } }.take(6)
                    _state.update { it.copy(suggestions = suggestions, suggestionsLoading = false) }
                }
                refreshDownloaded()
                analytics.track(AnalyticsEvents.STORE_BOOK_VIEW, "book_detail", bookProps(detail))
            }.onFailure { e ->
                if (e is CancellationException) throw e
                analytics.trackError("store_book", e, "book_detail")
                _state.update { it.copy(loading = false, error = e, signedIn = signedIn) }
            }
        }
    }

    /** The reader picked a language for the book (it is downloaded in that language). */
    fun onLanguageSelected(language: String) {
        if (_state.value.busy != Busy.None) return
        _state.update { it.copy(selectedLanguage = language, actionError = null) }
        analytics.track(AnalyticsEvents.STORE_LANGUAGE_SELECTED, "book_detail", bookProps(_state.value.detail) + ("language" to language))
    }

    private suspend fun refreshDownloaded() {
        val downloaded = runCatching { content.downloadedEditions(bookId) }.getOrDefault(emptySet())
        _state.update { it.copy(downloaded = downloaded) }
    }

    /**
     * The download of the picked language. The original keeps the record the app always used; a translation needs
     * its own checksum, which the details carry for readers who may read the book (fetched again if they were loaded
     * before the reader could).
     */
    private suspend fun downloadFor(original: PurchasedBook?): PurchasedBook {
        val edition = _state.value.selectedEdition
        if (edition == null || edition.original) {
            return original ?: throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")
        }
        val now = original?.grantedAt ?: System.currentTimeMillis()
        _state.value.detail?.download(edition, now)?.let { return it }
        val fresh = store.book(bookId)
        _state.update { it.copy(detail = fresh) }
        return fresh.editions.firstOrNull { it.language == edition.language }?.let { fresh.download(it, now) }
            ?: throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")
    }

    /** Without accounts in this version nobody counts as signed in, even if an old session is still stored on the phone. */
    private suspend fun isSignedIn(): Boolean = flags.isAuthEnabled && auth.authState.first() is AuthState.SignedIn

    /** "Read" for whoever may read the book; for a gold book otherwise "sign in" or "become gold". */
    fun openReadingStatus() {
        val state = _state.value
        val edition = state.selectedEdition
        val language = edition?.takeUnless { it.original }?.language.orEmpty()
        viewModelScope.launch {
            content.downloadedBookId(bookId, language)?.let { events.send(StoreBookEvent.OpenBookDetails(it)) }
        }
    }

    suspend fun watchPreparations() = watchStorePreparations(store, bookId, auth) { requests ->
        val statuses = requests.filter { it.bookId == bookId }.associate { it.language to it.status }
        val state = _state.value
        _state.update { it.copy(preparations = statuses) }
        val newlyReady = statuses.any { (language, status) ->
            status == "READY" && state.preparations[language] != "READY" &&
                state.editions.none { it.language == language }
        }
        val noLongerPending = state.preparations.any { (language, status) -> status != "READY" && statuses[language] == null }
        val earlyAccessEnded = state.editionIsFree && state.selectedEdition?.sha256 == null && (state.signedIn || !state.loginRequired)
        if ((newlyReady || noLongerPending || earlyAccessEnded) && !state.loading) load()
    }

    private fun requestPreparation(language: String) {
        val state = _state.value
        if (!state.signedIn || !state.goldMember) {
            getGold()
            return
        }
        _state.update { it.copy(busy = Busy.RequestingPreparation, actionError = null) }
        viewModelScope.launch {
            val message = try {
                when (val status = store.requestPreparation(bookId, language)) {
                    "READY" -> {
                        load()
                        R.string.store_translation_ready
                    }
                    else -> {
                        _state.update {
                            if (language in it.preparations) it else
                                it.copy(preparations = it.preparations + (language to status))
                        }
                        R.string.store_translation_requested
                    }
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                when {
                    e is VaraghException.Rejected && e.errorCode == "TRANSLATION_COOLDOWN" -> R.string.store_translation_cooldown
                    e is VaraghException.Rejected && e.errorCode == "BOOK_PREPARATION_ACTIVE" -> R.string.store_preparation_working
                    e is VaraghException.Rejected && e.errorCode == "PREPARATION_UNAVAILABLE" -> R.string.store_translation_unavailable
                    e is VaraghException.Forbidden && e.errorCode == "TRANSLATION_GOLD_REQUIRED" -> {
                        _state.update { it.copy(goldMember = false) }
                        null
                    }
                    e is VaraghException.Unauthorized -> {
                        _state.update { it.copy(signedIn = false, goldMember = false) }
                        null
                    }
                    else -> R.string.store_translation_failed
                }
            } finally {
                _state.update { it.copy(busy = Busy.None) }
            }
            if (message == null) getGold() else events.send(StoreBookEvent.PreparationNotice(message))
        }
    }

    fun onPrimaryAction() {
        val s = _state.value
        if (s.selectedPreparationStatus != null) return
        if (s.busy == Busy.RequestingPreparation) {
            events.trySend(StoreBookEvent.PreparationNotice(R.string.store_requesting_preparation))
            return
        }
        if (s.busy != Busy.None) return
        s.preparationLanguage?.let {
            requestPreparation(it)
            return
        }
        when {
            s.canRead -> read()
            s.comingSoon -> Unit
            s.goldLocked && !s.isPaid -> getGold()
            !s.signedIn -> events.trySend(StoreBookEvent.SignIn)
            s.isPaid -> checkout()
            else -> read() // a free book for a signed-in reader whose access check failed: the server decides
        }
    }

    private fun checkout() {
        _state.update { it.copy(busy = Busy.Purchasing, actionError = null) }
        viewModelScope.launch {
            try {
                val checkout = store.checkoutBook(bookId)
                savedStateHandle["checkoutOrderId"] = checkout.orderId
                events.send(StoreBookEvent.OpenPayment(checkout.paymentUrl))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(actionError = e) }
            } finally {
                _state.update { it.copy(busy = Busy.None) }
            }
        }
    }

    private fun getGold() {
        analytics.track(AnalyticsEvents.STORE_GET_GOLD, "book_detail", bookProps(_state.value.detail))
        events.trySend(StoreBookEvent.GetGold)
    }

    /** Called when the screen is shown again, e.g. back from signing in or from inviting friends. */
    fun onResume() {
        viewModelScope.launch {
            val signedIn = isSignedIn()
            if (signedIn != _state.value.signedIn && !_state.value.loading) load()
            val orderId = savedStateHandle.get<String>("checkoutOrderId")
            if (signedIn && orderId != null) {
                try {
                    val status = store.bookOrderStatus(orderId)
                    if (status != "PENDING") savedStateHandle.remove<String>("checkoutOrderId")
                    if (status == "PAID") load()
                } catch (e: CancellationException) {
                    throw e
                } catch (_: VaraghException) {
                    // Check again when the reader returns to the screen.
                }
            }
            if (signedIn) {
                try {
                    premium.refresh()
                    _state.update { it.copy(goldMember = premium.offer.value?.status?.active == true) }
                } catch (e: CancellationException) {
                    throw e
                } catch (_: Exception) {
                    // Keep the last known membership when the network is unavailable.
                }
            }
        }
    }

    private fun read() {
        viewModelScope.launch {
            _state.update { it.copy(busy = Busy.Downloading(0), actionError = null) }
            try {
                val s = _state.value
                // A book given to the reader keeps its record; anything else downloads by the details' checksum.
                val given = if (s.signedIn) {
                    val list = store.purchases()
                    // Housekeeping: copies the reader may no longer read are removed. A member's gold copies have no
                    // record, so the clean-up waits until the membership is over.
                    if (!s.goldMember) runCatching { content.reconcile(list) }
                    list.firstOrNull { it.book.id == bookId }
                } else {
                    null
                }
                val now = System.currentTimeMillis()
                val purchased = if (s.selectedEdition?.original == false) given else {
                    given ?: s.detail?.asDownload(now)
                        ?: store.book(bookId).also { fresh -> _state.update { it.copy(detail = fresh) } }.asDownload(now)
                        ?: throw VaraghException.Forbidden(if (s.isGold) "GOLD_ONLY" else "NOT_ENTITLED")
                }
                val download = downloadFor(purchased)
                val progress: (Float) -> Unit = { fraction -> _state.update { it.copy(busy = Busy.Downloading((fraction * 100).toInt())) } }
                // Free copies stay forever; gold ones follow the membership (see PurchasedContentRepository.reconcile).
                val localId = if (given == null && !s.isGold && !s.isPaid && !s.selectedEarlyAccess) content.openFreePdf(download, progress)
                    else content.openPdf(download, progress)
                _state.update { it.copy(busy = Busy.None) }
                refreshDownloaded()
                analytics.track(AnalyticsEvents.STORE_DOWNLOAD, "book_detail", bookProps(_state.value.detail) + ("signed_in" to s.signedIn) + languageProp())
                if (s.selectedEdition?.let(s::isDownloaded) == true ||
                    (s.selectedEdition == null && PurchasedContentRepository.ORIGINAL in s.downloaded)) {
                    events.send(StoreBookEvent.OpenReader(localId))
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Unauthorized) {
                analytics.trackError("store_download", e, "book_detail")
                // The server wants an account after all (a gold book, or login became required): send the reader to sign in.
                if (flags.isAuthEnabled) {
                    _state.update { it.copy(busy = Busy.None, loginRequired = true) }
                    events.send(StoreBookEvent.SignIn)
                } else {
                    _state.update { it.copy(busy = Busy.None, actionError = e) }
                }
            } catch (e: VaraghException.Forbidden) {
                analytics.trackError("store_download", e, "book_detail")
                // Gold ended, or the book became gold since the page opened: show what the reader can do now.
                _state.update { it.copy(busy = Busy.None, actionError = e) }
                if (e.errorCode == "GOLD_ONLY") load()
            } catch (e: Exception) {
                android.util.Log.w("VaraghStore", "download failed", e)
                analytics.trackError("store_download", e, "book_detail")
                _state.update { it.copy(busy = Busy.None, actionError = e) }
            }
        }
    }

    private fun languageProp(): Pair<String, Any?> = "language" to _state.value.selectedEdition?.language

    private fun bookProps(detail: StoreBookDetail?): Map<String, Any?> = mapOf(
        "title" to detail?.title, "author" to detail?.author, "free" to (detail?.isGold == false),
        "genre" to detail?.categories?.firstOrNull(), "book_id" to bookId,
    )

    companion object {
        /** The edition in the app's language when there is one (a reader using the app in English gets English), else the original. */
        fun preferredLanguage(editions: List<BookEdition>, appLanguage: String = java.util.Locale.getDefault().language): String? =
            editions.firstOrNull { it.language.substringBefore('-') == appLanguage }?.language
                ?: editions.firstOrNull { it.original }?.language
                ?: editions.firstOrNull()?.language
    }
}
