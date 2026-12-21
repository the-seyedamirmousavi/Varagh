package com.example.temporal.services;

import com.example.temporal.models.Task;
import com.example.temporal.operations.*;
import com.example.temporal.workflows.WorkflowEngine;
import com.example.temporal.workflows.WorkflowDiagram;
import lombok.extern.slf4j.Slf4j;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.boot.context.event.ApplicationReadyEvent;
import org.springframework.context.event.EventListener;
import org.springframework.scheduling.concurrent.ThreadPoolTaskScheduler;
import org.springframework.stereotype.Service;
import org.springframework.web.client.ResourceAccessException;
import org.springframework.web.client.RestClientResponseException;

import java.nio.file.Path;
import java.util.List;
import java.util.UUID;
import java.util.concurrent.atomic.AtomicReference;
import java.util.function.IntConsumer;

@Slf4j
@Service
@ConditionalOnProperty(name = "worker.test-auto-approve", havingValue = "false", matchIfMissing = true)
public class TaskRunner {
    private final TaskQueue queue;
    private final TaskReceiver receiver;
    private final Path workspaceRoot;
    private final ModelRouter models;
    private final String browser;
    private final boolean preview;
    private final PreviewRuns previewRuns;
    private final ThreadPoolTaskScheduler scheduler;
    private final int workers;

    public TaskRunner(TaskQueue queue, TaskReceiver receiver,
                      @Value("${worker.workspace-root:${user.home}/.varagh-worker/workspaces}") String workspaceRoot,
                      ModelRouter models,
                      @Value("${worker.pdf-browser:}") String browser,
                      @Value("${worker.preview:false}") boolean preview, PreviewRuns previewRuns,
                      @Qualifier("studioTaskScheduler") ThreadPoolTaskScheduler scheduler,
                      @Value("${worker.concurrency:4}") int workers) {
        this.queue = queue;
        this.receiver = receiver;
        this.preview = preview;
        this.previewRuns = previewRuns;
        this.scheduler = scheduler;
        this.workers = preview ? 1 : workers;
        this.workspaceRoot = Path.of(workspaceRoot);
        this.models = models;
        Path edge = Path.of("C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe");
        this.browser = browser.isBlank() ? (java.nio.file.Files.isRegularFile(edge) ? edge.toString() : "chromium") : browser;
    }

    @EventListener(ApplicationReadyEvent.class)
    public void startWorkers() {
        for (int i = 0; i < workers; i++) {
            scheduler.scheduleWithFixedDelay(new Worker(i + 1), java.time.Duration.ofSeconds(2));
        }
        log.info("Studio processing slots: {} | preview={}", workers, preview);
    }

    private final class Worker implements Runnable {
        private final int slot;
        private TaskOutcome pending;
        private long retryAt;

        private Worker(int slot) {
            this.slot = slot;
        }

        @Override
        public void run() {
            if (pending == null || "TEXT_BATCH".equals(pending.task().type())) {
                Task task;
                synchronized (receiver) {
                    if (!preview && !receiver.automatic()) return;
                    if (pending != null && System.currentTimeMillis() < retryAt) return;
                    task = pending == null ? queue.poll() : pending.task();
                }
                if (task == null) return;
                log.info("Processing task {} | slot={} | book={} | stages={}",
                        task.id(), slot, task.book().title(), task.stages());
                try {
                    pending = execute(slot, task);
                } catch (InterruptedException interrupted) {
                    Thread.currentThread().interrupt();
                    return;
                } catch (RuntimeException error) {
                    log.error("Could not run task {}", task.id(), error);
                    pending = new TaskOutcome(task, false, null);
                }
            }
            if ("TEXT_BATCH".equals(pending.task().type())) {
                if (!pending.completed() && !"LEASE_LOST".equals(pending.failedStage())) {
                    retryAt = System.currentTimeMillis() + 60000;
                    return;
                }
                queue.acknowledge(pending.task());
                pending = null;
            } else pending = preview ? finishPreview(pending) : finishPending(pending);
        }
    }

    private TaskOutcome finishPreview(TaskOutcome pending) {
        Task task = pending.task();
        if (!"LOCAL_PREVIEW".equals(task.type())) {
            try {
                String status = receiver.reportWork(task, "release", null, null);
                if (!"released".equals(status) && !"lost".equals(status)) {
                    log.warn("Preview reservation could not be released for task {}", task.id());
                    return pending;
                }
            } catch (org.springframework.web.client.RestClientException error) {
                log.warn("Preview reservation release will be retried for task {}", task.id());
                return pending;
            }
        }
        queue.acknowledge(task);
        return null;
    }

    private TaskOutcome execute(int slot, Task task) throws InterruptedException {
        List<String> stages = WorkflowDiagram.taskPlan(task);
        if (stages == null || stages.isEmpty()) {
            boolean standards = task.processDefinitions() != null
                    && task.processDefinitions().path("standardVersions").isObject();
            return new TaskOutcome(task, standards, null);
        }

        var outcome = new AtomicReference<TaskOutcome>();
        var batch = "TEXT_BATCH".equals(task.type()) ? new TextBatch(task, receiver, models, output(task, "batch.json")) : null;
        List<Operation> operations = stages.stream()
                .filter(stage -> WorkflowDiagram.executable(stage, preview))
                .map(stage -> batch == null ? reportedOperation(task, stage) : batch.operation(stage))
                .toList();
        if (operations.isEmpty()) return new TaskOutcome(task, false, null);
        var engine = new WorkflowEngine(operations, progress -> {
            previewRuns.update(slot, task, progress);
            switch (progress.status()) {
                case COMPLETED -> outcome.set(new TaskOutcome(task, true, null));
                case FAILED -> {
                    log.error("Studio task {} failed at {}", task.id(), progress.currentOperation(), progress.error());
                    boolean lost = batch != null && (progress.error() instanceof TextBatch.RejectedBatch
                            || progress.error() instanceof RestClientResponseException response
                            && response.getStatusCode().value() == 409);
                    outcome.set(new TaskOutcome(task, false, lost ? "LEASE_LOST" : progress.currentOperation()));
                }
                default -> { }
            }
        });
        try {
            engine.await();
        } catch (InterruptedException interrupted) {
            engine.stop();
            throw interrupted;
        }
        return outcome.get() == null ? new TaskOutcome(task, false, null) : outcome.get();
    }

    private Operation reportedOperation(Task task, String stage) {
        return new Operation() {
            @Override
            public String getName() {
                return stage;
            }

            @Override
            public void process() {
                process(value -> {});
            }

            @Override
            public void process(IntConsumer progress) {
                log.info("Stage starting | task={} | stage={}", task.id(), stage);
                if (!preview) renew(task, stage, "started");
                var context = receiver.context(task, output(task, "source.txt").getParent(),
                        TranslateTitleOperation.STAGE.equals(stage) ? "fa" : colophonLanguage(task),
                        models.plan(stage), browser,
                        file -> {
                            previewRuns.uploaded(task.id(), file);
                            log.info("Upload completed | task={} | stage={} | file={}", task.id(), stage, file);
                        },
                        null);
                ProductionContext.run(() -> executeStage(context, stage, progress));
                if (!preview) renew(task, stage, "finished");
                log.info("Stage finished | task={} | stage={} | preview={}", task.id(), stage, preview);
            }
        };
    }

    private void renew(Task task, String stage, String event) {
        String status = receiver.reportWork(task, "renew", stage, event);
        if (!"acquired".equals(status)) {
            throw new IllegalStateException("Stage report was not accepted: " + status);
        }
    }

    private TaskOutcome finishPending(TaskOutcome pending) {
        Task task = pending.task();
        try {
            boolean completed = pending.completed();
            String stage = pending.failedStage();
            String status = receiver.reportWork(task, completed ? "complete" : "fail",
                    stage, stage == null ? null : "failed");
            if (!(completed ? "complete" : "released").equals(status) && !"lost".equals(status)) {
                log.warn("Unexpected final status for task {}: {}", task.id(), status);
                return pending;
            }
            if ("lost".equals(status)) {
                log.warn("Server no longer owns the reservation for task {}", task.id());
            } else {
                log.info("Server acknowledged task {} | outcome={} | status={}",
                        task.id(), completed ? "completed" : "failed", status);
            }
            queue.acknowledge(task);
            return null;
        } catch (ResourceAccessException error) {
            log.warn("Final report for task {} will be retried", task.id());
        } catch (RestClientResponseException error) {
            int status = error.getStatusCode().value();
            if (status == 429 || status >= 500) {
                log.warn("Final report for task {} will be retried after HTTP {}", task.id(), status);
            } else if (pending.completed() || (status == 422 && pending.failedStage() != null)) {
                log.error("Server rejected the final report for task {} with HTTP {}", task.id(), status);
                return new TaskOutcome(task, false, null);
            } else {
                log.error("Server rejected failure report for task {} with HTTP {}", task.id(), status);
                queue.acknowledge(task);
                return null;
            }
        }
        return pending;
    }

    private void executeStage(ProductionContext context, String stage, IntConsumer progress) throws java.io.IOException {
        List<String> artifacts = switch (stage) {
            case "DOWNLOAD_GUTENBERG" -> List.of("source.txt");
            case "TRANSLATE" -> List.of("source.txt", "translation.txt");
            case "QUALITY_CONTROL" -> context.language().equalsIgnoreCase(context.task().sourceLanguage())
                    ? List.of("source.txt", "quality.json", "reviewed.txt") : List.of("source.txt", "translation.txt", "quality.json", "reviewed.txt");
            case "BUILD_COLOPHON" -> List.of("colophon.json");
            case "BUILD_COVER_ART" -> List.of("cover-art.png");
            case "BUILD_COVER", "APPLY_COVER_TEMPLATE", "PREPARE_PDF_COVER" -> List.of("cover.jpg");
            case "BUILD_POSTER" -> List.of("poster.jpg");
            case "BUILD_FINAL_BOOK" -> !context.originalPersian() && WorkflowDiagram.reviewed(context.task())
                    ? List.of("book.pdf", "contents.json", "reviewed.txt", "colophon.json", "cover.jpg") : List.of("book.pdf", "contents.json");
            case "PUBLISH" -> List.of("book.pdf", "cover.jpg", "poster.jpg");
            default -> List.of();
        };
        var operation = createOperation(context, stage);
        if (!stage.equals(operation.getStage())) throw new IllegalStateException("Stage mismatch: " + stage);
        if (context.originalPersian() && java.util.Set.of("TRANSLATE","QUALITY_CONTROL").contains(stage)) {
            context.signOriginal(operation);
            log.info("Stage skipped | task={} | stage={} | original Persian text",context.task().id(),stage);
            progress.accept(100);
            return;
        }
        boolean metadata = artifacts.isEmpty();
        boolean uploadsImage = !context.task().stages().contains("PUBLISH")
                && java.util.Set.of("BUILD_COVER", "APPLY_COVER_TEMPLATE", "BUILD_POSTER").contains(stage);
        boolean needsLocalCover = context.task().stages().contains("PREPARE_PDF_COVER")
                || ("APPLY_COVER_TEMPLATE".equals(stage) && context.task().stages().contains("BUILD_COVER"));
        boolean durable = metadata || (uploadsImage && (!needsLocalCover || stage.equals("BUILD_POSTER"))) || "PUBLISH".equals(stage);
        if ((!QualityControlOperation.STAGE.equals(stage) || QualityControlOperation.ENABLED)
                && !preview && context.task().stageSignatures() && context.language() != null
                && context.signed(operation, artifacts, durable)) {
            if ("READER_PREPARATION".equals(context.task().type())) context.backupStage(stage,artifacts);
            log.info("Stage skipped | task={} | stage={} | signed result already exists", context.task().id(), stage);
            progress.accept(100);
            return;
        }

        operation.process(progress);
        if (!preview && context.task().stageSignatures() && !metadata && context.language() != null) {
            if ("READER_PREPARATION".equals(context.task().type())) context.backupStage(stage,artifacts);
            context.sign(operation, artifacts);
        }
    }

    private BaseOperation createOperation(ProductionContext context, String stage) {
        Task task = context.task();
        return switch (stage) {
            case "DOWNLOAD_GUTENBERG" ->
                    new DownloadOperation(task.book().gutenbergId(), output(task, "source.txt"), context.language());
            case TranslateTitleOperation.STAGE -> new TranslateTitleOperation(context);
            case "ENRICH_METADATA" -> new EnrichMetadataOperation(context);
            case "WRITE_STORE_DESCRIPTION" -> new WriteStoreDescriptionOperation(context);
            case "SET_CATEGORIES" -> new SetCategoriesOperation(context);
            case "TRANSLATE" -> new TranslateOperation(context);
            case "BUILD_COLOPHON" -> new BuildColophonOperation(
                    task.book(), colophonLanguage(task), task.targetEdition(), output(task, "colophon.json"), context.originalPersian());
            case "BUILD_COVER" -> new BuildCoverOperation(context);
            case "BUILD_COVER_ART" -> new BuildCoverArtOperation(context);
            case "APPLY_COVER_TEMPLATE" -> new ApplyCoverTemplateOperation(context);
            case "BUILD_POSTER" -> new BuildPosterOperation(context);
            case "PREPARE_PDF_COVER" ->
                    new PreparePdfCoverOperation(output(task, "cover.jpg"), context.language());
            case "QUALITY_CONTROL" -> new QualityControlOperation(context, () -> models.plan("TRANSLATE"));
            case "BUILD_FINAL_BOOK" -> new BuildFinalBookOperation(context, () -> models.plan("TRANSLATE"));
            case "PUBLISH" -> new PublishOperation(context);
            default -> throw new IllegalArgumentException("Unknown studio stage: " + stage);
        };
    }

    private Path output(Task task, String filename) {
        return workspaceRoot.resolve(UUID.fromString(task.id()).toString()).resolve(filename);
    }

    private String colophonLanguage(Task task) {
        if (task.targetLanguage() != null && !task.targetLanguage().isBlank()) {
            return task.targetLanguage();
        }
        var languages = task.book().languages();
        if (task.originalLanguage() != null && !task.originalLanguage().isBlank()) {
            return task.originalLanguage();
        }
        return languages == null || languages.isEmpty() ? null : languages.getFirst();
    }

    private record TaskOutcome(Task task, boolean completed, String failedStage) {}
}
