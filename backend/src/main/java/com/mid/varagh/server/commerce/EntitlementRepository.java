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

public interface EntitlementRepository extends JpaRepository<Entitlement, UUID> {

    Optional<Entitlement> findByUserIdAndBookId(UUID userId, UUID bookId);

    boolean existsByBookId(UUID bookId);

    boolean existsByUserIdAndBookIdAndStatus(UUID userId, UUID bookId, CommerceEnums.EntitlementStatus status);

    Page<Entitlement> findByUserIdAndStatusOrderByGrantedAtDesc(UUID userId, CommerceEnums.EntitlementStatus status,
                                                                Pageable pageable);

    @Query("select e.bookId from Entitlement e where e.userId = :userId and e.status = 'ACTIVE' and e.bookId in :ids")
    Set<UUID> findActiveBookIds(@Param("userId") UUID userId, @Param("ids") Collection<UUID> ids);

    List<Entitlement> findByOrderId(UUID orderId);
}
