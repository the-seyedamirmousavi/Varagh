package com.example.temporal.services;

import com.example.temporal.models.Task;
import com.example.temporal.workflows.WorkflowProgress;
import com.example.temporal.workflows.WorkflowStatus;
import org.springframework.stereotype.Service;

import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;

@Service
public class PreviewRuns {
    private final LinkedHashMap<String, Run> runs = new LinkedHashMap<>();

    public synchronized void update(int slot, Task task, WorkflowProgress progress) {
        var previous = runs.get(task.id());
        runs.put(task.id(), new Run(slot, task, progress, previous == null || previous.progress().workflowId() != progress.workflowId() ? List.of() : previous.uploads()));
        // Never evict an active workflow just because other slots finish many tasks.
        while (runs.size() > 20) {
            var oldestFinished = runs.entrySet().stream()
                    .filter(entry -> isFinished(entry.getValue().progress().status()))
                    .findFirst();
            if (oldestFinished.isEmpty()) break;
            runs.remove(oldestFinished.get().getKey());
        }
    }

    private static boolean isFinished(WorkflowStatus status) {
        return status == WorkflowStatus.COMPLETED || status == WorkflowStatus.FAILED
                || status == WorkflowStatus.CANCELLED;
    }

    public synchronized void uploaded(String id, String filename) {
        var run = runs.get(id);
        if (run == null || run.uploads().contains(filename)) return;
        var uploads = new ArrayList<>(run.uploads());
        uploads.add(filename);
        runs.put(id, new Run(run.slot(), run.task(), run.progress(), List.copyOf(uploads)));
    }

    public synchronized List<Run> recent() {
        return new ArrayList<>(runs.sequencedValues().reversed());
    }

    public synchronized boolean contains(String id) {
        return runs.containsKey(id);
    }

    public record Run(int slot, Task task, WorkflowProgress progress, List<String> uploads) {}
}
