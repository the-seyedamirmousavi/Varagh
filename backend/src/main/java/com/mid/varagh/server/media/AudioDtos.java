package com.mid.varagh.server.media;

import com.fasterxml.jackson.annotation.JsonInclude;
import jakarta.validation.constraints.Min;
import jakarta.validation.constraints.NotNull;

import java.util.List;
import java.util.UUID;

/** Request/response bodies of the audiobook endpoints. */
public final class AudioDtos {
    private AudioDtos() {
    }

    public record ChapterDto(String title, long startMs) {
    }

    public record TrackDto(UUID id, int position, String title, long durationMs, long sizeBytes, String contentType,
                           String streamUrl, List<ChapterDto> chapters) {
    }

    /** [progress] is the reader's saved position across all devices, or null if they never listened. */
    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record AudioManifest(UUID bookId, long totalDurationMs, List<TrackDto> tracks, ProgressDto progress) {
    }

    /** Timestamps are epoch milliseconds, like the rest of the API. */
    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record ProgressDto(UUID bookId, UUID trackId, long positionMs, boolean completed, long updatedAt) {
    }

    public record ProgressRequest(
            /** Track the position refers to. */
            @NotNull UUID trackId,
            @Min(0) long positionMs,
            boolean completed,
            /** Epoch millis on the device when the position was recorded. Omit to mean "now". */
            Long clientUpdatedAt) {
    }

    /** [applied] is false when the server already held a newer position: adopt [progress] instead. */
    public record ProgressResult(boolean applied, ProgressDto progress) {
    }
}
