package com.mid.varagh.server.catalog;

import com.fasterxml.jackson.annotation.JsonInclude;

import java.util.List;
import java.util.UUID;

/** Response bodies of the catalog endpoints. */
public final class CatalogDtos {
    private CatalogDtos() {
    }

    public record Money(long amount, String currency) {
    }

    public record AuthorDto(String name, long bookCount) {
    }

    public record CategoryDto(String slug, String nameFa, String nameEn) {
        static CategoryDto of(Category c) {
            return new CategoryDto(c.getSlug(), c.getNameFa(), c.getNameEn());
        }
    }

    /** One entry of a list. [owned] is present only for signed-in callers. */
    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record BookSummary(
            UUID id,
            String title,
            String author,
            String coverUrl,
            Money price,
            boolean hasPdf,
            boolean hasAudiobook,
            long audioDurationMs,
            boolean featured,
            List<CategoryDto> categories,
            Long publishedAt,
            Boolean owned) {
    }

    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record BookDetail(
            UUID id,
            String title,
            String author,
            String description,
            String language,
            Integer pageCount,
            String coverUrl,
            Money price,
            boolean hasPdf,
            boolean hasAudiobook,
            int audioTrackCount,
            long audioDurationMs,
            int contentVersion,
            boolean featured,
            List<CategoryDto> categories,
            List<String> tags,
            Long publishedAt,
            Boolean owned) {
    }

    /** Shape of docs/api-contract.yaml#BookMeta, used by the library/social features. */
    @JsonInclude(JsonInclude.Include.NON_NULL)
    public record BookMeta(UUID id, String title, String author, Integer pageCount, String coverUrl) {
    }

    public record PageResponse<T>(List<T> items, int page, int size, long totalItems, int totalPages) {
        public static <T> PageResponse<T> of(org.springframework.data.domain.Page<T> page) {
            return new PageResponse<>(page.getContent(), page.getNumber(), page.getSize(),
                    page.getTotalElements(), page.getTotalPages());
        }
    }
}
