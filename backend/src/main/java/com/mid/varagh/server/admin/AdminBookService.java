package com.mid.varagh.server.admin;

import com.mid.varagh.server.admin.AdminDtos.AssetInfo;
import com.mid.varagh.server.admin.AdminDtos.BookRequest;
import com.mid.varagh.server.admin.AdminDtos.BookView;
import com.mid.varagh.server.admin.AdminDtos.CategoryRequest;
import com.mid.varagh.server.admin.AdminDtos.TrackView;
import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.catalog.AssetKind;
import com.mid.varagh.server.catalog.AudioTrackRepository;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookAsset;
import com.mid.varagh.server.catalog.BookAssetRepository;
import com.mid.varagh.server.catalog.BookOrigin;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.catalog.BookStatus;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.catalog.Category;
import com.mid.varagh.server.catalog.CategoryRepository;
import com.mid.varagh.server.commerce.EntitlementRepository;
import com.mid.varagh.server.commerce.OrderRepository;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.media.AudioDtos.ChapterDto;
import com.mid.varagh.server.media.StorageService;
import jakarta.persistence.criteria.Predicate;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.PageRequest;
import org.springframework.data.domain.Sort;
import org.springframework.data.jpa.domain.Specification;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.transaction.support.TransactionSynchronization;
import org.springframework.transaction.support.TransactionSynchronizationManager;

import java.time.Clock;
import java.time.Instant;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import java.util.TreeSet;
import java.util.UUID;
import java.util.stream.Collectors;

/** Catalog management for administrators. Every mutation is audited. */
@Service
public class AdminBookService {
    private final BookRepository books;
    private final CategoryRepository categories;
    private final BookAssetRepository assets;
    private final AudioTrackRepository tracks;
    private final OrderRepository orders;
    private final EntitlementRepository entitlements;
    private final StorageService storage;
    private final AuditService audit;
    private final VaraghProperties props;
    private final Clock clock;

    public AdminBookService(BookRepository books, CategoryRepository categories, BookAssetRepository assets,
                            AudioTrackRepository tracks, OrderRepository orders, EntitlementRepository entitlements,
                            StorageService storage, AuditService audit, VaraghProperties props, Clock clock) {
        this.books = books;
        this.categories = categories;
        this.assets = assets;
        this.tracks = tracks;
        this.orders = orders;
        this.entitlements = entitlements;
        this.storage = storage;
        this.audit = audit;
        this.props = props;
        this.clock = clock;
    }

    @Transactional
    public BookView create(UUID adminId, BookRequest request) {
        Instant now = Instant.now(clock);
        Book book = new Book();
        book.setOrigin(BookOrigin.CATALOG);
        book.setStatus(BookStatus.DRAFT);
        book.setCreatedAt(now);
        apply(book, request, true);
        book.setUpdatedAt(now);
        books.save(book);
        audit.admin(adminId, "BOOK_CREATED", "Book", book.getId(), "title=" + book.getTitle());
        return view(book);
    }

    @Transactional
    public BookView update(UUID adminId, UUID id, BookRequest request) {
        Book book = require(id);
        apply(book, request, false);
        guardPublishedHasContent(book);
        book.setUpdatedAt(Instant.now(clock));
        books.saveAndFlush(book);
        audit.admin(adminId, "BOOK_UPDATED", "Book", id, "price=" + book.getPriceAmount() + " " + book.getPriceCurrency());
        return view(book);
    }

    @Transactional(readOnly = true)
    public BookView get(UUID id) {
        return view(require(id));
    }

    @Transactional(readOnly = true)
    public PageResponse<BookView> list(String q, BookStatus status, int page, int size) {
        Specification<Book> spec = (root, cq, cb) -> {
            Predicate p = cb.equal(root.get("origin"), BookOrigin.CATALOG);
            if (status != null) {
                p = cb.and(p, cb.equal(root.get("status"), status));
            }
            if (q != null && !q.isBlank()) {
                String like = "%" + escape(q.trim().toLowerCase(Locale.ROOT)) + "%";
                p = cb.and(p, cb.or(cb.like(cb.lower(root.get("title")), like, '\\'),
                        cb.like(cb.lower(cb.coalesce(root.<String>get("author"), "")), like, '\\')));
            }
            return p;
        };
        Page<Book> result = books.findAll(spec, PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), 100),
                Sort.by(Sort.Order.desc("updatedAt"), Sort.Order.asc("id"))));
        return PageResponse.of(result.map(this::view));
    }

    @Transactional
    public BookView publish(UUID adminId, UUID id) {
        Book book = require(id);
        if (!book.isHasPdf() && !book.isAudiobookAvailable()) {
            throw ApiException.conflict("BOOK_HAS_NO_CONTENT",
                    "Upload a PDF or enable an audiobook with at least one track before publishing");
        }
        book.setStatus(BookStatus.PUBLISHED);
        if (book.getPublishedAt() == null) {
            book.setPublishedAt(Instant.now(clock));
        }
        book.setUpdatedAt(Instant.now(clock));
        books.save(book);
        audit.admin(adminId, "BOOK_PUBLISHED", "Book", id, null);
        return view(book);
    }

    /** Unpublished books vanish from the store; readers who bought them keep their access. */
    @Transactional
    public BookView unpublish(UUID adminId, UUID id) {
        return setStatus(adminId, id, BookStatus.DRAFT, "BOOK_UNPUBLISHED");
    }

    @Transactional
    public BookView archive(UUID adminId, UUID id) {
        return setStatus(adminId, id, BookStatus.ARCHIVED, "BOOK_ARCHIVED");
    }

    private BookView setStatus(UUID adminId, UUID id, BookStatus status, String action) {
        Book book = require(id);
        book.setStatus(status);
        book.setUpdatedAt(Instant.now(clock));
        books.save(book);
        audit.admin(adminId, action, "Book", id, null);
        return view(book);
    }

    @Transactional
    public BookView setAudiobookEnabled(UUID adminId, UUID id, boolean enabled) {
        Book book = require(id);
        book.setAudiobookEnabled(enabled);
        guardPublishedHasContent(book);
        book.setUpdatedAt(Instant.now(clock));
        books.save(book);
        audit.admin(adminId, "AUDIOBOOK_TOGGLED", "Book", id, "enabled=" + enabled);
        return view(book);
    }

    /** Only books nobody ever bought can be deleted; otherwise archive them. */
    @Transactional
    public void delete(UUID adminId, UUID id) {
        Book book = require(id);
        if (orders.existsByBookId(id) || entitlements.existsByBookId(id)) {
            throw ApiException.conflict("BOOK_HAS_PURCHASES", "This book has orders; archive it instead of deleting");
        }
        List<String> keys = assets.findByBookId(id).stream().map(BookAsset::getStorageKey).collect(Collectors.toList());
        tracks.findByBookIdOrderByPositionAsc(id).forEach(t -> keys.add(t.getStorageKey()));
        books.delete(book);
        audit.admin(adminId, "BOOK_DELETED", "Book", id, "title=" + book.getTitle());
        afterCommit(() -> keys.forEach(storage::delete));
    }

    // ---------------------------------------------------------------- categories

    @Transactional
    public Category createCategory(UUID adminId, CategoryRequest request) {
        if (categories.findBySlug(request.slug()).isPresent()) {
            throw ApiException.conflict("CATEGORY_EXISTS", "A category with this slug exists");
        }
        Category c = new Category();
        c.setSlug(request.slug());
        c.setNameFa(request.nameFa());
        c.setNameEn(request.nameEn());
        c.setSortOrder(request.sortOrder() == null ? 0 : request.sortOrder());
        categories.save(c);
        audit.admin(adminId, "CATEGORY_CREATED", "Category", c.getId(), request.slug());
        return c;
    }

    @Transactional
    public Category updateCategory(UUID adminId, UUID id, CategoryRequest request) {
        Category c = categories.findById(id).orElseThrow(() -> ApiException.notFound("CATEGORY_NOT_FOUND", "Category not found"));
        categories.findBySlug(request.slug()).filter(o -> !o.getId().equals(id)).ifPresent(o -> {
            throw ApiException.conflict("CATEGORY_EXISTS", "A category with this slug exists");
        });
        c.setSlug(request.slug());
        c.setNameFa(request.nameFa());
        c.setNameEn(request.nameEn());
        if (request.sortOrder() != null) {
            c.setSortOrder(request.sortOrder());
        }
        categories.save(c);
        audit.admin(adminId, "CATEGORY_UPDATED", "Category", id, request.slug());
        return c;
    }

    @Transactional
    public void deleteCategory(UUID adminId, UUID id) {
        Category c = categories.findById(id).orElseThrow(() -> ApiException.notFound("CATEGORY_NOT_FOUND", "Category not found"));
        categories.delete(c);
        categories.flush(); // surfaces a conflict (409) if books still use it
        audit.admin(adminId, "CATEGORY_DELETED", "Category", id, c.getSlug());
    }

    // ---------------------------------------------------------------- shared helpers

    Book require(UUID id) {
        return books.findById(id).filter(b -> b.getOrigin() == BookOrigin.CATALOG)
                .orElseThrow(() -> ApiException.notFound("BOOK_NOT_FOUND", "Book not found"));
    }

    private void apply(Book book, BookRequest r, boolean creating) {
        book.setTitle(r.title().trim());
        book.setAuthor(blankToNull(r.author()));
        book.setDescription(blankToNull(r.description()));
        if (r.language() != null) {
            book.setLanguage(r.language());
        } else if (creating) {
            book.setLanguage("fa");
        }
        book.setPageCount(r.pageCount());
        book.setPriceAmount(r.priceAmount());
        book.setPriceCurrency(r.priceCurrency() != null ? r.priceCurrency() : creating
                ? props.store().defaultCurrency() : book.getPriceCurrency());
        if (r.featured() != null) {
            book.setFeatured(r.featured());
        }
        if (r.audiobookEnabled() != null) {
            book.setAudiobookEnabled(r.audiobookEnabled());
        }
        if (r.categories() != null) {
            Set<String> slugs = r.categories();
            List<Category> found = slugs.isEmpty() ? List.of() : categories.findBySlugIn(slugs);
            if (found.size() != slugs.size()) {
                Set<String> known = found.stream().map(Category::getSlug).collect(Collectors.toSet());
                String missing = slugs.stream().filter(s -> !known.contains(s)).sorted().collect(Collectors.joining(", "));
                throw ApiException.invalid("UNKNOWN_CATEGORY", "Unknown category: " + missing);
            }
            book.setCategories(new HashSet<>(found));
        }
        if (r.tags() != null) {
            book.setTags(r.tags().stream().map(t -> t.trim().toLowerCase(Locale.ROOT)).filter(t -> !t.isEmpty())
                    .collect(Collectors.toCollection(HashSet::new)));
        }
        book.refreshNormalizedKey();
    }

    /** A published book must keep something to sell. */
    private void guardPublishedHasContent(Book book) {
        if (book.getStatus() == BookStatus.PUBLISHED && !book.isHasPdf() && !book.isAudiobookAvailable()) {
            throw ApiException.conflict("BOOK_WOULD_HAVE_NO_CONTENT",
                    "A published book needs a PDF or an available audiobook; unpublish it first");
        }
    }

    BookView view(Book b) {
        BookAsset pdf = assets.findByBookIdAndKindAndActiveTrue(b.getId(), AssetKind.PDF).orElse(null);
        List<TrackView> trackViews = tracks.findByBookIdOrderByPositionAsc(b.getId()).stream()
                .map(t -> new TrackView(t.getId(), t.getPosition(), t.getTitle(), t.getDurationMs(), t.getSizeBytes(),
                        t.getContentType(), t.getSha256(),
                        t.getChapters().stream().map(c -> new ChapterDto(c.getTitle(), c.getStartMs())).toList()))
                .toList();
        return new BookView(b.getId(), b.getTitle(), b.getAuthor(), b.getDescription(), b.getLanguage(), b.getPageCount(),
                b.getStatus(), b.getPriceAmount(), b.getPriceCurrency(), b.isFeatured(), b.isAudiobookEnabled(),
                b.isAudiobookAvailable(), b.isHasPdf(), b.isHasCover(), b.getAudioTrackCount(),
                b.getAudioTotalDurationMs(), b.getContentVersion(),
                b.getCategories().stream().map(Category::getSlug).collect(Collectors.toCollection(TreeSet::new)),
                new TreeSet<>(b.getTags()), b.getCreatedAt().toEpochMilli(), b.getUpdatedAt().toEpochMilli(),
                b.getPublishedAt() == null ? null : b.getPublishedAt().toEpochMilli(), b.getVersion(),
                pdf == null ? null : new AssetInfo(pdf.getSizeBytes(), pdf.getSha256(), pdf.getContentType(), pdf.getVersion()),
                trackViews);
    }

    static void afterCommit(Runnable action) {
        if (TransactionSynchronizationManager.isSynchronizationActive()) {
            TransactionSynchronizationManager.registerSynchronization(new TransactionSynchronization() {
                @Override
                public void afterCommit() {
                    action.run();
                }
            });
        } else {
            action.run();
        }
    }

    private static String blankToNull(String s) {
        return s == null || s.isBlank() ? null : s.trim();
    }

    private static String escape(String s) {
        return s.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_");
    }
}
