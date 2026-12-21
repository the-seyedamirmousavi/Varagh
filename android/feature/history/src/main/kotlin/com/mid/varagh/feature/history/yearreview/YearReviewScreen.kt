package com.mid.varagh.feature.history.yearreview

import android.content.Context
import android.net.Uri
import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.scaleIn
import androidx.compose.animation.togetherWith
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import com.mid.varagh.core.designsystem.theme.GoldColors
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghDateFormatter
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.formatYear
import com.mid.varagh.core.designsystem.component.rememberDateFormatter
import com.mid.varagh.core.designsystem.theme.BrandColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.ReadingTimeOfDay
import com.mid.varagh.core.model.YearInReview
import com.mid.varagh.core.sharing.ShareCard
import com.mid.varagh.core.sharing.ShareTarget
import com.mid.varagh.core.sharing.ShareTargets
import com.mid.varagh.core.sharing.rememberShareFooter
import com.mid.varagh.feature.history.R
import kotlinx.coroutines.launch
import java.util.Locale
import kotlin.math.abs
import com.mid.varagh.core.sharing.R as SharingR

/** «سالِ ورقیِ من»: story-style slides. Tap moves on, a swipe in any direction closes. */
@Composable
internal fun YearReviewScreenRoute(onClose: () -> Unit, viewModel: YearReviewViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val footer = rememberShareFooter(viewModel.featureFlags.shareLink)
    val review = state.review
    if (state.loading || review == null) {
        Box(Modifier.fillMaxSize().background(Color(BrandColors.NightCanvas)), contentAlignment = Alignment.Center) {
            CircularProgressIndicator(color = Color(BrandColors.GreenOnDark))
        }
        return
    }
    val gold by viewModel.gold.collectAsStateWithLifecycle()
    YearReviewScreen(
        review = review,
        slides = state.slides,
        gold = gold,
        onSlideShown = viewModel::onSlideShown,
        onClose = onClose,
        renderSummary = { card -> viewModel.renderSummary(card, footer) },
        facebookAppId = viewModel.featureFlags.facebookAppId,
        onShared = viewModel::onShared,
    )
}

@Composable
internal fun YearReviewScreen(
    review: YearInReview,
    slides: List<YearSlide>,
    onSlideShown: (Int) -> Unit,
    onClose: () -> Unit,
    renderSummary: suspend (ShareCard.YearSummary) -> Uri,
    facebookAppId: String,
    onShared: (String) -> Unit,
    gold: Boolean = false,
) {
    CompositionLocalProvider(LocalGold provides gold) {
        Slides(review, slides, onSlideShown, onClose, renderSummary, facebookAppId, onShared)
    }
}

/** A gold member's year is told in gold: charcoal and gold slides, gold numbers, a member badge on the first one. */
private val LocalGold = staticCompositionLocalOf { false }

@Composable
private fun Slides(
    review: YearInReview,
    slides: List<YearSlide>,
    onSlideShown: (Int) -> Unit,
    onClose: () -> Unit,
    renderSummary: suspend (ShareCard.YearSummary) -> Uri,
    facebookAppId: String,
    onShared: (String) -> Unit,
) {
    val gold = LocalGold.current
    var index by rememberSaveable { mutableStateOf(0) }
    LaunchedEffect(index) { onSlideShown(index) }
    val exitDistance = with(LocalDensity.current) { 96.dp.toPx() }
    val slide = slides.getOrElse(index) { YearSlide.SUMMARY }
    Box(
        Modifier
            .fillMaxSize()
            .then(if (gold) Modifier.background(GoldColors.night) else Modifier.background(Color(backgroundOf(slide))))
            .pointerInput(slides.size) {
                detectTapGestures { if (index < slides.lastIndex) index++ }
            }
            .pointerInput(Unit) {
                var dragged = 0f
                detectDragGestures(
                    onDragStart = { dragged = 0f },
                    onDragEnd = { if (dragged > exitDistance) onClose() },
                ) { _, amount -> dragged += abs(amount.x) + abs(amount.y) }
            }
            .testTag("year_review"),
    ) {
        Column(Modifier.fillMaxSize().safeDrawingPadding().padding(VaraghSpacing.ScreenGutter)) {
            SlideProgress(count = slides.size, current = index)
            AnimatedContent(
                targetState = slide,
                transitionSpec = { (fadeIn(tween(320)) + scaleIn(tween(320), initialScale = 0.94f)) togetherWith fadeOut(tween(160)) },
                modifier = Modifier.weight(1f),
                label = "slide",
            ) { current ->
                SlideContent(current, review, renderSummary, facebookAppId, onShared, onClose)
            }
            if (slide != YearSlide.SUMMARY) {
                Text(
                    stringResource(R.string.year_review_tap_hint),
                    color = Color(BrandColors.NightSlate),
                    style = MaterialTheme.typography.bodySmall,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        }
    }
}

@Composable
private fun SlideProgress(count: Int, current: Int) {
    Row(Modifier.fillMaxWidth().padding(bottom = VaraghSpacing.Large), horizontalArrangement = Arrangement.spacedBy(4.dp)) {
        repeat(count) { i ->
            Box(
                Modifier
                    .weight(1f)
                    .height(4.dp)
                    .clip(RoundedCornerShape(2.dp))
                    .background(
                        when {
                            LocalGold.current -> if (i <= current) GoldColors.Gold else GoldColors.NightSoft
                            else -> Color(if (i <= current) BrandColors.Snow else BrandColors.NightField)
                        },
                    ),
            )
        }
    }
}

@Composable
private fun SlideContent(
    slide: YearSlide,
    review: YearInReview,
    renderSummary: suspend (ShareCard.YearSummary) -> Uri,
    facebookAppId: String,
    onShared: (String) -> Unit,
    onClose: () -> Unit,
) {
    val locale = currentLocale()
    val context = LocalContext.current
    val dates = rememberDateFormatter()
    val year = formatYear(review.year, locale)
    when (slide) {
        YearSlide.INTRO -> BigSlide(
            eyebrow = stringResource(R.string.year_review_intro_eyebrow),
            big = year,
            body = stringResource(R.string.year_review_intro_body),
            badge = LocalGold.current,
        )
        YearSlide.TIME -> BigSlide(
            eyebrow = stringResource(R.string.year_review_time_eyebrow),
            big = duration(context, review.readingMillis, locale),
            body = stringResource(
                R.string.year_review_time_body,
                formatNumber(review.pagesRead.toLong(), locale),
                formatNumber(review.activeDays.toLong(), locale),
            ),
        )
        YearSlide.BOOKS -> BigSlide(
            eyebrow = stringResource(R.string.year_review_books_eyebrow),
            big = formatNumber(review.booksFinished.toLong(), locale),
            body = review.topBookTitle?.let { stringResource(R.string.year_review_top_book, it, duration(context, review.topBookMillis, locale)) }
                ?: stringResource(R.string.year_review_books_body),
        )
        YearSlide.RHYTHM -> BigSlide(
            eyebrow = stringResource(R.string.year_review_month_eyebrow),
            big = review.busiestMonth?.let(dates::solarMonthName).orEmpty(),
            body = review.busiestTimeOfDay?.let { stringResource(R.string.year_review_time_of_day, timeOfDay(context, it)) }.orEmpty(),
        )
        YearSlide.STREAK -> BigSlide(
            eyebrow = stringResource(R.string.year_review_streak_eyebrow),
            big = formatNumber(review.longestStreakDays.toLong(), locale),
            body = stringResource(R.string.year_review_streak_body, duration(context, review.averageMillisPerActiveDay, locale)),
        )
        YearSlide.ENCOURAGE -> BigSlide(
            eyebrow = stringResource(R.string.year_review_low_eyebrow),
            big = "🌱",
            body = if (review.readingMillis >= MINUTE) {
                stringResource(R.string.year_review_low_body, duration(context, review.readingMillis, locale))
            } else {
                stringResource(R.string.year_review_low_body_empty)
            },
        )
        YearSlide.SUMMARY -> SummarySlide(yearSummaryCard(context, review, locale, dates), renderSummary, facebookAppId, onShared, onClose)
    }
}

@Composable
private fun BigSlide(eyebrow: String, big: String, body: String, badge: Boolean = false) {
    val gold = LocalGold.current
    Column(
        Modifier.fillMaxSize(),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large, Alignment.CenterVertically),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        if (badge) {
            Text(
                "✦  " + stringResource(SharingR.string.share_gold_member) + "  ✦",
                color = GoldColors.Night,
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Bold,
                modifier = Modifier
                    .clip(RoundedCornerShape(50))
                    .background(GoldColors.gold)
                    .padding(horizontal = 18.dp, vertical = 6.dp)
                    .testTag("year_gold_badge"),
            )
        }
        Text(eyebrow, color = if (gold) GoldColors.GoldLight else Color(BrandColors.GreenOnDark), style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center)
        Text(
            big,
            color = Color(BrandColors.NightText),
            style = if (gold) MaterialTheme.typography.displayLarge.copy(brush = GoldColors.gold) else MaterialTheme.typography.displayLarge,
            fontWeight = FontWeight.Bold,
            textAlign = TextAlign.Center,
        )
        if (body.isNotBlank()) {
            Text(body, color = Color(BrandColors.NightText), style = MaterialTheme.typography.titleMedium, textAlign = TextAlign.Center)
        }
    }
}

@Composable
private fun SummarySlide(
    card: ShareCard.YearSummary,
    renderSummary: suspend (ShareCard.YearSummary) -> Uri,
    facebookAppId: String,
    onShared: (String) -> Unit,
    onClose: () -> Unit,
) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val chooser = stringResource(SharingR.string.share_chooser_title)
    val savedText = stringResource(SharingR.string.share_saved_to_gallery)
    val failedText = stringResource(SharingR.string.share_save_failed)
    var image by remember { mutableStateOf<Uri?>(null) }
    var message by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(card) { image = renderSummary(card) }
    Column(
        Modifier.fillMaxSize(),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Box(
            Modifier
                .weight(1f)
                .aspectRatio(9f / 16f)
                .clip(RoundedCornerShape(16.dp))
                .background(Color(BrandColors.NightCard)),
            contentAlignment = Alignment.Center,
        ) {
            val current = image
            if (current == null) CircularProgressIndicator(color = if (LocalGold.current) GoldColors.Gold else Color(BrandColors.GreenOnDark))
            else AsyncImage(model = current, contentDescription = stringResource(SharingR.string.share_preview), modifier = Modifier.fillMaxSize())
        }
        message?.let { Text(it, color = if (LocalGold.current) GoldColors.GoldLight else Color(BrandColors.GreenOnDark), style = MaterialTheme.typography.bodyMedium) }
        val uri = image
        StoryButton(stringResource(SharingR.string.share_to_instagram_story), enabled = uri != null, primary = true) {
            if (uri == null) return@StoryButton
            if (ShareTargets.toInstagramStory(context, uri, facebookAppId)) onShared(ShareTarget.Instagram.key)
            else {
                ShareTargets.share(context, uri, chooser)
                onShared(ShareTarget.Share.key)
            }
        }
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            StoryButton(stringResource(SharingR.string.share_other_apps), enabled = uri != null) {
                if (uri == null) return@StoryButton
                ShareTargets.share(context, uri, chooser)
                onShared(ShareTarget.Share.key)
            }
            if (ShareTargets.canSaveToGallery) {
                StoryButton(stringResource(SharingR.string.share_save_to_gallery), enabled = uri != null) {
                    if (uri == null) return@StoryButton
                    scope.launch {
                        val ok = ShareTargets.saveToGallery(context, uri, "varagh-year-${System.currentTimeMillis()}.png")
                        message = if (ok) savedText else failedText
                        if (ok) onShared(ShareTarget.Gallery.key)
                    }
                }
            }
        }
        StoryButton(stringResource(R.string.year_review_close), enabled = true, onClick = onClose)
    }
}

@Composable
private fun StoryButton(text: String, enabled: Boolean, primary: Boolean = false, onClick: () -> Unit) {
    val gold = LocalGold.current
    TextButton(
        onClick = onClick,
        enabled = enabled,
        modifier = Modifier
            .clip(RoundedCornerShape(50))
            .then(
                when {
                    gold && primary -> Modifier.background(GoldColors.gold)
                    gold -> Modifier.background(GoldColors.NightSoft)
                    else -> Modifier.background(Color(if (primary) BrandColors.Snow else BrandColors.NightField))
                },
            ),
    ) {
        Text(
            text,
            color = when {
                gold && primary -> GoldColors.Night
                primary -> Color(BrandColors.Charcoal)
                else -> Color(BrandColors.NightText)
            },
            style = MaterialTheme.typography.titleSmall,
        )
    }
}

/** The 9:16 card on the last slide. With little data it carries a kind word instead of zeros. */
internal fun yearSummaryCard(context: Context, review: YearInReview, locale: Locale, dates: VaraghDateFormatter): ShareCard.YearSummary {
    val eyebrow = context.getString(R.string.year_card_eyebrow, formatYear(review.year, locale))
    if (review.isLowData) {
        val stats = buildList {
            if (review.readingMillis >= MINUTE) add(duration(context, review.readingMillis, locale) to context.getString(R.string.year_card_reading))
            if (review.pagesRead > 0) add(formatNumber(review.pagesRead.toLong(), locale) to context.getString(R.string.year_card_pages))
        }
        return ShareCard.YearSummary(eyebrow, stats, context.getString(R.string.year_card_low_highlight))
    }
    val stats = listOf(
        formatNumber(review.booksFinished.toLong(), locale) to context.getString(R.string.year_card_books),
        formatNumber(review.readingMillis / HOUR, locale) to context.getString(R.string.year_card_hours),
        formatNumber(review.pagesRead.toLong(), locale) to context.getString(R.string.year_card_pages),
        formatNumber(review.longestStreakDays.toLong(), locale) to context.getString(R.string.year_card_streak),
    )
    val highlight = review.topBookTitle?.let { context.getString(R.string.year_card_top_book, it) }
        ?: review.busiestMonth?.let { context.getString(R.string.year_card_busiest_month, dates.solarMonthName(it)) }
    return ShareCard.YearSummary(eyebrow, stats, highlight)
}

private fun duration(context: Context, millis: Long, locale: Locale): String = if (millis >= HOUR) {
    context.getString(R.string.year_hours, formatNumber(millis / HOUR, locale))
} else {
    context.getString(R.string.year_minutes, formatNumber((millis / MINUTE).coerceAtLeast(0), locale))
}

private fun timeOfDay(context: Context, value: ReadingTimeOfDay): String = context.getString(
    when (value) {
        ReadingTimeOfDay.MORNING -> R.string.year_tod_morning
        ReadingTimeOfDay.NOON -> R.string.year_tod_noon
        ReadingTimeOfDay.AFTERNOON -> R.string.year_tod_afternoon
        ReadingTimeOfDay.NIGHT -> R.string.year_tod_night
    },
)

private fun backgroundOf(slide: YearSlide): Int = when (slide) {
    YearSlide.INTRO, YearSlide.SUMMARY -> BrandColors.NightCanvas
    YearSlide.TIME, YearSlide.STREAK -> BrandColors.NightCard
    else -> BrandColors.Charcoal
}

private const val MINUTE = 60_000L
private const val HOUR = 60 * MINUTE
