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

/** "Reader X started / is reading / finished book Y". Visibility is decided at read time by the reader's privacy flag. */
@Entity
@Table(name = "feed_events")
@Getter
@Setter
public class FeedEvent extends AbstractEntity {

    @Column(name = "user_id", nullable = false)
    private UUID userId;

    @Column(name = "book_id", nullable = false)
    private UUID bookId;

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    private FeedType type;

    @Column(name = "progress_percent")
    private Float progressPercent;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;
}
