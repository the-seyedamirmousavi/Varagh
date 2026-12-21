package com.example.temporal.workflows;

public record WorkflowProgress(

        long workflowId,

        WorkflowStatus status,

        String currentOperation,

        int completedOperations,

        int totalOperations,

        int operationProgress,

        Throwable error

) {

    public double progress() {

        if (status == WorkflowStatus.COMPLETED) {
            return 100;
        }

        if (totalOperations == 0) {
            return 0;
        }

        double value =
                (completedOperations * 100.0
                        + operationProgress)
                        / totalOperations;

        return Math.min(99.99, value);
    }
}
