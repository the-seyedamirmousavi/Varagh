package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.web.servlet.ResultActions;

import java.time.Instant;
import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.UUID;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.delete;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

class AnalyticsIntegrationTest extends IntegrationTest {

    private static Map<String, Object> event(String name, String screen, Integer openIndex, Map<String, Object> props) {
        Map<String, Object> e = new java.util.LinkedHashMap<>();
        e.put("eventId", UUID.randomUUID().toString());
        e.put("name", name);
        e.put("screen", screen);
        e.put("openIndex", openIndex);
        e.put("clientTime", Instant.now().toEpochMilli());
        e.put("props", props);
        return e;
    }

    private ResultActions send(UUID install, List<Map<String, Object>> events, Session session) throws Exception {
        var request = post("/v1/analytics/events").contentType(MediaType.APPLICATION_JSON).content(json.writeValueAsString(Map.of(
                "installId", install.toString(), "appVersion", "1.1.0", "platform", "android", "osVersion", "14",
                "deviceModel", "Pixel", "locale", "fa", "events", events)));
        return mvc.perform(session == null ? request : authed(request, session));
    }

    @Test
    void firstLaunchIsRecordedWithWhatTheReaderDid() throws Exception {
        UUID install = UUID.randomUUID();
        String title = unique("کتاب");
        send(install, List.of(
                event("app_open", null, 1, Map.of("first_open", true)),
                event("screen_view", "library", 1, Map.of()),
                event("screen_view", "store", 1, Map.of()),
                event("book_added", "library", 1, Map.of("title", title, "pages", 120, "source", "device"))), null)
                .andExpect(status().isOk()).andExpect(jsonPath("$.accepted").value(4)).andExpect(jsonPath("$.duplicates").value(0));

        Session admin = registerAdmin();
        JsonNode log = read(mvc.perform(authed(get("/v1/admin/analytics/events").param("installId", install.toString())
                .param("firstLaunchOnly", "true"), admin)).andExpect(status().isOk()).andReturn());
        assertThat(log).hasSize(4);
        assertThat(log.findValuesAsText("name")).containsExactlyInAnyOrder("app_open", "screen_view", "screen_view", "book_added");
        JsonNode added = null;
        for (JsonNode e : log) {
            if (e.get("name").asText().equals("book_added")) {
                added = e;
            }
        }
        assertThat(added.get("props").get("title").asText()).isEqualTo(title);
    }

    @Test
    void openCountsFollowTheAppsOwnCounterAndRetriesAreHarmless() throws Exception {
        UUID install = UUID.randomUUID();
        List<Map<String, Object>> first = List.of(event("app_open", null, 1, Map.of()));
        send(install, first, null).andExpect(jsonPath("$.accepted").value(1));
        send(install, first, null).andExpect(jsonPath("$.accepted").value(0)).andExpect(jsonPath("$.duplicates").value(1));
        send(install, List.of(event("app_open", null, 2, Map.of()), event("app_open", null, 3, Map.of())), null);

        Session admin = registerAdmin();
        JsonNode installs = read(mvc.perform(authed(get("/v1/admin/analytics/installs").param("size", "200"), admin))
                .andExpect(status().isOk()).andReturn());
        JsonNode mine = null;
        for (JsonNode i : installs) {
            if (i.get("installId").asText().equals(install.toString())) {
                mine = i;
            }
        }
        assertThat(mine).isNotNull();
        assertThat(mine.get("openCount").asInt()).isEqualTo(3);
        assertThat(mine.get("eventCount").asInt()).isEqualTo(3);
        assertThat(mine.get("deviceModel").asText()).isEqualTo("Pixel");
    }

    @Test
    void junkIsDroppedNotStored() throws Exception {
        UUID install = UUID.randomUUID();
        Map<String, Object> props = new java.util.LinkedHashMap<>();
        props.put("title", "x".repeat(500));
        props.put("Bad Key!", "dropped");
        props.put("nested", Map.of("a", 1));
        props.put("count", 3);
        send(install, List.of(event("book_added", null, 1, props)), null).andExpect(status().isOk());
        send(install, List.of(event("Bad Name", null, 1, Map.of())), null).andExpect(status().isUnprocessableEntity());
        List<Map<String, Object>> tooMany = new ArrayList<>();
        for (int i = 0; i < 101; i++) {
            tooMany.add(event("screen_view", "x", 1, Map.of()));
        }
        send(install, tooMany, null).andExpect(status().isUnprocessableEntity());

        Session admin = registerAdmin();
        JsonNode stored = read(mvc.perform(authed(get("/v1/admin/analytics/events").param("installId", install.toString()), admin))
                .andReturn()).get(0).get("props");
        assertThat(stored.get("title").asText()).hasSize(200);
        assertThat(stored.has("Bad Key!")).isFalse();
        assertThat(stored.has("nested")).isFalse();
        assertThat(stored.get("count").asInt()).isEqualTo(3);
    }

    @Test
    void signedInReadersAreLinkedToTheirInstall() throws Exception {
        Session reader = register();
        UUID install = UUID.randomUUID();
        send(install, List.of(event("login_succeeded", "login", 2, Map.of("method", "phone"))), reader).andExpect(status().isOk());
        Session admin = registerAdmin();
        JsonNode log = read(mvc.perform(authed(get("/v1/admin/analytics/events").param("installId", install.toString()), admin)).andReturn());
        assertThat(log.get(0).get("userId").asText()).isEqualTo(reader.userId().toString());
    }

    @Test
    void summaryAnswersWhatReadersNeed() throws Exception {
        UUID install = UUID.randomUUID();
        String book = unique("Summary book");
        send(install, List.of(
                event("app_open", null, 1, Map.of()),
                event("store_search", "store", 1, Map.of("query", "Hafez")),
                event("store_download", "book_detail", 1, Map.of("title", book, "genre", "poetry"))), null);
        Session admin = registerAdmin();
        JsonNode summary = read(mvc.perform(authed(get("/v1/admin/analytics/summary").param("days", "7"), admin))
                .andExpect(status().isOk()).andReturn());
        assertThat(summary.get("installsTotal").asLong()).isGreaterThanOrEqualTo(1);
        assertThat(summary.get("opensTotal").asLong()).isGreaterThanOrEqualTo(1);
        assertThat(summary.get("firstSessionActions").findValuesAsText("name")).contains("store_search", "store_download");
        assertThat(summary.get("topSearches").findValuesAsText("detail")).contains("hafez");
        assertThat(summary.get("topBooks").findValuesAsText("detail")).contains(book);
        assertThat(summary.get("daily")).isNotEmpty();
    }

    @Test
    void csvExportIsSafeForSpreadsheets() throws Exception {
        UUID install = UUID.randomUUID();
        send(install, List.of(event("book_added", null, 1, Map.of("title", "=HYPERLINK(\"http://evil\")"))), null);
        Session admin = registerAdmin();
        String csv = mvc.perform(authed(get("/v1/admin/analytics/export.csv").param("installId", install.toString()), admin))
                .andExpect(status().isOk()).andReturn().getResponse().getContentAsString(java.nio.charset.StandardCharsets.UTF_8);
        assertThat(csv).startsWith("﻿id,time,install_id");
        assertThat(csv).contains(install.toString()).contains("book_added");
        // the title sits inside the JSON cell, so no cell may itself begin with a formula character
        assertThat(csv).doesNotContain(",\"=").doesNotContain(",=");
    }

    @Test
    void anInstallCanBeErasedAndOnlyAdminsReadTheLog() throws Exception {
        UUID install = UUID.randomUUID();
        send(install, List.of(event("app_open", null, 1, Map.of())), null).andExpect(status().isOk());
        Session reader = register();
        mvc.perform(authed(get("/v1/admin/analytics/summary"), reader)).andExpect(status().isForbidden());
        mvc.perform(get("/v1/admin/analytics/summary")).andExpect(status().isUnauthorized());

        mvc.perform(delete("/v1/analytics/installs/" + install)).andExpect(status().isNoContent());
        Session admin = registerAdmin();
        JsonNode log = read(mvc.perform(authed(get("/v1/admin/analytics/events").param("installId", install.toString()), admin)).andReturn());
        assertThat(log).isEmpty();
    }

    @Test
    void configAdvertisesAnalytics() throws Exception {
        mvc.perform(get("/v1/config")).andExpect(jsonPath("$.analyticsEnabled").value(true));
    }
}
