package com.example.temporal.services;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import com.example.temporal.operations.BuildCoverArtOperation;
import com.example.temporal.operations.BuildPosterOperation;
import com.example.temporal.operations.ProductionContext;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.Test;

import org.junit.jupiter.api.io.TempDir;

import javax.imageio.ImageIO;
import java.awt.image.BufferedImage;
import java.io.ByteArrayInputStream;
import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.concurrent.Executors;
import java.util.concurrent.TimeUnit;

import static org.junit.jupiter.api.Assertions.*;

class ManualArtworkTest {
    @Test
    void approvalsAreSequentialAndBoundToTheDisplayedRequest(@TempDir Path temp) throws Exception {
        var queue = new ManualArtwork(false);
        queue.mode(true);
        var cover = temp.resolve("cover-art.png");
        var poster = temp.resolve("poster.png");
        var workers = Executors.newVirtualThreadPerTaskExecutor();
        try {
            var first = workers.submit(() -> {
                queue.await("A", "1024x1536", "illustrate A", cover, () -> {});
                return null;
            });
            waitFor(queue, 1);
            var id = queue.state().current().id();
            assertEquals("illustrate A", queue.state().current().prompt());
            var second = workers.submit(() -> {
                queue.await("B", "1536x864", "illustrate B", poster, () -> {});
                return null;
            });
            waitFor(queue, 2);
            assertThrows(IOException.class, () -> queue.approve(id, new ByteArrayInputStream(new byte[5])));
            assertThrows(IOException.class, () -> queue.approve(id, image(16, 9)));
            assertFalse(Files.exists(cover));
            assertTrue(queue.approve(id, image(2, 3)));
            first.get(3, TimeUnit.SECONDS);
            assertEquals(3, ImageIO.read(cover.toFile()).getHeight());
            assertFalse(queue.approve(id, image(16, 9)));
            assertEquals("B", queue.state().current().title());
            assertFalse(Files.exists(poster));
            assertTrue(queue.approve(queue.state().current().id(), image(16, 9)));
            second.get(3, TimeUnit.SECONDS);
            assertEquals(16, ImageIO.read(poster.toFile()).getWidth());
            assertEquals(0, queue.state().count());
        } finally {
            workers.shutdownNow();
        }
    }

    @Test
    void manualDashboardReceivesBothBriefsWithBookFacts(@TempDir Path temp) throws Exception {
        var queue = new ManualArtwork(true);
        var facts = new com.fasterxml.jackson.databind.ObjectMapper().createObjectNode();
        facts.putObject("descriptions").put("fa", "روایت یک اتاق خالی");
        facts.putArray("assignedCategories").add("mystery");
        var book = new Book("id", "اتاق خاموش", null, Map.of(), List.of("fa"), 1, 0);
        var task = new Task("lease", "STANDARDIZE", "job", null, true, List.of("BUILD_COVER", "BUILD_POSTER"),
                1, null, "fa", "fa", "fa", true, List.of(), null, facts, book);
        var context = new ProductionContext(task, temp, "fa", null, null, null, null, null, true,
                file -> fail("Unexpected upload"),
                (prompt, size, path) -> queue.await(book.title(), size, prompt, path, () -> {}));
        var workers = Executors.newVirtualThreadPerTaskExecutor();
        try {
            for (boolean poster : List.of(false, true)) {
                var job = workers.submit(() -> {
                    if (poster) new BuildPosterOperation(context).process();
                    else new BuildCoverArtOperation(context).process();
                });
                waitFor(queue, 1);
                var expected = context.designPrompt(poster);
                assertTrue(expected.contains("روایت یک اتاق خالی") && expected.contains("mystery"));
                assertTrue(expected.contains("symbolic still life") && expected.contains("Never invent characters"));
                assertEquals(expected, queue.state().current().prompt());
                assertEquals(poster, queue.state().current().poster());
                assertTrue(queue.approve(queue.state().current().id(), poster ? image(16, 9) : image(2, 3)));
                job.get(3, TimeUnit.SECONDS);
            }
        } finally {
            workers.shutdownNow();
        }
    }

    private void waitFor(ManualArtwork queue, int count) throws InterruptedException {
        for (int i = 0; i < 300 && queue.state().count() < count; i++) Thread.sleep(10);
        assertEquals(count, queue.state().count());
    }

    private ByteArrayInputStream image(int w, int h) throws IOException {
        var out = new ByteArrayOutputStream();
        ImageIO.write(new BufferedImage(w, h, BufferedImage.TYPE_INT_RGB), "jpeg", out);
        return new ByteArrayInputStream(out.toByteArray());
    }
}
