package com.mid.varagh.server.catalog;

import com.mid.varagh.server.catalog.CatalogDtos.BookDetail;
import com.mid.varagh.server.catalog.CatalogDtos.BookMeta;
import com.mid.varagh.server.catalog.CatalogDtos.BookSummary;
import com.mid.varagh.server.catalog.CatalogDtos.CategoryDto;
import com.mid.varagh.server.catalog.CatalogDtos.Money;
import com.mid.varagh.server.config.PublicUrls;
import org.springframework.stereotype.Component;

import java.util.Comparator;
import java.util.List;

/** Entity to DTO mapping. Call inside a transaction (categories and tags are lazy). */
@Component
public class BookMapper {
    private final PublicUrls urls;

    public BookMapper(PublicUrls urls) {
        this.urls = urls;
    }

    public BookSummary summary(Book b, Boolean owned) {
        return new BookSummary(b.getId(), b.getTitle(), b.getAuthor(), coverUrl(b), price(b), b.isHasPdf(),
                b.isAudiobookAvailable(), b.isAudiobookAvailable() ? b.getAudioTotalDurationMs() : 0,
                b.isFeatured(), categories(b), b.getPublishedAt() == null ? null : b.getPublishedAt().toEpochMilli(),
                owned);
    }

    public BookDetail detail(Book b, Boolean owned) {
        return new BookDetail(b.getId(), b.getTitle(), b.getAuthor(), b.getDescription(), b.getLanguage(),
                b.getPageCount(), coverUrl(b), price(b), b.isHasPdf(), b.isAudiobookAvailable(),
                b.isAudiobookAvailable() ? b.getAudioTrackCount() : 0,
                b.isAudiobookAvailable() ? b.getAudioTotalDurationMs() : 0, b.getContentVersion(), b.isFeatured(),
                categories(b), b.getTags().stream().sorted().toList(),
                b.getPublishedAt() == null ? null : b.getPublishedAt().toEpochMilli(), owned);
    }

    public BookMeta meta(Book b) {
        return new BookMeta(b.getId(), b.getTitle(), b.getAuthor(), b.getPageCount(), coverUrl(b));
    }

    public Money price(Book b) {
        return new Money(b.getPriceAmount(), b.getPriceCurrency());
    }

    private String coverUrl(Book b) {
        return b.isHasCover() ? urls.cover(b.getId(), b.getCoverVersion()) : null;
    }

    private List<CategoryDto> categories(Book b) {
        return b.getCategories().stream()
                .sorted(Comparator.comparingInt(Category::getSortOrder).thenComparing(Category::getSlug))
                .map(CategoryDto::of).toList();
    }
}
