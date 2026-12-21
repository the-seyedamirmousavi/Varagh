package com.mid.varagh.core.data.repository.remote

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.domain.repository.StoreRepository
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.PdfFile
import com.mid.varagh.core.model.PurchasedBook
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreBookDetail
import com.mid.varagh.core.model.StoreCategory
import com.mid.varagh.core.model.StoreFormat
import com.mid.varagh.core.model.StorePage
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.CategoryDto
import com.mid.varagh.core.network.model.PurchasedBookDto
import com.mid.varagh.core.network.model.StoreBookDto
import java.util.Locale
import javax.inject.Inject

/**
 * The store over the Varagh API. Nothing is cached or decided locally: who may read what always comes from the
 * server.
 */
class RemoteStoreRepository @Inject constructor(
    private val api: VaraghApi,
) : StoreRepository {

    override suspend fun checkoutBook(bookId: String): com.mid.varagh.core.domain.repository.BookCheckout = apiCall {
        val order = api.createBookOrder(mapOf("bookId" to bookId))
        val payment = api.startBookPayment(order.id)
        com.mid.varagh.core.domain.repository.BookCheckout(order.id, payment.paymentUrl)
    }

    override suspend fun bookOrderStatus(orderId: String): String = apiCall { api.bookOrder(orderId) }.status

    override suspend fun browse(
        query: String,
        format: StoreFormat,
        page: Int,
        category: String?,
        author: String?,
        orderByEdition: Boolean,
        authorId: String?,
    ): StorePage {
        val result = apiCall {
            api.storeBooks(
                query = query.trim().ifBlank { null },
                format = when (format) {
                    StoreFormat.ALL -> null
                    StoreFormat.PDF -> "PDF"
                    StoreFormat.AUDIO -> "AUDIO"
                },
                page = page,
                category = category?.ifBlank { null },
                author = author?.ifBlank { null },
                authorId = authorId,
                sort = if (orderByEdition) "EDITION_DESC" else null,
            )
        }
        return StorePage(result.items.map { it.toModel() }, result.page, result.totalPages)
    }

    override suspend fun undiscovered(page: Int): StorePage {
        val result = apiCall {
            api.storeBooks(query = null, format = null, page = page, sort = "UNDISCOVERED")
        }
        return StorePage(result.items.map { it.toModel() }, result.page, result.totalPages)
    }

    override suspend fun categories(): List<StoreCategory> =
        apiCall { api.storeCategories() }.map { StoreCategory(it.slug, it.localizedName()) }

    override suspend fun authors(): List<StoreAuthor> =
        apiCall { api.storeAuthors() }.map { StoreAuthor(it.name, it.bookCount) }

    override suspend fun featured(): List<StoreBook> = apiCall { api.featuredBooks() }.map { it.toModel() }

    override suspend fun banners(): List<StoreBook> = apiCall { api.bannerBooks() }.map { it.toModel() }

    override suspend fun preparations() = apiCall { api.library() }.flatMap { entry ->
        entry.preparations.mapNotNull { item -> entry.book.id?.let { id ->
            LibraryPreparation(
                id, entry.book.title, item.language, item.status, entry.book.author, entry.book.coverUrl,
                entry.updatedAt, item.targetEdition, item.originalLanguage,
            )
        } }
    }

    override suspend fun preparationCover(bookId: String, revision: String?): ByteArray? = apiCall {
        withContext(Dispatchers.IO) {
            api.preparationCover(bookId, revision).use { body ->
                val maxBytes = 8 * 1024 * 1024
                if (body.contentType()?.type != "image" || body.contentLength() > maxBytes) return@use null
                val source = body.source()
                if (source.request(maxBytes.toLong() + 1)) null else source.readByteArray()
            }
        }
    }

    override suspend fun requestPreparation(id: String, language: String): String =
        apiCall { api.requestPreparation(id, language) }.getValue("status")

    override suspend fun publicPreparations(bookId: String?): List<LibraryPreparation> =
        apiCall { api.publicPreparations(bookId) }.items.map {
            LibraryPreparation(it.bookId, "", it.language, it.status)
        }

    override suspend fun book(id: String): StoreBookDetail = apiCall { api.storeBook(id) }.let { d ->
        StoreBookDetail(
            id = d.id,
            title = d.title,
            author = d.author,
            authorId = d.authorId,
            description = d.description,
            language = d.language,
            pageCount = d.pageCount,
            coverUrl = d.coverUrl,
            access = BookAccessLevel.of(d.access),
            hasPdf = d.hasPdf,
            hasAudiobook = d.hasAudiobook,
            audioTrackCount = d.audioTrackCount,
            audioDurationMs = d.audioDurationMs,
            contentVersion = d.contentVersion,
            categorySlugs = d.categories.map { it.slug },
            price = d.price?.let { com.mid.varagh.core.model.Money(it.amount, it.currency) },
            categories = d.categories.map { it.localizedName() },
            owned = d.owned,
            pdfFile = if (d.pdfSha256 != null && d.pdfSizeBytes != null) PdfFile(d.pdfSizeBytes!!, d.pdfSha256!!) else null,
            requestableLanguages = d.requestableLanguages,
            editions = d.editions.map {
                BookEdition(
                    language = it.language, title = it.title, pageCount = it.pageCount,
                    sizeBytes = it.sizeBytes, sha256 = it.sha256, original = it.original,
                    author = it.author, description = it.description, coverUrl = it.coverUrl, posterUrl = it.posterUrl,
                    goldOnlyUntil = it.goldOnlyUntil,
                )
            },
            rating = d.rating,
            ratingCount = d.ratingCount,
        )
    }

    override suspend fun reviews(bookId: String) = apiCall { api.bookReviews(bookId) }.toReviews()

    override suspend fun saveReview(bookId: String, stars: Int, body: String?) =
        apiCall { api.saveBookReview(bookId, com.mid.varagh.core.network.model.BookReviewRequest(stars, body?.trim()?.ifBlank { null })) }.toReviews()

    override suspend fun deleteReview(bookId: String) = apiCall { api.deleteBookReview(bookId) }.toReviews()

    override suspend fun reportReview(reviewId: String, reason: String) =
        apiCall { api.reportBookReview(reviewId, com.mid.varagh.core.network.model.ReviewReportRequest(reason)) }

    override suspend fun access(bookId: String): BookAccess = apiCall { api.bookAccess(bookId) }.let { a ->
        BookAccess(
            bookId = a.bookId,
            owned = a.owned,
            access = BookAccessLevel.of(a.access),
            reason = a.reason,
            hasPdf = a.pdf.available,
            hasAudiobook = a.audio.available,
        )
    }

    override suspend fun purchases(): List<PurchasedBook> = apiCall {
        val first = api.purchases()
        buildList {
            addAll(first.items)
            for (page in 1 until first.totalPages) addAll(api.purchases(page = page).items)
        }.map { it.toModel() }
    }
}

internal fun StoreBookDto.toModel() = StoreBook(
    id = id,
    title = title,
    author = author,
    coverUrl = coverUrl,
    access = BookAccessLevel.of(access),
    hasPdf = hasPdf,
    hasAudiobook = hasAudiobook,
    audioDurationMs = audioDurationMs,
    owned = owned,
    languages = languages,
    posterUrl = posterUrl,
)

internal fun PurchasedBookDto.toModel() = PurchasedBook(
    book = book.toModel(),
    grantedAt = grantedAt,
    pdfSizeBytes = pdfSizeBytes,
    pdfSha256 = pdfSha256,
    contentVersion = contentVersion,
)

internal fun com.mid.varagh.core.network.model.BookReviewDto.toReview() = com.mid.varagh.core.model.BookReview(
    id = id, stars = stars, body = body?.takeIf { it.isNotBlank() }, createdAt = createdAt, updatedAt = updatedAt,
    author = author?.let { com.mid.varagh.core.model.ReviewAuthor(it.id, it.username, it.displayName.ifBlank { it.username }, it.avatarUrl, it.goldUntil) },
    mine = mine, hidden = hidden,
)

internal fun com.mid.varagh.core.network.model.BookReviewsDto.toReviews() = com.mid.varagh.core.model.BookReviews(
    average = average,
    count = count,
    stars = (1..5).associateWith { stars[it.toString()] ?: 0 },
    mine = mine?.toReview(),
    items = items.map { it.toReview() },
)


private fun CategoryDto.localizedName(): String =
    if (Locale.getDefault().language == "fa") nameFa.ifBlank { nameEn } else nameEn.ifBlank { nameFa }
