package com.mid.varagh.server.media;

import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.core.io.FileSystemResource;
import org.springframework.core.io.Resource;
import org.springframework.stereotype.Component;

import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.security.DigestInputStream;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.Arrays;
import java.util.HexFormat;
import java.util.Set;
import java.util.UUID;
import java.util.regex.Pattern;

/** Filesystem storage under {@code varagh.storage.root}. Keys look like {@code pdf/<uuid>}. */
@Component
public class LocalFileStorage implements StorageService {
    private static final Logger log = LoggerFactory.getLogger(LocalFileStorage.class);
    private static final Pattern KEY = Pattern.compile("^([a-z]{3,10})/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$");
    private static final Set<String> NAMESPACES = Set.of("pdf", "audio", "cover", "avatar");
    private static final int HEAD_BYTES = 1024;

    private final Path root;
    private final Path tmp;

    public LocalFileStorage(VaraghProperties properties) throws IOException {
        this.root = properties.storage().root().toAbsolutePath().normalize();
        this.tmp = root.resolve(".tmp");
        Files.createDirectories(tmp);
    }

    @Override
    public Staged stage(InputStream in, long maxBytes) throws IOException {
        Path file = Files.createTempFile(tmp, "upload-", ".part");
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            long total = 0;
            byte[] head = new byte[HEAD_BYTES];
            int headLen = 0;
            try (DigestInputStream din = new DigestInputStream(in, digest);
                 OutputStream out = Files.newOutputStream(file)) {
                byte[] buffer = new byte[64 * 1024];
                int read;
                while ((read = din.read(buffer)) != -1) {
                    total += read;
                    if (total > maxBytes) {
                        throw new TooLargeException(maxBytes);
                    }
                    if (headLen < HEAD_BYTES) {
                        int copy = Math.min(read, HEAD_BYTES - headLen);
                        System.arraycopy(buffer, 0, head, headLen, copy);
                        headLen += copy;
                    }
                    out.write(buffer, 0, read);
                }
            }
            return new Staged(file, total, HexFormat.of().formatHex(digest.digest()), Arrays.copyOf(head, headLen));
        } catch (IOException | RuntimeException e) {
            Files.deleteIfExists(file);
            throw e;
        } catch (NoSuchAlgorithmException e) {
            Files.deleteIfExists(file);
            throw new IllegalStateException(e);
        }
    }

    @Override
    public String commit(Staged staged, String namespace) throws IOException {
        if (!NAMESPACES.contains(namespace)) {
            throw new IllegalArgumentException("Unknown namespace");
        }
        String key = namespace + "/" + UUID.randomUUID();
        Path target = resolve(key);
        Files.createDirectories(target.getParent());
        Files.move(staged.file(), target, StandardCopyOption.ATOMIC_MOVE);
        return key;
    }

    @Override
    public void discard(Staged staged) {
        try {
            Files.deleteIfExists(staged.file());
        } catch (IOException e) {
            log.warn("Could not delete staged upload", e);
        }
    }

    @Override
    public Resource load(String key) {
        Path path = resolve(key);
        if (!Files.isRegularFile(path)) {
            throw new IllegalStateException("Stored object is missing: " + key);
        }
        return new FileSystemResource(path);
    }

    @Override
    public void delete(String key) {
        try {
            Files.deleteIfExists(resolve(key));
        } catch (IOException e) {
            log.warn("Could not delete stored object {}", key, e);
        }
    }

    /** Keys are validated against a strict pattern and the result must stay inside the root. */
    private Path resolve(String key) {
        if (key == null || !KEY.matcher(key).matches()) {
            throw new IllegalArgumentException("Invalid storage key");
        }
        Path path = root.resolve(key).normalize();
        if (!path.startsWith(root)) {
            throw new IllegalArgumentException("Invalid storage key");
        }
        return path;
    }
}
