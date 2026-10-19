package com.mid.varagh.server.catalog;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.Column;
import jakarta.persistence.Entity;
import jakarta.persistence.JoinColumn;
import jakarta.persistence.ManyToOne;
import jakarta.persistence.Table;
import lombok.Getter;
import lombok.Setter;

/** An optional chapter marker inside one audio track. */
@Entity
@Table(name = "audio_chapters")
@Getter
@Setter
public class AudioChapter extends AbstractEntity {

    @ManyToOne(optional = false)
    @JoinColumn(name = "track_id", nullable = false)
    private AudioTrack track;

    @Column(nullable = false)
    private int position;

    @Column(nullable = false)
    private String title;

    @Column(name = "start_ms", nullable = false)
    private long startMs;
}
