package com.example.temporal.operations;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.io.IOException;
import java.io.UncheckedIOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.time.Duration;
import java.util.concurrent.TimeUnit;
import java.util.regex.Pattern;

public class DownloadOperation extends BaseOperation {

    private static final Logger log =
            LoggerFactory.getLogger(DownloadOperation.class);

    private static final String OPERATION = "DOWNLOAD_GUTENBERG";
    private static final int VERSION = 2;

    private final int gutenbergId;
    private final Path destination;
    private final String language;

    public DownloadOperation(
            int gutenbergId,
            Path destination,
            String language
    ) {
        super(OPERATION, VERSION, language);

        this.gutenbergId = gutenbergId;
        this.destination = destination;
        this.language = language;
    }

    static Path cachePath(Path destination,int id) {
        return destination.toAbsolutePath().getParent().resolveSibling(".gutenberg")
                .resolve(Integer.toString(id)).resolve("source.txt");
    }

    @Override
    protected void execute() {

        long startedAt = System.nanoTime();

        // ==================== INPUT ====================

        log.info(
                "[{}] [START] gutenbergId={} | language={} | destination={} | version={}",
                OPERATION,
                gutenbergId,
                language,
                destination,
                VERSION
        );

        // ================= VALIDATION ==================

        if (gutenbergId <= 0 || destination == null) {

            log.error(
                    "[{}] [INVALID_INPUT] gutenbergId={} | destination={}",
                    OPERATION,
                    gutenbergId,
                    destination
            );

            throw new IllegalStateException(
                    "A Gutenberg ID and a destination are required"
            );
        }

        Path target = destination.toAbsolutePath();
        Path cache = cachePath(target,gutenbergId);
        synchronized (LOCKS[gutenbergId % LOCKS.length]) {
            try {
                Files.createDirectories(target.getParent());
                Files.createDirectories(cache.getParent());
                try (var channel=java.nio.channels.FileChannel.open(cache.resolveSibling("download.lock"),
                        java.nio.file.StandardOpenOption.CREATE,java.nio.file.StandardOpenOption.WRITE);
                     var lock=channel.lock()) {
                    obtain(cache,startedAt);
                }
                BookMemory.save(target, Files.readString(cache));
            } catch (IOException error) {
                throw new UncheckedIOException(error);
            }
        }
    }

    private static final Object[] LOCKS = java.util.stream.IntStream.range(0,64)
            .mapToObj(i -> new Object()).toArray();

    private void obtain(Path output,long startedAt) {
        log.info(
                "[{}] [WORKSPACE] output={}",
                OPERATION,
                output
        );

        // ==================== CACHE ====================

        try {

            log.info(
                    "[{}] [CACHE_CHECK] path={}",
                    OPERATION,
                    output
            );

            if (Files.isRegularFile(output)) {

                long size = Files.size(output);

                if (size > 0) {

                    log.info(
                            "[{}] [CACHE_HIT] gutenbergId={} | size={} bytes",
                            OPERATION,
                            gutenbergId,
                            size
                    );

                    reportProgress(100);

                    log.info(
                            "[{}] [SUCCESS] source=LOCAL_CACHE | duration={}ms",
                            OPERATION,
                            elapsed(startedAt)
                    );

                    return;
                }

                log.warn(
                        "[{}] [CACHE_INVALID] File is empty",
                        OPERATION
                );
            }

            log.info(
                    "[{}] [CACHE_MISS] Download required",
                    OPERATION
            );

        } catch (IOException error) {

            log.error(
                    "[{}] [CACHE_ERROR] path={}",
                    OPERATION,
                    output,
                    error
            );

            throw new UncheckedIOException(
                    "Could not check local source file",
                    error
            );
        }

        // ================== DOWNLOAD ===================

        try (var client = HttpClient.newBuilder()
                .connectTimeout(Duration.ofSeconds(15))
                .followRedirects(HttpClient.Redirect.NORMAL)
                .build()) {

            String[] urls = {

                    "https://www.gutenberg.org/cache/epub/"
                            + gutenbergId
                            + "/pg"
                            + gutenbergId
                            + ".txt",

                    "https://www.gutenberg.org/ebooks/"
                            + gutenbergId
                            + ".txt.utf-8",

                    "https://www.gutenberg.org/files/"
                            + gutenbergId
                            + "/"
                            + gutenbergId
                            + "-0.txt"
            };

            for (int i = 0; i < urls.length; i++) {

                log.info(
                        "[{}] [DOWNLOAD_ATTEMPT] attempt={}/{} | url={}",
                        OPERATION,
                        i + 1,
                        urls.length,
                        urls[i]
                );

                try {

                    download(
                            client,
                            URI.create(urls[i]),
                            output
                    );

                    log.info(
                            "[{}] [SUCCESS] gutenbergId={} | source=GUTENBERG | duration={}ms | output={}",
                            OPERATION,
                            gutenbergId,
                            elapsed(startedAt),
                            output
                    );

                    return;

                } catch (IOException failure) {

                    log.warn(
                            "[{}] [ATTEMPT_FAILED] attempt={}/{} | reason={}",
                            OPERATION,
                            i + 1,
                            urls.length,
                            failure.getMessage()
                    );

                    if (i == urls.length - 1) {
                        throw failure;
                    }

                    log.info(
                            "[{}] [FALLBACK] Trying alternate source",
                            OPERATION
                    );
                }
            }

        } catch (IOException error) {

            log.error(
                    "[{}] [FAILED] gutenbergId={} | duration={}ms",
                    OPERATION,
                    gutenbergId,
                    elapsed(startedAt),
                    error
            );

            throw new UncheckedIOException(
                    "Could not save Gutenberg source",
                    error
            );

        } catch (InterruptedException error) {

            Thread.currentThread().interrupt();

            log.warn(
                    "[{}] [INTERRUPTED] gutenbergId={}",
                    OPERATION,
                    gutenbergId,
                    error
            );

            throw new IllegalStateException(
                    "Gutenberg download was interrupted",
                    error
            );
        }
    }

    private void download(
            HttpClient client,
            URI uri,
            Path output
    ) throws IOException, InterruptedException {

        long startedAt = System.nanoTime();

        // ================= HTTP REQUEST ================

        var request = HttpRequest.newBuilder(uri)
                .timeout(Duration.ofMinutes(4))
                .build();

        log.info(
                "[{}] [HTTP_REQUEST] method=GET | uri={}",
                OPERATION,
                uri
        );

        var response = client.send(
                request,
                HttpResponse.BodyHandlers.ofInputStream()
        );

        String contentType = response.headers()
                .firstValue("Content-Type")
                .orElse("");

        log.info(
                "[{}] [HTTP_RESPONSE] status={} | contentType={} | duration={}ms",
                OPERATION,
                response.statusCode(),
                contentType,
                elapsed(startedAt)
        );

        try (var body = response.body()) {

            // ============== RESPONSE VALIDATION =========

            if (response.statusCode() != 200
                    || !contentType.startsWith("text/plain")) {

                throw new IOException(
                        "Gutenberg did not return plain text (HTTP "
                                + response.statusCode()
                                + ")"
                );
            }

            reportProgress(25);

            // ================= TEMP FILE ================

            Files.createDirectories(output.getParent());

            Path temporary = Files.createTempFile(
                    output.getParent(),
                    "gutenberg-",
                    ".tmp"
            );

            log.info(
                    "[{}] [TEMP_FILE] path={}",
                    OPERATION,
                    temporary
            );

            try {

                long downloadedBytes = Files.copy(
                        body,
                        temporary,
                        StandardCopyOption.REPLACE_EXISTING
                );

                log.info(
                        "[{}] [DOWNLOAD_COMPLETE] bytes={} | duration={}ms",
                        OPERATION,
                        downloadedBytes,
                        elapsed(startedAt)
                );

                if (downloadedBytes == 0) {

                    throw new IOException(
                            "Gutenberg returned an empty text"
                    );
                }

                // =============== READ CONTENT ===========

                String raw = Files.readString(temporary);

                log.info(
                        "[{}] [CONTENT_LOADED] characters={}",
                        OPERATION,
                        raw.length()
                );

                // ============= REMOVE METADATA ==========

                var start = Pattern.compile(
                        "(?im)^\\*{3}\\s*START OF (?:THE|THIS) PROJECT GUTENBERG[^\\r\\n]*"
                ).matcher(raw);

                var end = Pattern.compile(
                        "(?im)^\\*{3}\\s*END OF (?:THE|THIS) PROJECT GUTENBERG"
                ).matcher(raw);

                String cleanedText;

                if (start.find() && end.find(start.end())) {

                    log.info(
                            "[{}] [MARKERS_FOUND] start={} | end={}",
                            OPERATION,
                            start.end(),
                            end.start()
                    );

                    String bodyText = raw.substring(
                            start.end(),
                            end.start()
                    ).strip();

                    if (bodyText.isBlank()) {

                        throw new IOException(
                                "Empty Gutenberg body"
                        );
                    }

                    cleanedText = BookLayout.clean(bodyText);

                } else {

                    log.warn(
                            "[{}] [MARKERS_NOT_FOUND] Cleaning full document",
                            OPERATION
                    );

                    cleanedText = BookLayout.clean(raw);
                }

                // ================ CLEAN CONTENT =========

                log.info(
                        "[{}] [CONTENT_CLEANED] before={} chars | after={} chars | removed={} chars",
                        OPERATION,
                        raw.length(),
                        cleanedText.length(),
                        raw.length() - cleanedText.length()
                );

                Files.writeString(
                        temporary,
                        cleanedText
                );

                long finalSize = Files.size(temporary);

                // ================= SAVE FILE =============

                Files.move(
                        temporary,
                        output,
                        StandardCopyOption.REPLACE_EXISTING
                );

                log.info(
                        "[{}] [FILE_SAVED] path={} | size={} bytes",
                        OPERATION,
                        output,
                        finalSize
                );

            } finally {

                Files.deleteIfExists(temporary);

                log.debug(
                        "[{}] [TEMP_CLEANUP] path={}",
                        OPERATION,
                        temporary
                );
            }
        }
    }

    private static long elapsed(long startedAt) {

        return TimeUnit.NANOSECONDS.toMillis(
                System.nanoTime() - startedAt
        );
    }
}