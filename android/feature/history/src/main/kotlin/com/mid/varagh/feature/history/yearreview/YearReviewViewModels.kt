package com.mid.varagh.feature.history.yearreview

import android.net.Uri
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.usecase.GetYearInReviewUseCase
import com.mid.varagh.core.domain.usecase.GetYearReviewOfferUseCase
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.YearInReview
import com.mid.varagh.core.sharing.ShareCard
import com.mid.varagh.core.sharing.ShareCardRenderer
import com.mid.varagh.core.sharing.ShareFooter
import com.mid.varagh.core.sharing.ShareFormat
import com.mid.varagh.feature.history.navigation.YearReviewRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import com.mid.varagh.core.domain.repository.PremiumRepository
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.SharingStarted
import javax.inject.Inject

/** The slides of the year in review, in order. */
enum class YearSlide { INTRO, TIME, BOOKS, RHYTHM, STREAK, ENCOURAGE, SUMMARY }

object YearReviewSlides {
    /** 6 slides for a real year; with little data (no finished book or under an hour) a kind word instead of zeros. */
    fun of(review: YearInReview): List<YearSlide> = if (review.isLowData) {
        listOf(YearSlide.INTRO, YearSlide.ENCOURAGE, YearSlide.SUMMARY)
    } else {
        listOfNotNull(
            YearSlide.INTRO,
            YearSlide.TIME,
            YearSlide.BOOKS,
            YearSlide.RHYTHM.takeIf { review.busiestMonth != null },
            YearSlide.STREAK,
            YearSlide.SUMMARY,
        )
    }
}

data class YearReviewUiState(val loading: Boolean = true, val review: YearInReview? = null, val slides: List<YearSlide> = emptyList())

@HiltViewModel
class YearReviewViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val yearInReview: GetYearInReviewUseCase,
    private val renderer: ShareCardRenderer,
    private val analytics: Analytics,
    premium: PremiumRepository,
    val featureFlags: FeatureFlags,
) : ViewModel() {

    private val route = savedStateHandle.toRoute<YearReviewRoute>()
    val year: Int = route.year

    private val state = MutableStateFlow(YearReviewUiState())
    val uiState: StateFlow<YearReviewUiState> = state.asStateFlow()

    /** A gold member's year (and its card) is told in gold. */
    val gold: StateFlow<Boolean> = premium.offer.map { it?.status?.active == true }
        .stateIn(viewModelScope, SharingStarted.Eagerly, premium.offer.value?.status?.active == true)

    private var completed = false

    init {
        analytics.track(AnalyticsEvents.YEAR_REVIEW_OPENED, SCREEN, mapOf("year" to year, "source" to route.source))
        viewModelScope.launch {
            val review = yearInReview(year)
            state.value = YearReviewUiState(false, review, YearReviewSlides.of(review))
        }
    }

    fun onSlideShown(index: Int) {
        val slides = state.value.slides
        if (!completed && slides.isNotEmpty() && index == slides.lastIndex) {
            completed = true
            analytics.track(AnalyticsEvents.YEAR_REVIEW_COMPLETED, SCREEN, mapOf("year" to year, "slides" to slides.size, "low_data" to state.value.review?.isLowData))
        }
    }

    suspend fun renderSummary(card: ShareCard.YearSummary, footer: ShareFooter): Uri {
        val uri = renderer.render(card, ShareFormat.Story, footer)
        analytics.track(AnalyticsEvents.SHARE_CARD_SHOWN, SCREEN, mapOf("type" to card.type, "format" to ShareFormat.Story.key))
        return uri
    }

    fun onShared(target: String) =
        analytics.track(AnalyticsEvents.SHARE_CARD_SHARED, SCREEN, mapOf("type" to "year", "format" to ShareFormat.Story.key, "target" to target))

    private companion object {
        const val SCREEN = "year_review"
    }
}

data class YearArchiveUiState(val loading: Boolean = true, val years: List<Int> = emptyList(), val currentYear: Int? = null)

/** «گزارش سال‌های قبل»: every Solar Hijri year with some reading in it. */
@HiltViewModel
class YearArchiveViewModel @Inject constructor(
    private val yearInReview: GetYearInReviewUseCase,
    private val offer: GetYearReviewOfferUseCase,
) : ViewModel() {
    private val state = MutableStateFlow(YearArchiveUiState())
    val uiState: StateFlow<YearArchiveUiState> = state.asStateFlow()

    init {
        viewModelScope.launch {
            state.value = YearArchiveUiState(false, yearInReview.yearsWithData().sortedDescending(), offer.currentYear())
        }
    }
}
