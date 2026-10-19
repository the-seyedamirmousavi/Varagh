package com.mid.varagh.server.user;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.Column;
import jakarta.persistence.Entity;
import jakarta.persistence.Table;
import lombok.Getter;
import lombok.Setter;

import java.time.Instant;
import java.util.UUID;

/** Links a reader to their identity at an OpenID Connect provider. */
@Entity
@Table(name = "auth_identities")
@Getter
@Setter
public class AuthIdentity extends AbstractEntity {

    @Column(name = "user_id", nullable = false)
    private UUID userId;

    @Column(nullable = false)
    private String provider;

    /** The provider's stable "sub" claim. */
    @Column(nullable = false)
    private String subject;

    private String email;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;
}
