package com.mid.varagh.feature.history.yearreview

import android.graphics.Bitmap
import android.net.Uri
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.ReadingTimeOfDay
import com.mid.varagh.core.model.YearInReview
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/** A gold member's year in review is told in gold, with the member badge on the first slide. */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class YearReviewGoldTest {

    @get:Rule
    val rule = createComposeRule()

    private val review = YearInReview(
        year = 1404, booksFinished = 14, readingMillis = 96 * 3_600_000L, pagesRead = 4_210, longestStreakDays = 23,
        busiestMonth = 7, busiestTimeOfDay = ReadingTimeOfDay.NIGHT, topBookTitle = "صد سال تنهایی", topBookMillis = 9 * 3_600_000L,
        activeDays = 120, averageMillisPerActiveDay = 2_880_000L,
    )

    private fun show(gold: Boolean) {
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                YearReviewScreen(
                    review = review, slides = YearReviewSlides.of(review), onSlideShown = {}, onClose = {},
                    renderSummary = { Uri.EMPTY }, facebookAppId = "", onShared = {}, gold = gold,
                )
            } }
        }
    }

    @Test
    fun aGoldMemberSeesTheBadge() {
        show(gold = true)
        rule.onNodeWithTag("year_gold_badge").assertExists()
    }

    @Test
    fun othersDoNot() {
        show(gold = false)
        rule.onNodeWithTag("year_gold_badge").assertDoesNotExist()
    }

    @Test
    fun writeScreenshot() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        show(gold = true)
        rule.mainClock.advanceTimeBy(1_000)
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "year-review-gold.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }
}
