package com.example.temporal.services;

import com.example.temporal.dashboard.ModelSettingsController;
import com.example.temporal.operations.ProductionContext;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.sun.net.httpserver.HttpServer;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.condition.EnabledOnOs;
import org.junit.jupiter.api.condition.OS;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.test.web.servlet.setup.MockMvcBuilders;

import java.net.InetSocketAddress;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.*;
import java.util.concurrent.atomic.AtomicReference;

import static org.junit.jupiter.api.Assertions.*;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.*;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.*;

class ModelRouterTest {
    @TempDir Path temp;
    private static final ObjectMapper JSON = new ObjectMapper();
    private ModelRouter router() throws Exception {
        return new ModelRouter(temp.resolve("settings.json").toString(),"codex","small","large","private-openai-key","missing-codex");
    }

    private ModelRouter.Config config(ModelRouter router, String url) {
        var config = router.view().config();
        var profiles = new HashMap<>(config.providers());
        profiles.put("local", new ModelRouter.Provider("Local",url));
        var stages = new HashMap<>(config.stages());
        stages.put("TRANSLATE_TITLE", new ModelRouter.Choice("local","local-title"));
        stages.put("BUILD_POSTER", new ModelRouter.Choice("local","local-image"));
        return new ModelRouter.Config(profiles,stages);
    }

    @Test
    void settingsAreValidatedAndStageChoicesSurviveRestart() throws Exception {
        var router = router();
        var mvc = MockMvcBuilders.standaloneSetup(new ModelSettingsController(router)).build();
        mvc.perform(get("/settings/models").header("X-Studio-Action","models"))
                .andExpect(jsonPath("$.config.stages.TRANSLATE_TITLE.model").value("gpt-6-luna"));
        var before = router.plan("TRANSLATE_TITLE");
        var update = new ModelRouter.Update(config(router,"http://127.0.0.1:13305/v1"),Map.of());
        mvc.perform(post("/settings/models").header("X-Studio-Action","models").contentType("application/json")
                .content(JSON.writeValueAsBytes(update))).andExpect(status().isOk())
                .andExpect(jsonPath("$.config.stages.TRANSLATE_TITLE.model").value("local-title"));
        assertEquals("codex", before.provider());
        assertEquals("local-title",router().plan("TRANSLATE_TITLE").model());
        assertEquals("gpt-6-luna",router().plan("TRANSLATE").model());
        assertEquals("local-image",router().plan("BUILD_POSTER").model());
        assertNull(router.plan("DOWNLOAD_GUTENBERG"));
        assertThrows(IllegalArgumentException.class, () -> router.save(new ModelRouter.Update(
                config(router,"http://example.org/v1"),Map.of())));
        assertFalse(Files.readString(temp.resolve("settings.json")).contains("private-openai-key"));
    }

    @Test
    void olderSettingsKeepTheLocalTranslationProviderForReview() throws Exception {
        var router = router();
        var config = config(router,"http://127.0.0.1:13305/v1");
        config.stages().put("TRANSLATE",new ModelRouter.Choice("local","local-translate"));
        config.stages().remove("QUALITY_CONTROL");
        config.stages().remove("REPAIR_QUALITY");
        JSON.writeValue(temp.resolve("settings.json").toFile(),Map.of("config",config,"protectedKeys",Map.of()));
        var upgraded = router();
        assertEquals("local-translate",upgraded.plan("QUALITY_CONTROL").model());
        assertEquals("local",upgraded.plan("REPAIR_QUALITY").provider());
        var next = config(upgraded,"http://127.0.0.1:13305/v1");
        next.stages().put("QUALITY_CONTROL",new ModelRouter.Choice("local","small"));
        upgraded.save(new ModelRouter.Update(next,Map.of()));
        assertEquals("small",router().plan("QUALITY_CONTROL").model());
        assertEquals("small",router().plan("REPAIR_QUALITY").model());
    }

    @Test
    void compatibleApiReceivesSelectedModelsAndNoOpenAiKey() throws Exception {
        var router = router();
        HttpServer api = HttpServer.create(new InetSocketAddress("127.0.0.1",0),0);
        var endpoint = "http://127.0.0.1:"+api.getAddress().getPort()+"/v1";
        var auth = new AtomicReference<String>();
        var model = new AtomicReference<String>();
        api.createContext("/v1/", exchange -> {
            if (exchange.getRequestHeaders().containsKey("Authorization")) auth.set("unexpected");
            var body = JSON.readTree(exchange.getRequestBody());
            if (body != null) model.set(body.path("model").asText());
            var payload = switch(exchange.getRequestURI().getPath()) {
                case "/v1/models" -> Map.of("data",List.of(Map.of("id","local-title")));
                case "/v1/images/generations" -> Map.of("data",List.of(Map.of("b64_json",
                        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")));
                default -> Map.of("choices",List.of(Map.of("message",Map.of("content","دریا"),"finish_reason","stop")));
            };
            byte[] data = JSON.writeValueAsBytes(payload);
            exchange.getResponseHeaders().set("Content-Type","application/json");
            exchange.sendResponseHeaders(200,data.length);
            exchange.getResponseBody().write(data);
            exchange.close();
        });
        api.start();
        try {
            var next = config(router,endpoint);
            router.save(new ModelRouter.Update(next,Map.of()));
            assertEquals(List.of("local-title"),router.models("local",next.providers().get("local"),null));
            assertEquals("دریا",context(router,"TRANSLATE_TITLE").ask("Translate","The Sea",false));
            assertEquals("local-title",model.get());
            context(router,"BUILD_POSTER").image("Poster","1536x864","poster.png");
            assertEquals("local-image",model.get());
            assertTrue(Files.size(temp.resolve("poster.png"))>0);
            assertNull(auth.get());
        } finally { api.stop(0); }
    }

    private ProductionContext context(ModelRouter router,String stage) {
        return new ProductionContext(null,temp,"fa",null,null,null,router.plan(stage),null,true,file->{},null);
    }

    @EnabledOnOs(OS.WINDOWS)
    @Test
    void savedKeysAreProtectedAndNeverFollowEndpointChanges() throws Exception {
        var router=router();
        var config=config(router,"https://first.example/v1");
        String secret="fixture-secret";
        router.save(new ModelRouter.Update(config,Map.of("local",secret)));
        var disk=Files.readString(temp.resolve("settings.json"));
        assertFalse(disk.contains(secret));
        assertEquals(secret,LocalSecret.reveal(JSON.readTree(disk).path("protectedKeys").path("local").asText()));
        assertFalse(JSON.writeValueAsString(router.view()).contains(secret));
        assertTrue(router().view().keyed().contains("local"));
        router.save(new ModelRouter.Update(config(router,"https://second.example/v1"),Map.of()));
        assertFalse(router.view().keyed().contains("local"));
    }
}
