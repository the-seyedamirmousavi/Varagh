package com.mid.varagh.server.commerce;

import com.mid.varagh.server.commerce.CommerceEnums.PaymentStatus;
import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.Column;
import jakarta.persistence.Entity;
import jakarta.persistence.EnumType;
import jakarta.persistence.Enumerated;
import jakarta.persistence.Table;
import jakarta.persistence.Version;
import lombok.Getter;
import lombok.Setter;

import java.time.Instant;
import java.util.UUID;

/**
 * One attempt to pay an order through a gateway. Stores references only, never card data.
 * [providerReference] is the gateway's id for the attempt (e.g. Zarinpal "authority");
 * [providerPaymentId] is the gateway's id of the settled payment (e.g. Zarinpal "ref_id").
 */
@Entity
@Table(name = "payment_transactions")
@Getter
@Setter
public class PaymentTransaction extends AbstractEntity {

    @Column(name = "order_id", nullable = false)
    private UUID orderId;

    @Column(nullable = false)
    private String provider;

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    private PaymentStatus status = PaymentStatus.INITIATED;

    @Column(name = "provider_reference", nullable = false)
    private String providerReference;

    @Column(name = "provider_payment_id")
    private String providerPaymentId;

    @Column(nullable = false)
    private long amount;

    @Column(nullable = false)
    private String currency;

    @Column(name = "failure_reason")
    private String failureReason;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;

    @Column(name = "updated_at", nullable = false)
    private Instant updatedAt;

    @Column(name = "verified_at")
    private Instant verifiedAt;

    @Version
    private long version;
}
