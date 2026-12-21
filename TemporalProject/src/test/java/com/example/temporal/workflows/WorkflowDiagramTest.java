package com.example.temporal.workflows;

import org.junit.jupiter.api.Test;
import java.util.List;
import static org.junit.jupiter.api.Assertions.assertEquals;

class WorkflowDiagramTest {
    private static final List<String> PLAN = List.of("DOWNLOAD_GUTENBERG", "TRANSLATE", "QUALITY_CONTROL", "PUBLISH");

    @Test void customQualityDoesNotScheduleRepair() throws Exception {
        var task = new com.fasterxml.jackson.databind.ObjectMapper().readValue("""
                {"stages":["TRANSLATE","QUALITY_CONTROL"],"processDefinitions":{"explicitStages":true}}
                """, com.example.temporal.models.Task.class);
        assertEquals(List.of("TRANSLATE", "QUALITY_CONTROL"), WorkflowDiagram.taskPlan(task));
    }

    @Test void qualityAndRepairFollowTranslation() {
        var progress = new WorkflowProgress(1, WorkflowStatus.RUNNING, "TRANSLATE", 1, 3, 42, null);
        var steps = WorkflowDiagram.steps(PLAN, false, progress);
        assertEquals(List.of("COMPLETED", "RUNNING", "WAITING", "WAITING"), steps.stream().map(WorkflowDiagram.Step::status).toList());
        assertEquals(42, steps.get(1).progress());
    }

    @Test void failureDoesNotMarkUnexecutedStagesAsFailed() {
        var progress = new WorkflowProgress(2, WorkflowStatus.FAILED, "TRANSLATE", 1, 3, 35, new RuntimeException());
        assertEquals(List.of("COMPLETED", "FAILED", "WAITING", "WAITING"), WorkflowDiagram.steps(PLAN, false, progress).stream().map(WorkflowDiagram.Step::status).toList());
    }

    @Test void previewNeverMarksPublishAsCompleted() {
        var progress = new WorkflowProgress(3, WorkflowStatus.COMPLETED, null, 4, 4, 0, null);
        assertEquals(List.of("COMPLETED", "COMPLETED", "COMPLETED", "SKIPPED"), WorkflowDiagram.steps(PLAN, true, progress).stream().map(WorkflowDiagram.Step::status).toList());
    }

    @Test void explicitRepairIsNotDuplicated() {
        var plan = List.of("TRANSLATE", "QUALITY_CONTROL", "REPAIR_QUALITY", "BUILD_FINAL_BOOK");
        plan = WorkflowDiagram.plan(plan);
        assertEquals(plan, WorkflowDiagram.plan(List.of("TRANSLATE", "QUALITY_CONTROL", "BUILD_FINAL_BOOK")));
    }

    @Test void repeatedStageNamesAreIdentifiedByPosition() {
        var progress = new WorkflowProgress(4, WorkflowStatus.RUNNING, "TRANSLATE", 1, 3, 12, null);
        assertEquals(List.of("COMPLETED", "RUNNING", "WAITING"), WorkflowDiagram.steps(List.of("TRANSLATE", "TRANSLATE", "TRANSLATE"), false, progress).stream().map(WorkflowDiagram.Step::status).toList());
    }
}
