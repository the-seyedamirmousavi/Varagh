package com.mid.varagh.server.media;

import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.media.AudioDtos.AudioManifest;
import com.mid.varagh.server.media.AudioDtos.ProgressDto;
import com.mid.varagh.server.media.AudioDtos.ProgressRequest;
import com.mid.varagh.server.media.AudioDtos.ProgressResult;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.validation.Valid;
import org.springframework.core.io.Resource;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PutMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

import java.util.UUID;

/**
 * Reading and listening endpoints. Everything except covers needs a bearer token AND an active
 * entitlement for the book; both checks happen on the server for every single request.
 */
@RestController
@RequestMapping("/v1")
@Tag(name = "content")
public class MediaController {
    private final ContentService content;
    private final AudioService audio;

    public MediaController(ContentService content, AudioService audio) {
        this.content = content;
        this.audio = audio;
    }

    @Operation(summary = "Cover image of a store book (public)")
    @SecurityRequirements
    @GetMapping("/books/{id}/cover")
    public ResponseEntity<Resource> cover(@PathVariable UUID id) {
        ContentService.FileInfo f = content.cover(id);
        return MediaResponses.publicImage(f.resource(), f.contentType(), f.sizeBytes(), f.sha256());
    }

    @Operation(summary = "The book's PDF (owners; anyone for free books unless login is required). Supports HTTP Range and If-Range/ETag.",
            description = "ETag is the file's SHA-256; X-Content-Version matches contentVersion of the book.")
    @GetMapping("/books/{id}/content")
    public ResponseEntity<Resource> pdf(@PathVariable UUID id) {
        ContentService.FileInfo f = content.pdf(CurrentUser.id(), id);
        ResponseEntity<Resource> response = MediaResponses.privateFile(f.resource(), f.contentType(), f.sizeBytes(),
                f.sha256(), "book-" + id + ".pdf", true);
        return ResponseEntity.status(response.getStatusCode()).headers(response.getHeaders())
                .header("X-Content-Version", Integer.toString(f.version())).body(response.getBody());
    }

    @Operation(summary = "Audiobook manifest: tracks, chapters, stream URLs and the saved position (owners; anyone for free books unless login is required)")
    @GetMapping("/books/{id}/audio")
    public AudioManifest manifest(@PathVariable UUID id) {
        return audio.manifest(CurrentUser.id(), id);
    }

    @Operation(summary = "Stream one audio track (owners; anyone for free books unless login is required). Supports HTTP Range.")
    @GetMapping("/books/{id}/audio/tracks/{trackId}/stream")
    public ResponseEntity<Resource> stream(@PathVariable UUID id, @PathVariable UUID trackId) {
        AudioService.TrackFile f = audio.track(CurrentUser.id(), id, trackId);
        return MediaResponses.privateFile(f.resource(), f.contentType(), f.sizeBytes(), f.sha256(), null, true);
    }

    @Operation(summary = "Saved listening position (204 if the reader never listened)")
    @GetMapping("/books/{id}/audio/progress")
    public ResponseEntity<ProgressDto> progress(@PathVariable UUID id) {
        return audio.getProgress(CurrentUser.requireId(), id).map(ResponseEntity::ok)
                .orElseGet(() -> ResponseEntity.noContent().build());
    }

    @Operation(summary = "Save the listening position. The newest clientUpdatedAt wins; applied=false means "
            + "the server already had a newer position and returns it.")
    @PutMapping("/books/{id}/audio/progress")
    public ProgressResult saveProgress(@PathVariable UUID id, @Valid @RequestBody ProgressRequest request) {
        return audio.saveProgress(CurrentUser.requireId(), id, request);
    }

    @Operation(summary = "The reader's listening history")
    @GetMapping("/me/listening")
    public PageResponse<AudioService.HistoryItem> listening(@RequestParam(defaultValue = "0") int page,
                                                            @RequestParam(defaultValue = "20") int size) {
        return audio.history(CurrentUser.requireId(), page, size);
    }
}
