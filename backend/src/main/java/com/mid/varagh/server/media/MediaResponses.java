package com.mid.varagh.server.media;

import org.springframework.core.io.Resource;
import org.springframework.http.CacheControl;
import org.springframework.http.ContentDisposition;
import org.springframework.http.HttpHeaders;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;

import java.time.Duration;

/**
 * Builds streaming responses. Returning a {@link Resource} makes Spring MVC answer HTTP Range
 * requests itself (206 + Content-Range, 416 for unsatisfiable ranges, Accept-Ranges: bytes) while
 * reading straight from the file, so large files are never loaded into memory.
 */
final class MediaResponses {
    private MediaResponses() {
    }

    /** Private content: only the signed-in owner's client may cache it, and must revalidate. */
    static ResponseEntity<Resource> privateFile(Resource resource, String contentType, long size, String sha256,
                                                String filename, boolean inline) {
        ResponseEntity.BodyBuilder builder = ResponseEntity.ok()
                .cacheControl(CacheControl.noCache().cachePrivate().noTransform())
                .contentType(MediaType.parseMediaType(contentType))
                .eTag("\"" + sha256 + "\"")
                .header("X-Content-Type-Options", "nosniff");
        if (filename != null) {
            builder.header(HttpHeaders.CONTENT_DISPOSITION,
                    (inline ? ContentDisposition.inline() : ContentDisposition.attachment()).filename(filename).build().toString());
        }
        return builder.body(resource);
    }

    /** Covers of store books are public and cacheable; the URL carries a version, so cache hard. */
    static ResponseEntity<Resource> publicImage(Resource resource, String contentType, long size, String sha256) {
        return ResponseEntity.ok()
                .cacheControl(CacheControl.maxAge(Duration.ofDays(7)).cachePublic())
                .contentType(MediaType.parseMediaType(contentType))
                .eTag("\"" + sha256 + "\"")
                .header("X-Content-Type-Options", "nosniff")
                .body(resource);
    }
}
