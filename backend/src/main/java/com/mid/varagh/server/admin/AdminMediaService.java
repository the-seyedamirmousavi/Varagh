package com.mid.varagh.server.admin;

import com.mid.varagh.server.admin.AdminDtos.BookView;
import com.mid.varagh.server.admin.AdminDtos.TrackUpdate;
import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.catalog.AssetKind;
import com.mid.varagh.server.catalog.AudioChapter;
import com.mid.varagh.server.catalog.AudioTrack;
import com.mid.varagh.server.catalog.AudioTrackRepository;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookAsset;
import com.mid.varagh.server.catalog.BookAssetRepository;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.catalog.BookStatus;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.media.AudioDtos.ChapterDto;
import com.mid.varagh.server.media.ContentSniffer;
import com.mid.varagh.server.media.StorageService;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.web.multipart.MultipartFile;

import java.io.IOException;
import java.io.InputStream;
import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.List;
import java.util.Optional;
import java.util.Set;
import java.util.UUID;

/**
 * Manages the files of a book: the PDF, the cover and the audio tracks. Uploads are streamed to
 * temporary storage (never fully into memory), identified by their magic bytes, size-limited, and
 * only then committed under a random storage key. Old blobs are deleted after the database commit.
 */
@Service
public class AdminMediaService {
    private static final long MAX_TRACK_DURATION_MS = Duration.ofDays(2).toMillis();

    private final AdminBookService adminBooks;
    private final BookRepository books;
    private final BookAssetRepository assets;
    private final AudioTrackRepository tracks;
    private final StorageService storage;
    private final AuditService audit;
    private final VaraghProperties props;
    private final Clock clock;

    public AdminMediaService(AdminBookService adminBooks, BookRepository books, BookAssetRepository assets,
                             AudioTrackRepository tracks, StorageService storage, AuditService audit,
                             VaraghProperties props, Clock clock) {
        this.adminBooks = adminBooks;
        this.books = books;
        this.assets = assets;
        this.tracks = tracks;
        this.storage = storage;
        this.audit = audit;
        this.props = props;
        this.clock = clock;
    }

    // ---------------------------------------------------------------- PDF and cover

    @Transactional
    public BookView uploadPdf(UUID adminId, UUID bookId, MultipartFile file) {
        Book book = adminBooks.require(bookId);
        StorageService.Staged staged = stage(file, props.storage().maxPdfBytes(), "PDF");
        ContentSniffer.Type type = sniffOrReject(staged, Set.of(ContentSniffer.Type.PDF), "a PDF document");
        int version = book.getContentVersion() + 1;
        BookAsset asset = replaceAsset(book, AssetKind.PDF, staged, "pdf", type, version);
        book.setContentVersion(version);
        book.setHasPdf(true);
        touch(book);
        audit.admin(adminId, "BOOK_PDF_UPLOADED", "Book", bookId,
                "version=" + version + " size=" + asset.getSizeBytes() + " sha256=" + asset.getSha256());
        return adminBooks.view(book);
    }

    @Transactional
    public BookView removePdf(UUID adminId, UUID bookId) {
        Book book = adminBooks.require(bookId);
        if (book.getStatus() == BookStatus.PUBLISHED && !book.isAudiobookAvailable()) {
            throw ApiException.conflict("BOOK_WOULD_HAVE_NO_CONTENT",
                    "A published book needs a PDF or an available audiobook; unpublish it first");
        }
        assets.findByBookIdAndKindAndActiveTrue(bookId, AssetKind.PDF).ifPresent(a -> {
            a.setActive(false);
            assets.save(a);
            AdminBookService.afterCommit(() -> storage.delete(a.getStorageKey()));
        });
        book.setHasPdf(false);
        touch(book);
        audit.admin(adminId, "BOOK_PDF_REMOVED", "Book", bookId, null);
        return adminBooks.view(book);
    }

    @Transactional
    public BookView uploadCover(UUID adminId, UUID bookId, MultipartFile file) {
        Book book = adminBooks.require(bookId);
        StorageService.Staged staged = stage(file, props.storage().maxCoverBytes(), "Cover");
        ContentSniffer.Type type = sniffOrReject(staged, ContentSniffer.IMAGE, "a JPEG, PNG or WebP image");
        int version = book.getCoverVersion() + 1;
        replaceAsset(book, AssetKind.COVER, staged, "cover", type, version);
        book.setCoverVersion(version);
        book.setHasCover(true);
        touch(book);
        audit.admin(adminId, "BOOK_COVER_UPLOADED", "Book", bookId, "version=" + version);
        return adminBooks.view(book);
    }

    private BookAsset replaceAsset(Book book, AssetKind kind, StorageService.Staged staged, String namespace,
                                   ContentSniffer.Type type, int version) {
        Optional<BookAsset> previous = assets.findByBookIdAndKindAndActiveTrue(book.getId(), kind);
        previous.ifPresent(a -> {
            a.setActive(false);
            assets.saveAndFlush(a); // the partial unique index allows one active asset per kind
        });
        String key;
        try {
            key = storage.commit(staged, namespace);
        } catch (IOException e) {
            storage.discard(staged);
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "UPLOAD_FAILED", "Could not store the file");
        }
        BookAsset asset = new BookAsset();
        asset.setBookId(book.getId());
        asset.setKind(kind);
        asset.setStorageKey(key);
        asset.setContentType(type.mime);
        asset.setSizeBytes(staged.sizeBytes());
        asset.setSha256(staged.sha256());
        asset.setVersion(version);
        asset.setActive(true);
        asset.setCreatedAt(Instant.now(clock));
        assets.save(asset);
        previous.ifPresent(a -> AdminBookService.afterCommit(() -> storage.delete(a.getStorageKey())));
        // If the transaction rolls back the new blob would be orphaned; remove it in that case.
        org.springframework.transaction.support.TransactionSynchronizationManager.registerSynchronization(
                new org.springframework.transaction.support.TransactionSynchronization() {
                    @Override
                    public void afterCompletion(int status) {
                        if (status != STATUS_COMMITTED) {
                            storage.delete(key);
                        }
                    }
                });
        return asset;
    }

    // ---------------------------------------------------------------- audio

    @Transactional
    public BookView addTrack(UUID adminId, UUID bookId, MultipartFile file, String title, long durationMs,
                             Integer position, List<ChapterDto> chapters) {
        Book book = adminBooks.require(bookId);
        validateDuration(durationMs);
        String cleanTitle = requireTitle(title);
        List<AudioTrack> existing = new ArrayList<>(tracks.findByBookIdOrderByPositionAsc(bookId));
        int insertAt = position == null ? existing.size() + 1 : position;
        if (insertAt < 1 || insertAt > existing.size() + 1) {
            throw ApiException.invalid("INVALID_POSITION", "position must be between 1 and " + (existing.size() + 1));
        }
        StorageService.Staged staged = stage(file, props.storage().maxAudioBytes(), "Audio");
        ContentSniffer.Type type = sniffOrReject(staged, ContentSniffer.AUDIO, "an MP3, M4A/AAC, OGG, FLAC or WAV file");
        List<AudioChapter> parsedChapters;
        AudioTrack track = new AudioTrack();
        try {
            parsedChapters = chapters(track, chapters, durationMs);
        } catch (ApiException e) {
            storage.discard(staged);
            throw e;
        }
        String key;
        try {
            key = storage.commit(staged, "audio");
        } catch (IOException e) {
            storage.discard(staged);
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "UPLOAD_FAILED", "Could not store the file");
        }
        track.setBookId(bookId);
        track.setTitle(cleanTitle);
        track.setStorageKey(key);
        track.setContentType(type.mime);
        track.setSizeBytes(staged.sizeBytes());
        track.setSha256(staged.sha256());
        track.setDurationMs(durationMs);
        track.setCreatedAt(Instant.now(clock));
        track.setPosition(insertAt);
        track.getChapters().addAll(parsedChapters);
        for (AudioTrack t : existing) { // make room; the unique (book, position) constraint is deferred
            if (t.getPosition() >= insertAt) {
                t.setPosition(t.getPosition() + 1);
            }
        }
        tracks.saveAll(existing);
        tracks.save(track);
        org.springframework.transaction.support.TransactionSynchronizationManager.registerSynchronization(
                new org.springframework.transaction.support.TransactionSynchronization() {
                    @Override
                    public void afterCompletion(int status) {
                        if (status != STATUS_COMMITTED) {
                            storage.delete(key);
                        }
                    }
                });
        tracks.flush();
        recalcAudio(book);
        audit.admin(adminId, "AUDIO_TRACK_ADDED", "Book", bookId, "track=" + track.getId() + " size=" + track.getSizeBytes());
        return adminBooks.view(book);
    }

    @Transactional
    public BookView updateTrack(UUID adminId, UUID bookId, UUID trackId, TrackUpdate update) {
        Book book = adminBooks.require(bookId);
        AudioTrack track = tracks.findByIdAndBookId(trackId, bookId)
                .orElseThrow(() -> ApiException.notFound("TRACK_NOT_FOUND", "Track not found"));
        if (update.title() != null) {
            track.setTitle(requireTitle(update.title()));
        }
        if (update.durationMs() != null) {
            validateDuration(update.durationMs());
            track.setDurationMs(update.durationMs());
        }
        if (update.chapters() != null) {
            List<AudioChapter> fresh = chapters(track, update.chapters(), track.getDurationMs());
            track.getChapters().clear();
            tracks.saveAndFlush(track); // orphan removal before re-inserting positions
            track.getChapters().addAll(fresh);
        } else if (update.durationMs() != null) {
            long limit = track.getDurationMs();
            if (track.getChapters().stream().anyMatch(c -> c.getStartMs() >= limit)) {
                throw ApiException.invalid("CHAPTER_OUT_OF_RANGE", "A chapter starts after the new duration");
            }
        }
        tracks.save(track);
        tracks.flush();
        recalcAudio(book);
        audit.admin(adminId, "AUDIO_TRACK_UPDATED", "Book", bookId, "track=" + trackId);
        return adminBooks.view(book);
    }

    @Transactional
    public BookView reorderTracks(UUID adminId, UUID bookId, List<UUID> orderedIds) {
        Book book = adminBooks.require(bookId);
        List<AudioTrack> existing = tracks.findByBookIdOrderByPositionAsc(bookId);
        Set<UUID> known = new HashSet<>();
        existing.forEach(t -> known.add(t.getId()));
        if (orderedIds.size() != existing.size() || !known.equals(new HashSet<>(orderedIds))) {
            throw ApiException.invalid("INVALID_TRACK_ORDER", "trackIds must list every track of the book exactly once");
        }
        for (AudioTrack t : existing) {
            t.setPosition(orderedIds.indexOf(t.getId()) + 1);
        }
        tracks.saveAll(existing);
        tracks.flush();
        audit.admin(adminId, "AUDIO_TRACKS_REORDERED", "Book", bookId, null);
        return adminBooks.view(book);
    }

    @Transactional
    public BookView deleteTrack(UUID adminId, UUID bookId, UUID trackId) {
        Book book = adminBooks.require(bookId);
        AudioTrack track = tracks.findByIdAndBookId(trackId, bookId)
                .orElseThrow(() -> ApiException.notFound("TRACK_NOT_FOUND", "Track not found"));
        List<AudioTrack> all = tracks.findByBookIdOrderByPositionAsc(bookId);
        boolean lastTrack = all.size() == 1;
        if (lastTrack && book.getStatus() == BookStatus.PUBLISHED && book.isAudiobookEnabled() && !book.isHasPdf()) {
            throw ApiException.conflict("BOOK_WOULD_HAVE_NO_CONTENT",
                    "A published book needs a PDF or an available audiobook; unpublish it first");
        }
        tracks.delete(track);
        tracks.flush();
        int position = 1;
        for (AudioTrack t : tracks.findByBookIdOrderByPositionAsc(bookId)) {
            t.setPosition(position++);
        }
        tracks.flush();
        recalcAudio(book);
        audit.admin(adminId, "AUDIO_TRACK_DELETED", "Book", bookId, "track=" + trackId);
        AdminBookService.afterCommit(() -> storage.delete(track.getStorageKey()));
        return adminBooks.view(book);
    }

    private void recalcAudio(Book book) {
        List<AudioTrack> all = tracks.findByBookIdOrderByPositionAsc(book.getId());
        book.setAudioTrackCount(all.size());
        book.setAudioTotalDurationMs(all.stream().mapToLong(AudioTrack::getDurationMs).sum());
        touch(book);
    }

    // ---------------------------------------------------------------- validation helpers

    private StorageService.Staged stage(MultipartFile file, long maxBytes, String label) {
        if (file == null || file.isEmpty()) {
            throw ApiException.invalid("EMPTY_FILE", "No file uploaded");
        }
        try (InputStream in = file.getInputStream()) {
            return storage.stage(in, maxBytes);
        } catch (StorageService.TooLargeException e) {
            throw new ApiException(HttpStatus.PAYLOAD_TOO_LARGE, "FILE_TOO_LARGE",
                    label + " file exceeds the limit of " + (maxBytes / (1024 * 1024)) + " MB");
        } catch (IOException e) {
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "UPLOAD_FAILED", "Could not read the upload");
        }
    }

    private ContentSniffer.Type sniffOrReject(StorageService.Staged staged, Set<ContentSniffer.Type> allowed, String expected) {
        Optional<ContentSniffer.Type> type = ContentSniffer.sniff(staged.head()).filter(allowed::contains);
        if (type.isEmpty()) {
            storage.discard(staged);
            throw ApiException.invalid("INVALID_FILE_TYPE", "The file is not " + expected);
        }
        return type.get();
    }

    private static void validateDuration(long durationMs) {
        if (durationMs < 1 || durationMs > MAX_TRACK_DURATION_MS) {
            throw ApiException.invalid("INVALID_DURATION", "durationMs must be between 1 and " + MAX_TRACK_DURATION_MS);
        }
    }

    private static String requireTitle(String title) {
        if (title == null || title.isBlank() || title.length() > 200) {
            throw ApiException.invalid("INVALID_TITLE", "title is required (max 200 characters)");
        }
        return title.trim();
    }

    private static List<AudioChapter> chapters(AudioTrack track, List<ChapterDto> input, long durationMs) {
        List<AudioChapter> result = new ArrayList<>();
        if (input == null) {
            return result;
        }
        long previous = -1;
        int position = 1;
        for (ChapterDto dto : input) {
            if (dto.title() == null || dto.title().isBlank() || dto.title().length() > 200) {
                throw ApiException.invalid("INVALID_CHAPTER", "Every chapter needs a title (max 200 characters)");
            }
            if (dto.startMs() < 0 || dto.startMs() >= durationMs || dto.startMs() <= previous) {
                throw ApiException.invalid("INVALID_CHAPTER",
                        "Chapters must start inside the track and be strictly increasing");
            }
            previous = dto.startMs();
            AudioChapter chapter = new AudioChapter();
            chapter.setTrack(track);
            chapter.setPosition(position++);
            chapter.setTitle(dto.title().trim());
            chapter.setStartMs(dto.startMs());
            result.add(chapter);
        }
        return result;
    }

    private void touch(Book book) {
        book.setUpdatedAt(Instant.now(clock));
        books.save(book);
    }
}
