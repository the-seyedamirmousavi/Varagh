package com.mid.varagh.feature.store

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.OrderStatus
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
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class StoreUiState(
    val query: String = "",
    val format: StoreFormat = StoreFormat.ALL,
    val category: String? = null,
    val author: String? = null,
    val categories: List<StoreCategory> = emptyList(),
    val authors: List<StoreAuthor> = emptyList(),
    val items: List<StoreBook> = emptyList(),
    val page: Int = 0,
    val hasMore: Boolean = false,
    val loading: Boolean = true,
    val loadingMore: Boolean = false,
    val error: Throwable? = null,
)

@OptIn(FlowPreview::class)
@HiltViewModel
class StoreViewModel @Inject constructor(
    private val store: StoreRepository,
    private val analytics: Analytics,
) : ViewModel() {

    private val _state = MutableStateFlow(StoreUiState())
    val state: StateFlow<StoreUiState> = _state.asStateFlow()

    private val queries = MutableStateFlow("")
    private var job: Job? = null

    init {
        load(reset = true)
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

    fun onCategoryChange(slug: String?) {
        if (slug == _state.value.category) return
        _state.update { it.copy(category = slug) }
        slug?.let { analytics.track(AnalyticsEvents.STORE_FILTER, "store", mapOf("genre" to it)) }
        load(reset = true)
    }

    fun onAuthorChange(name: String?) {
        if (name == _state.value.author) return
        _state.update { it.copy(author = name) }
        name?.let { analytics.track(AnalyticsEvents.STORE_FILTER, "store", mapOf("author" to it)) }
        load(reset = true)
    }

    fun onFiltersToggled(open: Boolean) = analytics.track(AnalyticsEvents.STORE_FILTERS_TOGGLE, "store", mapOf("open" to open))

    fun retry() = load(reset = true)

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
            runCatching { store.browse(current.query, current.format, page, current.category, current.author) }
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
    data object Ordering : Busy
    data class Downloading(val percent: Int) : Busy
    data object AwaitingPayment : Busy
}

data class StoreBookUiState(
    val detail: StoreBookDetail? = null,
    val access: BookAccess? = null,
    val signedIn: Boolean = false,
    val loading: Boolean = true,
    val error: Throwable? = null,
    val busy: Busy = Busy.None,
    val actionError: Throwable? = null,
    val paymentMessage: PaymentMessage? = null,
    /** From the server's configuration: when true every download needs an account, even free ones. */
    val loginRequired: Boolean = false,
    /** False while the app has no accounts: paid books cannot be bought yet and the button says so. */
    val purchasesEnabled: Boolean = true,
) {
    val owned: Boolean get() = access?.owned == true

    /** A free book can be downloaded without signing in (version 1 of the server leaves sign-in optional). */
    val canGetWithoutAccount: Boolean
        get() = !signedIn && !loginRequired && detail?.price?.isFree == true && detail.freePdf != null

    /** Not owned, not free to take, and purchases are not open: the button reads "coming soon" and does nothing. */
    val comingSoon: Boolean get() = !owned && !canGetWithoutAccount && !purchasesEnabled
}

enum class PaymentMessage { PENDING, FAILED }

sealed interface StoreBookEvent {
    data class OpenReader(val localBookId: Long) : StoreBookEvent
    data class OpenPayment(val url: String) : StoreBookEvent
    data object SignIn : StoreBookEvent
}

@HiltViewModel
class StoreBookViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val store: StoreRepository,
    private val content: PurchasedContentRepository,
    private val auth: AuthRepository,
    private val appConfig: AppConfigRepository,
    private val analytics: Analytics,
    private val flags: FeatureFlags,
) : ViewModel() {

    private val bookId: String = savedStateHandle.toRoute<StoreBookRoute>().bookId

    private val _state = MutableStateFlow(StoreBookUiState(purchasesEnabled = flags.isAuthEnabled))
    val state: StateFlow<StoreBookUiState> = _state.asStateFlow()

    private val events = Channel<StoreBookEvent>(Channel.BUFFERED)
    val eventFlow: Flow<StoreBookEvent> = events.receiveAsFlow()

    private var awaitingOrderId: String? = null

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            val signedIn = isSignedIn()
            // without accounts in this version the server's switch is irrelevant: nothing here may ask for a login
            val loginRequired = flags.isAuthEnabled && appConfig.config.first().loginRequired
            runCatching {
                val detail = store.book(bookId)
                // Ownership needs a signed-in reader; a failed check must not hide the book.
                val access = if (signedIn) runCatching { store.access(bookId) }.getOrNull() else null
                detail to access
            }.onSuccess { (detail, access) ->
                _state.update { it.copy(detail = detail, access = access, signedIn = signedIn, loading = false, loginRequired = loginRequired) }
                analytics.track(AnalyticsEvents.STORE_BOOK_VIEW, "book_detail", bookProps(detail))
            }.onFailure { e ->
                if (e is CancellationException) throw e
                _state.update { it.copy(loading = false, error = e, signedIn = signedIn) }
            }
        }
    }

    /** Without accounts in this version nobody counts as signed in, even if an old session is still stored on the phone. */
    private suspend fun isSignedIn(): Boolean = flags.isAuthEnabled && auth.authState.first() is AuthState.SignedIn

    /** "Get", "Buy" or "Read", depending on what the server says the reader owns. */
    fun onPrimaryAction() {
        val s = _state.value
        if (s.busy != Busy.None && s.busy != Busy.AwaitingPayment) return
        when {
            s.owned -> read()
            s.canGetWithoutAccount -> readFree()
            s.comingSoon -> Unit
            !s.signedIn -> events.trySend(StoreBookEvent.SignIn)
            else -> obtain()
        }
    }

    private fun obtain() {
        viewModelScope.launch {
            _state.update { it.copy(busy = Busy.Ordering, actionError = null, paymentMessage = null) }
            try {
                val order = store.createOrder(bookId)
                when {
                    order.status.isPaid || order.granted -> {
                        refreshAccess()
                        read()
                    }
                    else -> {
                        val link = store.startPayment(order.id)
                        analytics.track(AnalyticsEvents.STORE_PURCHASE_STARTED, "book_detail", bookProps(_state.value.detail))
                        awaitingOrderId = order.id
                        _state.update { it.copy(busy = Busy.AwaitingPayment) }
                        events.send(StoreBookEvent.OpenPayment(link.paymentUrl))
                    }
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Rejected) {
                if (e.errorCode == "ALREADY_OWNED") {
                    refreshAccess()
                    _state.update { it.copy(busy = Busy.None) }
                } else {
                    _state.update { it.copy(busy = Busy.None, actionError = e) }
                }
            } catch (e: Exception) {
                _state.update { it.copy(busy = Busy.None, actionError = e) }
            }
        }
    }

    /** Called when the screen is shown again, e.g. after the browser tab used for paying closed. */
    fun onResume() {
        viewModelScope.launch {
            // Back from the sign-in screen: reload so ownership and the right button show up.
            val signedIn = isSignedIn()
            if (signedIn != _state.value.signedIn && !_state.value.loading) load()
        }
        val orderId = awaitingOrderId ?: return
        viewModelScope.launch {
            repeat(POLL_ATTEMPTS) {
                val order = runCatching { store.order(orderId) }.getOrNull()
                when (order?.status) {
                    OrderStatus.PAID -> {
                        awaitingOrderId = null
                        refreshAccess()
                        _state.update { it.copy(busy = Busy.None, paymentMessage = null) }
                        return@launch
                    }
                    OrderStatus.FAILED, OrderStatus.CANCELLED, OrderStatus.EXPIRED -> {
                        awaitingOrderId = null
                        _state.update { it.copy(busy = Busy.None, paymentMessage = PaymentMessage.FAILED) }
                        return@launch
                    }
                    else -> delay(POLL_INTERVAL_MS)
                }
            }
            _state.update { it.copy(paymentMessage = PaymentMessage.PENDING) }
        }
    }

    private suspend fun refreshAccess() {
        runCatching { store.access(bookId) }.onSuccess { access ->
            _state.update { it.copy(access = access) }
        }
    }

    private fun read() {
        viewModelScope.launch {
            _state.update { it.copy(busy = Busy.Downloading(0), actionError = null) }
            try {
                val purchases = store.purchases()
                val purchased = purchases.firstOrNull { it.book.id == bookId }
                    ?: throw VaraghException.Forbidden("NOT_ENTITLED")
                // Housekeeping: copies of books the reader no longer owns are removed.
                runCatching { content.reconcile(purchases) }
                val localId = content.openPdf(purchased) { fraction ->
                    _state.update { it.copy(busy = Busy.Downloading((fraction * 100).toInt())) }
                }
                _state.update { it.copy(busy = Busy.None) }
                analytics.track(AnalyticsEvents.STORE_DOWNLOAD, "book_detail", bookProps(_state.value.detail) + ("signed_in" to true))
                events.send(StoreBookEvent.OpenReader(localId))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(busy = Busy.None, actionError = e) }
            }
        }
    }

    /** Downloads a free book without an account: the PDF is verified against the checksum the server announced. */
    private fun readFree() {
        viewModelScope.launch {
            _state.update { it.copy(busy = Busy.Downloading(0), actionError = null) }
            try {
                val purchased = _state.value.detail?.asFreeDownload(System.currentTimeMillis())
                    ?: throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")
                val localId = content.openFreePdf(purchased) { fraction ->
                    _state.update { it.copy(busy = Busy.Downloading((fraction * 100).toInt())) }
                }
                _state.update { it.copy(busy = Busy.None) }
                analytics.track(AnalyticsEvents.STORE_DOWNLOAD, "book_detail", bookProps(_state.value.detail) + ("signed_in" to false))
                events.send(StoreBookEvent.OpenReader(localId))
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Unauthorized) {
                // The server wants an account after all (login became required): send the reader to sign in.
                if (flags.isAuthEnabled) {
                    _state.update { it.copy(busy = Busy.None, loginRequired = true) }
                    events.send(StoreBookEvent.SignIn)
                } else {
                    _state.update { it.copy(busy = Busy.None, actionError = e) }
                }
            } catch (e: Exception) {
                android.util.Log.w("VaraghStore", "free download failed", e)
                _state.update { it.copy(busy = Busy.None, actionError = e) }
            }
        }
    }

    private fun bookProps(detail: StoreBookDetail?): Map<String, Any?> = mapOf(
        "title" to detail?.title, "author" to detail?.author, "free" to detail?.price?.isFree,
        "genre" to detail?.categories?.firstOrNull(), "book_id" to bookId,
    )

    private companion object {
        const val POLL_ATTEMPTS = 8
        const val POLL_INTERVAL_MS = 1_500L
    }
}
