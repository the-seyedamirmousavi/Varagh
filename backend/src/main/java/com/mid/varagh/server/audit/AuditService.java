package com.mid.varagh.server.audit;

import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Propagation;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Instant;
import java.util.UUID;

/**
 * Append-only trail of security-relevant events. Runs in the caller's transaction so the audit
 * row commits or rolls back together with the change it describes. Never pass secrets as details.
 */
@Service
public class AuditService {
    private final AuditLogRepository repository;
    private final Clock clock;

    public AuditService(AuditLogRepository repository, Clock clock) {
        this.repository = repository;
        this.clock = clock;
    }

    @Transactional(propagation = Propagation.REQUIRED)
    public void record(String actorType, UUID actorId, String action, String entityType, Object entityId,
                       String details) {
        AuditLog log = new AuditLog();
        log.setOccurredAt(Instant.now(clock));
        log.setActorType(actorType);
        log.setActorId(actorId);
        log.setAction(action);
        log.setEntityType(entityType);
        log.setEntityId(entityId == null ? null : entityId.toString());
        log.setDetails(details == null ? null : details.substring(0, Math.min(details.length(), 1000)));
        repository.save(log);
    }

    public void system(String action, String entityType, Object entityId, String details) {
        record("SYSTEM", null, action, entityType, entityId, details);
    }

    public void user(UUID userId, String action, String entityType, Object entityId, String details) {
        record("USER", userId, action, entityType, entityId, details);
    }

    public void admin(UUID adminId, String action, String entityType, Object entityId, String details) {
        record("ADMIN", adminId, action, entityType, entityId, details);
    }
}
