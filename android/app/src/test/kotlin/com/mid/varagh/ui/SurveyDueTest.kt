package com.mid.varagh.ui

import com.mid.varagh.core.model.SurveyConfig
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The survey appears first after some days of use, then every few weeks, and never after "don't ask again". */
class SurveyDueTest {
    private val day = 24L * 60 * 60 * 1000
    private val survey = SurveyConfig(enabled = true, firstAfterDays = 14, everyDays = 30, question = "?")
    private val start = 1_000_000_000_000L

    private fun due(now: Long, lastShown: Long = 0, never: Boolean = false, s: SurveyConfig = survey) =
        FeedbackViewModel.isSurveyDue(s, now, firstSeen = start, lastShown = lastShown, never = never)

    @Test
    fun notBeforeTheFirstDays() {
        assertFalse(due(start + 13 * day))
        assertTrue(due(start + 14 * day))
    }

    @Test
    fun thenOnlyEveryFewWeeks() {
        val shown = start + 15 * day
        assertFalse(due(shown + 29 * day, lastShown = shown))
        assertTrue(due(shown + 30 * day, lastShown = shown))
    }

    @Test
    fun neverWhenSwitchedOffOrRefused() {
        assertFalse(due(start + 100 * day, never = true))
        assertFalse(due(start + 100 * day, s = survey.copy(enabled = false)))
    }
}
