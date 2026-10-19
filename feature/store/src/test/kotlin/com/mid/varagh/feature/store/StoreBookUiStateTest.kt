package com.mid.varagh.feature.store

import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.FreePdf
import com.mid.varagh.core.model.Money
import com.mid.varagh.core.model.StoreBookDetail
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Without accounts a free book is taken straight away and a paid one says "coming soon". */
class StoreBookUiStateTest {
    private fun detail(price: Long, freePdf: FreePdf? = null) = StoreBookDetail(
        id = "b", title = "t", author = null, description = null, language = "fa", pageCount = null, coverUrl = null,
        price = Money(price, "IRR"), hasPdf = true, hasAudiobook = false, audioTrackCount = 0, audioDurationMs = 0,
        contentVersion = 1, categories = emptyList(), owned = null, freePdf = freePdf,
    )

    private val pdf = FreePdf(sizeBytes = 10, sha256 = "x")

    @Test
    fun freeBookDownloadsWithoutAnAccount_andIsNotComingSoon() {
        val s = StoreBookUiState(detail = detail(0, pdf), purchasesEnabled = false, loading = false)
        assertTrue(s.canGetWithoutAccount)
        assertFalse(s.comingSoon)
    }

    @Test
    fun paidBookIsComingSoonWhilePurchasesAreClosed() {
        assertTrue(StoreBookUiState(detail = detail(50_000), purchasesEnabled = false, loading = false).comingSoon)
    }

    @Test
    fun paidBookIsBuyableWhenPurchasesAreOpen() {
        assertFalse(StoreBookUiState(detail = detail(50_000), purchasesEnabled = true, loading = false).comingSoon)
    }

    @Test
    fun anOwnedBookIsNeverComingSoon() {
        val s = StoreBookUiState(detail = detail(50_000), access = BookAccess(bookId = "b", owned = true, canPurchase = false, price = Money(50_000, "IRR"), pendingOrderId = null, hasPdf = true, hasAudiobook = false), purchasesEnabled = false, loading = false)
        assertFalse(s.comingSoon)
    }

    @Test
    fun theServerLoginSwitchStopsFreeDownloadsOnlyWhenAccountsExist() {
        // with accounts, a server that requires login blocks the anonymous download
        val required = StoreBookUiState(detail = detail(0, pdf), loginRequired = true, purchasesEnabled = true, loading = false)
        assertFalse(required.canGetWithoutAccount)
    }
}
