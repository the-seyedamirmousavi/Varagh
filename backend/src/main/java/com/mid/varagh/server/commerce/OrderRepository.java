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

public interface OrderRepository extends JpaRepository<PurchaseOrder, UUID> {

    Optional<PurchaseOrder> findByIdAndUserId(UUID id, UUID userId);

    boolean existsByBookId(UUID bookId);

    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select o from PurchaseOrder o where o.id = :id")
    Optional<PurchaseOrder> findByIdForUpdate(@Param("id") UUID id);

    Optional<PurchaseOrder> findFirstByUserIdAndBookIdAndStatus(UUID userId, UUID bookId, OrderStatus status);

    Optional<PurchaseOrder> findByUserIdAndIdempotencyKey(UUID userId, String key);

    Page<PurchaseOrder> findByUserIdOrderByCreatedAtDesc(UUID userId, Pageable pageable);

    Page<PurchaseOrder> findAllByOrderByCreatedAtDesc(Pageable pageable);

    @Query("select o from PurchaseOrder o where o.status = 'PENDING' and o.expiresAt < :now")
    List<PurchaseOrder> findExpired(@Param("now") Instant now);
}
