package com.mid.varagh.ui

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.PremiumSource
import com.mid.varagh.core.model.PremiumStatus
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * The welcome gift ("the first installs get months of gold"): the server gives it the moment a new installation first
 * talks to it, so the app asks for the membership at start and, the first time it sees a gift, says so in a gold window.
 */
@HiltViewModel
class GoldGiftViewModel @Inject constructor(
    private val premium: PremiumRepository,
    private val analytics: Analytics,
    flags: FeatureFlags,
) : ViewModel() {

    private val state = MutableStateFlow<PremiumStatus?>(null)

    /** The gift to celebrate now; null when there is nothing (new) to say. */
    val gift: StateFlow<PremiumStatus?> = state.asStateFlow()

    init {
        if (flags.useRemoteBackend) {
            viewModelScope.launch { premium.refresh() }
            viewModelScope.launch {
                premium.offer.collect { offer ->
                    val status = offer?.status ?: return@collect
                    val since = status.since ?: return@collect
                    if (status.active && status.source == PremiumSource.GIFT && !premium.giftCelebrated(since)) state.value = status
                }
            }
        }
    }

    fun onDismissed() {
        val since = state.value?.since ?: return
        state.value = null
        analytics.track(AnalyticsEvents.PREMIUM_ACTIVATED, "app", mapOf("source" to "gift"))
        viewModelScope.launch { premium.markGiftCelebrated(since) }
    }
}
