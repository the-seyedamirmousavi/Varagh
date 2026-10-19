package com.mid.varagh.server.user;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.CollectionTable;
import jakarta.persistence.Column;
import jakarta.persistence.ElementCollection;
import jakarta.persistence.Entity;
import jakarta.persistence.EnumType;
import jakarta.persistence.Enumerated;
import jakarta.persistence.FetchType;
import jakarta.persistence.JoinColumn;
import jakarta.persistence.Table;
import lombok.Getter;
import lombok.Setter;

import java.time.Instant;
import java.util.EnumSet;
import java.util.Set;
import java.util.UUID;

@Entity
@Table(name = "users")
@Getter
@Setter
public class User extends AbstractEntity {

    /** Absent for accounts created with a phone number. */
    private String email;

    @Column(nullable = false)
    private String username;

    /** Absent for accounts that sign in by SMS or OpenID Connect only. */
    @Column(name = "password_hash")
    private String passwordHash;

    /** E.164, e.g. +989123456789. */
    private String phone;

    @Column(name = "display_name", nullable = false)
    private String displayName = "";

    @Column(nullable = false)
    private String bio = "";

    @Column(name = "avatar_key")
    private String avatarKey;

    @Column(name = "is_public", nullable = false)
    private boolean publicProfile;

    @Column(name = "currently_reading_book_id")
    private UUID currentlyReadingBookId;

    @Column(nullable = false)
    private boolean enabled = true;

    @ElementCollection(fetch = FetchType.EAGER)
    @CollectionTable(name = "user_roles", joinColumns = @JoinColumn(name = "user_id"))
    @Column(name = "role")
    @Enumerated(EnumType.STRING)
    private Set<Role> roles = EnumSet.of(Role.USER);

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;

    @Column(name = "updated_at", nullable = false)
    private Instant updatedAt;

    public boolean isAdmin() {
        return roles.contains(Role.ADMIN);
    }
}
