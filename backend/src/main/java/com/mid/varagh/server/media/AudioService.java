package com.mid.varagh.server.media;

import com.mid.varagh.server.activity.AudioProgress;
import com.mid.varagh.server.activity.AudioProgressRepository;
import com.mid.varagh.server.catalog.AudioTrack;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.catalog.AudioTrackRepository;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.commerce.EntitlementService;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.media.AudioDtos.AudioManifest;
import com.mid.varagh.server.media.AudioDtos.ChapterDto;
import com.mid.varagh.server.media.AudioDtos.ProgressDto;
import com.mid.varagh.server.media.AudioDtos.ProgressRequest;
import com.mid.varagh.server.media.AudioDtos.ProgressResult;
import com.mid.varagh.server.media.AudioDtos.TrackDto;
import org.springframework.core.io.Resource;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.PageRequest;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.util.List;
import java.util.Map;
import java.util.Optional;
import java.util.UUID;
import java.util.function.Function;
import java.util.stream.Collectors;

/**
 * Audiobook delivery for entitled readers.
 *
 * Progress conflict strategy: the position with the newest {@code clientUpdatedAt} wins (last
 * write wins by when the listening happened, not by when the request arrived), so an offline
 * device that syncs late cannot overwrite a newer position from another device. Timestamps in the
 * future are clamped to now + 5 min to limit the damage of a wrong device clock.
 */
@Service
public class AudioService {
    private static final Duration MAX_CLOCK_SKEW = Duration.ofMinutes(5);
    private static final long POSITION_TOLERANCE_MS = 5_000;
    private static final Instant EPOCH = Instant.EPOCH;

    private final EntitlementService access;
    private final AudioTrackRepository tracks;
    private final AudioProgressRepository progress;
    private final BookRepository books;
    private final StorageService storage;
    private final PublicUrls urls;
    private final Clock clock;

    public AudioService(EntitlementService access, AudioTrackRepository tracks, AudioProgressRepository progress,
                        BookRepository books, StorageService storage, PublicUrls urls, Clock clock) {
        this.access = access;
        this.tracks = tracks;
        this.progress = progress;
        this.books = books;
        this.storage = storage;
        this.urls = urls;
        this.clock = clock;
    }

    /** Entitlement check plus "does this book actually have an audiobook". */
    private Book requireAudio(UUID userId, UUID bookId) {
        return requireAudio(Optional.of(userId), bookId);
    }

    private Book requireAudio(Optional<UUID> userId, UUID bookId) {
        Book book = access.requireAccessOrFree(userId, bookId);
        if (!book.isAudiobookAvailable()) {
            throw ApiException.notFound("AUDIO_NOT_AVAILABLE", "This book has no audiobook");
        }
        return book;
    }

    @Transactional(readOnly = true)
    public AudioManifest manifest(UUID userId, UUID bookId) {
        return manifest(Optional.of(userId), bookId);
    }

    @Transactional(readOnly = true)
    public AudioManifest manifest(Optional<UUID> userId, UUID bookId) {
        Book book = requireAudio(userId, bookId);
        List<TrackDto> list = tracks.findByBookIdOrderByPositionAsc(bookId).stream()
                .map(t -> new TrackDto(t.getId(), t.getPosition(), t.getTitle(), t.getDurationMs(), t.getSizeBytes(),
                        t.getContentType(), urls.api("/books/" + bookId + "/audio/tracks/" + t.getId() + "/stream"),
                        t.getChapters().stream().map(c -> new ChapterDto(c.getTitle(), c.getStartMs())).toList()))
                .toList();
        return new AudioManifest(bookId, book.getAudioTotalDurationMs(), list,
                userId.flatMap(u -> current(u, bookId)).orElse(null));
    }

    public record TrackFile(Resource resource, String contentType, long sizeBytes, String sha256) {
    }

    @Transactional(readOnly = true)
    public TrackFile track(UUID userId, UUID bookId, UUID trackId) {
        return track(Optional.of(userId), bookId, trackId);
    }

    @Transactional(readOnly = true)
    public TrackFile track(Optional<UUID> userId, UUID bookId, UUID trackId) {
        requireAudio(userId, bookId);
        AudioTrack track = tracks.findByIdAndBookId(trackId, bookId)
                .orElseThrow(() -> ApiException.notFound("TRACK_NOT_FOUND", "Track not found"));
        return new TrackFile(storage.load(track.getStorageKey()), track.getContentType(), track.getSizeBytes(),
                track.getSha256());
    }

    @Transactional(readOnly = true)
    public Optional<ProgressDto> current(UUID userId, UUID bookId) {
        return progress.find(userId, bookId).filter(p -> p.getClientUpdatedAt().isAfter(EPOCH)).map(this::toDto);
    }

    @Transactional(readOnly = true)
    public Optional<ProgressDto> getProgress(UUID userId, UUID bookId) {
        requireAudio(userId, bookId);
        return current(userId, bookId);
    }

    @Transactional
    public ProgressResult saveProgress(UUID userId, UUID bookId, ProgressRequest request) {
        requireAudio(userId, bookId);
        AudioTrack track = tracks.findByIdAndBookId(request.trackId(), bookId)
                .orElseThrow(() -> ApiException.invalid("INVALID_TRACK", "The track does not belong to this book"));
        Instant now = Instant.now(clock);
        Instant maxAllowed = now.plus(MAX_CLOCK_SKEW);
        Instant clientTime = request.clientUpdatedAt() == null ? now : Instant.ofEpochMilli(request.clientUpdatedAt());
        if (clientTime.isAfter(maxAllowed)) {
            clientTime = maxAllowed;
        }
        if (!clientTime.isAfter(EPOCH)) {
            throw ApiException.invalid("INVALID_TIMESTAMP", "clientUpdatedAt must be a positive epoch time");
        }
        long position = Math.min(request.positionMs(), track.getDurationMs() + POSITION_TOLERANCE_MS);

        progress.insertPlaceholder(userId, bookId, EPOCH, now);
        AudioProgress row = progress.findForUpdate(userId, bookId).orElseThrow();
        if (!clientTime.isAfter(row.getClientUpdatedAt())) {
            return new ProgressResult(false, toDto(row));
        }
        row.setTrackId(track.getId());
        row.setPositionMs(position);
        row.setCompleted(request.completed());
        row.setClientUpdatedAt(clientTime);
        row.setUpdatedAt(now);
        progress.save(row);
        return new ProgressResult(true, toDto(row));
    }

    public record HistoryItem(UUID bookId, String title, String author, String coverUrl, long totalDurationMs,
                              ProgressDto progress) {
    }

    /** The reader's listening history, most recent first (placeholder rows without a real save are skipped). */
    @Transactional(readOnly = true)
    public PageResponse<HistoryItem> history(UUID userId, int page, int size) {
        Page<AudioProgress> rows = progress.findByUser(userId, EPOCH,
                PageRequest.of(Math.max(page, 0), Math.min(Math.max(size, 1), 50)));
        Map<UUID, Book> byId = books.findAllById(rows.map(r -> r.getId().bookId()).toList()).stream()
                .collect(Collectors.toMap(Book::getId, Function.identity()));
        return PageResponse.of(rows.map(r -> {
            Book b = byId.get(r.getId().bookId());
            String cover = b != null && b.isHasCover() ? urls.cover(b.getId(), b.getCoverVersion()) : null;
            return new HistoryItem(r.getId().bookId(), b == null ? null : b.getTitle(), b == null ? null : b.getAuthor(),
                    cover, b == null ? 0 : b.getAudioTotalDurationMs(), toDto(r));
        }));
    }

    private ProgressDto toDto(AudioProgress p) {
        return new ProgressDto(p.getId().bookId(), p.getTrackId(), p.getPositionMs(), p.isCompleted(),
                p.getClientUpdatedAt().toEpochMilli());
    }
}
