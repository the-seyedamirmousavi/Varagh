package com.example.temporal.operations;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;

import java.io.BufferedReader;
import java.io.BufferedWriter;
import java.io.IOException;
import java.io.InputStreamReader;
import java.io.OutputStreamWriter;
import java.io.UncheckedIOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Map;
import java.util.Locale;
import java.util.concurrent.TimeUnit;
import java.util.function.Predicate;

@lombok.extern.slf4j.Slf4j
public record CodexAppServer(String executable) {
    private static final ObjectMapper JSON = new ObjectMapper();

    public static CodexAppServer locate(String configured) {
        if (!configured.isBlank()) return checked(configured);
        boolean windows = System.getProperty("os.name").toLowerCase(Locale.ROOT).startsWith("windows");
        String path = System.getenv("PATH");
        if (path != null) {
            for (String directory : path.split(java.util.regex.Pattern.quote(java.io.File.pathSeparator))) {
                if (directory.isBlank()) continue;
                Path candidate = Path.of(directory.strip().replace("\"", ""), windows ? "codex.exe" : "codex");
                if (Files.isRegularFile(candidate) && Files.isExecutable(candidate)) {
                    return checked(candidate.toAbsolutePath().toString());
                }
            }
        }
        if (windows) {
            String desktop = findWindowsDesktop();
            if (!desktop.isBlank()) return checked(desktop);
        }
        throw new IllegalStateException("Codex executable not found. Set worker.ai.codex-executable to its path.");
    }

    private static String findWindowsDesktop() {
        String windows = System.getenv("SystemRoot");
        if (windows == null) return "";
        Path shell = Path.of(windows, "System32", "WindowsPowerShell", "v1.0", "powershell.exe");
        String command = """
                [Console]::OutputEncoding = [System.Text.Encoding]::UTF8
                $repository = 'HKCU:\\Software\\Classes\\Local Settings\\Software\\Microsoft\\Windows\\CurrentVersion\\AppModel\\Repository\\Packages'
                Get-ChildItem -LiteralPath $repository -ErrorAction SilentlyContinue |
                    Where-Object PSChildName -like 'OpenAI.Codex_*' |
                    ForEach-Object {
                        $root = $_.GetValue('PackageRootFolder')
                        if ($root) { Join-Path $root 'app/resources/codex.exe' }
                    } |
                    Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } |
                    Select-Object -First 1
                """;
        try {
            var process = new ProcessBuilder(shell.toString(), "-NoProfile", "-NonInteractive", "-Command", command)
                    .redirectError(ProcessBuilder.Redirect.DISCARD).start();
            if (!process.waitFor(10, TimeUnit.SECONDS)) {
                process.destroyForcibly();
                return "";
            }
            try (var output = process.getInputStream()) {
                return new String(output.readAllBytes(), StandardCharsets.UTF_8).strip();
            }
        } catch (IOException error) {
            return "";
        } catch (InterruptedException error) {
            Thread.currentThread().interrupt();
            throw new IllegalStateException("Codex discovery was interrupted", error);
        }
    }

    private static CodexAppServer checked(String executable) {
        try {
            var process = new ProcessBuilder(executable, "--version")
                    .redirectOutput(ProcessBuilder.Redirect.DISCARD)
                    .redirectError(ProcessBuilder.Redirect.DISCARD).start();
            if (!process.waitFor(10, TimeUnit.SECONDS)) {
                process.destroyForcibly();
                throw new IllegalStateException("Codex version check timed out: " + executable);
            }
            if (process.exitValue() != 0) throw new IllegalStateException("Codex could not start: " + executable);
            return new CodexAppServer(executable);
        } catch (IOException error) {
            throw new UncheckedIOException("Codex executable could not be started: " + executable, error);
        } catch (InterruptedException error) {
            Thread.currentThread().interrupt();
            throw new IllegalStateException("Codex version check was interrupted", error);
        }
    }

    public List<String> models() {
        Process process = null;
        try {
            process = appServerProcess()
                    .redirectError(ProcessBuilder.Redirect.DISCARD).start();
            var active = process;
            var timeout = Thread.ofVirtual().start(() -> {
                try {
                    if (!active.waitFor(20, TimeUnit.SECONDS)) active.destroyForcibly();
                } catch (InterruptedException stopped) { Thread.currentThread().interrupt(); }
            });
            try (var input = process.inputReader(StandardCharsets.UTF_8);
                 var output = process.outputWriter(StandardCharsets.UTF_8)) {
                call(output, input, 1, "initialize", Map.of("clientInfo", Map.of(
                        "name", "varagh_worker", "title", "Varagh Worker", "version", "0.1.0")));
                send(output, Map.of("method", "initialized"));
                var names = new java.util.LinkedHashSet<String>();
                var result = call(output, input, 2, "model/list", Map.of("limit", 100));
                for (var item : result.path("data")) {
                    String name = item.path("model").asText(item.path("id").asText(""));
                    if (!name.isBlank()) names.add(name);
                }
                return List.copyOf(names);
            } finally {
                timeout.interrupt();
            }
        } catch (IOException error) {
            throw new UncheckedIOException("Codex model discovery failed", error);
        } finally {
            if (process != null && process.isAlive()) process.destroyForcibly();
        }
    }

    private ProcessBuilder appServerProcess() {
        var process = new ProcessBuilder(executable, "app-server", "--listen", "stdio://");
        // Respect system proxy settings unless direct routing was explicitly requested.
        if (Boolean.parseBoolean(System.getenv("VARAGH_CODEX_DIRECT"))) {
            var env = process.environment();
            String hosts = "chatgpt.com,api.openai.com,auth.openai.com,localhost,127.0.0.1";
            env.merge("NO_PROXY", hosts, (existing, added) -> existing + "," + added);
        }
        return process;
    }

    public String turn(Path workspace, String prompt, Path imageOutput, String model) {
        try (var session = new Session(workspace,model,imageOutput)) {
            return session.turn(prompt);
        }
    }

    Session bookSession(Path workspace, String model) {
        return new Session(workspace, model, null);
    }

    // Exclusive ownership prevents interleaved turns and cross-book history.
    final class Session implements AutoCloseable {
        private final Path workspace;
        private final String model;
        private final Path imageOutput;
        private Slot slot;
        private String threadId;
        private int number;
        private boolean closed;

        private Session(Path workspace,String model,Path imageOutput) {
            this.workspace=workspace;
            this.model=model;
            this.imageOutput=imageOutput;
        }

        synchronized String turn(String prompt) {
            if (closed) throw new IllegalStateException("Closed Codex session");
            // Always reserve the process before the global request permit.
            if (slot==null) {
                try { slot=imageOutput==null ? idle.takeFirst() : new Slot(); }
                catch (InterruptedException e) { throw TranslationEngine.cancel(); }
            }
            return imageOutput==null ? TranslationEngine.request(() -> exchange(prompt)) : exchange(prompt);
        }

        private String exchange(String prompt) {
            boolean completed=false;
            try {
                Files.createDirectories(workspace);
                boolean fresh=slot.open(CodexAppServer.this,workspace);
                if (fresh && threadId!=null) {
                    log.warn("Codex process lost, reopening session for {}",workspace.getFileName());
                    threadId=null;
                }
                var active=slot.process;
                var input=slot.input;
                var output=slot.output;
                long started=System.nanoTime();
                arm(active,started,TimeUnit.MINUTES.toNanos(8));
                if (fresh) {
                    call(output,input,++slot.id,"initialize",Map.of("clientInfo",Map.of(
                            "name","varagh_worker","title","Varagh Worker","version","5")));
                    send(output,Map.of("method","initialized"));
                }
                if (threadId==null) {
                    var threadOptions = new java.util.HashMap<String, Object>(Map.of(
                            "cwd", workspace.toAbsolutePath().toString(), "ephemeral", true, "approvalPolicy", "never",
                            "sandbox", "read-only"));
                    if (model != null) threadOptions.put("model", model);
                    var thread = call(output, input, ++slot.id, "thread/start", threadOptions);
                    if (model != null) {
                        String selected = thread.path("model").asText("");
                        if (!model.equals(selected)) throw new IOException("Codex selected an unexpected model: " + selected);
                        log.info("Codex model selected | pid={} | model={} | purpose={}", active.pid(), selected,
                                imageOutput == null ? "text" : "image");
                    }
                    threadId = thread.path("thread").path("id").asText("");
                    if (threadId.isBlank()) throw new IOException("Codex did not open a thread");

                }
                // A short turn can emit an item before the turn/start response arrives.
                int request = ++slot.id;
                send(output, Map.of("id", request, "method", "turn/start", "params", Map.of(
                        "threadId", threadId, "input", List.of(Map.of("type", "text", "text", prompt)))));
                log.info("Codex turn sent | pid={} | thread={} | turn={} | workspace={}",
                        active.pid(),threadId,++number,workspace.getFileName());
                String answer = "";
                String generated = "";
                while (true) {
                    JsonNode message = read(input, output, event -> true);
                    if (message.path("id").asInt(-1) == request && message.has("error")) {
                        throw new IOException("Codex rejected turn/start: " + message.path("error").path("message").asText());
                    }
                    var params = message.path("params");
                    if (!threadId.equals(params.path("threadId").asText())) continue;
                    switch (message.path("method").asText()) {
                        case "turn/started" -> log.info("Codex turn started | pid={}", active.pid());
                        case "item/started" -> log.info("Codex item started | pid={} | type={}",
                                active.pid(), params.path("item").path("type").asText());
                        case "thread/tokenUsage/updated" -> {
                            var total = params.path("tokenUsage").path("total").path("totalTokens");
                            if (total.isNumber()) log.info("Codex reported usage | pid={} | threadTokens={}", active.pid(), total.asLong());
                        }
                        case "item/completed" -> {
                            var item = params.path("item");
                            if ("agentMessage".equals(item.path("type").asText())) answer = item.path("text").asText();
                            if ("imageGeneration".equals(item.path("type").asText()) && item.hasNonNull("savedPath")) {
                                generated = item.path("savedPath").asText();
                            }
                        }
                        case "turn/completed" -> {
                            var turn = params.path("turn");
                            if (!"completed".equals(turn.path("status").asText())) {
                                throw new IOException("Codex turn failed: " + turn.path("error").path("message").asText());
                            }
                            if (imageOutput != null) copyImage(threadId, generated, imageOutput);
                            log.info("Codex turn completed | pid={} | elapsedSec={} | imageSaved={}", active.pid(),
                                    TimeUnit.NANOSECONDS.toSeconds(System.nanoTime() - started), imageOutput != null);
                            if (imageOutput==null && answer.isBlank()) throw new IOException("Empty Codex response");
                            slot.turns++;
                            completed=true;
                            return answer.strip();
                        }
                        default -> { }
                    }
                }
            } catch (IOException e) {
                throw new UncheckedIOException("Codex App Server failed",e);
            } finally {
                disarm();
                if (!completed) {
                    log.warn("Discarding failed Codex session thread={} workspace={}",threadId,workspace.getFileName());
                    threadId=null;
                    slot.close();
                }
            }
        }

        private void arm(Process active,long started,long limit) {
            Thread owner = Thread.currentThread();
            Thread deadline = Thread.startVirtualThread(() -> {
                try {
                    while (active.isAlive()) {
                        Thread.sleep(250);
                        if (owner.isInterrupted() || System.nanoTime()-started >= limit) {
                            synchronized (slot) {
                                if (slot.guard == Thread.currentThread()) {
                                    log.warn("Codex {} pid={} limitSeconds={}",owner.isInterrupted()?"cancelled":"timeout",
                                            active.pid(),TimeUnit.NANOSECONDS.toSeconds(limit));
                                    active.destroyForcibly();
                                }
                            }
                            return;
                        }
                    }
                } catch (InterruptedException ignored) { }
            });
            slot.guard = deadline;
        }

        private void disarm() {
            synchronized (slot) {
                if (slot.guard!=null) slot.guard.interrupt();
                slot.guard=null;
            }
        }

        @Override public synchronized void close() {
            if (closed) return;
            closed=true;
            if (slot==null) return;
            boolean keep=false;
            try {
                if (imageOutput==null && threadId!=null && slot.process!=null && slot.process.isAlive()
                        && slot.turns<100 && !Thread.currentThread().isInterrupted()) {
                    arm(slot.process,System.nanoTime(),TimeUnit.SECONDS.toNanos(5));
                    call(slot.output,slot.input,++slot.id,"thread/unsubscribe",Map.of("threadId",threadId));
                    keep=true;
                }
            } catch (IOException | RuntimeException e) {
                log.warn("Could not release Codex thread {}",threadId,e);
            } finally {
                disarm();
                if (!keep) slot.close();
                if (imageOutput==null) {
                    if (keep) idle.addFirst(slot);
                    else idle.addLast(slot);
                }
            }
        }
    }

    private static final java.util.concurrent.BlockingDeque<Slot> idle =
            new java.util.concurrent.LinkedBlockingDeque<>(4);
    private static final List<Slot> slots = java.util.stream.Stream.generate(Slot::new).limit(4).toList();
    static {
        idle.addAll(slots);
        Runtime.getRuntime().addShutdownHook(new Thread(CodexAppServer::shutdown));
    }
    static void shutdown() { slots.forEach(Slot::close); }

    private static class Slot {
        Process process;
        String executable;
        BufferedReader input;
        BufferedWriter output;
        volatile Thread guard;
        int id, turns;

        synchronized boolean open(CodexAppServer server, Path directory) throws IOException {
            if (process != null && process.isAlive() && server.executable.equals(executable)) return false;
            close();
            executable = server.executable;
            process = server.appServerProcess().directory(directory.toFile())
                    .redirectError(ProcessBuilder.Redirect.appendTo(directory.resolve("codex-app-server.log").toFile())).start();
            input = process.inputReader(StandardCharsets.UTF_8);
            output = process.outputWriter(StandardCharsets.UTF_8);
            id = turns = 0;
            log.info("Codex process started pid={}", process.pid());
            return true;
        }

        synchronized void close() {
            if (process == null) return;
            process.destroy();
            try {
                if (!process.waitFor(1,TimeUnit.SECONDS)) process.destroyForcibly();
            } catch (InterruptedException ex) {
                process.destroyForcibly();
                Thread.currentThread().interrupt();
            }
            process = null;
        }
    }

    private void copyImage(String threadId, String generated, Path output) throws IOException {
        if (generated.isBlank()) throw new IOException("Codex did not emit an image artifact");
        String home = System.getenv("CODEX_HOME");
        Path root = home == null || home.isBlank() ? Path.of(System.getProperty("user.home"), ".codex") : Path.of(home);
        Path expected = root.resolve("generated_images").resolve(java.util.UUID.fromString(threadId).toString()).toRealPath();
        Path image = Path.of(generated).toRealPath();
        if (!image.startsWith(expected) || !Files.isRegularFile(image)
                || !image.getFileName().toString().toLowerCase(java.util.Locale.ROOT).endsWith(".png")) {
            throw new IOException("Codex returned an invalid image artifact");
        }
        Files.copy(image, output, java.nio.file.StandardCopyOption.REPLACE_EXISTING);
    }

    private JsonNode call(BufferedWriter output, BufferedReader input, int id, String method, Object params)
            throws IOException {
        send(output, Map.of("id", id, "method", method, "params", params));
        var response = read(input, output, event -> event.path("id").asInt(-1) == id);
        if (response.has("error")) throw new IOException(method + ": " + response.path("error").path("message").asText());
        return response.path("result");
    }

    private JsonNode read(BufferedReader input, BufferedWriter output, Predicate<JsonNode> select) throws IOException {
        for (String line; (line = input.readLine()) != null;) {
            var event = JSON.readTree(line);
            if (event == null) continue;
            if (event.has("method") && event.has("id")) {
                send(output, Map.of("id", event.get("id"), "error", Map.of(
                        "code", -32601, "message", "Interactive requests are unavailable for this worker")));
            } else if (select.test(event)) {
                return event;
            }
        }
        throw new IOException("Codex App Server closed its event stream");
    }

    private void send(BufferedWriter output, Object message) throws IOException {
        output.write(JSON.writeValueAsString(message));
        output.newLine();
        output.flush();
    }
}
