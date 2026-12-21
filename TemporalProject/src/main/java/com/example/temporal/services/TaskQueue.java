package com.example.temporal.services;

import com.example.temporal.models.Task;
import org.springframework.stereotype.Service;

import java.util.ArrayDeque;
import java.util.ArrayList;
import java.util.HashSet;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Set;

@Service
public class TaskQueue {
    private static final int MAX_WAITING = 10;
    private static final String CUSTOMER_TASK = "READER_PREPARATION";

    // All admission, ownership and acknowledgement decisions share this monitor.
    private final ArrayDeque<Task> queue = new ArrayDeque<>();
    private final LinkedHashMap<String, Task> heldLeases = new LinkedHashMap<>();
    private final Set<String> active = new HashSet<>();

    private static boolean customer(Task task) {
        return CUSTOMER_TASK.equals(task.type());
    }

    public synchronized boolean priorityFocus() {
        return heldLeases.values().stream().anyMatch(TaskQueue::customer);
    }

    public synchronized int effectiveCapacity(int normalCapacity) {
        return priorityFocus() ? 1 : normalCapacity;
    }

    public synchronized boolean add(Task task) {
        if (heldLeases.containsKey(task.id()) || queue.size() >= MAX_WAITING) return false;
        queue.addLast(task);
        heldLeases.put(task.id(), task);
        notifyAll();
        return true;
    }

    public synchronized Task take() throws InterruptedException {
        Task task;
        while ((task = poll()) == null) wait();
        return task;
    }

    public synchronized Task poll() {
        Task task;
        if (priorityFocus()) {
            // Do not cancel an in-flight workflow. Drain active background work,
            // then run exactly one customer request until the server acknowledges it.
            if (!active.isEmpty()) return null;
            var iterator = queue.iterator();
            task = null;
            while (iterator.hasNext()) {
                var candidate = iterator.next();
                if (customer(candidate)) {
                    task = candidate;
                    iterator.remove();
                    break;
                }
            }
        } else {
            task = queue.pollFirst();
        }
        if (task != null) active.add(task.id());
        return task;
    }

    public synchronized List<Task> waiting() {
        var ordered = new ArrayList<Task>(queue.size());
        queue.stream().filter(TaskQueue::customer).forEach(ordered::add);
        queue.stream().filter(task -> !customer(task)).forEach(ordered::add);
        return List.copyOf(ordered);
    }

    public synchronized int size() {
        return queue.size();
    }

    public synchronized int getHeldCount() {
        return heldLeases.size();
    }

    public synchronized List<String> getHeldLeases() {
        return List.copyOf(heldLeases.keySet());
    }

    public synchronized void acknowledge(Task task) {
        queue.removeIf(waiting -> waiting.id().equals(task.id()));
        active.remove(task.id());
        heldLeases.remove(task.id());
        notifyAll();
    }
}
