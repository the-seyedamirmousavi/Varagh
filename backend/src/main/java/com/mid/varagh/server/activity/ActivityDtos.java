package com.mid.varagh.server.activity;

import com.fasterxml.jackson.annotation.JsonInclude;
import com.fasterxml.jackson.annotation.JsonProperty;
import com.mid.varagh.server.catalog.CatalogDtos.BookMeta;
import jakarta.validation.Valid;
import jakarta.validation.constraints.Max;
import jakarta.validation.constraints.Min;
import jakarta.validation.constraints.NotBlank;
import jakarta.validation.constraints.NotNull;
import jakarta.validation.constraints.Size;

import java.util.List;
import java.util.UUID;

/** Bodies of the library, session, stats and social endpoints (docs/api-contract.yaml). Timestamps are epoch ms. */
public final class ActivityDtos {
    private ActivityDtos() {
    }

    public record BookMetaRequest(
            @NotBlank @Size(max = 300) String title,
            @Size(max = 200) String author,
            @Min(1) Integer pageCount,
            String coverUrl) {
    }

    public record LibraryEntryRequest(
            @NotNull @Valid BookMetaRequest bookMeta,
            @NotNull ReadingStatus status,
            @Min(0) @Max(5) Integer rating) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record LibraryEntryDto(UUID id, BookMeta book, ReadingStatus status, Integer rating, Float progressPercent,
                                  Integer currentPage, long updatedAt) {
    }

    public record ReadingSessionDto(
            @NotNull UUID bookId,
            @NotNull Long startedAt,
            @NotNull Long endedAt,
            @NotNull @Min(0) Integer pagesRead) {
    }

    public record ReadingStatsDto(long totalBooksFinished, long totalPagesRead, long totalMinutesRead,
                                  int currentStreakDays) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record PublicReaderDto(UUID id, String username, String displayName, String bio, String avatarUrl,
                                  BookMeta currentlyReading, int booksFinished,
                                  @JsonProperty("isFollowedByMe") boolean isFollowedByMe) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record FeedItemDto(UUID id, PublicReaderDto reader, BookMeta book, FeedType type, Float progressPercent,
                              long createdAt) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record FeedPageDto(List<FeedItemDto> items, String nextCursor) {
    }
}
