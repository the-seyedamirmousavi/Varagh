package com.mid.varagh.core.data.notifications

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** One check-in a day: opening the app checks in only when the day's check-in has not happened. */
class InboxScheduleTest {
    private val hour = 60L * 60 * 1000
    private val now = 1_800_000_000_000L

    @Test
    fun aNewInstallChecksInAtOnce() = assertTrue(InboxWorker.dueNow(0L, now))

    @Test
    fun openingTheAppBeforeAnHourAddsNoRequest() = assertFalse(InboxWorker.dueNow(now - hour + 1, now))

    @Test
    fun anHourLaterItChecksInOnOpening() = assertTrue(InboxWorker.dueNow(now - hour, now))
}
