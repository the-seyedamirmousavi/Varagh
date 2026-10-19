package com.mid.varagh.server.admin;

import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.admin.AdminDtos.AudiobookToggle;
import com.mid.varagh.server.admin.AdminDtos.BookRequest;
import com.mid.varagh.server.admin.AdminDtos.BookView;
import com.mid.varagh.server.admin.AdminDtos.CategoryRequest;
import com.mid.varagh.server.admin.AdminDtos.GrantRequest;
import com.mid.varagh.server.admin.AdminDtos.RefundRequest;
import com.mid.varagh.server.admin.AdminDtos.TrackOrder;
import com.mid.varagh.server.admin.AdminDtos.TrackUpdate;
import com.mid.varagh.server.audit.AuditLogRepository;
import com.mid.varagh.server.catalog.BookStatus;
import com.mid.varagh.server.catalog.CatalogDtos.CategoryDto;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.commerce.CommerceDtos.OrderView;
import com.mid.varagh.server.commerce.CommerceEnums.EntitlementSource;
import com.mid.varagh.server.commerce.EntitlementService;
import com.mid.varagh.server.commerce.OrderRepository;
import com.mid.varagh.server.commerce.OrderService;
import com.mid.varagh.server.commerce.payment.PaymentService;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.media.AudioDtos.ChapterDto;
import com.mid.varagh.server.media.ContentService;
import com.mid.varagh.server.security.CurrentUser;
import com.mid.varagh.server.user.UserRepository;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.validation.Valid;
import org.springframework.core.io.Resource;
import org.springframework.data.domain.PageRequest;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.DeleteMapping;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PatchMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.PutMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RequestPart;
import org.springframework.web.bind.annotation.ResponseStatus;
import org.springframework.web.bind.annotation.RestController;
import org.springframework.web.multipart.MultipartFile;

import java.util.List;
import java.util.UUID;

/**
 * Administration API. Every route under /v1/admin requires the ADMIN role (enforced in
 * SecurityConfig, before the request reaches this class).
 */
@RestController
@RequestMapping("/v1/admin")
@Tag(name = "admin")
public class AdminController {
    private final AdminBookService books;
    private final AdminMediaService media;
    private final ContentService content;
    private final OrderService orderService;
    private final OrderRepository orders;
    private final PaymentService payments;
    private final EntitlementService entitlements;
    private final UserRepository users;
    private final AuditLogRepository auditLog;
    private final ObjectMapper mapper;

    public AdminController(AdminBookService books, AdminMediaService media, ContentService content,
                           OrderService orderService, OrderRepository orders, PaymentService payments,
                           EntitlementService entitlements, UserRepository users, AuditLogRepository auditLog,
                           ObjectMapper mapper) {
        this.books = books;
        this.media = media;
        this.content = content;
        this.orderService = orderService;
        this.orders = orders;
        this.payments = payments;
        this.entitlements = entitlements;
        this.users = users;
        this.auditLog = auditLog;
        this.mapper = mapper;
    }

    // ---------------------------------------------------------------- books

    @Operation(summary = "List all books including drafts")
    @GetMapping("/books")
    public PageResponse<BookView> list(@RequestParam(required = false) String q,
                                       @RequestParam(required = false) BookStatus status,
                                       @RequestParam(defaultValue = "0") int page,
                                       @RequestParam(defaultValue = "20") int size) {
        return books.list(q, status, page, size);
    }

    @Operation(summary = "Create a book (as a draft)")
    @PostMapping("/books")
    @ResponseStatus(HttpStatus.CREATED)
    public BookView create(@Valid @RequestBody BookRequest request) {
        return books.create(CurrentUser.requireId(), request);
    }

    @GetMapping("/books/{id}")
    public BookView get(@PathVariable UUID id) {
        return books.get(id);
    }

    @Operation(summary = "Update a book's metadata and price")
    @PutMapping("/books/{id}")
    public BookView update(@PathVariable UUID id, @Valid @RequestBody BookRequest request) {
        return books.update(CurrentUser.requireId(), id, request);
    }

    @Operation(summary = "Publish: the book becomes visible and purchasable")
    @PostMapping("/books/{id}/publish")
    public BookView publish(@PathVariable UUID id) {
        return books.publish(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Unpublish: hidden from the store, owners keep access")
    @PostMapping("/books/{id}/unpublish")
    public BookView unpublish(@PathVariable UUID id) {
        return books.unpublish(CurrentUser.requireId(), id);
    }

    @PostMapping("/books/{id}/archive")
    public BookView archive(@PathVariable UUID id) {
        return books.archive(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Delete a book that was never ordered")
    @DeleteMapping("/books/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void delete(@PathVariable UUID id) {
        books.delete(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Turn the audiobook on or off for this book, independently of everything else")
    @PutMapping("/books/{id}/audiobook")
    public BookView audiobook(@PathVariable UUID id, @RequestBody AudiobookToggle toggle) {
        return books.setAudiobookEnabled(CurrentUser.requireId(), id, toggle.enabled());
    }

    // ---------------------------------------------------------------- files

    @Operation(summary = "Upload or replace the PDF (multipart field 'file'); bumps contentVersion")
    @PostMapping(value = "/books/{id}/content", consumes = MediaType.MULTIPART_FORM_DATA_VALUE)
    public BookView uploadPdf(@PathVariable UUID id, @RequestPart("file") MultipartFile file) {
        return media.uploadPdf(CurrentUser.requireId(), id, file);
    }

    @DeleteMapping("/books/{id}/content")
    public BookView removePdf(@PathVariable UUID id) {
        return media.removePdf(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Upload or replace the cover image (JPEG, PNG or WebP)")
    @PostMapping(value = "/books/{id}/cover", consumes = MediaType.MULTIPART_FORM_DATA_VALUE)
    public BookView uploadCover(@PathVariable UUID id, @RequestPart("file") MultipartFile file) {
        return media.uploadCover(CurrentUser.requireId(), id, file);
    }

    @Operation(summary = "Cover preview for admins, including drafts")
    @GetMapping("/books/{id}/cover")
    public ResponseEntity<Resource> coverPreview(@PathVariable UUID id) {
        ContentService.FileInfo f = content.coverForAdmin(id);
        return ResponseEntity.ok().contentType(MediaType.parseMediaType(f.contentType())).body(f.resource());
    }

    @Operation(summary = "Add an audio track (multipart: file, title, durationMs, optional position, optional chapters as JSON)")
    @PostMapping(value = "/books/{id}/audio/tracks", consumes = MediaType.MULTIPART_FORM_DATA_VALUE)
    public BookView addTrack(@PathVariable UUID id,
                             @RequestPart("file") MultipartFile file,
                             @RequestParam String title,
                             @RequestParam long durationMs,
                             @RequestParam(required = false) Integer position,
                             @RequestParam(required = false) String chapters) {
        return media.addTrack(CurrentUser.requireId(), id, file, title, durationMs, position, parseChapters(chapters));
    }

    @PatchMapping("/books/{id}/audio/tracks/{trackId}")
    public BookView updateTrack(@PathVariable UUID id, @PathVariable UUID trackId, @Valid @RequestBody TrackUpdate update) {
        return media.updateTrack(CurrentUser.requireId(), id, trackId, update);
    }

    @PutMapping("/books/{id}/audio/tracks/order")
    public BookView reorder(@PathVariable UUID id, @Valid @RequestBody TrackOrder order) {
        return media.reorderTracks(CurrentUser.requireId(), id, order.trackIds());
    }

    @DeleteMapping("/books/{id}/audio/tracks/{trackId}")
    public BookView deleteTrack(@PathVariable UUID id, @PathVariable UUID trackId) {
        return media.deleteTrack(CurrentUser.requireId(), id, trackId);
    }

    private List<ChapterDto> parseChapters(String json) {
        if (json == null || json.isBlank()) {
            return List.of();
        }
        try {
            return mapper.readValue(json, new TypeReference<List<ChapterDto>>() {
            });
        } catch (JsonProcessingException e) {
            throw ApiException.invalid("INVALID_CHAPTERS", "chapters must be a JSON array of {title, startMs}");
        }
    }

    // ---------------------------------------------------------------- categories

    @PostMapping("/categories")
    @ResponseStatus(HttpStatus.CREATED)
    public CategoryDto createCategory(@Valid @RequestBody CategoryRequest request) {
        var c = books.createCategory(CurrentUser.requireId(), request);
        return new CategoryDto(c.getSlug(), c.getNameFa(), c.getNameEn());
    }

    @PutMapping("/categories/{id}")
    public CategoryDto updateCategory(@PathVariable UUID id, @Valid @RequestBody CategoryRequest request) {
        var c = books.updateCategory(CurrentUser.requireId(), id, request);
        return new CategoryDto(c.getSlug(), c.getNameFa(), c.getNameEn());
    }

    @DeleteMapping("/categories/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void deleteCategory(@PathVariable UUID id) {
        books.deleteCategory(CurrentUser.requireId(), id);
    }

    // ---------------------------------------------------------------- orders, refunds, entitlements

    @Operation(summary = "All orders, newest first")
    @GetMapping("/orders")
    public PageResponse<OrderView> orders(@RequestParam(defaultValue = "0") int page,
                                          @RequestParam(defaultValue = "20") int size) {
        return PageResponse.of(orders.findAllByOrderByCreatedAtDesc(
                PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), 100))).map(orderService::view));
    }

    @Operation(summary = "Record a refund: the order becomes REFUNDED and the entitlement is revoked",
            description = "Money is returned in the payment gateway's panel; this keeps the books and access in sync.")
    @PostMapping("/orders/{id}/refund")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void refund(@PathVariable UUID id, @Valid @RequestBody(required = false) RefundRequest request) {
        payments.refund(CurrentUser.requireId(), id, request == null ? null : request.reason());
    }

    @Operation(summary = "Grant a book to a reader without payment (e.g. a gift or support case)")
    @PostMapping("/entitlements")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void grant(@Valid @RequestBody GrantRequest request) {
        var user = users.findByEmail(request.email().trim())
                .orElseThrow(() -> ApiException.notFound("USER_NOT_FOUND", "No account with this e-mail"));
        entitlements.grant(user.getId(), request.bookId(), null, EntitlementSource.ADMIN_GRANT);
    }

    @Operation(summary = "Revoke a reader's access to a book")
    @DeleteMapping("/users/{userId}/entitlements/{bookId}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void revoke(@PathVariable UUID userId, @PathVariable UUID bookId,
                       @RequestParam(required = false) String reason) {
        entitlements.revoke(userId, bookId, reason == null ? "admin" : reason);
    }

    @Operation(summary = "Audit trail of one entity, e.g. an order id")
    @GetMapping("/audit")
    public List<AdminDtos.AuditEntry> audit(@RequestParam String entityType, @RequestParam String entityId) {
        return auditLog.findByEntityTypeAndEntityIdOrderByOccurredAtAsc(entityType, entityId).stream()
                .map(a -> new AdminDtos.AuditEntry(a.getId(), a.getOccurredAt().toEpochMilli(), a.getActorId(),
                        a.getActorType(), a.getAction(), a.getEntityType(), a.getEntityId(), a.getDetails()))
                .toList();
    }
}
