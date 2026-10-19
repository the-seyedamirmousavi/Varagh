package com.mid.varagh.server.activity;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.activity.ActivityDtos.FeedPageDto;
import com.mid.varagh.server.activity.ActivityDtos.LibraryEntryDto;
import com.mid.varagh.server.activity.ActivityDtos.LibraryEntryRequest;
import com.mid.varagh.server.activity.ActivityDtos.PublicReaderDto;
import com.mid.varagh.server.activity.ActivityDtos.ReadingSessionDto;
import com.mid.varagh.server.activity.ActivityDtos.ReadingStatsDto;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.validation.Valid;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.DeleteMapping;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PatchMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.ResponseStatus;
import org.springframework.web.bind.annotation.RestController;

import java.util.List;
import java.util.UUID;

/** Library sync, reading sessions, stats and social endpoints of docs/api-contract.yaml. */
@RestController
@RequestMapping("/v1")
@Tag(name = "library")
public class ActivityController {
    private final LibraryService library;
    private final SocialService social;

    public ActivityController(LibraryService library, SocialService social) {
        this.library = library;
        this.social = social;
    }

    @Operation(summary = "All library entries of the signed-in user")
    @GetMapping("/library")
    public List<LibraryEntryDto> library() {
        return library.list(CurrentUser.requireId());
    }

    @Operation(summary = "Add a book to the library (idempotent)")
    @PostMapping("/library")
    public LibraryEntryDto add(@Valid @RequestBody LibraryEntryRequest request) {
        return library.add(CurrentUser.requireId(), request);
    }

    @Operation(summary = "Update status, rating and/or progress; only sent fields change")
    @PatchMapping("/library/{id}")
    public LibraryEntryDto patch(@PathVariable UUID id, @RequestBody JsonNode body) {
        return library.patch(CurrentUser.requireId(), id, body);
    }

    @DeleteMapping("/library/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void remove(@PathVariable UUID id) {
        library.delete(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Batch-upload reading sessions (idempotent on user, book, startedAt)")
    @PostMapping("/sessions")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void sessions(@Valid @RequestBody List<@Valid ReadingSessionDto> sessions) {
        library.uploadSessions(CurrentUser.requireId(), sessions);
    }

    @Operation(summary = "Reading statistics from synced sessions and library")
    @GetMapping("/me/stats")
    public ReadingStatsDto stats() {
        return library.stats(CurrentUser.requireId());
    }

    @Operation(summary = "Public profile of a reader (404 if private)")
    @GetMapping("/users/{username}")
    public PublicReaderDto reader(@PathVariable String username) {
        return social.reader(CurrentUser.requireId(), username);
    }

    @PostMapping("/users/{id}/follow")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void follow(@PathVariable UUID id) {
        social.follow(CurrentUser.requireId(), id);
    }

    @DeleteMapping("/users/{id}/follow")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void unfollow(@PathVariable UUID id) {
        social.unfollow(CurrentUser.requireId(), id);
    }

    @Operation(summary = "What followed readers started, are reading or finished (newest first)")
    @GetMapping("/feed")
    public FeedPageDto feed(@RequestParam(required = false) String cursor) {
        return social.feed(CurrentUser.requireId(), cursor);
    }

    @Operation(summary = "Public readers who have this book in their library")
    @GetMapping("/books/{id}/readers")
    public List<PublicReaderDto> readers(@PathVariable UUID id) {
        return social.readersOfBook(CurrentUser.requireId(), id);
    }
}
