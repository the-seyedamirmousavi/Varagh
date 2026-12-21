package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.NoAnalytics
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.nudge.ReadingEvents
import com.mid.varagh.core.domain.nudge.StreakMilestones
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.domain.repository.UserProfileRepository
import com.mid.varagh.core.domain.stats.ReadingStatsCalculator
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.ReadingEvent
import com.mid.varagh.core.model.ReadingStats
import com.mid.varagh.core.model.ReadingStatus
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import java.time.Instant
import java.time.ZoneId
import javax.inject.Inject

/** Stores a finished reading session, ignoring very short ones (accidental opens). */
class RecordReadingSessionUseCase @Inject constructor(
    private val sessions: ReadingSessionRepository,
    private val analytics: Analytics = NoAnalytics,
    private val events: ReadingEvents = ReadingEvents.None,
    private val time: TimeProvider? = null,
) {
    /** Returns the new session id, or null if the session was too short to count. */
    suspend operator fun invoke(bookId: Long, startedAt: Long, endedAt: Long, pagesRead: Int): Long? {
        if (endedAt - startedAt < MIN_SESSION_MILLIS) return null
        analytics.track(
            AnalyticsEvents.READING_SESSION, "reader",
            // started_at/ended_at (epoch ms) let the server split a session that crosses midnight between the two days
            mapOf(
                "seconds" to (endedAt - startedAt) / 1000,
                "pages_read" to pagesRead.coerceAtLeast(0),
                "started_at" to startedAt,
                "ended_at" to endedAt,
            ),
        )
        val id = sessions.addSession(bookId, startedAt, endedAt, pagesRead.coerceAtLeast(0))
        if (events === ReadingEvents.None) return id // nobody listens: skip the streak work
        events.emit(ReadingEvent.SessionRecorded(bookId, endedAt - startedAt))
        // A streak of 7, 30 or 100 days is worth a celebration (the app shell shows each one once).
        val zone = time?.zone() ?: ZoneId.systemDefault()
        val days = sessions.observeAllSessions().first().map { Instant.ofEpochMilli(it.startedAt).atZone(zone).toLocalDate() }.toSet()
        val streak = ReadingStatsCalculator.currentStreak(days, Instant.ofEpochMilli(endedAt).atZone(zone).toLocalDate())
        if (streak in StreakMilestones.DAYS) events.emit(ReadingEvent.StreakReached(streak))
        return id
    }

    companion object {
        const val MIN_SESSION_MILLIS = 30_000L
    }
}

/** Live reading statistics (finished books, pages, minutes, streak, books per month). */
class ObserveReadingStatsUseCase @Inject constructor(
    private val books: BookRepository,
    private val sessions: ReadingSessionRepository,
    private val time: TimeProvider,
) {
    operator fun invoke(): Flow<ReadingStats> =
        combine(
            books.observeBooksByStatus(ReadingStatus.FINISHED),
            sessions.observeAllSessions(),
        ) { finished, allSessions ->
            ReadingStatsCalculator.calculate(
                finishedBooks = finished.map { it.book },
                sessions = allSessions,
                nowMillis = time.nowMillis(),
                zone = time.zone(),
            )
        }
}

/**
 * The book for the profile's "currently reading" card: the explicitly chosen one if it is still
 * being read, otherwise the most recently opened READING book, otherwise null.
 */
class ObserveCurrentlyReadingUseCase @Inject constructor(
    private val books: BookRepository,
    private val profile: UserProfileRepository,
) {
    operator fun invoke(): Flow<BookWithProgress?> =
        combine(
            profile.observeProfile().map { it.currentlyReadingBookId }.distinctUntilChanged(),
            books.observeBooksByStatus(ReadingStatus.READING),
        ) { pickedId, reading ->
            reading.firstOrNull { it.book.id == pickedId } ?: reading.firstOrNull()
        }.distinctUntilChanged()
}
