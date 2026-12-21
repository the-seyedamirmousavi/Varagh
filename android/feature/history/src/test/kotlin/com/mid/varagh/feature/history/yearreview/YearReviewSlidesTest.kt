package com.mid.varagh.feature.history.yearreview

import com.mid.varagh.core.model.ReadingTimeOfDay
import com.mid.varagh.core.model.YearInReview
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class YearReviewSlidesTest {

    private fun review(books: Int, hours: Long, month: Int? = 7) = YearInReview(
        year = 1404, booksFinished = books, readingMillis = hours * 3_600_000L, pagesRead = 300, longestStreakDays = 5,
        busiestMonth = month, busiestTimeOfDay = ReadingTimeOfDay.NIGHT, topBookTitle = "Top", topBookMillis = 3_600_000L,
        activeDays = 10, averageMillisPerActiveDay = 1_800_000L,
    )

    @Test
    fun `a real year gets six slides ending with the summary card`() {
        val slides = YearReviewSlides.of(review(books = 3, hours = 20))
        assertEquals(listOf(YearSlide.INTRO, YearSlide.TIME, YearSlide.BOOKS, YearSlide.RHYTHM, YearSlide.STREAK, YearSlide.SUMMARY), slides)
        assertTrue(slides.size in 5..7)
    }

    @Test
    fun `little data gets encouragement instead of zeros`() {
        listOf(review(books = 0, hours = 40), review(books = 2, hours = 0)).forEach {
            val slides = YearReviewSlides.of(it)
            assertEquals(listOf(YearSlide.INTRO, YearSlide.ENCOURAGE, YearSlide.SUMMARY), slides)
            assertFalse(YearSlide.TIME in slides)
        }
    }
}
