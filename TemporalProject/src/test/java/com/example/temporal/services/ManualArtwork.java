package com.example.temporal.services;

import org.springframework.beans.factory.annotation.Value;
import org.springframework.stereotype.Service;

import javax.imageio.ImageIO;
import javax.imageio.stream.MemoryCacheImageInputStream;
import java.awt.RenderingHints;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.io.InputStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.ArrayDeque;
import java.util.UUID;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.ExecutionException;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.TimeoutException;

@lombok.extern.slf4j.Slf4j
class ManualArtwork {
    public record Request(UUID id, String title, String size, String prompt, boolean poster) {}
    public record State(boolean enabled, Request current, int count) {}
    private record Pending(Request request, CompletableFuture<BufferedImage> result) {}
    private final ArrayDeque<Pending> queue = new ArrayDeque<>();
    private volatile boolean enabled;
    private boolean automatic;

    public synchronized boolean automatic() { return automatic; }

    public synchronized void automatic(boolean running) {
        if (enabled && running) throw new IllegalStateException("Select automatic mode first");
        automatic = running;
        log.info("Automatic queue running={} | manualArtwork={} | pendingManual={}", running, enabled, queue.size());
    }

    @org.springframework.beans.factory.annotation.Autowired
    public ManualArtwork() { this(false); }

    public ManualArtwork(boolean enabled) {
        this.enabled = enabled;
    }

    public boolean enabled() { return enabled; }

    public synchronized State mode(boolean value) {
        if (enabled != value) automatic = false;
        enabled = value;
        log.info("Artwork mode changed | manual={} | pendingManual={}", enabled, queue.size());
        if (!enabled && !queue.isEmpty()) log.warn("Existing manual requests still require image uploads");
        return state();
    }

    public synchronized State state() {
        return new State(enabled, queue.isEmpty() ? null : queue.element().request(), queue.size());
    }

    public void await(String title, String size, String prompt, Path output, Runnable renew) throws IOException {
        var request = new Request(UUID.randomUUID(), title, size, prompt, output.endsWith("poster.png"));
        var pending = new Pending(request, new CompletableFuture<>());
        synchronized (this) { queue.add(pending); }
        long start = System.nanoTime();
        log.info("Waiting for manual upload | book={} | size={} | request={} | no model request", title, size, request.id());
        try {
            while (true) {
                try {
                    var image = pending.result().get(2, TimeUnit.MINUTES);
                    renew.run();
                    Files.createDirectories(output.getParent());
                    writePng(image, output, request.poster());
                    log.info("Manual image saved | request={} | bytes={}", request.id(), Files.size(output));
                    return;
                } catch (TimeoutException waiting) {
                    log.info("Still waiting for manual upload | book={} | request={} | elapsedSec={}",
                            title, request.id(), TimeUnit.NANOSECONDS.toSeconds(System.nanoTime() - start));
                    renew.run();
                }
            }
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
            throw new IOException("Manual artwork interrupted", interrupted);
        } catch (ExecutionException failed) {
            throw new IOException(failed.getCause());
        } finally {
            synchronized (this) { queue.remove(pending); }
        }
    }

    private static void writePng(BufferedImage image, Path output, boolean poster) throws IOException {
        if (!ImageIO.write(image, "png", output.toFile())) throw new IOException("PNG writer unavailable");
        if (!poster || Files.size(output) <= 8L * 1024 * 1024) return;

        // The server accepts at most 8 MiB. Keep the requested bounding box and the original aspect ratio.
        double scale = Math.min(1536.0 / image.getWidth(), 864.0 / image.getHeight());
        var resized = new BufferedImage(Math.max(1, (int) (image.getWidth() * scale)),
                Math.max(1, (int) (image.getHeight() * scale)), BufferedImage.TYPE_INT_ARGB);
        var graphics = resized.createGraphics();
        try {
            graphics.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            graphics.drawImage(image, 0, 0, resized.getWidth(), resized.getHeight(), null);
        } finally {
            graphics.dispose();
        }
        if (!ImageIO.write(resized, "png", output.toFile())) throw new IOException("PNG writer unavailable");
    }

    public synchronized boolean approve(UUID id, InputStream input) throws IOException {
        var pending = queue.peek();
        if (pending == null || !pending.request().id().equals(id)) return false;
        try (var stream = new MemoryCacheImageInputStream(input)) {
            var readers = ImageIO.getImageReaders(stream);
            if (!readers.hasNext()) throw new IOException("Invalid image");
            var reader = readers.next();
            try {
                String format = reader.getFormatName();
                if (!"PNG".equalsIgnoreCase(format) && !"JPEG".equalsIgnoreCase(format))
                    throw new IOException("Unsupported format");
                reader.setInput(stream);
                int w = reader.getWidth(0), h = reader.getHeight(0);
                if ((long) w * h > 20000000 || (pending.request().poster() ? w <= h : h <= w))
                    throw new IOException("Invalid dimensions");
                pending.result().complete(reader.read(0));
                queue.remove();
                return true;
            } finally {
                reader.dispose();
            }
        }
    }
}
