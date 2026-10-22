package com.mid.varagh.core.model

/** Which app opens PDFs when the user taps one in another app. */
sealed interface DefaultPdfStatus {
    /** Varagh opens PDFs directly. */
    data object VaraghIsDefault : DefaultPdfStatus

    /** No default yet: the system asks every time ("Just once / Always"). */
    data object NoDefault : DefaultPdfStatus

    /** Another app is the default; the user must clear it in that app's settings first. */
    data class OtherDefault(val packageName: String, val label: String) : DefaultPdfStatus
}

/** Remembered state of the gentle suggestions the app makes (how often, when, and "never ask again"). */
data class NudgeState(
    val defaultPdfPromptCount: Int = 0,
    val defaultPdfLastPromptAt: Long? = null,
    val defaultPdfNeverAsk: Boolean = false,
    /** Streak lengths (7, 30, 100) already celebrated, so each is offered once. */
    val celebratedStreaks: Set<Int> = emptySet(),
    /** How many times the app has been started; suggestions wait until the second start (never on first run). */
    val appStarts: Int = 0,
    /** The default-PDF status at install is reported to analytics once. */
    val initialPdfStatusReported: Boolean = false,
)

/** Moments worth reacting to, raised by the use cases and shown by the app shell. */
sealed interface ReadingEvent {
    /** A reading session was saved. */
    data class SessionRecorded(val bookId: Long, val durationMillis: Long) : ReadingEvent

    data class BookFinished(val bookId: Long) : ReadingEvent

    data class StreakReached(val days: Int) : ReadingEvent
}

/** The part of the day someone reads most: for the year in review ("you read at night"). */
enum class ReadingTimeOfDay { MORNING, NOON, AFTERNOON, NIGHT }

/** A Solar Hijri (Persian) year of reading, all computed on the device. */
data class YearInReview(
    val year: Int,
    val booksFinished: Int,
    val readingMillis: Long,
    val pagesRead: Int,
    val longestStreakDays: Int,
    /** 1 = Farvardin ... 12 = Esfand; null when nothing was read. */
    val busiestMonth: Int?,
    val busiestTimeOfDay: ReadingTimeOfDay?,
    val topBookTitle: String?,
    val topBookMillis: Long,
    val activeDays: Int,
    val averageMillisPerActiveDay: Long,
) {
    /** Too little to celebrate with numbers (no finished book or under an hour): show encouragement instead. */
    val isLowData: Boolean get() = booksFinished < 1 || readingMillis < HOUR_MILLIS

    private companion object {
        const val HOUR_MILLIS = 60 * 60 * 1000L
    }
}

/** What the "I finished this book" card shows. */
data class FinishedBookSummary(
    val bookId: Long,
    val title: String,
    val author: String?,
    val coverPath: String?,
    /** Calendar days from the first reading session (or adding the book) to finishing it, at least 1. */
    val days: Int,
    val readingMillis: Long,
    val finishedAt: Long,
)
