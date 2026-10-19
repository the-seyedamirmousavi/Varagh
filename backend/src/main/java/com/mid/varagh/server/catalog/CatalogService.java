package com.mid.varagh.server.catalog;

import com.mid.varagh.server.catalog.CatalogDtos.BookDetail;
import com.mid.varagh.server.catalog.CatalogDtos.BookMeta;
import com.mid.varagh.server.catalog.CatalogDtos.BookSummary;
import com.mid.varagh.server.catalog.CatalogDtos.CategoryDto;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.catalog.CategoryRepository;
import com.mid.varagh.server.commerce.EntitlementRepository;
import com.mid.varagh.server.common.ApiException;
import jakarta.persistence.criteria.Join;
import jakarta.persistence.criteria.JoinType;
import jakarta.persistence.criteria.Predicate;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.PageRequest;
import org.springframework.data.domain.Pageable;
import org.springframework.data.domain.Sort;
import org.springframework.data.jpa.domain.Specification;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Locale;
import java.util.Optional;
import java.util.Set;
import java.util.UUID;

/** Read side of the store. Only published CATALOG books are ever visible here. */
@Service
@Transactional(readOnly = true)
public class CatalogService {
    public static final int MAX_PAGE_SIZE = 50;

    /** Which content a reader is looking for. */
    public enum Format {
        /** Has a readable PDF. */
        PDF,
        /** Has an audiobook. */
        AUDIO,
        /** Has both. */
        BOTH
    }

    public enum BookSort {
        RECENT, TITLE, PRICE_ASC, PRICE_DESC
    }

    private final BookRepository books;
    private final CategoryRepository categories;
    private final EntitlementRepository entitlements;
    private final BookMapper mapper;

    public CatalogService(BookRepository books, CategoryRepository categories, EntitlementRepository entitlements,
                          BookMapper mapper) {
        this.books = books;
        this.categories = categories;
        this.entitlements = entitlements;
        this.mapper = mapper;
    }

    public PageResponse<BookSummary> list(String query, String categorySlug, String author, Format format,
                                          Boolean featured, BookSort sort, int page, int size, Optional<UUID> viewer) {
        Pageable pageable = PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), MAX_PAGE_SIZE), order(sort));
        Specification<Book> spec = storeVisible()
                .and(textMatches(query))
                .and(inCategory(categorySlug))
                .and(byAuthor(author))
                .and(hasFormat(format))
                .and(isFeatured(featured));
        Page<Book> result = books.findAll(spec, pageable);
        return PageResponse.of(withOwnership(result, viewer));
    }

    public List<BookSummary> featured(int limit, Optional<UUID> viewer) {
        Page<Book> result = books.findAll(storeVisible().and(isFeatured(true)),
                PageRequest.of(0, clampLimit(limit), order(BookSort.RECENT)));
        return withOwnership(result, viewer).getContent();
    }

    public List<BookSummary> recent(int limit, Optional<UUID> viewer) {
        Page<Book> result = books.findAll(storeVisible(), PageRequest.of(0, clampLimit(limit), order(BookSort.RECENT)));
        return withOwnership(result, viewer).getContent();
    }

    public BookDetail detail(UUID id, Optional<UUID> viewer) {
        Book book = visibleBook(id);
        Boolean owned = viewer.map(u -> entitlements.existsByUserIdAndBookIdAndStatus(u, id,
                com.mid.varagh.server.commerce.CommerceEnums.EntitlementStatus.ACTIVE)).orElse(null);
        return mapper.detail(book, owned);
    }

    /**
     * Search used by the library "add a book" flow (docs/api-contract.yaml): published store books
     * plus reader-submitted metadata. Drafts and archived books are never returned.
     */
    public List<BookMeta> searchMeta(String q) {
        String needle = q == null ? "" : q.trim();
        if (needle.length() < 2) {
            throw ApiException.invalid("QUERY_TOO_SHORT", "Query must be at least 2 characters");
        }
        Specification<Book> visible = (root, cq, cb) -> cb.or(
                cb.equal(root.get("origin"), BookOrigin.COMMUNITY),
                cb.and(cb.equal(root.get("origin"), BookOrigin.CATALOG),
                        cb.equal(root.get("status"), BookStatus.PUBLISHED)));
        return books.findAll(visible.and(textMatches(needle)),
                        PageRequest.of(0, 30, Sort.by("title").ascending())).stream()
                .map(mapper::meta).toList();
    }

    public List<CatalogDtos.AuthorDto> authors() {
        return books.authorCounts().stream()
                .map(row -> new CatalogDtos.AuthorDto((String) row[0], ((Number) row[1]).longValue())).toList();
    }

    public List<CategoryDto> categories() {
        return categories.findAllByOrderBySortOrderAscNameEnAsc().stream().map(CategoryDto::of).toList();
    }

    /** The one place that decides "is this book visible to ordinary users". */
    public Book visibleBook(UUID id) {
        return books.findById(id).filter(Book::isPublishedInStore)
                .orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found"));
    }

    private Page<BookSummary> withOwnership(Page<Book> page, Optional<UUID> viewer) {
        Set<UUID> owned = viewer.isPresent() && page.hasContent()
                ? entitlements.findActiveBookIds(viewer.get(), page.getContent().stream().map(Book::getId).toList())
                : Collections.emptySet();
        return page.map(b -> mapper.summary(b, viewer.isPresent() ? owned.contains(b.getId()) : null));
    }

    private static int clampLimit(int limit) {
        return Math.min(Math.max(limit, 1), MAX_PAGE_SIZE);
    }

    private static Sort order(BookSort sort) {
        return switch (sort == null ? BookSort.RECENT : sort) {
            case TITLE -> Sort.by(Sort.Order.asc("title"), Sort.Order.asc("id"));
            case PRICE_ASC -> Sort.by(Sort.Order.asc("priceAmount"), Sort.Order.asc("title"), Sort.Order.asc("id"));
            case PRICE_DESC -> Sort.by(Sort.Order.desc("priceAmount"), Sort.Order.asc("title"), Sort.Order.asc("id"));
            case RECENT -> Sort.by(Sort.Order.desc("publishedAt"), Sort.Order.asc("id"));
        };
    }

    // ---- specifications (also reused by the admin listing) ----

    static Specification<Book> storeVisible() {
        return (root, cq, cb) -> cb.and(
                cb.equal(root.get("origin"), BookOrigin.CATALOG),
                cb.equal(root.get("status"), BookStatus.PUBLISHED));
    }

    static Specification<Book> textMatches(String query) {
        return (root, cq, cb) -> {
            if (query == null || query.isBlank()) {
                return cb.conjunction();
            }
            String like = "%" + escapeLike(query.trim().toLowerCase(Locale.ROOT)) + "%";
            return cb.or(
                    cb.like(cb.lower(root.get("title")), like, '\\'),
                    cb.like(cb.lower(cb.coalesce(root.<String>get("author"), "")), like, '\\'));
        };
    }

    static Specification<Book> inCategory(String slug) {
        return (root, cq, cb) -> {
            if (slug == null || slug.isBlank()) {
                return cb.conjunction();
            }
            cq.distinct(true);
            Join<Book, Category> join = root.join("categories", JoinType.INNER);
            return cb.equal(join.get("slug"), slug);
        };
    }

    /** Exact (case-insensitive) author match: the value comes from the authors list, not free text. */
    static Specification<Book> byAuthor(String author) {
        return (root, cq, cb) -> author == null || author.isBlank() ? cb.conjunction()
                : cb.equal(cb.lower(root.<String>get("author")), author.trim().toLowerCase(Locale.ROOT));
    }

    static Specification<Book> hasFormat(Format format) {
        return (root, cq, cb) -> {
            if (format == null) {
                return cb.conjunction();
            }
            List<Predicate> p = new ArrayList<>();
            if (format == Format.PDF || format == Format.BOTH) {
                p.add(cb.isTrue(root.get("hasPdf")));
            }
            if (format == Format.AUDIO || format == Format.BOTH) {
                p.add(cb.isTrue(root.get("audiobookEnabled")));
                p.add(cb.greaterThan(root.<Integer>get("audioTrackCount"), 0));
            }
            return cb.and(p.toArray(Predicate[]::new));
        };
    }

    static Specification<Book> isFeatured(Boolean featured) {
        return (root, cq, cb) -> featured == null ? cb.conjunction() : cb.equal(root.get("featured"), featured);
    }

    static String escapeLike(String s) {
        return s.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_");
    }
}
