package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

// DTOs of the store endpoints (catalog, orders, purchases, audiobooks) of the Varagh server.
// Unknown fields are ignored; fields the server may omit have defaults.

@Serializable
data class MoneyDto(val amount: Long, val currency: String)

/** The discount the server applied for this installation; see the book's originalPrice. */
@Serializable
data class DiscountDto(val id: String = "", val name: String = "", val occasion: String? = null, val percent: Int = 0, val endsAt: Long? = null)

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
    val price: MoneyDto,
    val hasPdf: Boolean = false,
    val hasAudiobook: Boolean = false,
    val audioDurationMs: Long = 0,
    val featured: Boolean = false,
    val categories: List<CategoryDto> = emptyList(),
    val publishedAt: Long? = null,
    val owned: Boolean? = null,
    val originalPrice: MoneyDto? = null,
    val discount: DiscountDto? = null,
)

@Serializable
data class StoreBookDetailDto(
    val id: String,
    val title: String,
    val author: String? = null,
    val description: String? = null,
    val language: String = "fa",
    val pageCount: Int? = null,
    val coverUrl: String? = null,
    val price: MoneyDto,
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
    /** Present for FREE books only: lets the app verify a download made without an account. */
    val pdfSizeBytes: Long? = null,
    val pdfSha256: String? = null,
    val originalPrice: MoneyDto? = null,
    val discount: DiscountDto? = null,
)

/** Only the book id is sent: the server decides price, status and owner. */
@Serializable
data class CreateOrderRequest(val bookId: String)

@Serializable
data class OrderDto(
    val id: String,
    val bookId: String,
    val bookTitle: String? = null,
    val price: MoneyDto,
    val status: String,
    val createdAt: Long = 0,
    val paidAt: Long? = null,
    val expiresAt: Long = 0,
    val granted: Boolean = false,
)

@Serializable
data class PaymentInitiationDto(
    val orderId: String,
    val transactionId: String,
    val provider: String,
    val paymentUrl: String,
)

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
    val canPurchase: Boolean = false,
    val reason: String? = null,
    val price: MoneyDto,
    val pendingOrderId: String? = null,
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
)

/** [applied] false means the server already had a newer position and returns it in [progress]. */
@Serializable
data class ProgressResultDto(val applied: Boolean, val progress: ListeningProgressDto)
