package com.mid.varagh.core.model

// Models of the book store: server-owned catalog, the reader's books and audiobooks. They exist only in
// remote-backend builds (FeatureFlags.isStoreEnabled). Ids are the server's UUID strings; timestamps
// are epoch milliseconds.

/** An amount in the smallest unit of [currency] as configured on the server (e.g. IRR rials): earnings, plans. */
data class Money(val amount: Long, val currency: String) {
    val isFree: Boolean get() = amount == 0L
}

/**
 * Who may read a book, an audiobook or a podcast of the store. Nothing is sold: it is free for everyone, or open to
 * gold members only.
 */
enum class BookAccessLevel {
    FREE,
    GOLD,
    PAID,
    ;

    companion object {
        /** The server's value; anything unknown is treated as gold, so a newer kind of book is never opened by mistake. */
        fun of(value: String?): BookAccessLevel = if (value.equals("PAID", ignoreCase = true)) PAID else if (value.equals("FREE", ignoreCase = true)) FREE else GOLD
    }
}

/** One entry of the store list. [owned] is null for signed-out callers. */
data class StoreBook(
    val id: String,
    val title: String,
    val author: String?,
    val coverUrl: String?,
    val access: BookAccessLevel,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
    val audioDurationMs: Long,
    val owned: Boolean?,
    /** Language codes the book can be read in ("fa", "en"...), the original first; empty for single-language books. */
    val languages: List<String> = emptyList(),
    /** The wide banner image, already in the language of the reader's country; null when the book has none. */
    val posterUrl: String? = null,
) {
    val isGold: Boolean get() = access == BookAccessLevel.GOLD
}

/**
 * The book in one language. [original] is its own PDF in [StoreBookDetail.language]; the others are translations.
 * [sha256] and [sizeBytes] verify a download; the server sends the checksum only to readers who may download.
 */
data class BookEdition(
    val language: String,
    val title: String,
    val pageCount: Int?,
    val sizeBytes: Long?,
    val sha256: String?,
    val original: Boolean,
    val author: String? = null,
    val description: String? = null,
    val coverUrl: String? = null,
    val posterUrl: String? = null,
    val goldOnlyUntil: Long? = null,
)

data class StoreBookDetail(
    val id: String,
    val title: String,
    val author: String?,
    val description: String?,
    val language: String,
    val pageCount: Int?,
    val coverUrl: String?,
    val access: BookAccessLevel,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
    val audioTrackCount: Int,
    val audioDurationMs: Long,
    val contentVersion: Int,
    val categories: List<String>,
    val owned: Boolean?,
    /**
     * Size and checksum of the original PDF, sent only to whoever may read the book now: everyone for a free book
     * (no account needed), a gold member for a gold one, a reader given the book.
     */
    val pdfFile: PdfFile? = null,
    /** Every language of the book, the original first. Empty when the server knows only the original. */
    val editions: List<BookEdition> = emptyList(),
    val requestableLanguages: List<String> = emptyList(),
    /** The readers' average stars; null without reviews. */
    val rating: Double? = null,
    val ratingCount: Int = 0,
    val categorySlugs: List<String> = emptyList(),
    val price: Money? = null,
    val authorId: String? = null,
) {
    /** More than one language to choose from. */
    val isMultilingual: Boolean get() = editions.size > 1

    val isGold: Boolean get() = access == BookAccessLevel.GOLD

    val fallbackCoverUrl: String?
        get() = editions.firstOrNull { it.language == "fa" }?.coverUrl?.takeIf { it.isNotBlank() }
            ?: coverUrl?.takeIf { it.isNotBlank() }

    fun coverFor(edition: BookEdition?): String? =
        edition?.coverUrl?.takeIf { it.isNotBlank() } ?: fallbackCoverUrl

    /**
     * The download of [edition] for a reader who may have it: the checksum and size of that language, its title, and
     * [PurchasedBook.language] set for a translation (null keeps the original, as before editions existed).
     */
    fun download(edition: BookEdition, grantedAt: Long): PurchasedBook? {
        val sha = edition.sha256 ?: return null
        return PurchasedBook(
            book = StoreBook(id, edition.title, edition.author ?: author, coverFor(edition), access, hasPdf, hasAudiobook, audioDurationMs, owned),
            grantedAt = grantedAt,
            pdfSizeBytes = edition.sizeBytes,
            pdfSha256 = sha,
            contentVersion = contentVersion,
            language = if (edition.original) null else edition.language,
        )
    }

    /** The original PDF as a download, or null when the server did not give this reader its checksum (or there is none). */
    fun asDownload(grantedAt: Long): PurchasedBook? = pdfFile?.takeIf { hasPdf }?.let { pdf ->
        PurchasedBook(
            book = StoreBook(id, title, author, coverUrl, access, hasPdf, hasAudiobook, audioDurationMs, owned),
            grantedAt = grantedAt,
            pdfSizeBytes = pdf.sizeBytes,
            pdfSha256 = pdf.sha256,
            contentVersion = contentVersion,
        )
    }
}

/** Size and SHA-256 of a book's PDF, announced by the server in the book's details to readers who may download it. */
data class PdfFile(val sizeBytes: Long, val sha256: String)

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

/**
 * What the signed-in reader may do with a book right now. [owned]: they may read it (free, given to them, or gold
 * while they are a member). [reason] says why not: GOLD_ONLY, ACCESS_BLOCKED or NOT_AVAILABLE.
 */
data class BookAccess(
    val bookId: String,
    val owned: Boolean,
    val access: BookAccessLevel,
    val reason: String?,
    val hasPdf: Boolean,
    val hasAudiobook: Boolean,
)

/** A book the reader owns, with what is needed to download or refresh the local copy. */
data class PurchasedBook(
    val book: StoreBook,
    val grantedAt: Long,
    val pdfSizeBytes: Long?,
    val pdfSha256: String?,
    val contentVersion: Int,
    /** The edition to download: null for the original PDF, a language code ("en") for a translation. */
    val language: String? = null,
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

/** Who wrote a review: the name and username they chose (never a phone number or e-mail). */
data class ReviewAuthor(val id: String, val username: String, val displayName: String, val avatarUrl: String?, val goldUntil: Long? = null)

/** A reader's review of a store book: stars (1-5) and, if they wrote any, their words. */
data class BookReview(
    val id: String,
    val stars: Int,
    val body: String?,
    val createdAt: Long,
    val updatedAt: Long,
    val author: ReviewAuthor?,
    val mine: Boolean,
    /** Hidden after reports (only its writer still sees it). */
    val hidden: Boolean = false,
)

/** «نظر خواننده‌ها» of a book: the average, how many gave each number of stars, the reader's own and the list. */
data class BookReviews(
    val average: Double?,
    val count: Int,
    /** 5 down to 1 -> how many reviews gave that many stars. */
    val stars: Map<Int, Int>,
    val mine: BookReview?,
    val items: List<BookReview>,
)
