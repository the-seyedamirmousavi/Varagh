package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.nudge.SolarCalendar
import com.mid.varagh.core.domain.nudge.YearReviewWindow
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.model.FinishedBookSummary
import com.mid.varagh.core.model.ReadingSession
import com.mid.varagh.core.model.ReadingStatus
import com.mid.varagh.core.model.ReadingTimeOfDay
import com.mid.varagh.core.model.YearInReview
import kotlinx.coroutines.flow.first
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.ChronoUnit
import javax.inject.Inject

/**
 * A Solar Hijri year of reading, computed on the device from the sessions and finished books. A session that runs
 * over the year's edge (past midnight of 29/30 Esfand) only counts the part inside the year; every session is cut at
 * hour boundaries so days, months and the time of day are exact.
 */
class GetYearInReviewUseCase @Inject constructor(
    private val books: BookRepository,
    private val sessions: ReadingSessionRepository,
    private val calendar: SolarCalendar,
    private val time: TimeProvider,
) {
    suspend operator fun invoke(year: Int): YearInReview {
        val bounds = calendar.yearBounds(year)
        val finished = books.observeBooksByStatus(ReadingStatus.FINISHED).first().map { it.book }
        val review = compute(year, bounds, sessions.observeAllSessions().first(), finished.mapNotNull { it.finishedAt }, time.zone())
        val title = review.topBookId?.let { books.getBook(it)?.title }
        return review.result.copy(topBookTitle = title)
    }

    /** Years (newest first) that have any reading or a finished book: for "earlier years" in History. */
    suspend fun yearsWithData(): List<Int> {
        val sessionYears = sessions.observeAllSessions().first().map { calendar.yearOf(it.startedAt) }
        val finishedYears = books.observeBooksByStatus(ReadingStatus.FINISHED).first().mapNotNull { it.book.finishedAt }.map { calendar.yearOf(it) }
        return (sessionYears + finishedYears).distinct().sortedDescending()
    }

    internal class Computed(val result: YearInReview, val topBookId: Long?)

    internal fun compute(year: Int, bounds: LongRange, all: List<ReadingSession>, finishedAt: List<Long>, zone: ZoneId): Computed {
        val yearStart = bounds.first
        val yearEnd = bounds.last + 1 // exclusive
        var total = 0L
        var pages = 0.0
        val byBook = HashMap<Long, Long>()
        val byMonth = HashMap<Int, Long>()
        val byTime = HashMap<ReadingTimeOfDay, Long>()
        val days = HashSet<LocalDate>()

        for (s in all) {
            val from = maxOf(s.startedAt, yearStart)
            val to = minOf(s.endedAt, yearEnd)
            if (to <= from) continue
            val inside = to - from
            total += inside
            pages += s.pagesRead.coerceAtLeast(0) * inside.toDouble() / (s.endedAt - s.startedAt).coerceAtLeast(1)
            byBook.merge(s.bookId, inside, Long::plus)
            var cursor = from
            while (cursor < to) {
                val here = Instant.ofEpochMilli(cursor).atZone(zone)
                val nextHour = here.truncatedTo(ChronoUnit.HOURS).plusHours(1).toInstant().toEpochMilli()
                val stop = minOf(nextHour, to)
                val piece = stop - cursor
                days += here.toLocalDate()
                byMonth.merge(calendar.monthOf(cursor), piece, Long::plus)
                byTime.merge(timeOfDay(here.hour), piece, Long::plus)
                cursor = stop
            }
        }
        val top = byBook.maxByOrNull { it.value }
        val review = YearInReview(
            year = year,
            booksFinished = finishedAt.count { it in yearStart until yearEnd },
            readingMillis = total,
            pagesRead = Math.round(pages).toInt(),
            longestStreakDays = longestRun(days),
            busiestMonth = byMonth.maxByOrNull { it.value }?.key,
            busiestTimeOfDay = byTime.maxByOrNull { it.value }?.key,
            topBookTitle = null,
            topBookMillis = top?.value ?: 0,
            activeDays = days.size,
            averageMillisPerActiveDay = if (days.isEmpty()) 0 else total / days.size,
        )
        return Computed(review, top?.key)
    }

    companion object {
        /** Morning 05-12, noon 12-15, afternoon 15-19, night 19-05. */
        fun timeOfDay(hour: Int): ReadingTimeOfDay = when (hour) {
            in 5..11 -> ReadingTimeOfDay.MORNING
            in 12..14 -> ReadingTimeOfDay.NOON
            in 15..18 -> ReadingTimeOfDay.AFTERNOON
            else -> ReadingTimeOfDay.NIGHT
        }

        fun longestRun(days: Set<LocalDate>): Int {
            var best = 0
            for (d in days) {
                if (d.minusDays(1) in days) continue // only count from the first day of a run
                var length = 1
                var next = d.plusDays(1)
                while (next in days) {
                    length++
                    next = next.plusDays(1)
                }
                best = maxOf(best, length)
            }
            return best
        }
    }
}

/**
 * Which year's review the library should offer right now: only from 15 Esfand to 15 Farvardin, and only when that
 * year has something to celebrate (at least one finished book and an hour of reading). Null otherwise.
 */
class GetYearReviewOfferUseCase @Inject constructor(
    private val review: GetYearInReviewUseCase,
    private val calendar: SolarCalendar,
    private val time: TimeProvider,
) {
    suspend operator fun invoke(): Int? {
        val now = time.nowMillis()
        val year = YearReviewWindow.yearToOffer(calendar.monthOf(now), calendar.dayOfMonth(now), calendar.yearOf(now)) ?: return null
        return year.takeUnless { review(it).isLowData }
    }

    /** The current Solar Hijri year (for the debug preview, which ignores the window). */
    fun currentYear(): Int = calendar.yearOf(time.nowMillis())
}

/** The "I finished this book" card: how many days it took and how long it was read. */
class GetFinishedBookSummaryUseCase @Inject constructor(
    private val books: BookRepository,
    private val sessions: ReadingSessionRepository,
    private val time: TimeProvider,
) {
    suspend operator fun invoke(bookId: Long): FinishedBookSummary? {
        val book = books.getBook(bookId) ?: return null
        val read = sessions.observeSessions(bookId).first()
        val zone = time.zone()
        val started = read.minOfOrNull { it.startedAt } ?: book.addedAt
        val finished = book.finishedAt ?: time.nowMillis()
        val day = { ms: Long -> Instant.ofEpochMilli(ms).atZone(zone).toLocalDate() }
        val days = (ChronoUnit.DAYS.between(day(started), day(finished)) + 1).toInt().coerceAtLeast(1)
        return FinishedBookSummary(
            bookId = book.id, title = book.title, author = book.author, coverPath = book.coverPath,
            days = days, readingMillis = com.mid.varagh.core.domain.stats.ReadingStatsCalculator.readingMillis(read), finishedAt = finished,
        )
    }
}
