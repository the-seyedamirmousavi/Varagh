package com.example.temporal.services;

import com.example.temporal.operations.CodexAppServer;
import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.http.client.JdkClientHttpRequestFactory;
import org.springframework.stereotype.Service;
import org.springframework.web.client.RestClient;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.nio.file.*;
import java.time.Duration;
import java.util.*;

@Service
public class ModelRouter {
    public record Provider(String name, String url) {}
    public record Choice(String provider, String model) {}
    public record Config(Map<String, Provider> providers, Map<String, Choice> stages) {}
    public record View(Config config, Set<String> keyed, Config defaults) {}
    public record Update(Config config, Map<String,String> keys) {}
    private record Stored(Config config, Map<String,String> protectedKeys) {}
    public record Target(String provider, String model, RestClient api, java.util.function.Supplier<CodexAppServer> codex) {}


    private static final String OPENAI = "https://api.openai.com/v1";
    private static final Map<String, Provider> BUILTINS = Map.of(
            "codex", new Provider("Codex", ""),
            "openai", new Provider("OpenAI API", OPENAI),
            "lemonade", new Provider("Lemonade", "http://127.0.0.1:13305/v1"),
            "ollama", new Provider("Ollama", "http://127.0.0.1:11434/v1"),
            "lmstudio", new Provider("LM Studio", "http://127.0.0.1:1234/v1"));
    private static final ObjectMapper JSON = new ObjectMapper();
    private final Path file;
    private final Config defaults;
    private final String openAiKey;
    private final String executable;
    private final HttpClient http = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10))
            .followRedirects(HttpClient.Redirect.NEVER).build();
    private CodexAppServer codex;
    private Stored stored;
    private final Map<String,String> unlocked = new HashMap<>();

    public ModelRouter(@Value("${worker.ai.settings:${user.home}/.varagh-worker/models.json}") String path,
                       @Value("${worker.ai.provider:codex}") String provider,
                       @Value("${worker.ai.text-model:gpt-4.1-mini}") String text,
                       @Value("${worker.ai.image-model:gpt-image-2.6-flare}") String image,
                       @Value("${worker.ai.key:${OPENAI_API_KEY:}}") String key,
                       @Value("${worker.ai.codex-executable:}") String executable) throws IOException {
        this.file = Path.of(path).toAbsolutePath();
        this.openAiKey = key;
        this.executable = executable;
        var stages = new LinkedHashMap<String,Choice>();
        boolean app = provider.equals("codex");
        stages.put("TRANSLATE_TITLE", new Choice(provider, "gpt-6-luna"));
        stages.put("TRANSLATE", new Choice(provider, app ? "gpt-6-luna" : text));
        stages.put("QUALITY_CONTROL", stages.get("TRANSLATE"));
        for (String stage : List.of("ENRICH_METADATA","WRITE_STORE_DESCRIPTION","SET_CATEGORIES","BUILD_FINAL_BOOK","PUBLISH"))
            stages.put(stage, new Choice(provider, app ? "" : text));
        for (String stage : List.of("BUILD_COVER","BUILD_COVER_ART","BUILD_POSTER"))
            stages.put(stage, new Choice(provider, app ? "gpt-6.2-sol" : image));
        defaults = new Config(BUILTINS, stages);
        stored = Files.exists(file) ? JSON.readValue(file.toFile(), Stored.class) : new Stored(defaults, Map.of());
        // Old settings inherit the selected translation provider, including local-only configurations.
        var upgraded = new LinkedHashMap<>(stored.config().stages());
        upgraded.remove("REPAIR_QUALITY");
        for (String stage : List.of("QUALITY_CONTROL"))
            upgraded.putIfAbsent(stage, upgraded.get("TRANSLATE"));
        stored = new Stored(new Config(stored.config().providers(), upgraded), stored.protectedKeys());
        validate(stored.config());
    }

    private void validate(Config config) {
        if (config == null || config.providers() == null || config.stages() == null
                || !config.stages().keySet().equals(defaults.stages().keySet())
                || !config.providers().keySet().containsAll(BUILTINS.keySet()) || config.providers().size() > 32)
            throw new IllegalArgumentException("Invalid settings");
        config.providers().forEach(ModelRouter::validateProvider);
        for (var choice : config.stages().values()) {
            if (choice == null || choice.provider() == null || !config.providers().containsKey(choice.provider())
                    || choice.model() == null || choice.model().length() > 200
                    || !choice.model().equals(choice.model().strip()) || choice.model().matches("(?s).*\\p{Cntrl}.*")
                    || (!choice.provider().equals("codex") && choice.model().isBlank()))
                throw new IllegalArgumentException("Invalid stage model");
        }
    }

    private static void validateProvider(String id, Provider provider) {
        if (id == null || !id.matches("[a-z0-9_-]{1,48}") || provider == null || provider.name() == null
                || provider.name().isBlank() || provider.name().length() > 60 || provider.url() == null)
            throw new IllegalArgumentException("Invalid provider");
        if (id.equals("codex") || id.equals("openai")) {
            if (!BUILTINS.get(id).equals(provider)) throw new IllegalArgumentException("Built-in endpoint");
            return;
        }
        URI uri = URI.create(provider.url());
        if (uri.getHost() == null || uri.getRawUserInfo() != null || uri.getQuery() != null || uri.getFragment() != null
                || provider.url().endsWith("/") || provider.url().length() > 500
                || !("https".equals(uri.getScheme()) || ("http".equals(uri.getScheme())
                && Set.of("localhost","127.0.0.1","[::1]").contains(uri.getHost()))))
            throw new IllegalArgumentException("HTTPS or local endpoint required");
    }

    public synchronized View view() {
        var keyed = new HashSet<>(stored.protectedKeys().keySet());
        if (!openAiKey.isBlank()) keyed.add("openai");
        return new View(stored.config(), keyed, defaults);
    }

    public synchronized View save(Update update) throws IOException {
        validate(update.config());
        var keys = new HashMap<String,String>();
        for (var entry : update.config().providers().entrySet()) {
            String id = entry.getKey();
            String key = update.keys() == null ? null : update.keys().get(id);
            if (key != null && !key.isBlank()) {
                validateKey(key);
                keys.put(id, LocalSecret.protect(key));
            } else if (key == null && stored.protectedKeys().containsKey(id)
                    && stored.config().providers().get(id).url().equals(entry.getValue().url())) {
                keys.put(id, stored.protectedKeys().get(id));
            }
        }
        var next = new Stored(update.config(), keys);
        Files.createDirectories(file.getParent());
        Path tmp = Files.createTempFile(file.getParent(), "models-", ".tmp");
        try {
            JSON.writerWithDefaultPrettyPrinter().writeValue(tmp.toFile(), next);
            Files.move(tmp, file, StandardCopyOption.ATOMIC_MOVE, StandardCopyOption.REPLACE_EXISTING);
        } finally {
            Files.deleteIfExists(tmp);
        }
        stored = next;
        unlocked.clear();
        return view();
    }

    private static void validateKey(String key) {
        if (!key.matches("[!-~]{1,4096}")) throw new IllegalArgumentException("Invalid key");
    }

    private synchronized String keyFor(String id, Provider profile) {
        if (stored.protectedKeys().containsKey(id) && stored.config().providers().get(id).url().equals(profile.url()))
            return unlocked.computeIfAbsent(id, k -> LocalSecret.reveal(stored.protectedKeys().get(k)));
        return id.equals("openai") ? openAiKey : "";
    }

    private RestClient client(String id, Provider profile, String key, boolean discovery) {
        var factory = new JdkClientHttpRequestFactory(http);
        factory.setReadTimeout(discovery ? Duration.ofSeconds(15) : Duration.ofMinutes(10));
        return RestClient.builder().baseUrl(profile.url()).requestFactory(factory)
                .requestInterceptor((request, body, execution) -> {
                    if (!key.isBlank()) request.getHeaders().setBearerAuth(key);
                    else if (id.equals("openai")) throw new IllegalStateException("OpenAI API key required");
                    return execution.execute(request, body);
                }).build();
    }

    public List<String> models(String id, Provider profile, String key) {
        validateProvider(id, profile);
        if (id.equals("codex")) return codex().models();
        if (key == null) key = keyFor(id, profile);
        if (!key.isEmpty()) validateKey(key);
        var result = client(id, profile, key, true).get().uri("/models").retrieve().body(JsonNode.class);
        if (result == null || !result.path("data").isArray()) throw new IllegalStateException("Invalid models response");
        var names = new TreeSet<String>();
        for (var row : result.path("data")) {
            String name = row.path("id").asText("");
            if (!name.isBlank() && name.length() <= 200) names.add(name);
        }
        return List.copyOf(names);
    }

    private synchronized CodexAppServer codex() {
        if (codex == null) codex = CodexAppServer.locate(executable);
        return codex;
    }

    private Target target(Choice choice) {
        String id = choice.provider();
        if (id.equals("codex")) return new Target(id, choice.model(), null, this::codex);
        var profile = stored.config().providers().get(id);
        return new Target(id, choice.model(), client(id, profile, keyFor(id, profile), false), null);
    }

    public synchronized Target plan(String stage) {
        if ("REPAIR_QUALITY".equals(stage)) stage = "QUALITY_CONTROL";
        var choice = stored.config().stages().get(stage);
        if (choice == null) return null;
        return target(choice);
    }
}
