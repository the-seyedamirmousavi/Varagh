package com.example.temporal.workflows;

import com.example.temporal.operations.Operation;

import java.util.List;
import java.util.Objects;
import java.util.concurrent.atomic.AtomicLong;
import java.util.function.Consumer;

public final class WorkflowEngine {

    private static final AtomicLong ID_GENERATOR =
            new AtomicLong();

    private final long id;

    private final Thread thread;

    private final Consumer<WorkflowProgress> listener;

    private volatile WorkflowProgress progress;

    public WorkflowEngine(
            List<Operation> operations,
            Consumer<WorkflowProgress> listener
    ) {

        this.id = ID_GENERATOR.incrementAndGet();

        this.listener = Objects.requireNonNull(listener);

        List<Operation> steps = List.copyOf(operations);

        this.progress = new WorkflowProgress(
                id,
                WorkflowStatus.READY,
                null,
                0,
                steps.size(),
                0,
                null
        );

        this.thread = Thread.ofPlatform()
                .name("workflow-" + id)
                .unstarted(() -> process(steps));

        this.thread.start();
    }

    private void process(List<Operation> operations) {

        int completed = 0;
        int total = operations.size();

        String current = null;

        try {

            for (Operation operation : operations) {

                if (Thread.currentThread().isInterrupted()) {

                    report(
                            WorkflowStatus.CANCELLED,
                            null,
                            completed,
                            total,
                            0,
                            null
                    );

                    return;
                }

                current = operation.getName();

                final int completedCount = completed;
                final String operationName = current;

                // گزارش شروع عملیات

                report(
                        WorkflowStatus.RUNNING,
                        operationName,
                        completedCount,
                        total,
                        0,
                        null
                );

                // اجرای عملیات و دریافت پیشرفت

                operation.process(value -> report(
                        WorkflowStatus.RUNNING,
                        operationName,
                        completedCount,
                        total,
                        value,
                        null
                ));

                completed++;

                current = null;

                // گزارش پایان عملیات

                report(
                        WorkflowStatus.RUNNING,
                        null,
                        completed,
                        total,
                        0,
                        null
                );
            }

            // پایان موفق Workflow

            report(
                    WorkflowStatus.COMPLETED,
                    null,
                    total,
                    total,
                    0,
                    null
            );

        } catch (RuntimeException | Error e) {

            report(
                    WorkflowStatus.FAILED,
                    current,
                    completed,
                    total,
                    progress.operationProgress(),
                    e
            );

            throw e;
        }
    }

    private void report(
            WorkflowStatus status,
            String operation,
            int completed,
            int total,
            int operationProgress,
            Throwable error
    ) {

        WorkflowProgress snapshot = new WorkflowProgress(
                id,
                status,
                operation,
                completed,
                total,
                operationProgress,
                error
        );

        this.progress = snapshot;

        try {

            listener.accept(snapshot);

        } catch (RuntimeException e) {

            System.getLogger(WorkflowEngine.class.getName())
                    .log(
                            System.Logger.Level.ERROR,
                            "Progress listener failed",
                            e
                    );
        }
    }

    public WorkflowProgress getProgress() {
        return progress;
    }

    public long getId() {
        return id;
    }

    public boolean isRunning() {
        return thread.isAlive();
    }

    public void stop() {
        thread.interrupt();
    }

    public void await() throws InterruptedException {
        thread.join();
    }
}