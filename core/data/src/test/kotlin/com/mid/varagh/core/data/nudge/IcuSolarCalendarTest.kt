package com.mid.varagh.core.data.nudge

import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.domain.TimeProvider
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith
import java.time.LocalDate
import java.time.ZoneId

/** The real Solar Hijri calendar (android.icu) behind the year in review: leap years and year edges. */
@RunWith(AndroidJUnit4::class)
class IcuSolarCalendarTest {
    private val zone = ZoneId.of("Asia/Tehran")
    private val calendar = IcuSolarCalendar(object : TimeProvider {
        override fun nowMillis() = 0L
        override fun zone() = zone
    })

    private fun ms(y: Int, m: Int, d: Int, h: Int = 0) = LocalDate.of(y, m, d).atStartOfDay(zone).plusHours(h.toLong()).toInstant().toEpochMilli()

    @Test
    fun yearEdgesAndLeapYears() {
        assertEquals(ms(2024, 3, 20)..<ms(2025, 3, 21), calendar.yearBounds(1403)) // 1403 is a leap year: 366 days
        assertEquals(ms(2025, 3, 21)..<ms(2026, 3, 21), calendar.yearBounds(1404))
        assertEquals(366L, (ms(2025, 3, 21) - ms(2024, 3, 20)) / 86_400_000L)

        // 30 Esfand 1403 exists, and the next day is 1 Farvardin 1404
        assertEquals(listOf(1403, 12, 30), listOf(calendar.yearOf(ms(2025, 3, 20, 12)), calendar.monthOf(ms(2025, 3, 20, 12)), calendar.dayOfMonth(ms(2025, 3, 20, 12))))
        assertEquals(listOf(1404, 1, 1), listOf(calendar.yearOf(ms(2025, 3, 21, 0)), calendar.monthOf(ms(2025, 3, 21, 0)), calendar.dayOfMonth(ms(2025, 3, 21, 0))))
        // 1 Mehr 1404 = 23 September 2025
        assertEquals(listOf(7, 1), listOf(calendar.monthOf(ms(2025, 9, 23, 9)), calendar.dayOfMonth(ms(2025, 9, 23, 9))))
    }
}
