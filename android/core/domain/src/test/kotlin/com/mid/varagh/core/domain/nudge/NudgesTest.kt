package com.mid.varagh.core.domain.nudge

import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.domain.usecase.RecordReadingSessionUseCase
import com.mid.varagh.core.domain.usecase.SetBookStatusUseCase
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.DefaultPdfStatus
import com.mid.varagh.core.model.NudgeState
import com.mid.varagh.core.model.ReadingEvent
import com.mid.varagh.core.model.ReadingSession
import com.mid.varagh.core.model.ReadingStatus
import io.mockk.coEvery
import io.mockk.every
import io.mockk.mockk
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class NudgesTest {

    // ---------------------------------------------------------------- which app opens PDFs

    private val checker = DefaultPdfAppChecker("com.mid.varagh", PdfHandlerSource { null })

    @Test
    fun `the checker tells the three states apart`() {
        assertEquals(DefaultPdfStatus.VaraghIsDefault, checker.classify(PdfHandler("com.mid.varagh", "com.mid.varagh.MainActivity", "ورق")))
        assertEquals(DefaultPdfStatus.NoDefault, checker.classify(null))
        assertEquals(
            DefaultPdfStatus.OtherDefault("com.google.android.apps.docs", "Drive PDF Viewer"),
            checker.classify(PdfHandler("com.google.android.apps.docs", "com.google.android.apps.viewer.PdfViewerActivity", "Drive PDF Viewer")),
        )
    }

    @Test
    fun `the system chooser is recognised in its different shapes`() {
        listOf(
            PdfHandler("android", "com.android.internal.app.ResolverActivity", "Android System"), // stock Android
            PdfHandler("com.android.intentresolver", "com.android.intentresolver.ResolverActivity", "Android"), // Android 14+
            PdfHandler("com.huawei.android.internal.app", "com.huawei.android.internal.app.HwResolverActivity", "Huawei"),
            PdfHandler("com.miui.securitycenter", "com.android.internal.app.ResolverActivity", "MIUI"), // only the activity gives it away
            PdfHandler("com.samsung.android.app", "com.android.internal.app.ChooserActivity", "Samsung"),
        ).forEach { assertEquals(it.toString(), DefaultPdfStatus.NoDefault, checker.classify(it)) }
        // the debug build has another package name: it is not mistaken for the release app
        assertTrue(DefaultPdfAppChecker("com.mid.varagh.debug", PdfHandlerSource { PdfHandler("com.mid.varagh", "x", "ورق") }).current() is DefaultPdfStatus.OtherDefault)
    }

    // ---------------------------------------------------------------- when to ask

    private val week = DefaultPdfPromptPolicy.MIN_GAP_MILLIS
    private val other = DefaultPdfStatus.OtherDefault("x", "X")

    @Test
    fun `at most three times, a week apart, never after never-ask, never when already default, never on first run`() {
        val now = 100 * week
        assertTrue(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2), DefaultPdfStatus.NoDefault, now))
        assertTrue(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2, defaultPdfPromptCount = 2, defaultPdfLastPromptAt = now - week), other, now))
        assertFalse(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2, defaultPdfPromptCount = 1, defaultPdfLastPromptAt = now - week + 1), other, now))
        assertFalse(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2, defaultPdfPromptCount = 3, defaultPdfLastPromptAt = now - 10 * week), other, now))
        assertFalse(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2, defaultPdfNeverAsk = true), DefaultPdfStatus.NoDefault, now))
        assertFalse(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 2), DefaultPdfStatus.VaraghIsDefault, now))
        // the very first start of the app never asks
        assertFalse(DefaultPdfPromptPolicy.mayPrompt(NudgeState(appStarts = 1), DefaultPdfStatus.NoDefault, now))
        assertFalse(DefaultPdfPromptPolicy.isRealSession(119_999))
        assertTrue(DefaultPdfPromptPolicy.isRealSession(120_000))
    }

    @Test
    fun `each streak milestone is celebrated once`() {
        assertEquals(7, StreakMilestones.toCelebrate(7, emptySet()))
        assertNull(StreakMilestones.toCelebrate(7, setOf(7)))
        assertNull(StreakMilestones.toCelebrate(8, emptySet()))
        assertEquals(30, StreakMilestones.toCelebrate(30, setOf(7)))
        assertEquals(100, StreakMilestones.toCelebrate(100, setOf(7, 30)))
    }

    @Test
    fun `the year review window runs from 15 Esfand to 15 Farvardin`() {
        assertNull(YearReviewWindow.yearToOffer(12, 14, 1404))
        assertEquals(1404, YearReviewWindow.yearToOffer(12, 15, 1404))
        assertEquals(1404, YearReviewWindow.yearToOffer(12, 30, 1404))
        assertEquals(1404, YearReviewWindow.yearToOffer(1, 1, 1405))
        assertEquals(1404, YearReviewWindow.yearToOffer(1, 15, 1405))
        assertNull(YearReviewWindow.yearToOffer(1, 16, 1405))
        assertNull(YearReviewWindow.yearToOffer(7, 1, 1404))
    }

    // ---------------------------------------------------------------- events from the use cases

    private class Recorder : ReadingEvents {
        val got = mutableListOf<ReadingEvent>()
        override val events: Flow<ReadingEvent> = MutableSharedFlow()
        override fun emit(event: ReadingEvent) {
            got += event
        }
    }

    @Test
    fun `a saved session is announced, and a 7-day streak too`() = runTest {
        val day = 86_400_000L
        val base = 1_700_000_000_000L
        val earlier = (1..6).map { ReadingSession(it.toLong(), 1, base - it * day, base - it * day + 600_000, 3) }
        val sessions = mockk<ReadingSessionRepository>()
        coEvery { sessions.addSession(any(), any(), any(), any()) } returns 99
        every { sessions.observeAllSessions() } returns flowOf(earlier + ReadingSession(99, 1, base, base + 180_000, 4))
        val recorder = Recorder()
        RecordReadingSessionUseCase(sessions, events = recorder)(1, base, base + 180_000, 4)
        assertEquals(listOf(ReadingEvent.SessionRecorded(1, 180_000), ReadingEvent.StreakReached(7)), recorder.got)
    }

    @Test
    fun `finishing a book is announced once`() = runTest {
        val books = mockk<BookRepository>(relaxUnitFun = true)
        var status = ReadingStatus.READING
        coEvery { books.getBook(5) } answers { Book(5, "t", null, "u", "h", 10, null, 0, null, null, status, null, null) }
        coEvery { books.setStatus(5, any()) } answers { status = secondArg() }
        val recorder = Recorder()
        val setStatus = SetBookStatusUseCase(books, recorder)
        setStatus(5, ReadingStatus.FINISHED)
        setStatus(5, ReadingStatus.FINISHED)
        assertEquals(listOf(ReadingEvent.BookFinished(5)), recorder.got)
    }
}
