package com.mid.varagh.server.user;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.Column;
import jakarta.persistence.Entity;
import jakarta.persistence.Table;
import lombok.Getter;
import lombok.Setter;

import java.time.Instant;

/** One SMS code that was sent to a phone. The code itself is never stored, only an HMAC of it. */
@Entity
@Table(name = "otp_challenges")
@Getter
@Setter
public class OtpChallenge extends AbstractEntity {

    @Column(nullable = false)
    private String phone;

    @Column(name = "code_hash", nullable = false)
    private String codeHash;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;

    @Column(name = "expires_at", nullable = false)
    private Instant expiresAt;

    @Column(nullable = false)
    private int attempts;

    @Column(name = "consumed_at")
    private Instant consumedAt;

    @Column(name = "client_ip")
    private String clientIp;
}
