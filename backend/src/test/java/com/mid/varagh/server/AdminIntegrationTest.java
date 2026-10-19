package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.mock.web.MockMultipartFile;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.stream.Stream;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.delete;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.multipart;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.patch;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Acceptance 13: invalid uploads and unauthorised administration are rejected, plus catalog management rules. */
class AdminIntegrationTest extends IntegrationTest {

    @Test
    void everyAdminRouteRejectsOrdinaryUsersAndAnonymousCallers() throws Exception {
        Session admin = registerAdmin();
        Session user = register();
        String id = adminCreateBook(admin, unique("Guard"), 1000).get("id").asText();
        String body = "{\"title\":\"x\",\"priceAmount\":1}";
        List<org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder> routes = List.of(
                get("/v1/admin/books"),
                post("/v1/admin/books").contentType(MediaType.APPLICATION_JSON).content(body),
                put("/v1/admin/books/" + id).contentType(MediaType.APPLICATION_JSON).content(body),
                post("/v1/admin/books/" + id + "/publish"),
                post("/v1/admin/books/" + id + "/unpublish"),
                delete("/v1/admin/books/" + id),
                put("/v1/admin/books/" + id + "/audiobook").contentType(MediaType.APPLICATION_JSON).content("{\"enabled\":true}"),
                multipart("/v1/admin/books/" + id + "/content").file(new MockMultipartFile("file", "a.pdf", "application/pdf", samplePdf(100))),
                multipart("/v1/admin/books/" + id + "/audio/tracks").file(new MockMultipartFile("file", "a.mp3", "audio/mpeg", sampleMp3(100)))
                        .param("title", "t").param("durationMs", "1000"),
                post("/v1/admin/orders/" + java.util.UUID.randomUUID() + "/refund"),
                post("/v1/admin/entitlements").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"a@b.co\",\"bookId\":\"" + id + "\"}"),
                get("/v1/admin/orders"),
                get("/v1/admin/audit").param("entityType", "Book").param("entityId", id));
        for (var route : routes) {
            mvc.perform(route).andExpect(status().isUnauthorized());
        }
        for (var route : routes) {
            mvc.perform(authed(route, user)).andExpect(status().isForbidden());
        }
        // Nothing the ordinary user sent changed the book.
        assertThat(read(mvc.perform(authed(get("/v1/admin/books/" + id), admin)).andReturn()).get("status").asText()).isEqualTo("DRAFT");
    }

    @Test
    void invalidAndOversizedUploadsAreRejected() throws Exception {
        Session admin = registerAdmin();
        String id = adminCreateBook(admin, unique("Upload"), 1000).get("id").asText();

        // Wrong content, honest name and type: not a PDF.
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/content")
                        .file(new MockMultipartFile("file", "book.pdf", "application/pdf", "just some text".getBytes())), admin))
                .andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("INVALID_FILE_TYPE"));
        // Executable disguised as a PDF by name and declared content type.
        byte[] exe = new byte[2048];
        exe[0] = 'M';
        exe[1] = 'Z';
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/content")
                        .file(new MockMultipartFile("file", "invoice.pdf", "application/pdf", exe)), admin))
                .andExpect(status().isUnprocessableEntity());
        // An image where audio is expected, and audio where an image is expected.
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/audio/tracks")
                        .file(new MockMultipartFile("file", "a.mp3", "audio/mpeg", samplePng())).param("title", "t")
                        .param("durationMs", "1000"), admin)).andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/cover")
                        .file(new MockMultipartFile("file", "c.png", "image/png", sampleMp3(100))), admin))
                .andExpect(status().isUnprocessableEntity());
        // Empty upload.
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/content")
                        .file(new MockMultipartFile("file", "empty.pdf", "application/pdf", new byte[0])), admin))
                .andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("EMPTY_FILE"));
        // Over the configured limit (1 MB for PDFs and 4 KB for covers in the test profile).
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/content")
                        .file(new MockMultipartFile("file", "big.pdf", "application/pdf", samplePdf(1_100_000))), admin))
                .andExpect(status().isPayloadTooLarge()).andExpect(jsonPath("$.code").value("FILE_TOO_LARGE"));
        byte[] bigCover = new byte[8192];
        System.arraycopy(samplePng(), 0, bigCover, 0, 16);
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/cover")
                        .file(new MockMultipartFile("file", "c.png", "image/png", bigCover)), admin))
                .andExpect(status().isPayloadTooLarge());

        // None of the rejected uploads left anything behind, in the database or on disk.
        JsonNode book = read(mvc.perform(authed(get("/v1/admin/books/" + id), admin)).andReturn());
        assertThat(book.get("hasPdf").asBoolean()).isFalse();
        assertThat(book.get("hasCover").asBoolean()).isFalse();
        assertThat(book.get("audioTrackCount").asInt()).isZero();
        try (Stream<Path> tmp = Files.list(STORAGE.resolve(".tmp"))) {
            assertThat(tmp.toList()).as("staged files are cleaned up").isEmpty();
        }
    }

    @Test
    void fileNamesFromTheClientNeverInfluenceStoragePaths() throws Exception {
        Session admin = registerAdmin();
        String id = adminCreateBook(admin, unique("Trav"), 1000).get("id").asText();
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/content")
                        .file(new MockMultipartFile("file", "../../../../evil.pdf", "application/pdf", samplePdf(512))), admin))
                .andExpect(status().isOk());
        assertThat(Files.exists(STORAGE.getParent().resolve("evil.pdf"))).isFalse();
        assertThat(Files.exists(STORAGE.resolve("evil.pdf"))).isFalse();
        String key = jdbc.queryForObject("select storage_key from book_assets where book_id = ?::uuid and kind = 'PDF' and active",
                String.class, id);
        assertThat(key).matches("^pdf/[0-9a-f-]{36}$");
        assertThat(Files.exists(STORAGE.resolve(key))).isTrue();
    }

    @Test
    void bookValidationAndPublicationRules() throws Exception {
        Session admin = registerAdmin();
        mvc.perform(authed(post("/v1/admin/books"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"title\":\"\",\"priceAmount\":-5}")).andExpect(status().isUnprocessableEntity())
                .andExpect(jsonPath("$.code").value("VALIDATION_FAILED")).andExpect(jsonPath("$.fields").isArray());
        mvc.perform(authed(post("/v1/admin/books"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"title\":\"Ok\",\"priceAmount\":5,\"categories\":[\"no-such-category\"]}"))
                .andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("UNKNOWN_CATEGORY"));

        String id = adminCreateBook(admin, unique("Rules"), 1000).get("id").asText();
        // A book with no content cannot be published.
        mvc.perform(authed(post("/v1/admin/books/" + id + "/publish"), admin)).andExpect(status().isConflict())
                .andExpect(jsonPath("$.code").value("BOOK_HAS_NO_CONTENT"));
        // Enabling the audiobook flag alone does not make it publishable: it needs a track.
        adminEnableAudiobook(admin, id, true);
        mvc.perform(authed(post("/v1/admin/books/" + id + "/publish"), admin)).andExpect(status().isConflict());
        adminUploadPdf(admin, id, samplePdf(512));
        adminPublish(admin, id);
        // A published book cannot lose its last readable content.
        mvc.perform(authed(delete("/v1/admin/books/" + id + "/content"), admin)).andExpect(status().isConflict())
                .andExpect(jsonPath("$.code").value("BOOK_WOULD_HAVE_NO_CONTENT"));
        // Never-ordered books can be deleted; their files go with them.
        String other = adminCreateBook(admin, unique("Del"), 1000).get("id").asText();
        adminUploadPdf(admin, other, samplePdf(512));
        mvc.perform(authed(delete("/v1/admin/books/" + other), admin)).andExpect(status().isNoContent());
        mvc.perform(authed(get("/v1/admin/books/" + other), admin)).andExpect(status().isNotFound());
    }

    @Test
    void categoriesAreManagedByAdminsAndFilterTheCatalog() throws Exception {
        Session admin = registerAdmin();
        String slug = unique("cat").toLowerCase();
        JsonNode created = read(mvc.perform(authed(post("/v1/admin/categories"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"slug\":\"" + slug + "\",\"nameFa\":\"رمان\",\"nameEn\":\"Novel\",\"sortOrder\":3}"))
                .andExpect(status().isCreated()).andReturn());
        assertThat(created.get("nameFa").asText()).isEqualTo("رمان");
        mvc.perform(authed(post("/v1/admin/categories"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"slug\":\"" + slug + "\",\"nameFa\":\"x\",\"nameEn\":\"x\"}")).andExpect(status().isConflict());

        String title = unique("Cat");
        JsonNode book = adminCreateBook(admin, title, 1000);
        String id = book.get("id").asText();
        mvc.perform(authed(put("/v1/admin/books/" + id), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"title\":\"" + title + "\",\"priceAmount\":1000,\"categories\":[\"" + slug + "\"]}"))
                .andExpect(status().isOk()).andExpect(jsonPath("$.categories[0]").value(slug));
        adminUploadPdf(admin, id, samplePdf(512));
        adminPublish(admin, id);

        JsonNode page = read(mvc.perform(get("/v1/books").param("category", slug)).andReturn());
        assertThat(page.get("items")).hasSize(1);
        assertThat(page.get("items").get(0).get("categories").get(0).get("nameEn").asText()).isEqualTo("Novel");
        assertThat(read(mvc.perform(get("/v1/categories")).andReturn()).findValuesAsText("slug")).contains(slug);
        assertThat(read(mvc.perform(get("/v1/books").param("category", "nope")).andReturn()).get("items")).isEmpty();
    }

    @Test
    void audioTrackManagementOrderingChaptersAndValidation() throws Exception {
        Session admin = registerAdmin();
        String id = adminCreateBook(admin, unique("Tracks"), 1000).get("id").asText();
        adminAddTrack(admin, id, "Chapter A", 100_000, sampleMp3(1000), "[{\"title\":\"Intro\",\"startMs\":0},{\"title\":\"Part 2\",\"startMs\":50000}]");
        adminAddTrack(admin, id, "Chapter B", 200_000, sampleMp3(1001), null);
        JsonNode book = adminAddTrack(admin, id, "Chapter C", 300_000, sampleMp3(1002), null);
        assertThat(book.get("audioTrackCount").asInt()).isEqualTo(3);
        assertThat(book.get("audioTotalDurationMs").asLong()).isEqualTo(600_000);
        assertThat(book.get("tracks").get(0).get("chapters")).hasSize(2);
        List<String> ids = book.get("tracks").findValuesAsText("id");

        // Reorder: C, A, B.
        String order = "{\"trackIds\":[\"" + ids.get(2) + "\",\"" + ids.get(0) + "\",\"" + ids.get(1) + "\"]}";
        JsonNode reordered = read(mvc.perform(authed(put("/v1/admin/books/" + id + "/audio/tracks/order"), admin)
                .contentType(MediaType.APPLICATION_JSON).content(order)).andExpect(status().isOk()).andReturn());
        assertThat(trackTitles(reordered)).containsExactly("Chapter C", "Chapter A", "Chapter B");
        // The order must name every track exactly once.
        mvc.perform(authed(put("/v1/admin/books/" + id + "/audio/tracks/order"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"trackIds\":[\"" + ids.get(0) + "\"]}")).andExpect(status().isUnprocessableEntity());

        // Inserting at a position shifts the rest; bad positions, durations and chapters are rejected.
        JsonNode inserted = read(mvc.perform(authed(multipart("/v1/admin/books/" + id + "/audio/tracks")
                .file(new MockMultipartFile("file", "x.mp3", "audio/mpeg", sampleMp3(900))).param("title", "First")
                .param("durationMs", "5000").param("position", "1"), admin)).andExpect(status().isOk()).andReturn());
        assertThat(trackTitles(inserted)).containsExactly("First", "Chapter C", "Chapter A", "Chapter B");
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/audio/tracks")
                .file(new MockMultipartFile("file", "x.mp3", "audio/mpeg", sampleMp3(900))).param("title", "Bad")
                .param("durationMs", "5000").param("position", "9"), admin)).andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/audio/tracks")
                .file(new MockMultipartFile("file", "x.mp3", "audio/mpeg", sampleMp3(900))).param("title", "Bad")
                .param("durationMs", "0"), admin)).andExpect(status().isUnprocessableEntity())
                .andExpect(jsonPath("$.code").value("INVALID_DURATION"));
        mvc.perform(authed(multipart("/v1/admin/books/" + id + "/audio/tracks")
                .file(new MockMultipartFile("file", "x.mp3", "audio/mpeg", sampleMp3(900))).param("title", "Bad")
                .param("durationMs", "1000").param("chapters", "[{\"title\":\"late\",\"startMs\":5000}]"), admin))
                .andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("INVALID_CHAPTER"));
        assertThat(read(mvc.perform(authed(get("/v1/admin/books/" + id), admin)).andReturn()).get("audioTrackCount").asInt()).isEqualTo(4);

        // Update metadata, then delete: counts and positions stay consistent.
        String trackId = inserted.get("tracks").get(0).get("id").asText();
        mvc.perform(authed(patch("/v1/admin/books/" + id + "/audio/tracks/" + trackId), admin)
                .contentType(MediaType.APPLICATION_JSON).content("{\"title\":\"Prologue\",\"durationMs\":7000}"))
                .andExpect(status().isOk()).andExpect(jsonPath("$.tracks[0].title").value("Prologue"));
        JsonNode afterDelete = read(mvc.perform(authed(delete("/v1/admin/books/" + id + "/audio/tracks/" + trackId), admin))
                .andExpect(status().isOk()).andReturn());
        assertThat(afterDelete.get("audioTrackCount").asInt()).isEqualTo(3);
        assertThat(afterDelete.get("audioTotalDurationMs").asLong()).isEqualTo(600_000);
        assertThat(afterDelete.get("tracks").findValues("position").stream().map(JsonNode::asInt).toList()).containsExactly(1, 2, 3);
    }

    private static List<String> trackTitles(JsonNode book) {
        List<String> titles = new java.util.ArrayList<>();
        book.get("tracks").forEach(t -> titles.add(t.get("title").asText()));
        return titles;
    }

    @Test
    void passwordHashesNeverAppearInAnyResponse() throws Exception {
        Session admin = registerAdmin();
        Session user = register();
        String all = mvc.perform(authed(get("/v1/me"), user)).andReturn().getResponse().getContentAsString()
                + mvc.perform(authed(get("/v1/admin/orders"), admin)).andReturn().getResponse().getContentAsString();
        assertThat(all).doesNotContain("$2a$").doesNotContain("passwordHash").doesNotContain("password");
    }
}
