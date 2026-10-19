package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.AudioManifest
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.ListeningProgress
import com.mid.varagh.core.model.PaymentLink
import com.mid.varagh.core.model.PurchasedBook
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreBookDetail
import com.mid.varagh.core.model.StoreCategory
import com.mid.varagh.core.model.StoreFormat
import com.mid.varagh.core.model.StoreOrder
import com.mid.varagh.core.model.StorePage

// Server-only repositories of the book store. They exist only in remote-backend builds
// (FeatureFlags.isStoreEnabled) and all of them treat the server as the source of truth for
// prices, orders and ownership: the app never decides that something was paid or owned.

/** Catalog, orders and the reader's purchases. */
interface StoreRepository {
    suspend fun browse(
        query: String,
        format: StoreFormat,
        page: Int,
        category: String? = null,
        author: String? = null,
    ): StorePage

    suspend fun categories(): List<StoreCategory>
    suspend fun authors(): List<StoreAuthor>
    suspend fun featured(): List<StoreBook>
    suspend fun book(id: String): StoreBookDetail

    /** Ownership and purchase eligibility of the signed-in reader for one book. */
    suspend fun access(bookId: String): BookAccess

    /** Creates (or returns the open) order. The price is the server's, the app sends only the book. */
    suspend fun createOrder(bookId: String): StoreOrder

    /** Starts a payment for an open order; the user pays in the browser at [PaymentLink.paymentUrl]. */
    suspend fun startPayment(orderId: String): PaymentLink
    suspend fun order(orderId: String): StoreOrder
    suspend fun cancelOrder(orderId: String): StoreOrder

    /** Every book the reader owns. Also tells the app which local copies are no longer allowed. */
    suspend fun purchases(): List<PurchasedBook>
}

/** Turns a purchase into a normal library book on the device, so the existing PDF reader opens it. */
interface PurchasedContentRepository {
    /**
     * Downloads the PDF of an owned book (resumable, checksum-verified) unless a valid local copy
     * exists, adds it to the library and returns its local book id. [onProgress] is 0f..1f.
     */
    suspend fun openPdf(book: PurchasedBook, onProgress: (Float) -> Unit = {}): Long

    /**
     * Like [openPdf] for a FREE book the reader downloads without an account. The same protection applies;
     * the copy is remembered as free, so [reconcile] (which only knows purchases) never removes it.
     */
    suspend fun openFreePdf(book: PurchasedBook, onProgress: (Float) -> Unit = {}): Long

    /** Encrypts downloads made before protection existed. Safe to call repeatedly; does nothing when there are none. */
    suspend fun protectLegacyDownloads() {}

    /** Deletes local copies of purchased books that [owned] no longer contains (refund, revocation). */
    suspend fun reconcile(owned: Collection<PurchasedBook>)
}

/** Audiobook manifests and listening progress, synchronised without a request per position update. */
interface AudiobookRepository {
    /** Fetches the manifest and merges the server's saved position with this device's (newest wins). */
    suspend fun manifest(bookId: String): AudioManifest

    /** The saved position on this device, without touching the network. */
    suspend fun savedProgress(bookId: String): ListeningProgress?

    /** Cheap, local-only write for the player's periodic tick. Marks the position as unsynced. */
    suspend fun recordProgress(bookId: String, trackId: String, positionMs: Long, completed: Boolean)

    /** Pushes an unsynced position. Returns false when offline (it stays queued and is retried). */
    suspend fun syncProgress(bookId: String): Boolean

    /** Retries every queued position, e.g. at app start or when connectivity returns. */
    suspend fun syncAllPending()
}
