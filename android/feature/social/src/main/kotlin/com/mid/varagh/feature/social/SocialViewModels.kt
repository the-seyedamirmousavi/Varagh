package com.mid.varagh.feature.social

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.OidcPending
import com.mid.varagh.core.domain.repository.OidcSignInClient
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AppConfig
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeedItem
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.model.PublicReader
import com.mid.varagh.feature.social.navigation.PublicProfileRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Generic load state for server-backed screens: graceful when the server is unreachable. */
sealed interface Remote<out T> {
    data object Loading : Remote<Nothing>
    data class Loaded<T>(val value: T) : Remote<T>
    data class Failed(val error: Throwable) : Remote<Nothing>
}

data class FeedUiState(
    val items: List<FeedItem> = emptyList(),
    val nextCursor: String? = null,
    val loading: Boolean = true,
    val loadingMore: Boolean = false,
    val error: Throwable? = null,
    val signedIn: Boolean = true,
) {
    val endReached: Boolean get() = !loading && nextCursor == null
}

@HiltViewModel
class FeedViewModel @Inject constructor(
    private val social: SocialRepository,
    auth: AuthRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(FeedUiState())
    val state: StateFlow<FeedUiState> = _state.asStateFlow()

    val authState: StateFlow<AuthState?> = auth.authState.stateIn(viewModelScope, SharingStarted.Eagerly, null)

    private var job: Job? = null

    init {
        viewModelScope.launch {
            authState.collect { auth ->
                val signedIn = auth is AuthState.SignedIn
                _state.update { it.copy(signedIn = signedIn) }
                if (signedIn) refresh() else _state.update { it.copy(loading = false, items = emptyList()) }
            }
        }
    }

    fun refresh() {
        job?.cancel()
        job = viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            runCatching { social.getFeed(cursor = null) }
                .onSuccess { page -> _state.update { it.copy(items = page.items, nextCursor = page.nextCursor, loading = false) } }
                .onFailure { e -> _state.update { it.copy(loading = false, error = e, signedIn = e !is VaraghException.Unauthorized && it.signedIn) } }
        }
    }

    fun loadMore() {
        val cursor = _state.value.nextCursor ?: return
        if (_state.value.loadingMore || job?.isActive == true) return
        job = viewModelScope.launch {
            _state.update { it.copy(loadingMore = true) }
            runCatching { social.getFeed(cursor) }
                .onSuccess { page ->
                    _state.update { s ->
                        s.copy(items = (s.items + page.items).distinctBy { it.id }, nextCursor = page.nextCursor, loadingMore = false)
                    }
                }
                .onFailure { e -> _state.update { it.copy(loadingMore = false, error = e) } }
        }
    }
}

@HiltViewModel
class DiscoverViewModel @Inject constructor(
    private val social: SocialRepository,
) : ViewModel() {
    private val _result = MutableStateFlow<Remote<PublicReader>?>(null)
    val result: StateFlow<Remote<PublicReader>?> = _result.asStateFlow()

    fun search(username: String) {
        val query = username.trim().removePrefix("@")
        if (query.length < MIN_QUERY) return
        viewModelScope.launch {
            _result.value = Remote.Loading
            _result.value = runCatching { social.getReader(query) }.fold({ Remote.Loaded(it) }, { Remote.Failed(it) })
        }
    }

    private companion object {
        const val MIN_QUERY = 3
    }
}

@HiltViewModel
class PublicProfileViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val social: SocialRepository,
    auth: AuthRepository,
    private val downloads: com.mid.varagh.core.domain.repository.PurchasedContentRepository,
    private val books: com.mid.varagh.core.domain.repository.BookRepository,
) : ViewModel() {
    suspend fun downloadedActivityBook(note: com.mid.varagh.core.model.ProfileHighlight): Long? {
        val bookId = note.bookId ?: return null
        for (language in downloads.downloadedEditions(bookId)) {
            val localId = downloads.downloadedBookId(bookId, language) ?: continue
            val book = books.getBook(localId) ?: continue
            if ((note.edition == null || book.fileHash == note.edition) && note.page in 0 until book.pageCount) {
                return localId
            }
        }
        return null
    }

    /** Asks the screen to open the sign-in page (following someone needs an account). */
    private val signIn = Channel<Unit>(Channel.CONFLATED)
    val signInRequests: Flow<Unit> = signIn.receiveAsFlow()
    private var signedIn = false
    var username: String = savedStateHandle.get<String>("username").orEmpty()
        private set

    private val _reader = MutableStateFlow<Remote<PublicReader>>(Remote.Loading)
    val reader: StateFlow<Remote<PublicReader>> = _reader.asStateFlow()

    private val _followBusy = MutableStateFlow(false)
    val followBusy: StateFlow<Boolean> = _followBusy.asStateFlow()

    private val errors = Channel<Throwable>(Channel.BUFFERED)
    val errorFlow: Flow<Throwable> = errors.receiveAsFlow()

    init {
        viewModelScope.launch {
            auth.authState.collect {
                val now = it is AuthState.SignedIn
                // back from signing in: a page that needed an account is asked for again (once, not on every return)
                if (now && !signedIn && _reader.value is Remote.Failed) load()
                signedIn = now
            }
        }
        load()
    }

    private var profileLoad: kotlinx.coroutines.Job? = null

    fun load() {
        if (username.isBlank()) return
        profileLoad?.cancel()
        val requested = username
        profileLoad = viewModelScope.launch {
            val previous = (_reader.value as? Remote.Loaded)?.value
            val preserve = previous?.username.equals(requested, ignoreCase = true)
            if (!preserve) _reader.value = Remote.Loading
            // a server that still wants an account for this page: the screen explains it and offers «ورود»;
            // the sign-in page opens only when the reader taps it, never by itself
            try {
                _reader.value = Remote.Loaded(social.getReader(requested))
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (error: Exception) {
                if (!preserve || error !is VaraghException.Network && error !is VaraghException.Server) {
                    _reader.value = Remote.Failed(error)
                }
            }
        }
    }

    suspend fun activityReplies(note: com.mid.varagh.core.model.ProfileHighlight) =
        social.publicHighlights(requireNotNull(note.bookId), note.page, requireNotNull(note.edition))
            .firstOrNull { it.id == note.id }?.replies.orEmpty()

    suspend fun replyToActivity(note: com.mid.varagh.core.model.ProfileHighlight, body: String) =
        social.postPublicHighlight(requireNotNull(note.bookId), note.page, requireNotNull(note.edition), body, note.id, emptyList())
            .firstOrNull { it.id == note.id }?.replies.orEmpty()

    suspend fun likeActivity(id: String, liked: Boolean) = social.likeHighlight(id, liked)

    fun loadOwnProfile(name: String) {
        username = name
        load()
    }

    private val _inviting = MutableStateFlow(false)
    val inviting = _inviting.asStateFlow()
    private val sent = Channel<Unit>(Channel.CONFLATED)
    val inviteSent = sent.receiveAsFlow()

    fun suggestCoreading(book: com.mid.varagh.core.model.BookMeta) {
        if (_inviting.value) return
        if (!signedIn) {
            signIn.trySend(Unit)
            return
        }
        _inviting.value = true
        viewModelScope.launch {
            try {
                social.changeCoreading(book.remoteId, "create", null, book.title.take(80), 30, username)
                sent.trySend(Unit)
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (error: Exception) {
                if (error is VaraghException.Unauthorized) signIn.trySend(Unit) else errors.send(error)
            } finally {
                _inviting.value = false
            }
        }
    }

    fun toggleFollow() {
        val current = (_reader.value as? Remote.Loaded)?.value ?: return
        if (!signedIn) {
            signIn.trySend(Unit) // following needs an account: sign in first, then come back here
            return
        }
        viewModelScope.launch {
            _followBusy.value = true
            runCatching { if (current.isFollowedByMe) social.unfollow(current.id) else social.follow(current.id) }
                .onSuccess { _reader.value = Remote.Loaded(current.copy(isFollowedByMe = !current.isFollowedByMe)) }
                .onFailure { if (it is VaraghException.Unauthorized) signIn.trySend(Unit) else errors.send(it) }
            _followBusy.value = false
        }
    }
}

/** How the reader signs in on the sign-in screen. */
enum class LoginMethod { PHONE, EMAIL }

enum class PhoneStep { ENTER_PHONE, ENTER_CODE }

data class LoginUiState(
    val registering: Boolean = false,
    val busy: Boolean = false,
    val error: Throwable? = null,
    val done: Boolean = false,
    /** What the server offers (`GET /v1/config`); defaults until it answered. */
    val config: AppConfig = AppConfig(),
    val method: LoginMethod = LoginMethod.EMAIL,
    val phoneStep: PhoneStep = PhoneStep.ENTER_PHONE,
    /** The number the code was sent to. */
    val phone: String = "",
    /** Seconds until another code may be requested. */
    val resendIn: Int = 0,
    /** Id of the identity provider whose sign-in is waiting in the browser. */
    val providerInProgress: String? = null,
)

sealed interface LoginEvent {
    /** Send the reader to the provider's page. */
    data class OpenBrowser(val url: String) : LoginEvent
}

/** The system browser hands the OpenID Connect redirect back through this (see OidcRedirectActivity in :app). */
object OidcRedirects {
    // A broadcast: every sign-in screen sees the redirect, only the one that is waiting for it acts.
    private val shared = MutableSharedFlow<String>(extraBufferCapacity = 4)
    val events: Flow<String> = shared.asSharedFlow()

    fun deliver(redirectUri: String) {
        shared.tryEmit(redirectUri)
    }
}

@HiltViewModel
class LoginViewModel @Inject constructor(
    private val auth: AuthRepository,
    private val appConfig: AppConfigRepository,
    private val oidc: OidcSignInClient,
    private val analytics: Analytics,
) : ViewModel() {
    private val _state = MutableStateFlow(LoginUiState())
    val state: StateFlow<LoginUiState> = _state.asStateFlow()

    private val events = Channel<LoginEvent>(Channel.BUFFERED)
    val eventFlow: Flow<LoginEvent> = events.receiveAsFlow()

    private var methodChosen = false
    private var countdown: Job? = null
    private var pendingOidc: OidcPending? = null

    init {
        analytics.track(AnalyticsEvents.LOGIN_STARTED)
        viewModelScope.launch { appConfig.refresh() }
        viewModelScope.launch {
            appConfig.config.collect { config ->
                _state.update { it.copy(config = config, method = pickMethod(it.method, config)) }
            }
        }
        viewModelScope.launch { OidcRedirects.events.collect(::onRedirect) }
    }

    /** Phone first when the server offers it; the reader's own choice sticks as long as it is still available. */
    private fun pickMethod(current: LoginMethod, config: AppConfig): LoginMethod {
        val phone = config.loginMethods.phone
        val email = config.loginMethods.password
        return when {
            methodChosen && current == LoginMethod.PHONE && phone -> LoginMethod.PHONE
            methodChosen && current == LoginMethod.EMAIL && email -> LoginMethod.EMAIL
            phone -> LoginMethod.PHONE
            else -> LoginMethod.EMAIL
        }
    }

    fun setRegistering(registering: Boolean) = _state.update { it.copy(registering = registering, error = null) }

    fun selectMethod(method: LoginMethod) {
        methodChosen = true
        _state.update { it.copy(method = method, error = null) }
    }

    fun submit(email: String, password: String, username: String) {
        if (_state.value.busy) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            runCatching {
                if (_state.value.registering) auth.register(username, email, password) else auth.login(email, password)
            }.onSuccess { succeeded("email") }
                .onFailure { e -> failed("email", e) }
        }
    }

    // ---- phone + SMS code ----

    fun requestCode(rawPhone: String) {
        if (_state.value.busy || !isValidPhone(rawPhone)) return
        val phone = normalizeDigits(rawPhone).trim()
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            runCatching { auth.requestPhoneCode(phone) }
                .onSuccess {
                    _state.update { it.copy(busy = false, phoneStep = PhoneStep.ENTER_CODE, phone = phone) }
                    startCountdown(RESEND_SECONDS)
                }
                .onFailure { e ->
                    if (e is CancellationException) throw e
                    _state.update { it.copy(busy = false, error = e) }
                }
        }
    }

    fun verifyCode(rawCode: String) {
        val code = normalizeDigits(rawCode).trim()
        if (_state.value.busy || code.length < MIN_CODE) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            runCatching { auth.verifyPhoneCode(_state.value.phone, code) }
                .onSuccess { succeeded("phone") }
                .onFailure { e -> failed("phone", e) }
        }
    }

    fun changeNumber() {
        countdown?.cancel()
        _state.update { it.copy(phoneStep = PhoneStep.ENTER_PHONE, resendIn = 0, error = null) }
    }

    private fun startCountdown(seconds: Int) {
        countdown?.cancel()
        countdown = viewModelScope.launch {
            for (left in seconds downTo 0) {
                _state.update { it.copy(resendIn = left) }
                delay(1_000)
            }
        }
    }

    // ---- a development server's sample accounts ----

    fun signInDemo(account: String) {
        if (_state.value.busy) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null, providerInProgress = "demo:$account") }
            runCatching { auth.signInDemo(account) }
                .onSuccess { succeeded("demo") }
                .onFailure { e -> failed("demo", e) }
        }
    }

    // ---- Google (Credential Manager) ----

    /** A Google sign-in to start, when the server accepts Google; each attempt gets its own nonce. */
    fun googleRequest(): GoogleSignInRequest? {
        val config = _state.value.config
        if (_state.value.busy || !config.loginMethods.oidc) return null
        val google = config.oidcProviders.firstOrNull { it.isGoogle() } ?: return null
        _state.update { it.copy(busy = true, error = null, providerInProgress = google.id) }
        return GoogleSignInRequest(google, java.util.UUID.randomUUID().toString())
    }

    fun onGoogleToken(request: GoogleSignInRequest, idToken: String?) {
        if (idToken == null) { // closed the sheet
            _state.update { it.copy(busy = false, providerInProgress = null) }
            return
        }
        viewModelScope.launch {
            runCatching { auth.signInWithIdToken(request.provider.id, idToken, request.nonce) }
                .onSuccess { succeeded("google") }
                .onFailure { e -> failed("google", e) }
        }
    }

    fun onGoogleFailed(e: Throwable) = failed("google", e)

    // ---- OpenID Connect ----

    fun signInWithProvider(provider: OidcProviderInfo) {
        if (_state.value.busy) return
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null, providerInProgress = provider.id) }
            runCatching { oidc.begin(provider) }
                .onSuccess { pending ->
                    pendingOidc = pending
                    _state.update { it.copy(busy = false) }
                    events.send(LoginEvent.OpenBrowser(pending.authorizationUrl))
                }
                .onFailure { e ->
                    if (e is CancellationException) throw e
                    _state.update { it.copy(busy = false, error = e, providerInProgress = null) }
                }
        }
    }

    private fun onRedirect(redirectUri: String) {
        val pending = pendingOidc ?: return
        pendingOidc = null
        viewModelScope.launch {
            _state.update { it.copy(busy = true, error = null) }
            runCatching {
                val idToken = oidc.finish(pending, redirectUri)
                auth.signInWithIdToken(pending.provider.id, idToken, pending.nonce)
            }.onSuccess { succeeded(pending.provider.id) }
                .onFailure { e -> failed(pending.provider.id, e) }
        }
    }

    private fun succeeded(method: String) {
        analytics.track(AnalyticsEvents.LOGIN_SUCCEEDED, props = mapOf("method" to method))
        _state.update { it.copy(busy = false, done = true, providerInProgress = null) }
    }

    private fun failed(method: String, e: Throwable) {
        if (e is CancellationException) throw e
        analytics.track(AnalyticsEvents.LOGIN_FAILED, props = mapOf("method" to method, "reason" to e.javaClass.simpleName))
        _state.update { it.copy(busy = false, error = e, providerInProgress = null) }
    }

    companion object {
        private val EmailPattern = Regex("^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$")
        const val MIN_PASSWORD = 8
        const val RESEND_SECONDS = 60
        const val MIN_CODE = 4

        fun isValid(registering: Boolean, email: String, password: String, username: String): Boolean =
            EmailPattern.matches(email.trim()) && password.length >= MIN_PASSWORD &&
                (!registering || Regex("^[a-z0-9_.]{3,20}$").matches(username.trim()))

        /** Persian and Arabic-Indic digits to ASCII, the way readers type them. */
        fun normalizeDigits(input: String): String = buildString {
            for (c in input) {
                append(
                    when (c) {
                        in '\u06F0'..'\u06F9' -> '0' + (c - '\u06F0')
                        in '\u0660'..'\u0669' -> '0' + (c - '\u0660')
                        else -> c
                    },
                )
            }
        }

        /** A plausible mobile number: 10 to 15 digits once spaces and dashes are ignored (the server normalises it). */
        fun isValidPhone(input: String): Boolean {
            val digits = normalizeDigits(input).filter { it.isDigit() }
            return digits.length in 10..15
        }
    }
}

@HiltViewModel
class ReadersOfBookViewModel @Inject constructor(
    private val social: SocialRepository,
) : ViewModel() {
    private val _readers = MutableStateFlow<Remote<List<PublicReader>>>(Remote.Loading)
    val readers: StateFlow<Remote<List<PublicReader>>> = _readers.asStateFlow()
    private var loadedFor: String? = null

    fun load(remoteBookId: String, force: Boolean = false) {
        if (!force && loadedFor == remoteBookId) return
        loadedFor = remoteBookId
        viewModelScope.launch {
            _readers.value = Remote.Loading
            _readers.value = runCatching { social.readersOfBook(remoteBookId) }.fold({ Remote.Loaded(it) }, { Remote.Failed(it) })
        }
    }
}

@HiltViewModel
internal class ReaderCoreadingViewModel @Inject constructor(
    private val social: SocialRepository,
) : ViewModel() {
    val reader = MutableStateFlow<Remote<PublicReader>>(Remote.Loading)
    val sending = MutableStateFlow(false)
    val feedback = MutableStateFlow<Remote<Unit>?>(null)

    fun load(username: String) {
        if (!sending.value) feedback.value = null
        viewModelScope.launch {
            reader.value = runCatching { social.getReader(username) }
                .fold({ Remote.Loaded(it) }, { Remote.Failed(it) })
        }
    }

    fun send(username: String, bookId: String, title: String) {
        if (sending.value) return
        sending.value = true
        viewModelScope.launch {
            try {
                social.changeCoreading(bookId, "create", null, title.take(80), 30, username)
                feedback.value = Remote.Loaded(Unit)
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (error: Exception) {
                feedback.value = Remote.Failed(error)
            } finally {
                sending.value = false
            }
        }
    }
}
