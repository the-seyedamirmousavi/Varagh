package com.mid.varagh.server.audit;

import org.springframework.data.domain.Page;
import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;

import java.util.List;
import java.util.UUID;

public interface AuditLogRepository extends JpaRepository<AuditLog, UUID> {
    List<AuditLog> findByEntityTypeAndEntityIdOrderByOccurredAtAsc(String entityType, String entityId);

    Page<AuditLog> findAllByOrderByOccurredAtDesc(Pageable pageable);
}
