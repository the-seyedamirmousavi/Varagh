package com.mid.varagh.core.domain.nudge

/**
 * The Solar Hijri (Persian) calendar in the user's time zone. Implemented with android.icu in :core:data, the same
 * calendar the app's date formatting uses; the domain stays plain Kotlin and testable with a fake.
 */
interface SolarCalendar {
    /** Start (inclusive) and end (exclusive) of [year]: 1 Farvardin 00:00 to the next 1 Farvardin, epoch millis. */
    fun yearBounds(year: Int): LongRange

    fun yearOf(epochMillis: Long): Int

    /** 1 = Farvardin ... 12 = Esfand. */
    fun monthOf(epochMillis: Long): Int

    fun dayOfMonth(epochMillis: Long): Int
}

/**
 * The year-in-review card on the library is offered from 15 Esfand to 15 Farvardin: in Esfand for the year that is
 * ending, in Farvardin for the one that just ended. Outside that window there is no card (the report stays in History).
 */
object YearReviewWindow {
    fun yearToOffer(month: Int, day: Int, currentYear: Int): Int? = when {
        month == 12 && day >= 15 -> currentYear
        month == 1 && day <= 15 -> currentYear - 1
        else -> null
    }
}
