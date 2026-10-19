package com.mid.varagh.server.activity;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.activity.ActivityDtos.BookMetaRequest;
import com.mid.varagh.server.activity.ActivityDtos.LibraryEntryDto;
import com.mid.varagh.server.activity.ActivityDtos.LibraryEntryRequest;
import com.mid.varagh.server.activity.ActivityDtos.ReadingSessionDto;
import com.mid.varagh.server.activity.ActivityDtos.ReadingStatsDto;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookMapper;
import com.mid.varagh.server.catalog.BookOrigin;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.catalog.BookStatus;
import com.mid.varagh.server.common.ApiException;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.time.LocalDate;
import java.time.ZoneOffset;
import java.util.List;
import java.util.Map;
import java.util.UUID;
import java.util.function.Function;
import java.util.stream.Collectors;

/**
 * The reader's synced library (docs/api-contract.yaml). Entries reference shared books; books
 * submitted by readers are stored as COMMUNITY metadata, matched by normalised title and author.
 * Owning a library entry says nothing about owning the book's content: that is the entitlement.
 */
@Service
public class LibraryService {
    private final LibraryEntryRepository entries;
    private final ReadingSessionRepository sessions;
    private final FeedEventRepository feed;
    private final BookRepository books;
    private final BookMapper mapper;
    private final Clock clock;

    public LibraryService(LibraryEntryRepository entries, ReadingSessionRepository sessions, FeedEventRepository feed,
                          BookRepository books, BookMapper mapper, Clock clock) {
        this.entries = entries;
        this.sessions = sessions;
        this.feed = feed;
        this.books = books;
        this.mapper = mapper;
        this.clock = clock;
    }

    @Transactional(readOnly = true)
    public List<LibraryEntryDto> list(UUID userId) {
        List<LibraryEntry> rows = entries.findByUserIdOrderByUpdatedAtDesc(userId);
        Map<UUID, Book> byId = books.findAllById(rows.stream().map(LibraryEntry::getBookId).toList()).stream()
                .collect(Collectors.toMap(Book::getId, Function.identity()));
        return rows.stream().map(e -> dto(e, byId.get(e.getBookId()))).toList();
    }

    /** Idempotent: a book already on the shelf returns the existing entry unchanged. */
    @Transactional
    public LibraryEntryDto add(UUID userId, LibraryEntryRequest request) {
        Book book = matchOrCreate(request.bookMeta());
        LibraryEntry existing = entries.findByUserIdAndBookId(userId, book.getId()).orElse(null);
        if (existing != null) {
            return dto(existing, book);
        }
        Instant now = Instant.now(clock);
        LibraryEntry entry = new LibraryEntry();
        entry.setUserId(userId);
        entry.setBookId(book.getId());
        entry.setStatus(request.status());
        entry.setRating(request.rating());
        entry.setCreatedAt(now);
        entry.setUpdatedAt(now);
        entries.save(entry);
        recordTransition(entry, null);
        return dto(entry, book);
    }

    /** Applies only the fields present in [patch]; bumps updatedAt. */
    @Transactional
    public LibraryEntryDto patch(UUID userId, UUID entryId, JsonNode patch) {
        if (patch == null || !patch.isObject()) {
            throw ApiException.badRequest("BAD_REQUEST", "Expected a JSON object");
        }
        LibraryEntry entry = entries.findByIdAndUserId(entryId, userId)
                .orElseThrow(() -> ApiException.notFound("LIBRARY_ENTRY_NOT_FOUND", "Library entry not found"));
        ReadingStatus before = entry.getStatus();
        if (patch.has("status") && !patch.get("status").isNull()) {
            try {
                entry.setStatus(ReadingStatus.valueOf(patch.get("status").asText()));
            } catch (IllegalArgumentException e) {
                throw ApiException.invalid("INVALID_STATUS", "Unknown reading status");
            }
        }
        if (patch.has("rating")) {
            JsonNode node = patch.get("rating");
            if (node.isNull()) {
                entry.setRating(null);
            } else if (node.isInt() && node.asInt() >= 0 && node.asInt() <= 5) {
                entry.setRating(node.asInt());
            } else {
                throw ApiException.invalid("INVALID_RATING", "rating must be 0..5");
            }
        }
        if (patch.has("progressPercent") && patch.get("progressPercent").isNumber()) {
            double p = patch.get("progressPercent").asDouble();
            if (p < 0 || p > 1) {
                throw ApiException.invalid("INVALID_PROGRESS", "progressPercent must be between 0 and 1");
            }
            entry.setProgressPercent((float) p);
        }
        if (patch.has("currentPage") && patch.get("currentPage").isInt()) {
            if (patch.get("currentPage").asInt() < 0) {
                throw ApiException.invalid("INVALID_PAGE", "currentPage must be zero or more");
            }
            entry.setCurrentPage(patch.get("currentPage").asInt());
        }
        entry.setUpdatedAt(Instant.now(clock));
        entries.save(entry);
        if (before != entry.getStatus()) {
            recordTransition(entry, before);
        }
        return dto(entry, books.findById(entry.getBookId()).orElseThrow());
    }

    @Transactional
    public void delete(UUID userId, UUID entryId) {
        LibraryEntry entry = entries.findByIdAndUserId(entryId, userId)
                .orElseThrow(() -> ApiException.notFound("LIBRARY_ENTRY_NOT_FOUND", "Library entry not found"));
        entries.delete(entry);
    }

    /** Batch upload, idempotent on (user, book, startedAt). */
    @Transactional
    public void uploadSessions(UUID userId, List<ReadingSessionDto> batch) {
        if (batch.size() > 500) {
            throw ApiException.invalid("TOO_MANY_SESSIONS", "At most 500 sessions per request");
        }
        Instant now = Instant.now(clock);
        for (ReadingSessionDto s : batch) {
            Instant start = Instant.ofEpochMilli(s.startedAt());
            Instant end = Instant.ofEpochMilli(s.endedAt());
            if (end.isBefore(start) || Duration.between(start, end).toHours() > 24 || start.isAfter(now.plus(Duration.ofDays(1)))) {
                throw ApiException.invalid("INVALID_SESSION", "Session times are invalid");
            }
            if (!books.existsById(s.bookId())) {
                throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found: " + s.bookId());
            }
            sessions.insertIgnoringDuplicate(UUID.randomUUID(), userId, s.bookId(), start, end, s.pagesRead());
        }
    }

    @Transactional(readOnly = true)
    public ReadingStatsDto stats(UUID userId) {
        long minutes = Math.round(sessions.totalSeconds(userId) / 60.0);
        return new ReadingStatsDto(entries.countFinished(userId), sessions.totalPages(userId), minutes, streak(userId));
    }

    /** Consecutive UTC days with reading, counting back from today (or yesterday if today has none yet). */
    private int streak(UUID userId) {
        List<LocalDate> days = sessions.activeDays(userId).stream().map(java.sql.Date::toLocalDate).toList();
        LocalDate cursor = LocalDate.now(clock.withZone(ZoneOffset.UTC));
        if (days.isEmpty() || (!days.get(0).equals(cursor) && !days.get(0).equals(cursor.minusDays(1)))) {
            return 0;
        }
        cursor = days.get(0);
        int streak = 0;
        for (LocalDate day : days) {
            if (day.equals(cursor)) {
                streak++;
                cursor = cursor.minusDays(1);
            } else if (day.isBefore(cursor)) {
                break;
            }
        }
        return streak;
    }

    private Book matchOrCreate(BookMetaRequest meta) {
        Book probe = new Book();
        probe.setTitle(meta.title().trim());
        probe.setAuthor(meta.author() == null || meta.author().isBlank() ? null : meta.author().trim());
        probe.refreshNormalizedKey();
        for (Book candidate : books.findByNormalizedKey(probe.getNormalizedKey())) {
            boolean visible = candidate.getOrigin() == BookOrigin.COMMUNITY || candidate.getStatus() == BookStatus.PUBLISHED;
            if (visible) {
                if (candidate.getPageCount() == null && meta.pageCount() != null && candidate.getOrigin() == BookOrigin.COMMUNITY) {
                    candidate.setPageCount(meta.pageCount());
                    books.save(candidate);
                }
                return candidate;
            }
        }
        Instant now = Instant.now(clock);
        probe.setOrigin(BookOrigin.COMMUNITY);
        probe.setStatus(BookStatus.PUBLISHED);
        probe.setPageCount(meta.pageCount());
        probe.setCreatedAt(now);
        probe.setUpdatedAt(now);
        return books.save(probe);
    }

    private void recordTransition(LibraryEntry entry, ReadingStatus before) {
        FeedType type = switch (entry.getStatus()) {
            case READING -> before == ReadingStatus.ABANDONED || before == ReadingStatus.READING ? FeedType.READING : FeedType.STARTED;
            case FINISHED -> FeedType.FINISHED;
            default -> null;
        };
        if (type == null) {
            return;
        }
        FeedEvent event = new FeedEvent();
        event.setUserId(entry.getUserId());
        event.setBookId(entry.getBookId());
        event.setType(type);
        event.setProgressPercent(entry.getProgressPercent());
        event.setCreatedAt(Instant.now(clock));
        feed.save(event);
    }

    private LibraryEntryDto dto(LibraryEntry e, Book book) {
        return new LibraryEntryDto(e.getId(), mapper.meta(book), e.getStatus(), e.getRating(), e.getProgressPercent(),
                e.getCurrentPage(), e.getUpdatedAt().toEpochMilli());
    }
}
