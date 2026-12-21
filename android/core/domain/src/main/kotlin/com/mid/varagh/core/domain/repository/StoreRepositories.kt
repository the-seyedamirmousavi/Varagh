package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.AudioManifest
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.ListeningProgress
import com.mid.varagh.core.model.PurchasedBook
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreBookDetail
import com.mid.varagh.core.model.StoreCategory
import com.mid.varagh.core.model.StoreFormat
import com.mid.varagh.core.model.StorePage

// Server-only repositories of the book store. They exist only in remote-backend builds
// (FeatureFlags.isStoreEnabled) and all of them treat the server as the source of truth for who
// may read what: the app never decides that a book is free, gold or the reader's.

/** Catalog and the books given to the reader. */
data class LibraryPreparation(
    val bookId: String,
    val title: String,
    val language: String,
    val status: String,
    val author: String? = null,
    val coverUrl: String? = null,
    val updatedAt: Long = 0,
    val targetEdition: Int = 0,
    val originalLanguage: Boolean = false,
)

data class BookCheckout(val orderId: String, val paymentUrl: String)

interface StoreRepository {
    suspend fun checkoutBook(bookId: String): BookCheckout = throw UnsupportedOperationException()
    suspend fun bookOrderStatus(orderId: String): String = throw UnsupportedOperationException()
    suspend fun preparations(): List<LibraryPreparation> = emptyList()
    suspend fun publicPreparations(bookId: String? = null): List<LibraryPreparation> = emptyList()
    suspend fun preparationCover(bookId: String, revision: String?): ByteArray? = null
    suspend fun browse(
        query: String,
        format: StoreFormat,
        page: Int,
        category: String? = null,
        author: String? = null,
        orderByEdition: Boolean = false,
        authorId: String? = null,
    ): StorePage

    suspend fun undiscovered(page: Int): StorePage = StorePage(emptyList(), page, 0)

    suspend fun categories(): List<StoreCategory>
    suspend fun authors(): List<StoreAuthor>
    suspend fun featured(): List<StoreBook>

    /** The books of the banner at the top of the store, each with its [StoreBook.posterUrl]. */
    suspend fun banners(): List<StoreBook>
    suspend fun requestPreparation(id: String, language: String): String = throw UnsupportedOperationException()
    suspend fun book(id: String): StoreBookDetail

    /** Whether the signed-in reader may read one book now, and why not. */
    suspend fun access(bookId: String): BookAccess

    /**
     * Every book given to the reader (by an admin, or bought before books stopped being sold). Also tells the app
     * which local copies are no longer allowed.
     */
    suspend fun purchases(): List<PurchasedBook>

    /** «نظر خواننده‌ها» of a book (everyone may read them). */
    suspend fun reviews(bookId: String): com.mid.varagh.core.model.BookReviews

    /** The reader's review (stars 1-5, words optional): a new one, or replacing theirs. Needs an account. */
    suspend fun saveReview(bookId: String, stars: Int, body: String?): com.mid.varagh.core.model.BookReviews

    suspend fun deleteReview(bookId: String): com.mid.varagh.core.model.BookReviews

    /** [reason]: SPAM, INAPPROPRIATE, SPOILER or OTHER. */
    suspend fun reportReview(reviewId: String, reason: String)
}

/** Turns a purchase into a normal library book on the device, so the existing PDF reader opens it. */
interface PurchasedContentRepository {
    /**
     * Downloads the PDF of an owned book (resumable, checksum-verified) unless a valid local copy
     * exists, adds it to the library and returns its local book id. [onProgress] is 0f..1f.
     */
    suspend fun openPdf(book: PurchasedBook, onProgress: (Float) -> Unit = {}): Long

    /**
     * Like [openPdf] for a FREE book (signed in or not). The same protection applies; the copy is remembered as free,
     * so [reconcile] (which only knows the books given to the reader) never removes it. Gold books go through
     * [openPdf]: when the membership ends and nothing else gives the book, [reconcile] removes the copy.
     */
    suspend fun openFreePdf(book: PurchasedBook, onProgress: (Float) -> Unit = {}): Long

    /** Encrypts downloads made before protection existed. Safe to call repeatedly; does nothing when there are none. */
    suspend fun protectLegacyDownloads() {}

    /** Replaces older store PDFs in the existing library entries after verifying the new files. */
    suspend fun refreshDownloadedBooks() {}

    /** Deletes local copies of non-free books that [owned] no longer contains (a gift taken back, gold that ended). */
    suspend fun reconcile(owned: Collection<PurchasedBook>)

    /**
     * Which editions of the store book [bookId] are already in the library on this device: [ORIGINAL] for its
     * original PDF, a language code ("en") for each translation.
     */
    suspend fun downloadedBookId(bookId: String, language: String): Long? = null

    suspend fun catalogIdForDownload(localBookId: Long): String? = null

    fun observeDownloadCatalogIds(): kotlinx.coroutines.flow.Flow<Map<Long, String>> =
        kotlinx.coroutines.flow.flowOf(emptyMap())

    suspend fun downloadedEditions(bookId: String): Set<String> = emptySet()

    companion object {
        /** Stands for the original edition in [downloadedEditions]. */
        const val ORIGINAL = ""
    }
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
