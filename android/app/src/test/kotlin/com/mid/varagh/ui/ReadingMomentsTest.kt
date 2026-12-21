package com.mid.varagh.ui

import com.mid.varagh.core.model.FinishedBookSummary
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ReadingMomentsTest {

    private val finished = Celebration.Finished(FinishedBookSummary(1, "Book", null, null, days = 3, readingMillis = 3_600_000, finishedAt = 0))

    @Test
    fun `nothing is shown over the reader, celebrations come first afterwards`() {
        val moments = ReadingMoments()
        moments.onReaderVisible(true)
        moments.onSession(5 * 60_000L)
        moments.onCelebration(finished)
        assertNull(moments.nextCelebration())
        assertNull(moments.nextNudge())

        moments.onReaderVisible(false)
        assertEquals(finished, moments.nextCelebration())
        assertEquals(ReadingMoments.TRIGGER_READING, moments.nextNudge())
        assertNull(moments.nextNudge())
    }

    @Test
    fun `a short session does not suggest anything`() {
        val moments = ReadingMoments()
        moments.onSession(119_000L)
        assertNull(moments.nextNudge())
    }

    @Test
    fun `closing a book opened from another app asks about next time`() {
        val moments = ReadingMoments()
        moments.onExternalBook(7)
        moments.onReaderVisible(true)
        moments.onSession(30_000L)
        moments.onReaderVisible(false)
        assertEquals(ReadingMoments.TRIGGER_EXTERNAL, moments.nextNudge())
        // the next book, from the library, is an ordinary one
        moments.onReaderVisible(true)
        moments.onReaderVisible(false)
        assertNull(moments.nextNudge())
    }

    @Test
    fun `the same celebration is queued once`() {
        val moments = ReadingMoments()
        moments.onCelebration(Celebration.Streak(7))
        moments.onCelebration(Celebration.Streak(7))
        assertEquals(Celebration.Streak(7), moments.nextCelebration())
        assertNull(moments.nextCelebration())
    }
}
