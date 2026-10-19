package com.mid.varagh.server.catalog;

import com.mid.varagh.server.common.AbstractEntity;
import jakarta.persistence.CollectionTable;
import jakarta.persistence.Column;
import jakarta.persistence.ElementCollection;
import jakarta.persistence.Entity;
import jakarta.persistence.EnumType;
import jakarta.persistence.Enumerated;
import jakarta.persistence.JoinColumn;
import jakarta.persistence.JoinTable;
import jakarta.persistence.ManyToMany;
import jakarta.persistence.Table;
import jakarta.persistence.Version;
import lombok.Getter;
import lombok.Setter;

import java.text.Normalizer;
import java.time.Instant;
import java.util.HashSet;
import java.util.Locale;
import java.util.Set;

@Entity
@Table(name = "books")
@Getter
@Setter
public class Book extends AbstractEntity {

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    private BookOrigin origin = BookOrigin.CATALOG;

    @Column(nullable = false)
    private String title;

    private String author;

    /** Normalised "title|author" used to match reader-submitted metadata to existing books. */
    @Column(name = "normalized_key", nullable = false)
    private String normalizedKey;

    @Column(columnDefinition = "text")
    private String description;

    @Column(nullable = false)
    private String language = "fa";

    @Column(name = "page_count")
    private Integer pageCount;

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    private BookStatus status = BookStatus.DRAFT;

    @Column(name = "price_amount", nullable = false)
    private long priceAmount;

    @Column(name = "price_currency", nullable = false)
    private String priceCurrency = "IRR";

    /** Admin switch: an audiobook is offered only if this is on AND at least one track exists. */
    @Column(name = "audiobook_enabled", nullable = false)
    private boolean audiobookEnabled;

    /** Denormalised from audio_tracks by AdminMediaService. */
    @Column(name = "audio_track_count", nullable = false)
    private int audioTrackCount;

    @Column(name = "audio_total_duration_ms", nullable = false)
    private long audioTotalDurationMs;

    /** Denormalised from book_assets by AdminMediaService. */
    @Column(name = "has_pdf", nullable = false)
    private boolean hasPdf;

    @Column(name = "has_cover", nullable = false)
    private boolean hasCover;

    /** Bumped when the cover changes; part of the cover URL so clients and CDNs refetch it. */
    @Column(name = "cover_version", nullable = false)
    private int coverVersion;

    /** Bumped whenever the PDF is replaced; clients use it to refresh their downloaded copy. */
    @Column(name = "content_version", nullable = false)
    private int contentVersion;

    @Column(nullable = false)
    private boolean featured;

    @Column(name = "published_at")
    private Instant publishedAt;

    @Column(name = "created_at", nullable = false)
    private Instant createdAt;

    @Column(name = "updated_at", nullable = false)
    private Instant updatedAt;

    @Version
    private long version;

    @ManyToMany
    @JoinTable(name = "book_categories",
            joinColumns = @JoinColumn(name = "book_id"),
            inverseJoinColumns = @JoinColumn(name = "category_id"))
    private Set<Category> categories = new HashSet<>();

    @ElementCollection
    @CollectionTable(name = "book_tags", joinColumns = @JoinColumn(name = "book_id"))
    @Column(name = "tag")
    private Set<String> tags = new HashSet<>();

    /** A real audiobook is on offer only when the admin enabled it and tracks exist. */
    public boolean isAudiobookAvailable() {
        return audiobookEnabled && audioTrackCount > 0;
    }

    public boolean isPublishedInStore() {
        return origin == BookOrigin.CATALOG && status == BookStatus.PUBLISHED;
    }

    public void refreshNormalizedKey() {
        this.normalizedKey = normalize(title) + "|" + normalize(author);
    }

    public static String normalize(String value) {
        if (value == null) {
            return "";
        }
        String folded = Normalizer.normalize(value, Normalizer.Form.NFKC)
                .toLowerCase(Locale.ROOT)
                .replace('ي', 'ی').replace('ك', 'ک') // Arabic yeh/kaf -> Persian
                .replaceAll("[\\p{Punct}\\p{M}\\s]+", " ")
                .trim();
        return folded.length() > 250 ? folded.substring(0, 250) : folded;
    }
}
