package com.mid.varagh.core.model

// Models of the book store: server-owned catalog, purchases and audiobooks. They exist only in
// remote-backend builds (FeatureFlags.isStoreEnabled). Ids are the server's UUID strings; timestamps
// are epoch milliseconds.

/** A price in the smallest unit of [currency] as configured on the server (e.g. IRR rials). */
data class Money(val amount: Long, val currency: String) {
    val isFree: Boolean get() = amount == 0L
}

/** One entry of the store list. [owned] is null for signed-out callers. */
data class StoreBook(
    val id: String,
    val title: String,
    val author: String?,
    val coverUrl: String?,
    val price: Money,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
    val audioDurationMs: Long,
    val owned: Boolean?,
    /** With a discount for this reader: the catalog price ([price] is what they pay) and which discount it is. */
    val originalPrice: Money? = null,
    val discount: StoreDiscount? = null,
)

/** A discount the server applied for this installation (an occasion, the first installs...). */
data class StoreDiscount(val name: String, val occasion: String?, val percent: Int, val endsAt: Long?)

data class StoreBookDetail(
    val id: String,
    val title: String,
    val author: String?,
    val description: String?,
    val language: String,
    val pageCount: Int?,
    val coverUrl: String?,
    val price: Money,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
    val audioTrackCount: Int,
    val audioDurationMs: Long,
    val contentVersion: Int,
    val categories: List<String>,
    val owned: Boolean?,
    /** Present for FREE books: what the app needs to download and verify the PDF without an account. */
    val freePdf: FreePdf? = null,
    val originalPrice: Money? = null,
    val discount: StoreDiscount? = null,
) {
    /** The detail as a downloadable "purchase" for a free book, or null if it is not free or has no PDF. */
    fun asFreeDownload(grantedAt: Long): PurchasedBook? = freePdf?.takeIf { price.isFree && hasPdf }?.let { pdf ->
        PurchasedBook(
            book = StoreBook(id, title, author, coverUrl, price, hasPdf, hasAudiobook, audioDurationMs, owned),
            grantedAt = grantedAt,
            pdfSizeBytes = pdf.sizeBytes,
            pdfSha256 = pdf.sha256,
            contentVersion = contentVersion,
        )
    }
}

/** Size and SHA-256 of a free book's PDF, announced by the server in the book's details. */
data class FreePdf(val sizeBytes: Long, val sha256: String)

data class StorePage(
    val items: List<StoreBook>,
    val page: Int,
    val totalPages: Int,
) {
    val hasMore: Boolean get() = page + 1 < totalPages
}

/** A genre of the store. */
data class StoreCategory(val slug: String, val name: String)

/** An author of published books and how many books they have. */
data class StoreAuthor(val name: String, val bookCount: Long)

/** Which content the reader is looking for in the store. */
enum class StoreFormat { ALL, PDF, AUDIO }

/** What the signed-in reader may do with a book right now. */
data class BookAccess(
    val bookId: String,
    val owned: Boolean,
    val canPurchase: Boolean,
    val price: Money,
    /** An unpaid order of this reader for the book, if one is open. */
    val pendingOrderId: String?,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
)

enum class OrderStatus {
    PENDING,
    PAID,
    FAILED,
    CANCELLED,
    EXPIRED,
    REFUNDED,
    DISPUTED,

    /** A status this app version does not know; treated as "not paid". */
    UNKNOWN,
    ;

    val isPaid: Boolean get() = this == PAID
    val isFinalUnpaid: Boolean get() = this == FAILED || this == CANCELLED || this == EXPIRED
}

data class StoreOrder(
    val id: String,
    val bookId: String,
    val bookTitle: String?,
    val price: Money,
    val status: OrderStatus,
    /** True once the server has granted this reader the book through this order. */
    val granted: Boolean,
)

/** Where to send the user to pay. The order is completed by the server, never by the app. */
data class PaymentLink(val orderId: String, val paymentUrl: String)

/** A book the reader owns, with what is needed to download or refresh the local copy. */
data class PurchasedBook(
    val book: StoreBook,
    val grantedAt: Long,
    val pdfSizeBytes: Long?,
    val pdfSha256: String?,
    val contentVersion: Int,
)

data class AudioChapter(val title: String, val startMs: Long)

data class AudioTrack(
    val id: String,
    val position: Int,
    val title: String,
    val durationMs: Long,
    val streamUrl: String,
    val chapters: List<AudioChapter>,
)

/** Where one reader stopped listening to one book, on any device. */
data class ListeningProgress(
    val bookId: String,
    val trackId: String?,
    val positionMs: Long,
    val completed: Boolean,
    val updatedAt: Long,
)

data class AudioManifest(
    val bookId: String,
    val totalDurationMs: Long,
    val tracks: List<AudioTrack>,
    val progress: ListeningProgress?,
)
