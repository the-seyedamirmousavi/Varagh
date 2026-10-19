package com.mid.varagh.server.commerce;

import com.fasterxml.jackson.annotation.JsonInclude;
import com.mid.varagh.server.catalog.CatalogDtos.BookSummary;
import com.mid.varagh.server.catalog.CatalogDtos.Money;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementSource;
import com.mid.varagh.server.commerce.CommerceEnums.OrderStatus;
import com.mid.varagh.server.commerce.CommerceEnums.PaymentStatus;
import jakarta.validation.constraints.NotNull;
import jakarta.validation.constraints.Size;

import java.util.UUID;

/** Request/response bodies of the purchase endpoints. Timestamps are epoch milliseconds. */
public final class CommerceDtos {
    private CommerceDtos() {
    }

    public record CreateOrderRequest(@NotNull UUID bookId) {
    }

    public record PayRequest(@Size(max = 30) String provider) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record PaymentSummary(UUID transactionId, String provider, PaymentStatus status) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record OrderView(
            UUID id,
            UUID bookId,
            String bookTitle,
            Money price,
            OrderStatus status,
            long createdAt,
            Long paidAt,
            long expiresAt,
            /** True once the reader owns the book through this order. */
            boolean granted,
            PaymentSummary payment) {
    }

    /** Where to send the user to pay. Open [paymentUrl] in a browser; the result arrives via the order status. */
    public record PaymentInitiation(UUID orderId, UUID transactionId, String provider, String paymentUrl) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record PurchasedBook(BookSummary book, long grantedAt, EntitlementSource source, Long pdfSizeBytes,
                                String pdfSha256, int contentVersion) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record FormatAccess(boolean available, Long sizeBytes, String sha256, Integer version, Integer trackCount,
                               Long durationMs) {
    }

    /** What the reader may do with a book right now (docs: GET /books/{id}/access). */
    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record AccessInfo(UUID bookId, boolean owned, boolean canPurchase, String reason, Money price,
                             UUID pendingOrderId, FormatAccess pdf, FormatAccess audio) {
    }
}
