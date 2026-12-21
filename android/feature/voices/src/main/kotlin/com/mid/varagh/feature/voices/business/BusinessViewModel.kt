package com.mid.varagh.feature.voices.business

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.BusinessRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.model.BusinessDraft
import com.mid.varagh.core.model.BusinessKind
import com.mid.varagh.core.model.BusinessProfile
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.VoicesEvent
import com.mid.varagh.feature.voices.attempt
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/** What the creator is typing about themselves (their page). */
data class BusinessForm(
    val kind: BusinessKind = BusinessKind.NARRATOR,
    val brandName: String = "",
    val headline: String = "",
    val about: String = "",
    val categories: List<String> = emptyList(),
    val city: String = "",
    val website: String = "",
    val instagram: String = "",
    val telegram: String = "",
    val contactEmail: String = "",
    val youtube: String = "",
    val dirty: Boolean = false,
) {
    companion object {
        fun of(b: BusinessProfile) = BusinessForm(
            b.kind, b.brandName, b.headline, b.about, b.categories, b.city, b.website, b.instagram, b.telegram, b.contactEmail, b.youtube,
        )
    }
}

data class BusinessUiState(
    val loading: Boolean = true,
    val profile: BusinessProfile? = null,
    val form: BusinessForm = BusinessForm(),
    val categories: List<VoiceCategory> = emptyList(),
    val error: Throwable? = null,
    val busy: Boolean = false,
)

@HiltViewModel
class BusinessViewModel @Inject constructor(
    private val business: BusinessRepository,
    private val voices: VoiceRepository,
    private val analytics: Analytics,
) : ViewModel() {
    private val state = MutableStateFlow(BusinessUiState())
    val uiState: StateFlow<BusinessUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    fun refresh() {
        viewModelScope.launch {
            state.update { it.copy(loading = it.profile == null, error = null) }
            try {
                val b = business.refresh()
                val categories = runCatching { voices.categories() }.getOrDefault(state.value.categories)
                state.update { s -> s.copy(loading = false, profile = b, categories = categories, form = if (s.form.dirty) s.form else BusinessForm.of(b)) }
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

    fun setEnabled(enabled: Boolean) = busy {
        events.attempt { business.setEnabled(enabled) }?.let { b ->
            state.update { it.copy(profile = b, form = BusinessForm.of(b)) }
            analytics.track(if (enabled) "business_enabled" else "business_disabled", "business")
            events.send(VoicesEvent.Done(if (enabled) R.string.business_enabled else R.string.business_disabled))
        }
    }

    fun edit(transform: (BusinessForm) -> BusinessForm) = state.update { it.copy(form = transform(it.form).copy(dirty = true)) }

    fun save() = busy {
        val f = state.value.form
        val b = events.attempt {
            business.update(
                BusinessDraft(
                    kind = f.kind, brandName = f.brandName, headline = f.headline, about = f.about, categories = f.categories, city = f.city,
                    website = f.website, instagram = f.instagram, telegram = f.telegram, youtube = f.youtube, contactEmail = f.contactEmail,
                ),
            )
        } ?: return@busy
        state.update { it.copy(profile = b, form = BusinessForm.of(b)) }
        analytics.track("business_saved", "business", mapOf("completeness" to b.completeness))
        events.send(VoicesEvent.Done(R.string.business_saved))
    }

    /** Money matters are only on the website: asks for a one-time link and opens it in the browser, signed in. */
    fun openDashboard() = busy {
        events.attempt { business.dashboardLink() }?.let {
            analytics.track("business_website_opened", "business")
            events.send(VoicesEvent.OpenUrl(it))
        }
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
