package com.mid.varagh.server.catalog;

import com.mid.varagh.server.catalog.CatalogDtos.BookDetail;
import com.mid.varagh.server.catalog.CatalogDtos.BookMeta;
import com.mid.varagh.server.catalog.CatalogDtos.BookSummary;
import com.mid.varagh.server.catalog.CatalogDtos.CategoryDto;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.tags.Tag;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

import java.util.List;
import java.util.Locale;
import java.util.UUID;

/**
 * Public store catalog. Anonymous callers get metadata; signed-in callers additionally get the
 * "owned" flag. Drafts and archived books are indistinguishable from non-existent ones (404).
 */
@RestController
@RequestMapping("/v1")
@Tag(name = "catalog")
public class CatalogController {
    private final CatalogService catalog;

    public CatalogController(CatalogService catalog) {
        this.catalog = catalog;
    }

    @Operation(summary = "List published books",
            description = "Filters: q (title/author), category (slug), author (exact name from /books/authors), "
                    + "format (PDF|AUDIO|BOTH), featured. "
                    + "sort: RECENT (default), TITLE, PRICE_ASC, PRICE_DESC. size is capped at 50.")
    @GetMapping("/books")
    public PageResponse<BookSummary> list(
            @RequestParam(required = false) String q,
            @RequestParam(required = false) String category,
            @RequestParam(required = false) String author,
            @RequestParam(required = false) String format,
            @RequestParam(required = false) Boolean featured,
            @RequestParam(required = false) String sort,
            @RequestParam(defaultValue = "0") int page,
            @RequestParam(defaultValue = "20") int size) {
        return catalog.list(q, category, author, parse(CatalogService.Format.class, format, "format"), featured,
                parse(CatalogService.BookSort.class, sort, "sort"), page, size, CurrentUser.id());
    }

    @Operation(summary = "Featured books")
    @GetMapping("/books/featured")
    public List<BookSummary> featured(@RequestParam(defaultValue = "10") int limit) {
        return catalog.featured(limit, CurrentUser.id());
    }

    @Operation(summary = "Recently added books")
    @GetMapping("/books/recent")
    public List<BookSummary> recent(@RequestParam(defaultValue = "10") int limit) {
        return catalog.recent(limit, CurrentUser.id());
    }

    @Operation(summary = "Search book metadata (library 'add a book' flow)")
    @GetMapping("/books/search")
    public List<BookMeta> search(@RequestParam String q) {
        return catalog.searchMeta(q);
    }

    @Operation(summary = "Book details, price and available formats")
    @GetMapping("/books/{id}")
    public BookDetail detail(@PathVariable UUID id) {
        return catalog.detail(id, CurrentUser.id());
    }

    @Operation(summary = "Authors of published books with their book counts (for the author filter)")
    @GetMapping("/books/authors")
    public List<CatalogDtos.AuthorDto> authors() {
        return catalog.authors();
    }

    @Operation(summary = "Categories")
    @GetMapping("/categories")
    public List<CategoryDto> categories() {
        return catalog.categories();
    }

    private static <E extends Enum<E>> E parse(Class<E> type, String value, String param) {
        if (value == null || value.isBlank()) {
            return null;
        }
        try {
            return Enum.valueOf(type, value.trim().toUpperCase(Locale.ROOT));
        } catch (IllegalArgumentException e) {
            throw ApiException.invalid("INVALID_" + param.toUpperCase(Locale.ROOT), "Unsupported " + param + ": " + value);
        }
    }
}
