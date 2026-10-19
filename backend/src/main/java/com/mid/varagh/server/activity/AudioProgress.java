package com.mid.varagh.server.activity;

import jakarta.persistence.Column;
import jakarta.persistence.Embeddable;
import jakarta.persistence.EmbeddedId;
import jakarta.persistence.Entity;
import jakarta.persistence.PostLoad;
import jakarta.persistence.PostPersist;
import jakarta.persistence.Table;
import jakarta.persistence.Transient;
import lombok.Getter;
import lombok.Setter;
import org.springframework.data.domain.Persistable;

import java.io.Serializable;
import java.time.Instant;
import java.util.Objects;
import java.util.UUID;

/** Where one user stopped listening to one book. One row per (user, book). */
@Entity
@Table(name = "audio_progress")
@Getter
@Setter
public class AudioProgress implements Persistable<AudioProgress.Key> {

    @Embeddable
    public record Key(@Column(name = "user_id") UUID userId, @Column(name = "book_id") UUID bookId)
            implements Serializable {
    }

    @EmbeddedId
    private Key id;

    @Column(name = "track_id")
    private UUID trackId;

    @Column(name = "position_ms", nullable = false)
    private long positionMs;

    @Column(nullable = false)
    private boolean completed;

    /** When the position was recorded on the device; decides conflicts between devices. */
    @Column(name = "client_updated_at", nullable = false)
    private Instant clientUpdatedAt;

    /** When the server stored it. */
    @Column(name = "updated_at", nullable = false)
    private Instant updatedAt;

    @Transient
    private boolean isNew = true;

    protected AudioProgress() {
    }

    public AudioProgress(UUID userId, UUID bookId) {
        this.id = new Key(userId, bookId);
    }

    @Override
    public Key getId() {
        return id;
    }

    @Override
    public boolean isNew() {
        return isNew;
    }

    @PostLoad
    @PostPersist
    void markNotNew() {
        this.isNew = false;
    }

    @Override
    public boolean equals(Object o) {
        return o instanceof AudioProgress other && Objects.equals(id, other.id);
    }

    @Override
    public int hashCode() {
        return Objects.hashCode(id);
    }
}
