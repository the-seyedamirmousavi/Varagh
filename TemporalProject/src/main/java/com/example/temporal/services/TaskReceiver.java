package com.example.temporal.services;

import com.example.temporal.models.Task;
import com.example.temporal.models.TaskResponse;

import lombok.extern.slf4j.Slf4j;

import org.springframework.beans.factory.annotation.Value;
import org.springframework.stereotype.Service;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.web.client.RestClient;
import org.springframework.http.client.SimpleClientHttpRequestFactory;

import java.time.Duration;
import java.util.Map;

@Slf4j
@Service
public class TaskReceiver {

    private final RestClient restClient;
    private final TaskQueue taskQueue;
    private boolean automatic;

    @Value("${worker.translation-maintenance:false}")
    private boolean maintenance;
    @Value("${worker.retry-book:}")
    private String retryBook="";
    @org.springframework.beans.factory.annotation.Autowired
    private org.springframework.beans.factory.ObjectProvider<ModelRouter> routing;


    @org.springframework.context.event.EventListener(org.springframework.boot.context.event.ApplicationReadyEvent.class)
    public synchronized void startMaintenance() {
        if (maintenance && control().available()) automatic=true;
    }

    public synchronized boolean automatic() { return automatic; }
    private boolean fetching;
    private String lastResult = "";

    public record Control(boolean manual, boolean automatic, boolean fetching, boolean available,
                          int held, int capacity, String result, boolean priorityFocus) {}

    public Control control() {
        synchronized (this) {
            return new Control(false, automatic, fetching,
                    !preview && configured && !testAutoApprove && !singleTaskClaimed,
                    taskQueue.getHeldCount(), claimLimit(), lastResult, taskQueue.priorityFocus());
        }
    }

    public Control command(String action) {
        synchronized (this) {
            if (!control().available()) throw new IllegalStateException();
            switch (action) {
                case "stop" -> {
                    automatic = false;
                    return control();
                }
                case "start" -> { automatic = true; nextClaim = 0; claimFailures = 0; }
                default -> throw new IllegalStateException();
            }
        }
        fetch();
        return control();
    }

    private final String tasksUrl;
    private final int capacity;
    private final String baseUrl;
    private final boolean configured;
    private final boolean testAutoApprove;
    private final boolean singleTask;
    private final boolean preview;
    private Task testTask;
    private boolean testFinished;
    private boolean singleTaskClaimed;

    @Value("${worker.instance-id:}")
    private String instanceId = "";

    @Value("${worker.concurrency:4}")
    private int concurrency = 4;

    private String identity() {
        if (!instanceId.isBlank()) return java.util.UUID.fromString(instanceId).toString();
        String key = System.getenv("COMPUTERNAME") + "|" + System.getenv("HOSTNAME") + "|"
                + System.getProperty("user.home") + "|" + System.getProperty("user.dir");
        return java.util.UUID.nameUUIDFromBytes(key.getBytes(java.nio.charset.StandardCharsets.UTF_8)).toString();
    }

    public TaskReceiver(
            RestClient.Builder builder,
            TaskQueue taskQueue,

            @Value("${worker.api.tasks-url}")
            String tasksUrl,

            @Value("${worker.api.token}")
            String token,

            @Value("${worker.capacity:10}") int capacity,
            @Value("${worker.api.base-url}") String baseUrl,
            @Value("${worker.test-auto-approve:false}") boolean testAutoApprove,
            @Value("${worker.single-task:false}") boolean singleTask,
            @Value("${worker.preview:false}") boolean preview
    ) {

        this.taskQueue = taskQueue;
        this.baseUrl = baseUrl.replaceFirst("/+$", "");
        boolean production = "https://varagh.m-id.ir".equals(this.baseUrl);
        String automaticUrl = this.baseUrl + "/v1/publish/studio-automatic/claim";
        this.tasksUrl = production && (this.baseUrl + "/v1/publish/studio-tasks/claim").equals(tasksUrl)
                ? automaticUrl : tasksUrl;
        if (token.isBlank() && production && automaticUrl.equals(this.tasksUrl)) {
            token = readSavedToken();
        }
        this.configured = !token.isBlank();
        this.testAutoApprove = testAutoApprove;
        this.singleTask = singleTask;
        this.preview = preview;
        if (!configured) log.warn("Varagh sync is idle: VARAGH_DEVELOPER_TOKEN is missing.");

        if (capacity < 1 || capacity > 10) {
            throw new IllegalArgumentException(
                    "Capacity must be between 1 and 10"
            );
        }

        this.capacity = capacity;

        var factory = new SimpleClientHttpRequestFactory();

        factory.setConnectTimeout(Duration.ofSeconds(10));
        factory.setReadTimeout(Duration.ofSeconds(30));

        this.restClient = builder
                .requestFactory(factory)
                .defaultHeader(
                        "Authorization",
                        "Bearer " + token
                )
                .defaultHeader(
                        "Accept",
                        "application/json"
                )
                .build();
    }

    private static String readSavedToken() {
        var path = java.nio.file.Path.of(System.getProperty("user.home"), ".varagh-studio", "settings.properties");
        if (!java.nio.file.Files.isRegularFile(path)) return "";
        var settings = new java.util.Properties();
        try (var reader = java.nio.file.Files.newBufferedReader(path)) {
            settings.load(reader);
            return settings.getProperty("token", "").strip();
        } catch (java.io.IOException | IllegalArgumentException error) {
            log.warn("Saved Varagh settings could not be read.");
            return "";
        }
    }

    @Scheduled(fixedDelayString = "${worker.polling-interval:60000}")
    public void receiveTasks() {
        fetch();
    }

    private volatile long nextClaim;
    private int claimFailures;

    private int claimLimit() {
        int normal = singleTask || testAutoApprove || maintenance || preview
                ? 1 : Math.min(capacity, concurrency);
        return taskQueue.effectiveCapacity(normal);
    }

    private void fetch() {
        synchronized (this) {
            if (System.currentTimeMillis()<nextClaim || fetching || preview || !configured || testFinished || singleTaskClaimed) return;
            if (!testAutoApprove && !automatic) return;
            if (testTask == null && taskQueue.getHeldCount() >= claimLimit()) return;
            fetching = true;
            lastResult = "";
        }
        String result = "error";
        try {
            if (automatic() || testAutoApprove) result = claim();
        } catch (Exception e) {
            long delay = Math.min(30, 5L << Math.min(3,claimFailures++));
            nextClaim=System.currentTimeMillis()+delay*1000;
            log.warn("Claim failed, retry in {} seconds: {}",delay,e.getMessage());
        } finally {
            synchronized (this) {
                fetching = false;
                if (!"error".equals(result)) claimFailures=0;
                lastResult = result;
            }
        }
    }

    private String claim() {
        if (testTask != null) {
            releaseTestTask();
            return "test";
        }
        int added = 0;
        var payload = new java.util.HashMap<String,Object>(Map.of(
                        "limit", claimLimit(),
                        "resumeLeases", true,
                        "stageSignatures", !testAutoApprove,
                        "coverStandardV1", !testAutoApprove,
                        "processStandards", !testAutoApprove, "titleTranslation", !testAutoApprove,
                        "storeListing", !testAutoApprove, "catalogWorkflow", !testAutoApprove,
                        "heldLeases",
                        taskQueue.getHeldLeases()
                ));
        if (testAutoApprove) return "test";
        payload.put("studioInstance", identity());
        payload.put("textBatch", true);
        payload.put("languagePreparation", true);
        payload.put("categoryStage", true);
        payload.put("storeDescriptionStage", true);
        if (maintenance) {
            payload.put("translationMaintenance",true);
            if (!retryBook.isBlank() && singleTask) payload.put("retryBook",java.util.UUID.fromString(retryBook));
            payload.put("limit",1);
        }
        TaskResponse response = restClient.post().uri(tasksUrl).body(payload)
                .retrieve()
                .body(TaskResponse.class);

        if (response == null ||
                response.tasks() == null) {
            return "error";
        }

        // Publish the whole response before any Worker can poll its first task.
        synchronized (this) {
            for (Task task : response.tasks()) {
                if (maintenance && singleTask && !retryBook.isBlank()
                        && (task.book() == null || !retryBook.equalsIgnoreCase(task.book().id())
                        || !"fa".equalsIgnoreCase(task.targetLanguage()))) {
                    log.warn("Ignoring unrelated task returned for requested Persian edition");
                    continue;
                }

                if (task.type() == null || !java.util.Set.of("TEXT_BATCH","AUTO_ART","READER_PREPARATION").contains(task.type())) {
                    log.error("Unsupported task type: {}, refusing execution", task.type());
                    return "error";
                }
                if (maintenance && singleTask && !retryBook.isBlank()) {
                    var definitions = task.processDefinitions() instanceof com.fasterxml.jackson.databind.node.ObjectNode obj
                            ? obj.deepCopy() : com.fasterxml.jackson.databind.node.JsonNodeFactory.instance.objectNode();
                    definitions.put("reuseTranslationOnly",true);
                    task = new Task(task.id(),task.type(),task.commandId(),task.coverRevision(),task.customCommand(),
                            task.stages(),task.targetEdition(),task.expiresAt(),task.sourceLanguage(),task.targetLanguage(),
                            task.originalLanguage(),task.stageSignatures(),task.publishLanguages(),definitions,
                            task.metadataContext(),task.book());
                }
                if (taskQueue.add(task)) {

                    added++;
                    onTaskReceived(task);
                    if (testAutoApprove) {
                        testTask = task;
                        for (String stage : task.stages()) {
                            log.info("Test approval | task={} | stage={}", task.id(), stage);
                        }
                        releaseTestTask();
                        break;
                    }
                    if (singleTask) {
                        singleTaskClaimed = true;
                        break;
                    }
                }
            }
        }

        return added == 0 ? "empty" : "received";
    }

    public synchronized boolean receivePreviewTask() {
        if (!preview || !configured) {
            throw new IllegalStateException("Server preview queue is unavailable");
        }
        if (taskQueue.getHeldCount() != 0) {
            throw new IllegalStateException("Finish the local preview queue first");
        }
        TaskResponse response = restClient.post().uri(tasksUrl).body(Map.of(
                "limit", 1, "resumeLeases", false, "stageSignatures", true, "coverStandardV1", true, "processStandards", true, "titleTranslation", true,
                "categoryStage", true, "storeDescriptionStage", true)).retrieve().body(TaskResponse.class);
        if (response == null || response.tasks() == null || response.tasks().isEmpty()) return false;
        Task task = response.tasks().getFirst();
        if (!taskQueue.add(task)) {
            reportWork(task, "release", null, null);
            throw new IllegalStateException("The preview queue is full");
        }
        onTaskReceived(task);
        return true;
    }

    public com.example.temporal.operations.ProductionContext context(Task task, java.nio.file.Path workspace,
            String language, ModelRouter.Target target, String browser,
            java.util.function.Consumer<String> uploaded,
            com.example.temporal.operations.ProductionContext.ArtworkInput manual) {
        String publishUrl = baseUrl + "/v1/publish";
        String bookId = java.util.UUID.fromString(task.book().id()).toString();
        return new com.example.temporal.operations.ProductionContext(task, workspace, language,
                restClient, publishUrl + "/books/" + bookId, publishUrl + "/categories",
                target, browser, preview, uploaded, manual);
    }

    com.fasterxml.jackson.databind.JsonNode submitBatch(Object body) {
        String resultUrl = singleTask && tasksUrl.startsWith(baseUrl + "/v1/publish/books/")
                && tasksUrl.endsWith("/studio-stage-results?listing=single")
                ? tasksUrl : baseUrl + "/v1/publish/studio-text-results";
        return restClient.post().uri(resultUrl).body(body)
                .retrieve().body(com.fasterxml.jackson.databind.JsonNode.class);
    }

    String reportWork(Task task, String operation, String stage, String event) {
        var payload = new java.util.HashMap<String, Object>(Map.of(
                "operation", operation, "lease", task.id(), "edition", task.targetEdition()));
        if (stage != null) payload.put("stage", stage);
        if (event != null) payload.put("event", event);
        String workPath = tasksUrl.equals(baseUrl + "/v1/publish/studio-automatic/claim")
                ? "/v1/publish/studio-automatic/books/{id}/studio-work" : "/v1/publish/books/{id}/studio-work";
        var response = restClient.post()
                .uri(baseUrl + workPath, task.book().id())
                .body(payload)
                .retrieve().body(com.fasterxml.jackson.databind.JsonNode.class);
        return response == null ? "" : response.path("status").asText();
    }

    private void releaseTestTask() {
        try {
            String status = reportWork(testTask, "release", null, null);
            if (!"released".equals(status) && !"lost".equals(status)) {
                log.warn("Test lease update not confirmed: {}", status);
                return;
            }
            taskQueue.acknowledge(testTask);
            testTask = null;
            testFinished = true;
            log.info("Sync test finished. No production operation was run.");
        } catch (org.springframework.web.client.RestClientException error) {
            log.warn("Could not release the test reservation; will retry on the next poll: {}", error.getMessage());
        }
    }

    private void onTaskReceived(Task task) {

        log.info(
                "Task received: {} | Book: {} | Stages: {}",
                task.id(),
                task.book().title(),
                task.stages()
        );
    }
}
