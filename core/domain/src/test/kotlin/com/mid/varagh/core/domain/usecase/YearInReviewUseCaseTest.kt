package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.nudge.SolarCalendar
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.ReadingSession
import com.mid.varagh.core.model.ReadingStatus
import com.mid.varagh.core.model.ReadingTimeOfDay
import io.mockk.coEvery
import io.mockk.every
import io.mockk.mockk
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.ZoneId

class YearInReviewUseCaseTest {

    private val zone: ZoneId = ZoneId.of("Asia/Tehran")

    /**
     * Two real Solar Hijri years: 1403 is a leap year (30 Esfand = 20 March 2025), 1404 starts on 21 March 2025.
     * Months: 6 x 31 days, 5 x 30 days, then Esfand (29 or 30).
     */
    private val calendar = object : SolarCalendar {
        val starts = mapOf(1403 to LocalDate.of(2024, 3, 20), 1404 to LocalDate.of(2025, 3, 21), 1405 to LocalDate.of(2026, 3, 21), 1406 to LocalDate.of(2027, 3, 21))

        private fun ms(d: LocalDate) = d.atStartOfDay(zone).toInstant().toEpochMilli()
        override fun yearBounds(year: Int): LongRange = ms(starts.getValue(year)) until ms(starts.getValue(year + 1))
        override fun yearOf(epochMillis: Long): Int = starts.keys.last { ms(starts.getValue(it)) <= epochMillis }
        private fun dayIndex(epochMillis: Long): Int {
            val y = yearOf(epochMillis)
            return ((epochMillis - yearBounds(y).first) / 86_400_000L).toInt()
        }
        override fun monthOf(epochMillis: Long): Int {
            val d = dayIndex(epochMillis)
            return if (d < 186) d / 31 + 1 else minOf((d - 186) / 30 + 7, 12)
        }
        override fun dayOfMonth(epochMillis: Long): Int {
            val d = dayIndex(epochMillis)
            return if (d < 186) d % 31 + 1 else if (d < 336) (d - 186) % 30 + 1 else d - 336 + 1
        }
    }

    private fun at(y: Int, m: Int, d: Int, h: Int, min: Int = 0): Long = LocalDateTime.of(y, m, d, h, min).atZone(zone).toInstant().toEpochMilli()

    private fun session(bookId: Long, start: Long, minutes: Long, pages: Int = 10) = ReadingSession(0, bookId, start, start + minutes * 60_000, pages)

    private fun book(id: Long, title: String, finishedAt: Long? = null) = Book(
        id = id, title = title, author = null, fileUri = "content://x/$id", fileHash = "h$id", pageCount = 100, coverPath = null,
        addedAt = 0, lastOpenedAt = null, finishedAt = finishedAt, status = if (finishedAt != null) ReadingStatus.FINISHED else ReadingStatus.READING,
        rating = null, remoteId = null,
    )

    private fun useCase(sessions: List<ReadingSession>, books: List<Book>): GetYearInReviewUseCase {
        val bookRepo = mockk<BookRepository>()
        every { bookRepo.observeBooksByStatus(ReadingStatus.FINISHED) } returns flowOf(books.filter { it.finishedAt != null }.map { BookWithProgress(it, null) })
        coEvery { bookRepo.getBook(any()) } answers { books.firstOrNull { it.id == firstArg() } }
        val sessionRepo = mockk<ReadingSessionRepository>()
        every { sessionRepo.observeAllSessions() } returns flowOf(sessions)
        val time = object : TimeProvider {
            override fun nowMillis() = at(2025, 3, 25, 12)
            override fun zone() = zone
        }
        return GetYearInReviewUseCase(bookRepo, sessionRepo, calendar, time)
    }

    @Test
    fun `a session over midnight of 30 Esfand of a leap year is split between the two years`() = runTest {
        // 30 Esfand 1403 (20 March 2025) 23:30 -> 1 Farvardin 1404 00:30
        val crossing = session(1, at(2025, 3, 20, 23, 30), 60, pages = 20)
        val books = listOf(book(1, "Crossing"))
        val y1403 = useCase(listOf(crossing), books)(1403)
        val y1404 = useCase(listOf(crossing), books)(1404)
        assertEquals(30 * 60_000L, y1403.readingMillis)
        assertEquals(30 * 60_000L, y1404.readingMillis)
        assertEquals(10, y1403.pagesRead)
        assertEquals(10, y1404.pagesRead)
        assertEquals(12, y1403.busiestMonth) // Esfand
        assertEquals(1, y1404.busiestMonth) // Farvardin
    }

    @Test
    fun `the leap year has 366 days and 30 Esfand belongs to it`() = runTest {
        assertEquals(366L * 86_400_000L, calendar.yearBounds(1403).let { it.last + 1 - it.first })
        val thirtiethEsfand = session(1, at(2025, 3, 20, 10), 45)
        assertEquals(45 * 60_000L, useCase(listOf(thirtiethEsfand), listOf(book(1, "A")))(1403).readingMillis)
        assertEquals(0L, useCase(listOf(thirtiethEsfand), listOf(book(1, "A")))(1404).readingMillis)
    }

    @Test
    fun `an empty year is all zeros and low on data`() = runTest {
        val r = useCase(emptyList(), emptyList())(1404)
        assertEquals(0, r.booksFinished)
        assertEquals(0L, r.readingMillis)
        assertEquals(0, r.longestStreakDays)
        assertNull(r.busiestMonth)
        assertNull(r.busiestTimeOfDay)
        assertNull(r.topBookTitle)
        assertEquals(0L, r.averageMillisPerActiveDay)
        assertTrue(r.isLowData)
    }

    @Test
    fun `busiest month, time of day, top book and averages`() = runTest {
        val sessions = listOf(
            // Farvardin 1404, mornings: 3 x 20 min of book 1
            session(1, at(2025, 3, 22, 8), 20), session(1, at(2025, 3, 23, 8), 20), session(1, at(2025, 3, 24, 8), 20),
            // Mehr 1404 (October 2025), nights: 2 x 90 min of book 2
            session(2, at(2025, 10, 1, 22), 90), session(2, at(2025, 10, 2, 22), 90),
        )
        val books = listOf(book(1, "Morning book", finishedAt = at(2025, 3, 25, 9)), book(2, "Night book", finishedAt = at(2025, 10, 3, 9)))
        val r = useCase(sessions, books)(1404)
        assertEquals(7, r.busiestMonth) // Mehr
        assertEquals(ReadingTimeOfDay.NIGHT, r.busiestTimeOfDay)
        assertEquals("Night book", r.topBookTitle)
        assertEquals(180 * 60_000L, r.topBookMillis)
        assertEquals(2, r.booksFinished)
        assertEquals(5, r.activeDays)
        assertEquals(240 * 60_000L / 5, r.averageMillisPerActiveDay)
        assertFalse(r.isLowData)
    }

    @Test
    fun `the longest streak is the longest run of consecutive days`() = runTest {
        val days = listOf(1, 2, 3, 6, 7, 8, 9, 10, 12)
        val r = useCase(days.map { session(1, at(2025, 5, it, 18), 15) }, listOf(book(1, "B")))(1404)
        assertEquals(5, r.longestStreakDays)
        // a session that runs past midnight makes both days active
        val overNight = useCase(listOf(session(1, at(2025, 6, 1, 23, 30), 60)), listOf(book(1, "B")))(1404)
        assertEquals(2, overNight.activeDays)
        assertEquals(2, overNight.longestStreakDays)
    }

    @Test
    fun `time of day buckets`() {
        assertEquals(ReadingTimeOfDay.NIGHT, GetYearInReviewUseCase.timeOfDay(4))
        assertEquals(ReadingTimeOfDay.MORNING, GetYearInReviewUseCase.timeOfDay(5))
        assertEquals(ReadingTimeOfDay.NOON, GetYearInReviewUseCase.timeOfDay(12))
        assertEquals(ReadingTimeOfDay.AFTERNOON, GetYearInReviewUseCase.timeOfDay(18))
        assertEquals(ReadingTimeOfDay.NIGHT, GetYearInReviewUseCase.timeOfDay(19))
    }

    @Test
    fun `the library card is offered only in its window and only with enough to show`() = runTest {
        val rich = useCase(
            listOf(session(1, at(2025, 4, 1, 10), 120)),
            listOf(book(1, "Done", finishedAt = at(2025, 4, 2, 10))),
        )
        fun offer(now: Long, review: GetYearInReviewUseCase) = GetYearReviewOfferUseCase(review, calendar, object : TimeProvider {
            override fun nowMillis() = now
            override fun zone() = zone
        })
        // 20 Esfand 1404 = 11 March 2026: the ending year is offered
        assertEquals(1404, offer(at(2026, 3, 11, 12), rich)())
        // 10 Farvardin 1405 = 30 March 2026: the year that just ended
        assertEquals(1404, offer(at(2026, 3, 30, 12), rich)())
        // 1 Mehr 1404: outside the window
        assertNull(offer(at(2025, 9, 23, 12), rich)())
        // inside the window but almost nothing read: no card
        assertNull(offer(at(2026, 3, 11, 12), useCase(listOf(session(1, at(2025, 4, 1, 10), 20)), listOf(book(1, "x"))))())
    }
}
