package com.mid.varagh.server.activity;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.Column;
import jakarta.persistence.Entity;
import jakarta.persistence.EnumType;
import jakarta.persistence.Enumerated;
import jakarta.persistence.Table;
import lombok.Getter;
import lombok.Setter;

import java.time.Instant;
import java.util.UUID;

/** A book on one reader's shelf with their status, rating and progress (the app's synced library). */
@Entity
@Table(name = "library_entries")
@Getter
@Setter
public class LibraryEntry extends AbstractEntity {

    @Column(name = "user_id", nullable = false)
    private UUID userId;

    @Column(name = "book_id", nullable = false)
    private UUID bookId;

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    private ReadingStatus status;

    private Integer rating;

    @Column(name = "progress_percent")
    private Float progressPercent;

    @Column(name = "current_page")
    private Integer currentPage;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;

    @Column(name = "updated_at", nullable = false)
    private Instant updatedAt;
}
