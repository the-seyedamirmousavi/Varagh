package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.mock.web.MockMultipartFile;

import java.time.Instant;
import java.time.temporal.ChronoUnit;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.delete;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.multipart;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.patch;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** The pre-existing contract of docs/api-contract.yaml: library sync, sessions, stats, profile, social. */
class ActivityIntegrationTest extends IntegrationTest {

    private JsonNode addToLibrary(Session s, String title, String status) throws Exception {
        return addToLibrary(s, title, "Some Author", status);
    }

    private JsonNode addToLibrary(Session s, String title, String author, String status) throws Exception {
        return read(mvc.perform(authed(post("/v1/library"), s).contentType(MediaType.APPLICATION_JSON)
                .content("{\"bookMeta\":{\"title\":\"" + title + "\",\"author\":\"" + author + "\",\"pageCount\":200},\"status\":\"" + status + "\"}"))
                .andExpect(status().isOk()).andReturn());
    }

    @Test
    void libraryEntriesAreIdempotentPatchableAndPrivate() throws Exception {
        Session alice = register();
        Session bob = register();
        String title = unique("Shelf");
        JsonNode entry = addToLibrary(alice, title, "WANT_TO_READ");
        assertThat(entry.get("book").get("title").asText()).isEqualTo(title);
        assertThat(entry.get("status").asText()).isEqualTo("WANT_TO_READ");
        // Adding the same book again returns the existing entry; the same title by another reader shares the catalog book.
        assertThat(addToLibrary(alice, title, "READING").get("id").asText()).isEqualTo(entry.get("id").asText());
        JsonNode bobEntry = addToLibrary(bob, title.toUpperCase(), "READING");
        assertThat(bobEntry.get("book").get("id").asText()).isEqualTo(entry.get("book").get("id").asText());
        assertThat(bobEntry.get("id").asText()).isNotEqualTo(entry.get("id").asText());

        String id = entry.get("id").asText();
        JsonNode patched = read(mvc.perform(authed(patch("/v1/library/" + id), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"status\":\"READING\",\"rating\":4,\"progressPercent\":0.25,\"currentPage\":50}"))
                .andExpect(status().isOk()).andReturn());
        assertThat(patched.get("status").asText()).isEqualTo("READING");
        assertThat(patched.get("rating").asInt()).isEqualTo(4);
        assertThat(patched.get("currentPage").asInt()).isEqualTo(50);
        // Only sent fields change; null clears the rating.
        JsonNode cleared = read(mvc.perform(authed(patch("/v1/library/" + id), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"rating\":null}")).andReturn());
        assertThat(cleared.has("rating")).isFalse();
        assertThat(cleared.get("currentPage").asInt()).isEqualTo(50);
        mvc.perform(authed(patch("/v1/library/" + id), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"rating\":9}")).andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(patch("/v1/library/" + id), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"progressPercent\":1.5}")).andExpect(status().isUnprocessableEntity());

        // Bob cannot touch Alice's entry (it is "not found" for him), and each list holds only its owner's entries.
        mvc.perform(authed(patch("/v1/library/" + id), bob).contentType(MediaType.APPLICATION_JSON)
                .content("{\"rating\":1}")).andExpect(status().isNotFound());
        mvc.perform(authed(delete("/v1/library/" + id), bob)).andExpect(status().isNotFound());
        assertThat(read(mvc.perform(authed(get("/v1/library"), alice)).andReturn())).hasSize(1);
        assertThat(read(mvc.perform(authed(get("/v1/library"), bob)).andReturn()).get(0).get("id").asText())
                .isEqualTo(bobEntry.get("id").asText());

        mvc.perform(authed(delete("/v1/library/" + id), alice)).andExpect(status().isNoContent());
        assertThat(read(mvc.perform(authed(get("/v1/library"), alice)).andReturn())).isEmpty();
        mvc.perform(get("/v1/library")).andExpect(status().isUnauthorized());
    }

    @Test
    void aLibraryEntryDoesNotGrantContentAccess() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        JsonNode book = publishedBook(admin, unique("Shelved"), 1000, samplePdf(512), 0);
        // Putting a store book on the shelf by title matches the store book, but gives no entitlement.
        JsonNode entry = addToLibrary(reader, book.get("title").asText(), book.get("author").asText(), "READING");
        assertThat(entry.get("book").get("id").asText()).isEqualTo(book.get("id").asText());
        mvc.perform(authed(get("/v1/books/" + book.get("id").asText() + "/content"), reader)).andExpect(status().isForbidden());
    }

    @Test
    void sessionsAreIdempotentAndFeedStats() throws Exception {
        Session reader = register();
        String bookId = addToLibrary(reader, unique("Stats"), "READING").get("book").get("id").asText();
        long start = Instant.now().minus(1, ChronoUnit.HOURS).toEpochMilli();
        String batch = "[{\"bookId\":\"" + bookId + "\",\"startedAt\":" + start + ",\"endedAt\":" + (start + 600_000)
                + ",\"pagesRead\":12},{\"bookId\":\"" + bookId + "\",\"startedAt\":" + (start - 86_400_000L)
                + ",\"endedAt\":" + (start - 86_400_000L + 1_200_000) + ",\"pagesRead\":8}]";
        for (int i = 0; i < 2; i++) { // uploading the same batch twice must not double count
            mvc.perform(authed(post("/v1/sessions"), reader).contentType(MediaType.APPLICATION_JSON).content(batch))
                    .andExpect(status().isNoContent());
        }
        JsonNode stats = read(mvc.perform(authed(get("/v1/me/stats"), reader)).andExpect(status().isOk()).andReturn());
        assertThat(stats.get("totalPagesRead").asLong()).isEqualTo(20);
        assertThat(stats.get("totalMinutesRead").asLong()).isEqualTo(30);
        assertThat(stats.get("currentStreakDays").asInt()).isEqualTo(2);
        assertThat(stats.get("totalBooksFinished").asLong()).isZero();

        mvc.perform(authed(post("/v1/sessions"), reader).contentType(MediaType.APPLICATION_JSON)
                .content("[{\"bookId\":\"" + bookId + "\",\"startedAt\":2000,\"endedAt\":1000,\"pagesRead\":1}]"))
                .andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(post("/v1/sessions"), reader).contentType(MediaType.APPLICATION_JSON)
                .content("[{\"bookId\":\"" + java.util.UUID.randomUUID() + "\",\"startedAt\":1000,\"endedAt\":2000,\"pagesRead\":1}]"))
                .andExpect(status().isNotFound());
    }

    @Test
    void profileUpdatesAvatarAndUsernameRules() throws Exception {
        Session user = register();
        Session other = register();
        JsonNode me = read(mvc.perform(authed(patch("/v1/me"), user).contentType(MediaType.APPLICATION_JSON)
                .content("{\"displayName\":\"سارا\",\"bio\":\"کتاب‌خوان\",\"isPublic\":true}")).andExpect(status().isOk()).andReturn());
        assertThat(me.get("displayName").asText()).isEqualTo("سارا");
        assertThat(me.get("isPublic").asBoolean()).isTrue();
        // Usernames are unique case-insensitively and validated.
        String otherName = read(mvc.perform(authed(get("/v1/me"), other)).andReturn()).get("username").asText();
        mvc.perform(authed(patch("/v1/me"), user).contentType(MediaType.APPLICATION_JSON)
                .content("{\"username\":\"" + otherName + "\"}")).andExpect(status().isConflict());
        mvc.perform(authed(patch("/v1/me"), user).contentType(MediaType.APPLICATION_JSON)
                .content("{\"username\":\"" + otherName.toUpperCase() + "\"}")).andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(patch("/v1/me"), user).contentType(MediaType.APPLICATION_JSON)
                .content("{\"username\":\"no spaces!\"}")).andExpect(status().isUnprocessableEntity());
        mvc.perform(authed(patch("/v1/me"), user).contentType(MediaType.APPLICATION_JSON)
                .content("{\"bio\":\"" + "x".repeat(161) + "\"}")).andExpect(status().isUnprocessableEntity());

        // Avatar: only real JPEG/PNG images are accepted.
        mvc.perform(authed(multipart("/v1/me/avatar").file(new MockMultipartFile("avatar", "a.png", "image/png", samplePng())), user))
                .andExpect(status().isOk()).andExpect(jsonPath("$.avatarUrl").isString());
        mvc.perform(authed(multipart("/v1/me/avatar").file(new MockMultipartFile("avatar", "a.png", "image/png", samplePdf(64))), user))
                .andExpect(status().isUnprocessableEntity());
        String userId = user.userId().toString();
        mvc.perform(get("/v1/users/" + userId + "/avatar")).andExpect(status().isOk()); // public profile
        mvc.perform(patch("/v1/me").header("Authorization", user.bearer()).contentType(MediaType.APPLICATION_JSON)
                .content("{\"isPublic\":false}")).andExpect(status().isOk());
        mvc.perform(get("/v1/users/" + userId + "/avatar")).andExpect(status().isNotFound()); // private again
    }

    @Test
    void followsFeedAndPrivacy() throws Exception {
        Session alice = register();
        Session bob = register();
        Session carol = register();
        String aliceName = read(mvc.perform(authed(get("/v1/me"), alice)).andReturn()).get("username").asText();

        // A private profile is invisible and cannot be followed.
        mvc.perform(authed(get("/v1/users/" + aliceName), bob)).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/users/" + alice.userId() + "/follow"), bob)).andExpect(status().isNotFound());

        mvc.perform(authed(patch("/v1/me"), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"isPublic\":true,\"displayName\":\"Alice\"}")).andExpect(status().isOk());
        JsonNode reader = read(mvc.perform(authed(get("/v1/users/" + aliceName), bob)).andExpect(status().isOk()).andReturn());
        assertThat(reader.get("isFollowedByMe").asBoolean()).isFalse();

        mvc.perform(authed(post("/v1/users/" + alice.userId() + "/follow"), bob)).andExpect(status().isNoContent());
        mvc.perform(authed(post("/v1/users/" + alice.userId() + "/follow"), bob)).andExpect(status().isNoContent()); // idempotent
        mvc.perform(authed(post("/v1/users/" + bob.userId() + "/follow"), bob)).andExpect(status().isUnprocessableEntity());
        assertThat(read(mvc.perform(authed(get("/v1/users/" + aliceName), bob)).andReturn()).get("isFollowedByMe").asBoolean()).isTrue();

        // Alice's activity reaches Bob's feed, but not Carol's (she follows nobody).
        String title = unique("Feed");
        JsonNode entry = addToLibrary(alice, title, "WANT_TO_READ");
        mvc.perform(authed(patch("/v1/library/" + entry.get("id").asText()), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"status\":\"READING\"}")).andExpect(status().isOk());
        mvc.perform(authed(patch("/v1/library/" + entry.get("id").asText()), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"status\":\"FINISHED\"}")).andExpect(status().isOk());
        JsonNode feed = read(mvc.perform(authed(get("/v1/feed"), bob)).andExpect(status().isOk()).andReturn());
        assertThat(feed.get("items")).hasSize(2);
        assertThat(feed.get("items").get(0).get("type").asText()).isEqualTo("FINISHED");
        assertThat(feed.get("items").get(1).get("type").asText()).isEqualTo("STARTED");
        assertThat(feed.get("items").get(0).get("book").get("title").asText()).isEqualTo(title);
        assertThat(feed.get("items").get(0).get("reader").get("username").asText()).isEqualTo(aliceName);
        assertThat(read(mvc.perform(authed(get("/v1/feed"), carol)).andReturn()).get("items")).isEmpty();

        // The feed is keyset-paginated.
        for (int i = 0; i < 24; i++) {
            addToLibrary(alice, title + " n" + i, "READING");
        }
        JsonNode page1 = read(mvc.perform(authed(get("/v1/feed"), bob)).andReturn());
        assertThat(page1.get("items")).hasSize(20);
        String cursor = page1.get("nextCursor").asText();
        JsonNode page2 = read(mvc.perform(authed(get("/v1/feed").param("cursor", cursor), bob)).andReturn());
        assertThat(page2.get("items").size()).isEqualTo(6);
        assertThat(page2.has("nextCursor")).isFalse();
        java.util.List<String> ids1 = new java.util.ArrayList<>();
        page1.get("items").forEach(n -> ids1.add(n.get("id").asText()));
        java.util.List<String> ids2 = new java.util.ArrayList<>();
        page2.get("items").forEach(n -> ids2.add(n.get("id").asText()));
        assertThat(ids1).doesNotContainAnyElementsOf(ids2);
        mvc.perform(authed(get("/v1/feed").param("cursor", "garbage!"), bob)).andExpect(status().isUnprocessableEntity());

        // Readers of a book: public readers only.
        String bookId = entry.get("book").get("id").asText();
        JsonNode readers = read(mvc.perform(authed(get("/v1/books/" + bookId + "/readers"), bob)).andReturn());
        assertThat(readers).hasSize(1);
        assertThat(readers.get(0).get("username").asText()).isEqualTo(aliceName);

        // Going private again hides her from feed and profile, and unfollow works.
        mvc.perform(authed(patch("/v1/me"), alice).contentType(MediaType.APPLICATION_JSON).content("{\"isPublic\":false}"))
                .andExpect(status().isOk());
        assertThat(read(mvc.perform(authed(get("/v1/feed"), bob)).andReturn()).get("items")).isEmpty();
        mvc.perform(authed(delete("/v1/users/" + alice.userId() + "/follow"), bob)).andExpect(status().isNoContent());
        mvc.perform(authed(delete("/v1/users/" + alice.userId() + "/follow"), bob)).andExpect(status().isNoContent());
    }
}
