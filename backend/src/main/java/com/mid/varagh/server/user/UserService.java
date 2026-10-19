package com.mid.varagh.server.user;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.catalog.BookRepository;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.media.ContentSniffer;
import com.mid.varagh.server.media.StorageService;
import com.mid.varagh.server.user.UserDtos.UserProfile;
import org.springframework.core.io.Resource;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.web.multipart.MultipartFile;

import java.io.IOException;
import java.io.InputStream;
import java.time.Clock;
import java.time.Instant;
import java.util.UUID;
import java.util.regex.Pattern;

@Service
public class UserService {
    private static final Pattern USERNAME = Pattern.compile("^[a-z0-9_.]{3,20}$");

    private final UserRepository users;
    private final BookRepository books;
    private final StorageService storage;
    private final PublicUrls urls;
    private final VaraghProperties props;
    private final Clock clock;

    public UserService(UserRepository users, BookRepository books, StorageService storage, PublicUrls urls,
                       VaraghProperties props, Clock clock) {
        this.users = users;
        this.books = books;
        this.storage = storage;
        this.urls = urls;
        this.props = props;
        this.clock = clock;
    }

    public UserProfile toProfile(User u) {
        return new UserProfile(u.getId(), u.getUsername(), u.getDisplayName(), u.getBio(),
                u.getAvatarKey() == null ? null : urls.avatar(u.getId()), u.isPublicProfile(),
                u.getCurrentlyReadingBookId());
    }

    @Transactional(readOnly = true)
    public UserProfile me(UUID userId) {
        return toProfile(require(userId));
    }

    /** Applies only the fields present in [patch] (an explicit JSON null clears nullable fields). */
    @Transactional
    public UserProfile patch(UUID userId, JsonNode patch) {
        if (patch == null || !patch.isObject()) {
            throw ApiException.badRequest("BAD_REQUEST", "Expected a JSON object");
        }
        User user = require(userId);
        if (patch.has("displayName") && !patch.get("displayName").isNull()) {
            String v = patch.get("displayName").asText().trim();
            if (v.length() > 40) throw ApiException.invalid("DISPLAY_NAME_TOO_LONG", "Display name is at most 40 characters");
            user.setDisplayName(v);
        }
        if (patch.has("bio") && !patch.get("bio").isNull()) {
            String v = patch.get("bio").asText().trim();
            if (v.length() > 160) throw ApiException.invalid("BIO_TOO_LONG", "Bio is at most 160 characters");
            user.setBio(v);
        }
        if (patch.has("username") && !patch.get("username").isNull()) {
            String v = patch.get("username").asText();
            if (!USERNAME.matcher(v).matches()) {
                throw ApiException.invalid("INVALID_USERNAME", "3-20 characters: a-z, 0-9, _ or .");
            }
            if (!v.equalsIgnoreCase(user.getUsername()) && users.existsByUsername(v)) {
                throw ApiException.conflict("USERNAME_TAKEN", "This username is taken");
            }
            user.setUsername(v);
        }
        if (patch.has("isPublic") && patch.get("isPublic").isBoolean()) {
            user.setPublicProfile(patch.get("isPublic").asBoolean());
        }
        if (patch.has("currentlyReadingBookId")) {
            JsonNode node = patch.get("currentlyReadingBookId");
            if (node.isNull()) {
                user.setCurrentlyReadingBookId(null);
            } else {
                UUID bookId = parseUuid(node.asText());
                if (!books.existsById(bookId)) {
                    throw ApiException.notFound("BOOK_NOT_FOUND", "Book not found");
                }
                user.setCurrentlyReadingBookId(bookId);
            }
        }
        user.setUpdatedAt(Instant.now(clock));
        users.saveAndFlush(user);
        return toProfile(user);
    }

    @Transactional
    public String saveAvatar(UUID userId, MultipartFile file) {
        if (file == null || file.isEmpty()) {
            throw ApiException.invalid("EMPTY_FILE", "No file uploaded");
        }
        StorageService.Staged staged;
        try (InputStream in = file.getInputStream()) {
            staged = storage.stage(in, props.storage().maxAvatarBytes());
        } catch (StorageService.TooLargeException e) {
            throw new ApiException(org.springframework.http.HttpStatus.PAYLOAD_TOO_LARGE, "FILE_TOO_LARGE",
                    "Avatar must be at most 2 MB");
        } catch (IOException e) {
            throw new ApiException(org.springframework.http.HttpStatus.INTERNAL_SERVER_ERROR, "UPLOAD_FAILED",
                    "Could not store the file");
        }
        boolean valid = ContentSniffer.sniff(staged.head())
                .filter(t -> t == ContentSniffer.Type.JPEG || t == ContentSniffer.Type.PNG).isPresent();
        if (!valid) {
            storage.discard(staged);
            throw ApiException.invalid("INVALID_IMAGE", "Avatar must be a JPEG or PNG image");
        }
        try {
            User user = require(userId);
            String old = user.getAvatarKey();
            user.setAvatarKey(storage.commit(staged, "avatar"));
            user.setUpdatedAt(Instant.now(clock));
            users.save(user);
            if (old != null) {
                storage.delete(old);
            }
            return urls.avatar(userId);
        } catch (IOException e) {
            storage.discard(staged);
            throw new ApiException(org.springframework.http.HttpStatus.INTERNAL_SERVER_ERROR, "UPLOAD_FAILED",
                    "Could not store the file");
        }
    }

    /** Avatars are served only for public profiles. */
    @Transactional(readOnly = true)
    public AvatarFile publicAvatar(UUID userId) {
        User user = users.findById(userId).filter(User::isPublicProfile).filter(u -> u.getAvatarKey() != null)
                .orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
        Resource resource = storage.load(user.getAvatarKey());
        return new AvatarFile(resource, user.getUpdatedAt());
    }

    public record AvatarFile(Resource resource, Instant lastModified) {
    }

    User require(UUID userId) {
        return users.findById(userId).orElseThrow(() -> ApiException.unauthorized("UNAUTHORIZED", "Account not found"));
    }

    static UUID parseUuid(String value) {
        try {
            return UUID.fromString(value);
        } catch (IllegalArgumentException e) {
            throw ApiException.invalid("INVALID_ID", "Invalid id");
        }
    }
}
