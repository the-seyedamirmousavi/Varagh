package com.mid.varagh.core.data.repository.remote

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.BookAccess
import com.mid.varagh.core.model.FreePdf
import com.mid.varagh.core.model.Money
import com.mid.varagh.core.model.OrderStatus
import com.mid.varagh.core.model.PaymentLink
import com.mid.varagh.core.model.PurchasedBook
import com.mid.varagh.core.model.StoreAuthor
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreBookDetail
import com.mid.varagh.core.model.StoreDiscount
import com.mid.varagh.core.model.StoreCategory
import com.mid.varagh.core.model.StoreFormat
import com.mid.varagh.core.model.StoreOrder
import com.mid.varagh.core.model.StorePage
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.CreateOrderRequest
import com.mid.varagh.core.network.model.DiscountDto
import com.mid.varagh.core.network.model.MoneyDto
import com.mid.varagh.core.network.model.OrderDto
import com.mid.varagh.core.network.model.PurchasedBookDto
import com.mid.varagh.core.network.model.StoreBookDto
import javax.inject.Inject

/**
 * The store over the Varagh API. Nothing is cached or decided locally: prices, ownership and order
 * status always come from the server.
 */
class RemoteStoreRepository @Inject constructor(
    private val api: VaraghApi,
) : StoreRepository {

    override suspend fun browse(query: String, format: StoreFormat, page: Int, category: String?, author: String?): StorePage {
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
            )
        }
        return StorePage(result.items.map { it.toModel() }, result.page, result.totalPages)
    }

    override suspend fun categories(): List<StoreCategory> =
        apiCall { api.storeCategories() }.map { StoreCategory(it.slug, it.nameFa.ifBlank { it.nameEn }) }

    override suspend fun authors(): List<StoreAuthor> =
        apiCall { api.storeAuthors() }.map { StoreAuthor(it.name, it.bookCount) }

    override suspend fun featured(): List<StoreBook> = apiCall { api.featuredBooks() }.map { it.toModel() }

    override suspend fun book(id: String): StoreBookDetail = apiCall { api.storeBook(id) }.let { d ->
        StoreBookDetail(
            id = d.id,
            title = d.title,
            author = d.author,
            description = d.description,
            language = d.language,
            pageCount = d.pageCount,
            coverUrl = d.coverUrl,
            price = d.price.toModel(),
            hasPdf = d.hasPdf,
            hasAudiobook = d.hasAudiobook,
            audioTrackCount = d.audioTrackCount,
            audioDurationMs = d.audioDurationMs,
            contentVersion = d.contentVersion,
            categories = d.categories.map { it.nameFa.ifBlank { it.nameEn } },
            owned = d.owned,
            freePdf = if (d.pdfSha256 != null && d.pdfSizeBytes != null) FreePdf(d.pdfSizeBytes!!, d.pdfSha256!!) else null,
            originalPrice = d.originalPrice?.toModel(),
            discount = d.discount?.toModel(),
        )
    }

    override suspend fun access(bookId: String): BookAccess = apiCall { api.bookAccess(bookId) }.let { a ->
        BookAccess(
            bookId = a.bookId,
            owned = a.owned,
            canPurchase = a.canPurchase,
            price = a.price.toModel(),
            pendingOrderId = a.pendingOrderId,
            hasPdf = a.pdf.available,
            hasAudiobook = a.audio.available,
        )
    }

    override suspend fun createOrder(bookId: String): StoreOrder =
        apiCall { api.createOrder(CreateOrderRequest(bookId)) }.toModel()

    override suspend fun startPayment(orderId: String): PaymentLink =
        apiCall { api.startPayment(orderId) }.let { PaymentLink(it.orderId, it.paymentUrl) }

    override suspend fun order(orderId: String): StoreOrder = apiCall { api.order(orderId) }.toModel()

    override suspend fun cancelOrder(orderId: String): StoreOrder = apiCall { api.cancelOrder(orderId) }.toModel()

    override suspend fun purchases(): List<PurchasedBook> = apiCall { api.purchases() }.items.map { it.toModel() }
}

internal fun MoneyDto.toModel() = Money(amount, currency)

internal fun DiscountDto.toModel() = StoreDiscount(name = name, occasion = occasion, percent = percent, endsAt = endsAt)

internal fun StoreBookDto.toModel() = StoreBook(
    id = id,
    title = title,
    author = author,
    coverUrl = coverUrl,
    price = price.toModel(),
    hasPdf = hasPdf,
    hasAudiobook = hasAudiobook,
    audioDurationMs = audioDurationMs,
    owned = owned,
    originalPrice = originalPrice?.toModel(),
    discount = discount?.toModel(),
)

internal fun PurchasedBookDto.toModel() = PurchasedBook(
    book = book.toModel(),
    grantedAt = grantedAt,
    pdfSizeBytes = pdfSizeBytes,
    pdfSha256 = pdfSha256,
    contentVersion = contentVersion,
)

internal fun OrderDto.toModel() = StoreOrder(
    id = id,
    bookId = bookId,
    bookTitle = bookTitle,
    price = price.toModel(),
    status = OrderStatus.entries.firstOrNull { it.name == status } ?: OrderStatus.UNKNOWN,
    granted = granted,
)
