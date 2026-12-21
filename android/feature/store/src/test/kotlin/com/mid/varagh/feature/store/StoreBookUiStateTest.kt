package com.mid.varagh.feature.store

import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.PdfFile
import com.mid.varagh.core.model.StoreBookDetail
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** A free book is read by anyone straight away; a gold book asks to sign in, then to become gold, unless the reader is gold. */
class StoreBookUiStateTest {
    private fun detail(access: BookAccessLevel, pdfFile: PdfFile? = null) = StoreBookDetail(
        id = "b", title = "t", author = null, description = null, language = "fa", pageCount = null, coverUrl = null,
        access = access, hasPdf = true, hasAudiobook = false, audioTrackCount = 0, audioDurationMs = 0,
        contentVersion = 1, categories = emptyList(), owned = null, pdfFile = pdfFile,
    )

    private val pdf = PdfFile(sizeBytes = 10, sha256 = "x")

    private fun access(owned: Boolean, level: BookAccessLevel = BookAccessLevel.GOLD) =
        BookAccess(bookId = "b", owned = owned, access = level, reason = if (owned) null else "GOLD_ONLY", hasPdf = true, hasAudiobook = false)

    @Test
    fun aFreeBookIsReadWithoutAnAccount() {
        val s = StoreBookUiState(detail = detail(BookAccessLevel.FREE, pdf), loading = false)
        assertTrue(s.canGetWithoutAccount)
        assertTrue(s.canRead)
        assertFalse(s.goldLocked)
    }

    @Test
    fun aGoldBookIsLockedForSomeoneSignedOut_andForANonMember() {
        val signedOut = StoreBookUiState(detail = detail(BookAccessLevel.GOLD), loading = false)
        assertFalse(signedOut.canRead)
        assertTrue(signedOut.goldLocked)
        assertFalse(signedOut.comingSoon)
        val member = StoreBookUiState(detail = detail(BookAccessLevel.GOLD), access = access(owned = false), signedIn = true, loading = false)
        assertTrue(member.goldLocked)
    }

    @Test
    fun aGoldMemberReadsAGoldBook() {
        val s = StoreBookUiState(detail = detail(BookAccessLevel.GOLD, pdf), access = access(owned = true), signedIn = true, goldMember = true, loading = false)
        assertTrue(s.canRead)
        assertFalse(s.goldLocked)
    }

    @Test
    fun withoutAccountsAGoldBookOnlySaysSoon() {
        assertTrue(StoreBookUiState(detail = detail(BookAccessLevel.GOLD), accountsEnabled = false, loading = false).comingSoon)
        assertFalse(StoreBookUiState(detail = detail(BookAccessLevel.FREE, pdf), accountsEnabled = false, loading = false).comingSoon)
    }

    @Test
    fun theServerLoginSwitchStopsFreeDownloadsWithoutAnAccount() {
        val required = StoreBookUiState(detail = detail(BookAccessLevel.FREE, pdf), loginRequired = true, loading = false)
        assertFalse(required.canGetWithoutAccount)
    }

    @Test
    fun anUnknownAccessLevelCountsAsGold() {
        assertTrue(BookAccessLevel.of("PLATINUM") == BookAccessLevel.GOLD)
        assertTrue(BookAccessLevel.of("free") == BookAccessLevel.FREE)
    }

    @Test
    fun preparedEditionOpensToEveryoneAfterItsGoldWindow() {
        val now = System.currentTimeMillis()
        val edition = BookEdition("en", "Translation", 12, 100, "hash", false, goldOnlyUntil = now + 60_000)
        val book = detail(BookAccessLevel.FREE, pdf).copy(editions = listOf(edition))
        val viewer = StoreBookUiState(detail = book, selectedLanguage = "en")
        assertTrue(viewer.goldLocked)
        assertFalse(viewer.canRead)
        assertTrue(viewer.copy(signedIn = true, goldMember = true).canRead)
        val expired = book.copy(editions = listOf(edition.copy(goldOnlyUntil = now - 60_000)))
        assertTrue(viewer.copy(detail = expired).canRead)
        assertFalse(viewer.copy(detail = expired, loginRequired = true).canRead)
    }
}
