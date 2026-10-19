package com.mid.varagh.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ScreenTrackerTest {
    @Test
    fun firstScreenHasNoOrigin_laterOnesCountVisitsAndTimeOnTheScreenLeft() {
        val tracker = ScreenTracker()
        assertEquals(ScreenChange("library", null, 1, null), tracker.enter("library", 1_000))
        assertEquals(ScreenChange("store", "library", 1, 4), tracker.enter("store", 5_000))
        assertEquals(ScreenChange("profile", "store", 1, 20), tracker.enter("profile", 25_000))
        assertEquals(ScreenChange("store", "profile", 2, 6), tracker.enter("store", 31_500))
        assertEquals(ScreenChange("profile", "store", 2, 0), tracker.enter("profile", 31_900))
    }

    @Test
    fun enteringTheCurrentScreenAgainIsNotAVisit() {
        val tracker = ScreenTracker()
        tracker.enter("store", 0)
        assertNull(tracker.enter("store", 9_000))
        assertEquals("store", tracker.current)
    }
}
