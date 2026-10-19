package com.mid.varagh.server.commerce;

import com.mid.varagh.server.commerce.CommerceEnums.OrderStatus;
import jakarta.persistence.LockModeType;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Lock;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;
import java.time.Instant;
import java.util.Collection;
import java.util.List;
import java.util.Optional;
import java.util.Set;
import java.util.UUID;

public interface PaymentTransactionRepository extends JpaRepository<PaymentTransaction, UUID> {

    /** Locked: concurrent callbacks for one attempt are serialised, which makes settlement idempotent. */
    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select t from PaymentTransaction t where t.provider = :provider and t.providerReference = :ref")
    Optional<PaymentTransaction> findByProviderAndReferenceForUpdate(@Param("provider") String provider,
                                                                     @Param("ref") String reference);

    List<PaymentTransaction> findByOrderIdOrderByCreatedAtAsc(UUID orderId);

    /** Lock order everywhere: transaction rows first, then the order row (prevents deadlocks). */
    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select t from PaymentTransaction t where t.orderId = :orderId order by t.createdAt asc")
    List<PaymentTransaction> findByOrderIdForUpdate(@Param("orderId") UUID orderId);

    boolean existsByProviderAndProviderPaymentId(String provider, String providerPaymentId);

    Optional<PaymentTransaction> findFirstByOrderIdAndProviderAndStatusOrderByCreatedAtDesc(
            UUID orderId, String provider, CommerceEnums.PaymentStatus status);

    @Query("select t from PaymentTransaction t where t.status = 'INITIATED' and t.createdAt < :before and t.createdAt > :after order by t.createdAt asc")
    List<PaymentTransaction> findOpenBetween(@Param("after") Instant after, @Param("before") Instant before,
                                             Pageable pageable);

    @Query("select count(t) from PaymentTransaction t where t.orderId = :orderId and t.status = 'SUCCEEDED'")
    long countSucceeded(@Param("orderId") UUID orderId);
}
