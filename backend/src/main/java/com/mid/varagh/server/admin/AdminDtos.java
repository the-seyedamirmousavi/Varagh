package com.mid.varagh.server.admin;

import com.fasterxml.jackson.annotation.JsonInclude;
import com.mid.varagh.server.catalog.BookStatus;
import com.mid.varagh.server.media.AudioDtos.ChapterDto;
import jakarta.validation.Valid;
import jakarta.validation.constraints.Email;
import jakarta.validation.constraints.Min;
import jakarta.validation.constraints.NotBlank;
import jakarta.validation.constraints.NotEmpty;
import jakarta.validation.constraints.NotNull;
import jakarta.validation.constraints.Pattern;
import jakarta.validation.constraints.Size;

import java.util.List;
import java.util.Set;
import java.util.UUID;

/** Request/response bodies of the administrative endpoints. Timestamps are epoch milliseconds. */
public final class AdminDtos {
    private AdminDtos() {
    }

    /** Create or fully update a book's metadata. Null optional fields keep the current value on update. */
    public record BookRequest(
            @NotBlank @Size(max = 300) String title,
            @Size(max = 200) String author,
            @Size(max = 20000) String description,
            @Pattern(regexp = "^[a-z]{2,3}$", message = "ISO 639 language code, e.g. fa or en") String language,
            @Min(1) Integer pageCount,
            @NotNull @Min(0) Long priceAmount,
            @Pattern(regexp = "^[A-Z]{3}$", message = "ISO 4217 currency code, e.g. IRR") String priceCurrency,
            @Size(max = 20) Set<@Size(min = 1, max = 60) String> categories,
            @Size(max = 30) Set<@Size(min = 1, max = 40) String> tags,
            Boolean featured,
            Boolean audiobookEnabled) {
    }

    public record AssetInfo(long sizeBytes, String sha256, String contentType, int version) {
    }

    public record TrackView(UUID id, int position, String title, long durationMs, long sizeBytes, String contentType,
                            String sha256, List<ChapterDto> chapters) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record BookView(
            UUID id,
            String title,
            String author,
            String description,
            String language,
            Integer pageCount,
            BookStatus status,
            long priceAmount,
            String priceCurrency,
            boolean featured,
            boolean audiobookEnabled,
            boolean audiobookAvailable,
            boolean hasPdf,
            boolean hasCover,
            int audioTrackCount,
            long audioTotalDurationMs,
            int contentVersion,
            Set<String> categories,
            Set<String> tags,
            long createdAt,
            long updatedAt,
            Long publishedAt,
            long version,
            AssetInfo pdf,
            List<TrackView> tracks) {
    }

    public record TrackUpdate(
            @Size(min = 1, max = 200) String title,
            @Min(1) Long durationMs,
            @Valid @Size(max = 500) List<ChapterDto> chapters) {
    }

    public record TrackOrder(@NotEmpty List<UUID> trackIds) {
    }

    public record AudiobookToggle(boolean enabled) {
    }

    public record CategoryRequest(
            @NotBlank @Pattern(regexp = "^[a-z0-9-]{1,60}$", message = "lower-case letters, digits and dashes") String slug,
            @NotBlank @Size(max = 80) String nameFa,
            @NotBlank @Size(max = 80) String nameEn,
            Integer sortOrder) {
    }

    public record RefundRequest(@Size(max = 200) String reason) {
    }

    public record AuditEntry(UUID id, long occurredAt, UUID actorId, String actorType, String action,
                             String entityType, String entityId, String details) {
    }

    public record GrantRequest(@NotBlank @Email String email, @NotNull UUID bookId) {
    }
}
