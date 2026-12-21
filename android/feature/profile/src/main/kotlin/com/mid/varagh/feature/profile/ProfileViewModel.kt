package com.mid.varagh.feature.profile

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.AvatarStore
import com.mid.varagh.core.domain.repository.ReferralRepository
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.domain.repository.UserProfileRepository
import com.mid.varagh.core.domain.usecase.ObserveReadingStatsUseCase
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumPlan
import com.mid.varagh.core.model.ReadingStats
import com.mid.varagh.core.model.UserProfile
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

data class ProfileUiState(
    val loading: Boolean = true,
    val profile: UserProfile = UserProfile.DefaultLocal,
    val stats: ReadingStats = ReadingStats.Empty,
    val auth: AuthState? = null,
)

/** Invitations on the profile: friends brought towards the next gold reward. */
data class VoicesHub(val invited: Int?, val inviteGoal: Int, val rewardDays: Int? = null)

sealed interface ProfileEvent {
    data class Failed(val error: Throwable) : ProfileEvent

    /** The membership has just started (a payment went through): celebrate. */
    data object PremiumWelcome : ProfileEvent

    /** The gateway page for a plan, to open in the browser. */
    data class OpenPayment(val url: String) : ProfileEvent
}

@HiltViewModel
class ProfileViewModel @Inject constructor(
    private val profiles: UserProfileRepository,
    private val avatars: AvatarStore,
    private val auth: AuthRepository,
    private val premium: PremiumRepository,
    private val referrals: ReferralRepository,
    private val analytics: Analytics,
    val featureFlags: FeatureFlags,
    observeStats: ObserveReadingStatsUseCase,
) : ViewModel() {

    private val events = Channel<ProfileEvent>(Channel.BUFFERED)
    val eventFlow: Flow<ProfileEvent> = events.receiveAsFlow()

    val uiState: StateFlow<ProfileUiState> = combine(
        profiles.observeProfile(),
        observeStats(),
        auth.authState,
    ) { profile, stats, authState ->
        ProfileUiState(false, profile, stats, authState)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), ProfileUiState())

    /** The membership of this installation; null until anything is known. */
    val premiumOffer: StateFlow<PremiumOffer?> = premium.offer

    private val sheet = MutableStateFlow(false)

    /** The sheet for buying the gold membership is open. */
    val purchaseSheet: StateFlow<Boolean> = sheet.asStateFlow()

    private val startingPayment = MutableStateFlow(false)
    val paymentStarting: StateFlow<Boolean> = startingPayment.asStateFlow()

    /** A payment was started: when the membership turns up (back from the gateway), say welcome. */
    private var awaitingPayment = false

    init {
        viewModelScope.launch {
            premium.offer.collect { offer ->
                if (awaitingPayment && offer?.status?.active == true) {
                    awaitingPayment = false
                    sheet.value = false
                    analytics.track(AnalyticsEvents.PREMIUM_ACTIVATED, SCREEN, mapOf("source" to "purchase"))
                    events.send(ProfileEvent.PremiumWelcome)
                }
            }
        }
    }

    private val hubState = MutableStateFlow<VoicesHub?>(null)

    /** Invitations at a glance (signed-in readers, when voices are on). */
    val hub: StateFlow<VoicesHub?> = hubState.asStateFlow()

    /** Asks the server again (each time the profile is shown: a payment or the admin may have changed it). */
    fun refreshPremium() {
        if (featureFlags.useRemoteBackend) viewModelScope.launch { premium.refresh() }
        if (featureFlags.isVoicesEnabled && uiState.value.auth is AuthState.SignedIn) {
            viewModelScope.launch {
                val referral = runCatching { referrals.state() }.getOrNull()
                hubState.value = VoicesHub(referral?.progress, referral?.every ?: 5, referral?.rewardDays)
            }
        }
    }

    fun onOpenGold() {
        sheet.value = true
        analytics.track(AnalyticsEvents.PREMIUM_SHEET_OPENED, SCREEN)
    }

    fun onGoldDismissed() {
        sheet.value = false
    }

    fun onBuy(plan: PremiumPlan, method: PaymentMethod) {
        if (startingPayment.value) return
        startingPayment.value = true
        analytics.track(AnalyticsEvents.PREMIUM_PURCHASE_STARTED, SCREEN, mapOf("plan" to plan.name, "method" to method.name.lowercase()))
        viewModelScope.launch {
            runCatching { premium.purchase(plan.id, method) }
                .onSuccess { url ->
                    awaitingPayment = true
                    events.send(ProfileEvent.OpenPayment(url))
                }
                .onFailure { events.send(ProfileEvent.Failed(it)) }
            startingPayment.value = false
        }
    }

    /** Not signed in on a build with accounts: the profile cannot be filled in until there is an account. */
    private val isGuest: Boolean get() = featureFlags.isAuthEnabled && uiState.value.auth !is AuthState.SignedIn

    fun onSaveProfile(displayName: String, username: String, bio: String) =
        saveProfile(displayName, username, bio) {}

    fun saveProfile(displayName: String, username: String, bio: String, onSaved: () -> Unit) = launchSafely {
        if (isGuest) return@launchSafely
        profiles.updateProfile {
            it.copy(
                displayName = displayName.trim().take(MAX_NAME),
                username = if (username == it.username) it.username else normalizeUsername(username),
                bio = bio.trim().take(MAX_BIO),
            )
        }
        onSaved()
    }

    fun onAvatarPicked(uri: String) = launchSafely {
        if (isGuest) return@launchSafely
        val old = uiState.value.profile.avatarPath
        val path = avatars.saveAvatar(uri)
        profiles.updateProfile { it.copy(avatarPath = path) }
        avatars.deleteAvatar(old)
    }

    private fun launchSafely(block: suspend () -> Unit) {
        viewModelScope.launch { runCatching { block() }.onFailure { events.send(ProfileEvent.Failed(it)) } }
    }

    companion object {
        private const val SCREEN = "profile"

        const val MAX_NAME = 40
        const val MAX_BIO = 160
        private val UsernameAllowed = Regex("[^a-z0-9_.]")

        /** Lower-case latin letters, digits, '_' and '.', at most 20 characters. */
        fun normalizeUsername(input: String): String =
            input.trim().removePrefix("@").lowercase().replace(UsernameAllowed, "").take(20)

        fun isValidUsername(input: String): Boolean = input.isEmpty() || normalizeUsername(input).length >= 3
    }
}
