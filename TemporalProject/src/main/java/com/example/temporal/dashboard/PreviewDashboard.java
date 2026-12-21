package com.example.temporal.dashboard;

import com.example.temporal.models.Task;
import com.example.temporal.services.PreviewRuns;
import com.example.temporal.services.TaskQueue;
import com.example.temporal.services.TaskReceiver;
import com.example.temporal.workflows.WorkflowDiagram;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.core.io.FileSystemResource;
import org.springframework.http.CacheControl;
import org.springframework.http.ContentDisposition;
import org.springframework.http.HttpHeaders;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.stereotype.Controller;
import org.springframework.web.bind.annotation.*;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.UUID;

@Controller
public class PreviewDashboard {
    private static final List<String> ARTIFACTS = List.of(
            "cover.jpg", "poster.jpg", "poster.png", "cover-art.png", "book.pdf", "source.txt", "translation.txt",
            "quality.json", "reviewed.txt", "titles.json", "display.json", "colophon.json", "store-description.json", "categories.json");
    private final TaskQueue queue;
    private final TaskReceiver receiver;

    @PostMapping(value="/queue/{action}", headers="X-Studio-Action=queue")
    public ResponseEntity<TaskReceiver.Control> command(@PathVariable String action) {
        try {
            return ResponseEntity.ok(receiver.command(action));
        } catch (IllegalStateException unavailable) {
            return ResponseEntity.status(409).body(receiver.control());
        }
    }
    private final PreviewRuns runs;
    private final Path workspace;
    private final boolean preview;
    private final int workers;
    private final long pollingInterval;

    public PreviewDashboard(TaskReceiver receiver, TaskQueue queue, PreviewRuns runs,
                            @Value("${worker.workspace-root:${user.home}/.varagh-worker/workspaces}") String workspace,
                            @Value("${worker.preview:false}") boolean preview,
                            @Value("${worker.concurrency:4}") int workers,
                            @Value("${worker.polling-interval:60000}") long pollingInterval) {
        this.receiver = receiver;
        this.queue = queue;
        this.runs = runs;
        this.workspace = Path.of(workspace);
        this.preview = preview;
        this.workers = preview ? 1 : workers;
        this.pollingInterval = pollingInterval;
    }

    @GetMapping("/")
    public String home() {
        return "forward:/studio-preview.html";
    }

    @ResponseBody
    @GetMapping("/preview/status")
    public ResponseEntity<Status> status() {
        var waiting = queue.waiting().stream().map(this::item).toList();
        var views = runs.recent().stream().map(run -> {
            var progress = run.progress();
            String id = run.task().id();
            var artifacts = ARTIFACTS.stream().filter(name -> artifactPath(id, name) != null).toList();
            return new RunView(progress.workflowId(), run.slot(), item(run.task()), progress.status().name(),
                    progress.progress(), WorkflowDiagram.stepsForPlan(WorkflowDiagram.taskPlan(run.task()), preview, progress),
                    artifacts, run.uploads(), progress.error() == null ? null : progress.error().getMessage());
        }).toList();
        var control = receiver.control();
        int effectiveWorkers = preview ? 1 : Math.min(workers, control.capacity());
        return ResponseEntity.ok().cacheControl(CacheControl.noStore())
                .body(new Status(control, preview, effectiveWorkers, pollingInterval, waiting, views));
    }

    @GetMapping("/preview/artifacts/{id}/{file}")
    public ResponseEntity<FileSystemResource> artifact(@PathVariable UUID id, @PathVariable String file) {
        if (!runs.contains(id.toString())) return ResponseEntity.notFound().build();
        Path path = artifactPath(id.toString(), file);
        if (path == null) return ResponseEntity.notFound().build();
        MediaType type = mediaType(file);
        boolean inline = type.getType().equals("image") || MediaType.APPLICATION_PDF.equals(type);
        return ResponseEntity.ok().contentType(type).cacheControl(CacheControl.noStore())
                .header("X-Content-Type-Options", "nosniff")
                .header(HttpHeaders.CONTENT_DISPOSITION, (inline ? ContentDisposition.inline() : ContentDisposition.attachment())
                        .filename(file).build().toString())
                .body(new FileSystemResource(path));
    }

    private Path artifactPath(String id, String file) {
        if (!ARTIFACTS.contains(file)) return null;
        try {
            String canonical = UUID.fromString(id).toString();
            if (!canonical.equals(id)) return null;
            Path root = workspace.toRealPath();
            Path directory = root.resolve(canonical);
            Path path = directory.resolve(file);
            if (Files.isSymbolicLink(directory) || Files.isSymbolicLink(path)
                    || !Files.isRegularFile(path) || Files.size(path) == 0) return null;
            Path real = path.toRealPath();
            return real.startsWith(root) ? real : null;
        } catch (IOException | IllegalArgumentException error) {
            return null;
        }
    }

    private static MediaType mediaType(String name) {
        if (name.endsWith(".jpg")) return MediaType.IMAGE_JPEG;
        if (name.endsWith(".png")) return MediaType.IMAGE_PNG;
        if (name.endsWith(".pdf")) return MediaType.APPLICATION_PDF;
        if (name.endsWith(".json")) return MediaType.APPLICATION_JSON;
        return MediaType.parseMediaType("text/plain;charset=UTF-8");
    }

    private QueueItem item(Task task) {
        return new QueueItem(task.id(), task.book().title(), task.targetLanguage(),
                com.example.temporal.workflows.WorkflowDiagram.taskPlan(task), !"LOCAL_PREVIEW".equals(task.type()));
    }

    public record QueueItem(String id, String title, String language, List<String> stages, boolean fromServer) {}
    public record RunView(long workflowId, int slot, QueueItem task, String status, double progress,
                          List<WorkflowDiagram.Step> steps, List<String> artifacts, List<String> uploads, String error) {}
    public record Status(TaskReceiver.Control control, boolean preview, int workers, long pollingInterval, List<QueueItem> waiting, List<RunView> runs) {}
}
