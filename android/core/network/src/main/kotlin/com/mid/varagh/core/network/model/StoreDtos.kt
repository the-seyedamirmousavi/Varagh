package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

// DTOs of the store endpoints (catalog, the reader's books, audiobooks) of the Varagh server.
// Unknown fields are ignored; fields the server may omit have defaults.

@Serializable
data class MoneyDto(val amount: Long, val currency: String)

@Serializable
data class BookOrderDto(val id: String, val status: String)

@Serializable
data class BookPaymentDto(val paymentUrl: String)

@Serializable
data class BookPreparationDto(val bookId: String, val language: String, val status: String)

@Serializable
data class CategoryDto(val slug: String, val nameFa: String = "", val nameEn: String = "")

@Serializable
data class AuthorDto(val name: String, val bookCount: Long = 0)

@Serializable
data class PageDto<T>(
    val items: List<T> = emptyList(),
    val page: Int = 0,
    val size: Int = 0,
    val totalItems: Long = 0,
    val totalPages: Int = 0,
)

@Serializable
data class StoreBookDto(
    val id: String,
    val title: String,
    val author: String? = null,
    val coverUrl: String? = null,
    /** FREE (everyone) or GOLD (gold members only). */
    val access: String = "FREE",
    val hasPdf: Boolean = false,
    val hasAudiobook: Boolean = false,
    val audioDurationMs: Long = 0,
    val featured: Boolean = false,
    val categories: List<CategoryDto> = emptyList(),
    val publishedAt: Long? = null,
    val owned: Boolean? = null,
    /** Present only when the book has editions in other languages. */
    val languages: List<String> = emptyList(),
    /** The banner poster for the caller's country (the server picks the language from the IP); null without one. */
    val posterUrl: String? = null,
)

/** One language of a book; [sha256] only for readers who may download it. */
@Serializable
data class BookEditionDto(
    val language: String,
    val title: String,
    val pageCount: Int? = null,
    val sizeBytes: Long? = null,
    val sha256: String? = null,
    val original: Boolean = false,
    val author: String? = null,
    val description: String? = null,
    val coverUrl: String? = null,
    val posterUrl: String? = null,
    val goldOnlyUntil: Long? = null,
)

@Serializable
data class StoreBookDetailDto(
    val id: String,
    val title: String,
    val author: String? = null,
    val authorId: String? = null,
    val description: String? = null,
    val language: String = "fa",
    val pageCount: Int? = null,
    val coverUrl: String? = null,
    val access: String = "FREE",
    val hasPdf: Boolean = false,
    val hasAudiobook: Boolean = false,
    val audioTrackCount: Int = 0,
    val audioDurationMs: Long = 0,
    val contentVersion: Int = 0,
    val featured: Boolean = false,
    val categories: List<CategoryDto> = emptyList(),
    val tags: List<String> = emptyList(),
    val publishedAt: Long? = null,
    val owned: Boolean? = null,
    /** Only for readers who may read the book now (anyone for a free book): lets the app verify the download. */
    val pdfSizeBytes: Long? = null,
    val pdfSha256: String? = null,
    val editions: List<BookEditionDto> = emptyList(),
    val requestableLanguages: List<String> = emptyList(),
    val rating: Double? = null,
    val ratingCount: Int = 0,
    val price: MoneyDto? = null,
)

@Serializable
data class ReviewAuthorDto(val id: String, val username: String = "", val displayName: String = "", val avatarUrl: String? = null, val goldUntil: Long? = null)

@Serializable
data class BookReviewDto(
    val id: String,
    val stars: Int = 0,
    val body: String? = null,
    val createdAt: Long = 0,
    val updatedAt: Long = 0,
    val author: ReviewAuthorDto? = null,
    val mine: Boolean = false,
    val hidden: Boolean = false,
)

@Serializable
data class BookReviewsDto(
    val average: Double? = null,
    val count: Int = 0,
    val stars: Map<String, Int> = emptyMap(),
    val mine: BookReviewDto? = null,
    val items: List<BookReviewDto> = emptyList(),
)

@Serializable
data class BookReviewRequest(val stars: Int, val body: String? = null)

@Serializable
data class ReviewReportRequest(val reason: String)

@Serializable
data class PurchasedBookDto(
    val book: StoreBookDto,
    val grantedAt: Long,
    val source: String? = null,
    val pdfSizeBytes: Long? = null,
    val pdfSha256: String? = null,
    val contentVersion: Int = 0,
)

@Serializable
data class FormatAccessDto(
    val available: Boolean = false,
    val sizeBytes: Long? = null,
    val sha256: String? = null,
    val version: Int? = null,
    val trackCount: Int? = null,
    val durationMs: Long? = null,
)

@Serializable
data class AccessInfoDto(
    val bookId: String,
    val owned: Boolean,
    val access: String = "FREE",
    val reason: String? = null,
    val pdf: FormatAccessDto = FormatAccessDto(),
    val audio: FormatAccessDto = FormatAccessDto(),
)

@Serializable
data class ChapterDto(val title: String, val startMs: Long)

@Serializable
data class TrackDto(
    val id: String,
    val position: Int,
    val title: String,
    val durationMs: Long,
    val sizeBytes: Long = 0,
    val contentType: String = "audio/mpeg",
    val streamUrl: String,
    val chapters: List<ChapterDto> = emptyList(),
)

@Serializable
data class ListeningProgressDto(
    val bookId: String,
    val trackId: String? = null,
    val positionMs: Long,
    val completed: Boolean = false,
    val updatedAt: Long,
)

@Serializable
data class AudioManifestDto(
    val bookId: String,
    val totalDurationMs: Long = 0,
    val tracks: List<TrackDto> = emptyList(),
    val progress: ListeningProgressDto? = null,
)

@Serializable
data class ProgressRequest(
    val trackId: String,
    val positionMs: Long,
    val completed: Boolean,
    val clientUpdatedAt: Long,
    /** Played since the last save, for the server's listening accounts (what pays creators and shows what readers use). */
    val listenedMs: Long = 0,
)

/** [applied] false means the server already had a newer position and returns it in [progress]. */
@Serializable
data class ProgressResultDto(val applied: Boolean, val progress: ListeningProgressDto)
