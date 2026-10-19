package com.mid.varagh.server.activity;

import com.mid.varagh.server.activity.ActivityDtos.FeedItemDto;
import com.mid.varagh.server.activity.ActivityDtos.FeedPageDto;
import com.mid.varagh.server.activity.ActivityDtos.PublicReaderDto;
import com.mid.varagh.server.catalog.Book;
import com.mid.varagh.server.catalog.BookMapper;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.user.User;
import com.mid.varagh.server.user.UserRepository;
import org.springframework.data.domain.PageRequest;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.nio.charset.StandardCharsets;
import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.time.temporal.ChronoUnit;
import java.util.Base64;
import java.util.Collection;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.Set;
import java.util.UUID;
import java.util.function.Function;
import java.util.stream.Collectors;

/** Public profiles, follows and the feed. Only readers who chose "public" are ever visible. */
@Service
@Transactional(readOnly = true)
public class SocialService {
    private static final int FEED_PAGE = 20;
    private static final UUID MAX_UUID = UUID.fromString("ffffffff-ffff-ffff-ffff-ffffffffffff");

    private final UserRepository users;
    private final FollowRepository follows;
    private final FeedEventRepository feed;
    private final LibraryEntryRepository library;
    private final BookRepository books;
    private final BookMapper mapper;
    private final PublicUrls urls;
    private final Clock clock;

    public SocialService(UserRepository users, FollowRepository follows, FeedEventRepository feed,
                         LibraryEntryRepository library, BookRepository books, BookMapper mapper, PublicUrls urls,
                         Clock clock) {
        this.users = users;
        this.follows = follows;
        this.feed = feed;
        this.library = library;
        this.books = books;
        this.mapper = mapper;
        this.urls = urls;
        this.clock = clock;
    }

    public PublicReaderDto reader(UUID viewerId, String username) {
        User user = users.findByUsername(username).filter(User::isPublicProfile).filter(User::isEnabled)
                .orElseThrow(() -> ApiException.notFound("READER_NOT_FOUND", "Reader not found"));
        return readers(viewerId, List.of(user)).get(0);
    }

    @Transactional
    public void follow(UUID viewerId, UUID targetId) {
        if (viewerId.equals(targetId)) {
            throw ApiException.invalid("CANNOT_FOLLOW_SELF", "You cannot follow yourself");
        }
        users.findById(targetId).filter(User::isPublicProfile).filter(User::isEnabled)
                .orElseThrow(() -> ApiException.notFound("READER_NOT_FOUND", "Reader not found"));
        follows.insertIgnoringDuplicate(viewerId, targetId, Instant.now(clock));
    }

    @Transactional
    public void unfollow(UUID viewerId, UUID targetId) {
        follows.remove(viewerId, targetId);
    }

    public List<PublicReaderDto> readersOfBook(UUID viewerId, UUID bookId) {
        if (!books.existsById(bookId)) {
            throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found");
        }
        List<UUID> ids = library.publicReadersOf(bookId, PageRequest.of(0, 50));
        return readers(viewerId, users.findAllById(ids)).stream()
                .sorted((a, b) -> Integer.compare(ids.indexOf(a.id()), ids.indexOf(b.id()))).toList();
    }

    public FeedPageDto feed(UUID viewerId, String cursor) {
        List<UUID> followees = follows.followeeIds(viewerId);
        if (followees.isEmpty()) {
            return new FeedPageDto(List.of(), null);
        }
        Instant ts = Instant.now(clock).plus(Duration.ofDays(1));
        UUID id = MAX_UUID;
        if (cursor != null && !cursor.isBlank()) {
            try {
                String[] parts = new String(Base64.getUrlDecoder().decode(cursor), StandardCharsets.UTF_8).split("_", 2);
                ts = Instant.EPOCH.plus(Long.parseLong(parts[0]), ChronoUnit.MICROS);
                id = UUID.fromString(parts[1]);
            } catch (RuntimeException e) {
                throw ApiException.invalid("INVALID_CURSOR", "Invalid cursor");
            }
        }
        List<FeedEvent> events = feed.page(followees, ts, id, PageRequest.of(0, FEED_PAGE + 1));
        boolean more = events.size() > FEED_PAGE;
        List<FeedEvent> pageEvents = more ? events.subList(0, FEED_PAGE) : events;

        Map<UUID, User> authors = users.findAllById(pageEvents.stream().map(FeedEvent::getUserId).distinct().toList())
                .stream().collect(Collectors.toMap(User::getId, Function.identity()));
        Map<UUID, Book> booksById = books.findAllById(pageEvents.stream().map(FeedEvent::getBookId).distinct().toList())
                .stream().collect(Collectors.toMap(Book::getId, Function.identity()));
        Map<UUID, PublicReaderDto> readers = readers(viewerId, authors.values()).stream()
                .collect(Collectors.toMap(PublicReaderDto::id, Function.identity()));
        List<FeedItemDto> items = pageEvents.stream()
                .map(e -> new FeedItemDto(e.getId(), readers.get(e.getUserId()), mapper.meta(booksById.get(e.getBookId())),
                        e.getType(), e.getProgressPercent(), e.getCreatedAt().toEpochMilli()))
                .toList();
        String next = null;
        if (more) {
            FeedEvent last = pageEvents.get(pageEvents.size() - 1);
            long micros = ChronoUnit.MICROS.between(Instant.EPOCH, last.getCreatedAt());
            next = Base64.getUrlEncoder().withoutPadding()
                    .encodeToString((micros + "_" + last.getId()).getBytes(StandardCharsets.UTF_8));
        }
        return new FeedPageDto(items, next);
    }

    private List<PublicReaderDto> readers(UUID viewerId, Collection<User> list) {
        if (list.isEmpty()) {
            return List.of();
        }
        List<UUID> ids = list.stream().map(User::getId).toList();
        Map<UUID, Integer> finished = new HashMap<>();
        library.countFinishedByUser(ids).forEach(row -> finished.put((UUID) row[0], ((Number) row[1]).intValue()));
        Set<UUID> followed = follows.followedAmong(viewerId, ids);
        Map<UUID, Book> reading = books.findAllById(list.stream().map(User::getCurrentlyReadingBookId)
                        .filter(java.util.Objects::nonNull).toList()).stream()
                .collect(Collectors.toMap(Book::getId, Function.identity()));
        return list.stream().map(u -> new PublicReaderDto(u.getId(), u.getUsername(), u.getDisplayName(), u.getBio(),
                u.getAvatarKey() == null ? null : urls.avatar(u.getId()),
                u.getCurrentlyReadingBookId() == null || !reading.containsKey(u.getCurrentlyReadingBookId()) ? null
                        : mapper.meta(reading.get(u.getCurrentlyReadingBookId())),
                finished.getOrDefault(u.getId(), 0), followed.contains(u.getId()))).toList();
    }
}
