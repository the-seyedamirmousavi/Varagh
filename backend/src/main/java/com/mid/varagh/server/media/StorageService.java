package com.mid.varagh.server.media;

import org.springframework.core.io.Resource;

import java.io.IOException;
import java.io.InputStream;
import java.nio.file.Path;

/**
 * Binary storage, separate from the relational database. Callers only ever see opaque keys;
 * server filesystem paths and permanent public URLs are never exposed. Swap the implementation
 * (e.g. S3-compatible object storage) without touching the domain.
 *
 * Uploads are two-phase so content can be validated before it becomes visible:
 * {@link #stage} streams the bytes to a temporary file (bounded size, hashed on the fly),
 * then {@link #commit} gives it a key or {@link #discard} removes it.
 */
public interface StorageService {

    record Staged(Path file, long sizeBytes, String sha256, byte[] head) {
    }

    /** Streams [in] to temporary storage, enforcing [maxBytes]. Does not close the stream. */
    Staged stage(InputStream in, long maxBytes) throws IOException;

    /** Moves staged bytes into [namespace] ("pdf", "audio", "cover", "avatar") and returns the key. */
    String commit(Staged staged, String namespace) throws IOException;

    void discard(Staged staged);

    Resource load(String key);

    void delete(String key);

    /** Thrown by [stage] when the stream is larger than allowed. */
    class TooLargeException extends IOException {
        public TooLargeException(long max) {
            super("Upload exceeds " + max + " bytes");
        }
    }
}
