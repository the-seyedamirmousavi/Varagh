package com.example.temporal.services;

import com.example.temporal.models.Task;
import com.example.temporal.workflows.WorkflowProgress;
import com.example.temporal.workflows.WorkflowStatus;
import org.junit.jupiter.api.Test;
import java.util.List;
import static org.junit.jupiter.api.Assertions.*;

class PreviewRunsTest {
    @Test void historyLimitDoesNotEvictActiveRun() {
        var runs = new PreviewRuns();
        var active = task("active");
        runs.update(1, active, new WorkflowProgress(1, WorkflowStatus.RUNNING, "TRANSLATE", 0, 1, 30, null));
        for (int i = 2; i <= 30; i++) {
            runs.update(2, task("task-" + i), new WorkflowProgress(i, WorkflowStatus.COMPLETED, null, 1, 1, 0, null));
        }
        assertTrue(runs.contains(active.id()));
        assertEquals(20, runs.recent().size());
    }

    @Test void newWorkflowDoesNotInheritOldUploadFlags() {
        var runs = new PreviewRuns();
        var task = task("same-task");
        runs.update(1, task, new WorkflowProgress(1, WorkflowStatus.COMPLETED, null, 1, 1, 0, null));
        runs.uploaded(task.id(), "book.pdf");
        runs.update(1, task, new WorkflowProgress(2, WorkflowStatus.RUNNING, "TRANSLATE", 0, 1, 0, null));
        assertTrue(runs.recent().getFirst().uploads().isEmpty());
    }

    private Task task(String id) {
        return new Task(id, "TEST", null, null, false, List.of("TRANSLATE"), 0, null,
                "en", "fa", "en", false, List.of("fa"), null, null, null);
    }
}
