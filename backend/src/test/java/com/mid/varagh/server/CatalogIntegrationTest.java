package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;

import java.util.ArrayList;
import java.util.List;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Acceptance 1, 2 and the "audiobook is optional per book" requirement. */
class CatalogIntegrationTest extends IntegrationTest {

    private List<String> titles(JsonNode page) {
        List<String> result = new ArrayList<>();
        page.get("items").forEach(n -> result.add(n.get("title").asText()));
        return result;
    }

    @Test
    void anonymousUsersBrowsePublishedBooksOnly() throws Exception {
        Session admin = registerAdmin();
        String tag = unique("Zq");
        JsonNode published = publishedBook(admin, tag + " Published", 50_000, samplePdf(2048), 0);
        JsonNode draft = adminCreateBook(admin, tag + " Draft", 10_000);
        adminUploadPdf(admin, draft.get("id").asText(), samplePdf(2048)); // has content but is not published

        JsonNode page = read(mvc.perform(get("/v1/books").param("q", tag)).andExpect(status().isOk()).andReturn());
        assertThat(titles(page)).containsExactly(tag + " Published");
        assertThat(page.get("totalItems").asInt()).isEqualTo(1);
        assertThat(page.get("items").get(0).get("price").get("amount").asLong()).isEqualTo(50_000);
        assertThat(page.get("items").get(0).has("owned")).as("anonymous callers get no ownership flag").isFalse();

        mvc.perform(get("/v1/books/" + published.get("id").asText())).andExpect(status().isOk())
                .andExpect(jsonPath("$.title").value(tag + " Published"));
    }

    @Test
    void unpublishedBooksAreInvisibleEverywhereToOrdinaryUsers() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String tag = unique("Hid");
        JsonNode draft = adminCreateBook(admin, tag, 10_000);
        String id = draft.get("id").asText();
        adminUploadPdf(admin, id, samplePdf(2048));
        mvc.perform(authed(org.springframework.test.web.servlet.request.MockMvcRequestBuilders.multipart("/v1/admin/books/" + id + "/cover")
                .file(new org.springframework.mock.web.MockMultipartFile("file", "c.png", "image/png", samplePng())), admin))
                .andExpect(status().isOk());

        mvc.perform(get("/v1/books/" + id)).andExpect(status().isNotFound());
        mvc.perform(get("/v1/books/" + id + "/cover")).andExpect(status().isNotFound());
        mvc.perform(authed(get("/v1/books/" + id + "/access"), reader)).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/orders"), reader).contentType("application/json")
                .content("{\"bookId\":\"" + id + "\"}")).andExpect(status().isNotFound());
        mvc.perform(authed(get("/v1/books/" + id + "/content"), reader)).andExpect(status().isNotFound());
        assertThat(titles(read(mvc.perform(get("/v1/books").param("q", tag)).andReturn()))).isEmpty();
        assertThat(read(mvc.perform(get("/v1/books/search").param("q", tag)).andReturn())).isEmpty();

        // The admin still sees it, and unpublishing a published book hides it again.
        mvc.perform(authed(get("/v1/admin/books/" + id), admin)).andExpect(status().isOk());
        adminPublish(admin, id);
        mvc.perform(get("/v1/books/" + id)).andExpect(status().isOk());
        mvc.perform(authed(post("/v1/admin/books/" + id + "/unpublish"), admin)).andExpect(status().isOk());
        mvc.perform(get("/v1/books/" + id)).andExpect(status().isNotFound());
    }

    @Test
    void formatsAreConfiguredIndependentlyPerBook() throws Exception {
        Session admin = registerAdmin();
        String tag = unique("Fmt");
        JsonNode pdfOnly = publishedBook(admin, tag + " pdf", 1000, samplePdf(1024), 0);
        JsonNode audioOnly = publishedBook(admin, tag + " audio", 1000, null, 2);
        JsonNode both = publishedBook(admin, tag + " both", 1000, samplePdf(1024), 1);

        assertThat(pdfOnly.get("hasPdf").asBoolean()).isTrue();
        assertThat(pdfOnly.get("audiobookAvailable").asBoolean()).isFalse();
        assertThat(audioOnly.get("hasPdf").asBoolean()).isFalse();
        assertThat(audioOnly.get("audiobookAvailable").asBoolean()).isTrue();
        assertThat(audioOnly.get("audioTotalDurationMs").asLong()).isEqualTo(60_000 + 120_000);

        assertThat(titles(read(mvc.perform(get("/v1/books").param("q", tag).param("format", "PDF")).andReturn())))
                .containsExactlyInAnyOrder(tag + " pdf", tag + " both");
        assertThat(titles(read(mvc.perform(get("/v1/books").param("q", tag).param("format", "audio")).andReturn())))
                .containsExactlyInAnyOrder(tag + " audio", tag + " both");
        assertThat(titles(read(mvc.perform(get("/v1/books").param("q", tag).param("format", "BOTH")).andReturn())))
                .containsExactly(tag + " both");

        JsonNode detail = read(mvc.perform(get("/v1/books/" + both.get("id").asText())).andReturn());
        assertThat(detail.get("hasPdf").asBoolean()).isTrue();
        assertThat(detail.get("hasAudiobook").asBoolean()).isTrue();
        assertThat(detail.get("audioTrackCount").asInt()).isEqualTo(1);

        // Switching the audiobook off hides it from the public view without deleting the tracks.
        adminEnableAudiobook(admin, both.get("id").asText(), false);
        detail = read(mvc.perform(get("/v1/books/" + both.get("id").asText())).andReturn());
        assertThat(detail.get("hasAudiobook").asBoolean()).isFalse();
        assertThat(detail.get("audioTrackCount").asInt()).isZero();
    }

    @Test
    void paginationSortingAndValidation() throws Exception {
        Session admin = registerAdmin();
        String tag = unique("Pg");
        for (int i = 3; i >= 1; i--) {
            publishedBook(admin, tag + " book " + i, 1000L * i, samplePdf(512), 0);
        }
        JsonNode first = read(mvc.perform(get("/v1/books").param("q", tag).param("size", "2").param("sort", "title"))
                .andReturn());
        assertThat(titles(first)).containsExactly(tag + " book 1", tag + " book 2");
        assertThat(first.get("totalPages").asInt()).isEqualTo(2);
        JsonNode second = read(mvc.perform(get("/v1/books").param("q", tag).param("size", "2").param("page", "1")
                .param("sort", "TITLE")).andReturn());
        assertThat(titles(second)).containsExactly(tag + " book 3");

        JsonNode cheap = read(mvc.perform(get("/v1/books").param("q", tag).param("sort", "price_asc")).andReturn());
        assertThat(titles(cheap).get(0)).isEqualTo(tag + " book 1");

        // size is capped, % and _ in the query are literals, bad enums are rejected cleanly.
        assertThat(read(mvc.perform(get("/v1/books").param("size", "100000")).andReturn()).get("size").asInt()).isEqualTo(50);
        assertThat(titles(read(mvc.perform(get("/v1/books").param("q", "%")).andReturn()))).isEmpty();
        mvc.perform(get("/v1/books").param("format", "hologram")).andExpect(status().isUnprocessableEntity())
                .andExpect(jsonPath("$.code").value("INVALID_FORMAT"));
        mvc.perform(get("/v1/books/not-a-uuid")).andExpect(status().isUnprocessableEntity());
    }

    @Test
    void metadataSearchForTheLibraryFlow() throws Exception {
        Session admin = registerAdmin();
        String tag = unique("Srch");
        publishedBook(admin, tag + " findable", 1000, samplePdf(512), 0);
        JsonNode hits = read(mvc.perform(get("/v1/books/search").param("q", tag)).andExpect(status().isOk()).andReturn());
        assertThat(hits).hasSize(1);
        assertThat(hits.get(0).get("title").asText()).isEqualTo(tag + " findable");
        mvc.perform(get("/v1/books/search").param("q", "a")).andExpect(status().isUnprocessableEntity());
    }

    @Test
    void ownedFlagAppearsForSignedInReaders() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String tag = unique("Own");
        JsonNode book = publishedBook(admin, tag, 1000, samplePdf(512), 0);
        String id = book.get("id").asText();
        JsonNode before = read(mvc.perform(authed(get("/v1/books/" + id), reader)).andReturn());
        assertThat(before.get("owned").asBoolean()).isFalse();
        buyThroughSandbox(reader, id);
        JsonNode after = read(mvc.perform(authed(get("/v1/books/" + id), reader)).andReturn());
        assertThat(after.get("owned").asBoolean()).isTrue();
        JsonNode list = read(mvc.perform(authed(get("/v1/books").param("q", tag), reader)).andReturn());
        assertThat(list.get("items").get(0).get("owned").asBoolean()).isTrue();
    }

    @Test
    void authorsListAndAuthorFilter() throws Exception {
        Session admin = registerAdmin();
        String tag = unique("Au");
        String author = "Writer " + tag;
        for (int i = 1; i <= 2; i++) {
            JsonNode b = adminCreateBook(admin, tag + " title " + i, 1000);
            String id = b.get("id").asText();
            mvc.perform(authed(org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put("/v1/admin/books/" + id), admin)
                    .contentType("application/json")
                    .content("{\"title\":\"" + tag + " title " + i + "\",\"author\":\"" + author + "\",\"priceAmount\":1000}"))
                    .andExpect(status().isOk());
            adminUploadPdf(admin, id, samplePdf(512));
            adminPublish(admin, id);
        }
        // An unpublished book's author must not leak into the list.
        String hiddenAuthor = "Hidden " + tag;
        JsonNode draft = adminCreateBook(admin, tag + " draft", 1000);
        mvc.perform(authed(org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put("/v1/admin/books/" + draft.get("id").asText()), admin)
                .contentType("application/json")
                .content("{\"title\":\"" + tag + " draft\",\"author\":\"" + hiddenAuthor + "\",\"priceAmount\":1000}"))
                .andExpect(status().isOk());

        JsonNode authors = read(mvc.perform(get("/v1/books/authors")).andExpect(status().isOk()).andReturn());
        JsonNode mine = null;
        for (JsonNode a : authors) {
            if (a.get("name").asText().equals(author)) mine = a;
            assertThat(a.get("name").asText()).isNotEqualTo(hiddenAuthor);
        }
        assertThat(mine).isNotNull();
        assertThat(mine.get("bookCount").asInt()).isEqualTo(2);

        JsonNode page = read(mvc.perform(get("/v1/books").param("author", author.toUpperCase())).andReturn());
        assertThat(titles(page)).containsExactlyInAnyOrder(tag + " title 1", tag + " title 2");
        assertThat(read(mvc.perform(get("/v1/books").param("author", "Nobody " + tag)).andReturn()).get("items")).isEmpty();
    }
}
