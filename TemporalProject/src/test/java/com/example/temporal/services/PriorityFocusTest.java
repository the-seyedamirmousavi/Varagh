package com.example.temporal.services;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import org.junit.jupiter.api.Test;

import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.Executors;
import java.util.concurrent.TimeUnit;

import static org.junit.jupiter.api.Assertions.*;

class PriorityFocusTest {
    private static Task task(String id, String type) {
        return new Task(id, type, null, null, false, List.of("BUILD_COVER"), 4, null,
                "en", "fa", "en", true, List.of("fa"), null, null,
                new Book(id, "Book " + id, "Author", Map.of(), List.of("en"), 0, 1));
    }

    @Test void drainsExistingWorkAndRunsCustomerBeforeWaitingBackground() {
        var queue = new TaskQueue();
        var art = task("a", "AUTO_ART");
        var text = task("b", "TEXT_BATCH");
        var waiting = task("c", "AUTO_ART");
        var customer = task("d", "READER_PREPARATION");
        assertTrue(queue.add(art));
        assertTrue(queue.add(text));
        assertTrue(queue.add(waiting));
        assertEquals(4, queue.effectiveCapacity(4));
        assertEquals(art, queue.poll());
        assertEquals(text, queue.poll());
        assertTrue(queue.add(customer));
        assertFalse(queue.add(customer));
        assertTrue(queue.priorityFocus());
        assertEquals(1, queue.effectiveCapacity(4));
        assertEquals(List.of(customer, waiting), queue.waiting());
        assertNull(queue.poll());
        queue.acknowledge(art);
        assertNull(queue.poll());
        queue.acknowledge(text);
        assertEquals(customer, queue.poll());
        assertNull(queue.poll());
        assertEquals(2, queue.getHeldCount());
        assertTrue(queue.getHeldLeases().contains(customer.id()));
        queue.acknowledge(customer);
        assertFalse(queue.priorityFocus());
        assertEquals(4, queue.effectiveCapacity(4));
        assertEquals(waiting, queue.poll());
        queue.acknowledge(waiting);
        assertEquals(0, queue.getHeldCount());
    }

    @Test void multipleCustomerRequestsAreSerialAndNormalCapacityIsRestoredOnlyAfterLast() {
        var queue = new TaskQueue();
        var normal = task("n", "TEXT_BATCH");
        var first = task("p1", "READER_PREPARATION");
        var second = task("p2", "READER_PREPARATION");
        queue.add(normal);
        queue.add(first);
        queue.add(second);
        assertEquals(first, queue.poll());
        assertNull(queue.poll());
        queue.acknowledge(first);
        assertEquals(1, queue.effectiveCapacity(4));
        assertEquals(second, queue.poll());
        assertNull(queue.poll());
        queue.acknowledge(second);
        assertEquals(4, queue.effectiveCapacity(4));
        assertEquals(normal, queue.poll());
    }

    @Test void concurrentPollsCannotStartTwoTasksWhileFocused() throws Exception {
        var queue = new TaskQueue();
        var customer = task("p", "READER_PREPARATION");
        queue.add(task("n", "AUTO_ART"));
        queue.add(customer);
        queue.add(task("p2", "READER_PREPARATION"));
        try (var pool = Executors.newFixedThreadPool(4)) {
            var start = new CountDownLatch(1);
            var futures = new ArrayList<java.util.concurrent.Future<Task>>();
            for (int i = 0; i < 4; i++) futures.add(pool.submit(() -> {
                start.await();
                return queue.poll();
            }));
            start.countDown();
            var admitted = new ArrayList<Task>();
            for (var future : futures) {
                var result = future.get(5, TimeUnit.SECONDS);
                if (result != null) admitted.add(result);
            }
            assertEquals(List.of(customer), admitted);
        }
    }

    @Test void normalWorkCanStillUseFourSlots() {
        var queue = new TaskQueue();
        for (int i = 0; i < 4; i++) queue.add(task("normal" + i, "AUTO_ART"));
        for (int i = 0; i < 4; i++) assertEquals("normal" + i, queue.poll().id());
        assertEquals(4, queue.getHeldCount());
        assertFalse(queue.priorityFocus());
        assertEquals(4, queue.effectiveCapacity(4));
    }
}
