package com.example.temporal.workflows;

import com.example.temporal.models.Task;
import java.util.ArrayList;
import java.util.List;

/** Read-only projection of the same sequential plan executed by TaskRunner. */
public final class WorkflowDiagram {
    private WorkflowDiagram() {}

    public static List<String> plan(List<String> stages) {
        if (stages == null) return List.of();
        var plan = new ArrayList<String>();
        boolean hasQualityControl = stages.contains("QUALITY_CONTROL");
        for (String stage : stages) {
            if (stage.equals("REPAIR_QUALITY")) {
                if (!hasQualityControl && !plan.contains("QUALITY_CONTROL")) plan.add("QUALITY_CONTROL");
            } else {
                plan.add(stage);
            }
        }
        return List.copyOf(plan);
    }

    public static List<String> taskPlan(Task task) {
        return plan(task.stages());
    }

    public static boolean reviewed(Task task) {
        return task.stages().contains("QUALITY_CONTROL") || task.stages().contains("REPAIR_QUALITY");
    }

    public static boolean executable(String stage, boolean preview) {
        return !preview || !"PUBLISH".equals(stage);
    }

    public static List<Step> steps(List<String> stages, boolean preview, WorkflowProgress progress) {
        return stepsForPlan(plan(stages), preview, progress);
    }

    public static List<Step> stepsForPlan(List<String> stages, boolean preview, WorkflowProgress progress) {
        var result = new ArrayList<Step>();
        int index = 0;
        if (stages == null) return List.of();
        for (String stage : stages) {
            if (!executable(stage, preview)) {
                result.add(new Step(stage, "SKIPPED", 0));
                continue;
            }
            String state = "WAITING";
            int percent = 0;
            if (index < progress.completedOperations()) {
                state = "COMPLETED";
                percent = 100;
            } else if (index == progress.completedOperations() && stage.equals(progress.currentOperation())) {
                state = switch (progress.status()) {
                    case RUNNING -> "RUNNING";
                    case FAILED -> "FAILED";
                    case CANCELLED -> "CANCELLED";
                    default -> "WAITING";
                };
                percent = Math.clamp(progress.operationProgress(), 0, 100);
            }
            if (stage.equals("QUALITY_CONTROL") && state.equals("COMPLETED")
                    && !com.example.temporal.operations.QualityControlOperation.ENABLED) state="SKIPPED";
            result.add(new Step(stage, state, percent));
            index++;
        }
        return List.copyOf(result);
    }

    public record Step(String name, String status, int progress) {}
}
