package com.mid.varagh.feature.voices

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.ReferralRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.model.ExplorePage
import com.mid.varagh.core.model.ReferralState
import com.mid.varagh.core.model.ReportReason
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.model.VoiceComment
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.model.VoiceSearchResult
import com.mid.varagh.core.model.VoiceSummary
import com.mid.varagh.feature.voices.navigation.CreatorRoute
import com.mid.varagh.feature.voices.navigation.VoiceCategoryRoute
import com.mid.varagh.feature.voices.navigation.VoiceDetailRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/** Something a screen tells once: an error, a need to sign in, a page to open. */
sealed interface VoicesEvent {
    data class Failed(val error: Throwable) : VoicesEvent
    data object NeedSignIn : VoicesEvent
    data class OpenUrl(val url: String) : VoicesEvent
    data class Done(val message: Int) : VoicesEvent
}

/** Runs [block]; an unauthorized answer asks to sign in, anything else is reported. Cancellation passes through. */
internal suspend fun <T> Channel<VoicesEvent>.attempt(block: suspend () -> T): T? = try {
    block()
} catch (e: CancellationException) {
    throw e
} catch (e: VaraghException.Unauthorized) {
    send(VoicesEvent.NeedSignIn)
    null
} catch (e: Exception) {
    send(VoicesEvent.Failed(e))
    null
}

// ---------------------------------------------------------------- explore

data class ExploreUiState(
    val loading: Boolean = true,
    val page: ExplorePage? = null,
    val error: Throwable? = null,
    val query: String = "",
    val searching: Boolean = false,
    val result: VoiceSearchResult? = null,
)

@OptIn(FlowPreview::class)
@HiltViewModel
class ExploreViewModel @Inject constructor(
    private val voices: VoiceRepository,
    auth: AuthRepository,
    private val analytics: Analytics,
) : ViewModel() {
    private val state = MutableStateFlow(ExploreUiState())
    val uiState: StateFlow<ExploreUiState> = state.asStateFlow()
    val signedIn: StateFlow<Boolean> = auth.authState.map { it is AuthState.SignedIn }.stateIn(viewModelScope, SharingStarted.Eagerly, false)
    private val queries = MutableStateFlow("")
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    init {
        refresh()
        viewModelScope.launch {
            queries.drop(1).debounce(350).collect { q ->
                if (q.trim().length < 2) {
                    state.update { it.copy(result = null, searching = false) }
                    return@collect
                }
                state.update { it.copy(searching = true) }
                val result = runCatching { voices.search(q.trim()) }.getOrNull()
                state.update { it.copy(result = result, searching = false) }
                analytics.track("voices_search", "voices", mapOf("query" to q.trim()))
            }
        }
    }

    fun refresh() {
        viewModelScope.launch {
            state.update { it.copy(loading = it.page == null, error = null) }
            runCatching { voices.explore() }
                .onSuccess { page -> state.update { it.copy(loading = false, page = page) } }
                .onFailure { e -> if (e is CancellationException) throw e else state.update { it.copy(loading = false, error = e) } }
        }
    }

    fun onQuery(q: String) {
        state.update { it.copy(query = q) }
        queries.value = q
    }

    fun follow(userId: String) {
        viewModelScope.launch {
            events.attempt { voices.follow(userId) } ?: return@launch
            state.update { s -> s.copy(page = s.page?.copy(creators = s.page.creators.filterNot { it.creator.id == userId })) }
            events.send(VoicesEvent.Done(R.string.voices_followed))
        }
    }
}

// ---------------------------------------------------------------- one category

data class ListUiState(val loading: Boolean = true, val works: List<VoiceSummary> = emptyList(), val error: Throwable? = null, val category: VoiceCategory? = null)

@HiltViewModel
class VoiceCategoryViewModel @Inject constructor(savedState: SavedStateHandle, private val voices: VoiceRepository) : ViewModel() {
    val slug: String = savedState.toRoute<VoiceCategoryRoute>().slug
    private val state = MutableStateFlow(ListUiState())
    val uiState: StateFlow<ListUiState> = state.asStateFlow()

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            state.update { it.copy(loading = true, error = null) }
            runCatching { voices.category(slug) to voices.categories().firstOrNull { it.slug == slug } }
                .onSuccess { (works, category) -> state.update { it.copy(loading = false, works = works, category = category) } }
                .onFailure { e -> if (e is CancellationException) throw e else state.update { it.copy(loading = false, error = e) } }
        }
    }
}

// ---------------------------------------------------------------- a recording's page

data class VoiceDetailUiState(
    val loading: Boolean = true,
    val detail: VoiceDetail? = null,
    val comments: List<VoiceComment> = emptyList(),
    val error: Throwable? = null,
    val busy: Boolean = false,
    val suggestions: List<VoiceSummary> = emptyList(),
)

@HiltViewModel
class VoiceDetailViewModel @Inject constructor(
    savedState: SavedStateHandle,
    private val voices: VoiceRepository,
    private val analytics: Analytics,
) : ViewModel() {
    val id: String = savedState.toRoute<VoiceDetailRoute>().id
    private val state = MutableStateFlow(VoiceDetailUiState())
    val uiState: StateFlow<VoiceDetailUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    init {
        load()
        analytics.track("voice_view", "voice", mapOf("id" to id))
    }

    fun load() {
        viewModelScope.launch {
            state.update { it.copy(loading = it.detail == null, error = null) }
            runCatching { voices.detail(id) }
                .onSuccess { d ->
                    state.update { it.copy(loading = false, detail = d) }
                    if (state.value.suggestions.isEmpty()) launch { loadSuggestions(d.summary) }
                }
                .onFailure { e -> if (e is CancellationException) throw e else state.update { it.copy(loading = false, error = e) } }
            runCatching { voices.comments(id) }.onSuccess { c -> state.update { it.copy(comments = c) } }
        }
    }

    private suspend fun loadSuggestions(current: VoiceSummary) {
        val related = runCatching { voices.category(current.category) }.getOrElse {
            if (it is CancellationException) throw it
            emptyList()
        }
        val discovery = runCatching { voices.explore() }.getOrElse {
            if (it is CancellationException) throw it
            null
        }
        val candidates = (related + discovery.orEmptySuggestions())
            .filter { it.id != current.id }
            .distinctBy { it.id }
            .sortedWith(compareByDescending<VoiceSummary> { it.category == current.category }
                .thenByDescending { it.language.equals(current.language, ignoreCase = true) })
            .take(8)
        state.update { it.copy(suggestions = candidates) }
    }

    private fun ExplorePage?.orEmptySuggestions(): List<VoiceSummary> =
        if (this == null) emptyList() else forYou + trending + topRated + newVoices

    /** The heart: shown at once, put right if the server says otherwise. */
    fun toggleLike() {
        val d = state.value.detail ?: return
        if (d.mine) return
        val want = !d.likedByMe
        state.update { s -> s.copy(detail = s.detail?.copy(likedByMe = want, likeCount = (d.likeCount + if (want) 1 else -1).coerceAtLeast(0))) }
        analytics.track(if (want) "voice_like" else "voice_unlike", "voice", mapOf("id" to id))
        viewModelScope.launch {
            val result = events.attempt { voices.setLiked(id, want) }
            state.update { s -> s.copy(detail = s.detail?.copy(likedByMe = result?.liked ?: d.likedByMe, likeCount = result?.likeCount ?: d.likeCount)) }
        }
    }

    fun review(stars: Int, body: String) = busy {
        events.attempt { voices.comment(id, body.trim(), stars = stars) } ?: return@busy
        events.send(VoicesEvent.Done(R.string.voices_review_saved))
        load()
    }

    fun reply(parentId: String, body: String) = busy {
        events.attempt { voices.comment(id, body.trim(), parentId = parentId) } ?: return@busy
        load()
    }

    fun deleteComment(commentId: String) = busy {
        events.attempt { voices.deleteComment(id, commentId) } ?: return@busy
        load()
    }

    fun report(targetType: String, targetId: String, reason: ReportReason, details: String?) = busy {
        events.attempt { voices.report(targetType, targetId, reason, details?.takeIf { it.isNotBlank() }) } ?: return@busy
        events.send(VoicesEvent.Done(R.string.voices_reported))
    }

    private fun busy(block: suspend () -> Unit) {
        if (state.value.busy) return
        viewModelScope.launch {
            state.update { it.copy(busy = true) }
            try {
                block()
            } finally {
                state.update { it.copy(busy = false) }
            }
        }
    }
}

// ---------------------------------------------------------------- a creator's page

data class CreatorUiState(val loading: Boolean = true, val profile: CreatorProfile? = null, val error: Throwable? = null, val busy: Boolean = false)

@HiltViewModel
class CreatorViewModel @Inject constructor(savedState: SavedStateHandle, private val voices: VoiceRepository) : ViewModel() {
    private val username: String = savedState.toRoute<CreatorRoute>().username
    private val state = MutableStateFlow(CreatorUiState())
    val uiState: StateFlow<CreatorUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            runCatching { voices.creator(username) }
                .onSuccess { p -> state.update { it.copy(loading = false, profile = p, error = null) } }
                .onFailure { e -> if (e is CancellationException) throw e else state.update { it.copy(loading = false, error = e) } }
        }
    }

    fun toggleFollow() {
        val profile = state.value.profile ?: return
        if (state.value.busy) return
        viewModelScope.launch {
            state.update { it.copy(busy = true) }
            val following = profile.followedByMe == true
            events.attempt { if (following) voices.unfollow(profile.creator.id) else voices.follow(profile.creator.id) }?.let {
                state.update { s ->
                    s.copy(profile = profile.copy(followedByMe = !following, followers = profile.followers + if (following) -1 else 1))
                }
            }
            state.update { it.copy(busy = false) }
        }
    }
}

// ---------------------------------------------------------------- invitations

data class ReferralUiState(
    val loading: Boolean = true,
    val referral: ReferralState? = null,
    val error: Throwable? = null,
    val busy: Boolean = false,
    val code: String = "",
)

@HiltViewModel
class ReferralViewModel @Inject constructor(private val referrals: ReferralRepository, private val analytics: Analytics) : ViewModel() {
    private val state = MutableStateFlow(ReferralUiState())
    val uiState: StateFlow<ReferralUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    fun refresh() {
        viewModelScope.launch {
            state.update { it.copy(loading = it.referral == null, error = null) }
            try {
                val r = referrals.state()
                state.update { it.copy(loading = false, referral = r) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Unauthorized) {
                // the page says an account is needed and offers «ورود»; it opens only when the reader taps it
                state.update { it.copy(loading = false, error = e) }
            } catch (e: Exception) {
                state.update { it.copy(loading = false, error = e) }
            }
        }
    }

    fun onCode(code: String) = state.update { it.copy(code = code.uppercase().filter { c -> c.isLetterOrDigit() }.take(12)) }

    /** The new reader enters the friend's code. */
    fun redeem() {
        val code = state.value.code
        if (code.length < 4 || state.value.busy) return
        viewModelScope.launch {
            state.update { it.copy(busy = true) }
            events.attempt { referrals.redeem(code) }?.let { r ->
                state.update { it.copy(referral = r, code = "") }
                analytics.track("referral_redeemed", "referral")
                events.send(VoicesEvent.Done(R.string.referral_redeemed))
            }
            state.update { it.copy(busy = false) }
        }
    }

    fun shared() = analytics.track("referral_shared", "referral")
}
