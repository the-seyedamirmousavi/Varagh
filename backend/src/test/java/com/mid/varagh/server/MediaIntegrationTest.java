package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.web.servlet.MvcResult;

import java.util.Arrays;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.head;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.header;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Acceptance 8 to 12: PDF access, audiobook access, optional audio, progress and ranges. */
class MediaIntegrationTest extends IntegrationTest {

    private byte[] bytes(MvcResult r) {
        return r.getResponse().getContentAsByteArray();
    }

    @Test
    void anEntitledReaderDownloadsTheExactPdfWithRangeSupport() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        byte[] pdf = samplePdf(10_000);
        String bookId = publishedBook(admin, unique("Pdf"), 1000, pdf, 0).get("id").asText();
        buyThroughSandbox(reader, bookId);

        MvcResult full = mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk())
                .andExpect(header().string("Content-Type", "application/pdf"))
                .andExpect(header().string("Accept-Ranges", "bytes"))
                .andExpect(header().exists("ETag"))
                .andExpect(header().string("X-Content-Version", "1"))
                .andExpect(header().string("X-Content-Type-Options", "nosniff")).andReturn();
        assertThat(bytes(full)).isEqualTo(pdf);
        // Content must never be cached by shared caches, and the file name is generic (no server path).
        assertThat(full.getResponse().getHeader("Cache-Control")).contains("private");
        assertThat(full.getResponse().getHeader("Content-Disposition")).doesNotContain("/").doesNotContain("\\");

        // A reader that resumes a download asks for a byte range.
        MvcResult part = mvc.perform(authed(get("/v1/books/" + bookId + "/content").header("Range", "bytes=100-199"), reader))
                .andExpect(status().isPartialContent())
                .andExpect(header().string("Content-Range", "bytes 100-199/10000")).andReturn();
        assertThat(bytes(part)).isEqualTo(Arrays.copyOfRange(pdf, 100, 200));
        MvcResult tail = mvc.perform(authed(get("/v1/books/" + bookId + "/content").header("Range", "bytes=9990-"), reader))
                .andExpect(status().isPartialContent()).andReturn();
        assertThat(bytes(tail)).isEqualTo(Arrays.copyOfRange(pdf, 9990, 10_000));
        mvc.perform(authed(get("/v1/books/" + bookId + "/content").header("Range", "bytes=20000-30000"), reader))
                .andExpect(status().isRequestedRangeNotSatisfiable());
        mvc.perform(authed(head("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
    }

    @Test
    void replacingThePdfBumpsTheContentVersionAndKeepsIntegrityData() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Ver"), 1000, samplePdf(2000), 0).get("id").asText();
        buyThroughSandbox(reader, bookId);
        String sha1 = read(mvc.perform(authed(get("/v1/books/" + bookId + "/access"), reader)).andReturn())
                .get("pdf").get("sha256").asText();

        byte[] second = samplePdf(2500);
        JsonNode updated = adminUploadPdf(admin, bookId, second);
        assertThat(updated.get("contentVersion").asInt()).isEqualTo(2);
        JsonNode access = read(mvc.perform(authed(get("/v1/books/" + bookId + "/access"), reader)).andReturn());
        assertThat(access.get("pdf").get("version").asInt()).isEqualTo(2);
        assertThat(access.get("pdf").get("sizeBytes").asLong()).isEqualTo(2500);
        assertThat(access.get("pdf").get("sha256").asText()).isNotEqualTo(sha1);
        MvcResult download = mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader))
                .andExpect(header().string("X-Content-Version", "2")).andReturn();
        assertThat(bytes(download)).isEqualTo(second);
        // The old blob is gone from storage, only the new one is active.
        assertThat(jdbc.queryForObject("select count(*) from book_assets where book_id = ?::uuid and kind = 'PDF' and active", Long.class, bookId)).isEqualTo(1);
    }

    @Test
    void anEntitledReaderStreamsAnAvailableAudiobook() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        JsonNode book = publishedBook(admin, unique("Audio"), 1000, samplePdf(1024), 2);
        String bookId = book.get("id").asText();
        buyThroughSandbox(reader, bookId);

        JsonNode manifest = read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isOk())
                .andReturn());
        assertThat(manifest.get("tracks")).hasSize(2);
        assertThat(manifest.get("totalDurationMs").asLong()).isEqualTo(180_000);
        JsonNode first = manifest.get("tracks").get(0);
        assertThat(first.get("position").asInt()).isEqualTo(1);
        assertThat(first.get("contentType").asText()).isEqualTo("audio/mpeg");
        assertThat(first.get("streamUrl").asText()).startsWith("http://localhost/v1/books/" + bookId + "/audio/tracks/");
        assertThat(first.get("streamUrl").asText()).doesNotContain(STORAGE.toString());
        assertThat(manifest.has("progress")).isFalse();

        String path = java.net.URI.create(first.get("streamUrl").asText()).getPath();
        byte[] expected = sampleMp3(4097);
        MvcResult stream = mvc.perform(authed(get(path), reader)).andExpect(status().isOk())
                .andExpect(header().string("Accept-Ranges", "bytes")).andExpect(header().string("Content-Type", "audio/mpeg"))
                .andReturn();
        assertThat(bytes(stream)).isEqualTo(expected);

        // Seeking: players request ranges.
        MvcResult range = mvc.perform(authed(get(path).header("Range", "bytes=1000-1999"), reader))
                .andExpect(status().isPartialContent())
                .andExpect(header().string("Content-Range", "bytes 1000-1999/4097")).andReturn();
        assertThat(bytes(range)).isEqualTo(Arrays.copyOfRange(expected, 1000, 2000));
        MvcResult open = mvc.perform(authed(get(path).header("Range", "bytes=4000-"), reader))
                .andExpect(status().isPartialContent()).andReturn();
        assertThat(bytes(open)).hasSize(97);
        MvcResult suffix = mvc.perform(authed(get(path).header("Range", "bytes=-50"), reader))
                .andExpect(status().isPartialContent()).andReturn();
        assertThat(bytes(suffix)).isEqualTo(Arrays.copyOfRange(expected, 4047, 4097));
        mvc.perform(authed(get(path).header("Range", "bytes=99999-"), reader)).andExpect(status().isRequestedRangeNotSatisfiable());

        // Without a token or without owning the book the stream is closed.
        mvc.perform(get(path)).andExpect(status().isUnauthorized());
        mvc.perform(authed(get(path), register())).andExpect(status().isForbidden());
    }

    @Test
    void aBookWithoutAnAudiobookExposesNoWorkingAudioEndpoint() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("NoAudio"), 1000, samplePdf(1024), 0).get("id").asText();
        buyThroughSandbox(reader, bookId);
        String randomTrack = java.util.UUID.randomUUID().toString();

        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isNotFound())
                .andExpect(jsonPath("$.code").value("AUDIO_NOT_AVAILABLE"));
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio/tracks/" + randomTrack + "/stream"), reader))
                .andExpect(status().isNotFound());
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), reader)).andExpect(status().isNotFound());
        mvc.perform(authed(put("/v1/books/" + bookId + "/audio/progress"), reader).contentType(MediaType.APPLICATION_JSON)
                .content("{\"trackId\":\"" + randomTrack + "\",\"positionMs\":10}")).andExpect(status().isNotFound());
        JsonNode access = read(mvc.perform(authed(get("/v1/books/" + bookId + "/access"), reader)).andReturn());
        assertThat(access.get("audio").get("available").asBoolean()).isFalse();
    }

    @Test
    void disablingTheAudiobookClosesItEvenWhenTracksExist() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Off"), 1000, samplePdf(1024), 1).get("id").asText();
        buyThroughSandbox(reader, bookId);
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isOk());
        adminEnableAudiobook(admin, bookId, false);
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isNotFound());
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
        adminEnableAudiobook(admin, bookId, true);
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isOk());
    }

    private String firstTrackId(Session reader, String bookId) throws Exception {
        return read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andReturn())
                .get("tracks").get(0).get("id").asText();
    }

    private JsonNode saveProgress(Session reader, String bookId, String trackId, long positionMs, boolean completed,
                                  Long clientUpdatedAt) throws Exception {
        String body = "{\"trackId\":\"" + trackId + "\",\"positionMs\":" + positionMs + ",\"completed\":" + completed
                + (clientUpdatedAt == null ? "" : ",\"clientUpdatedAt\":" + clientUpdatedAt) + "}";
        return read(mvc.perform(authed(put("/v1/books/" + bookId + "/audio/progress"), reader)
                .contentType(MediaType.APPLICATION_JSON).content(body)).andExpect(status().isOk()).andReturn());
    }

    @Test
    void listeningProgressIsSavedAndRestoredAcrossDevices() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Prog"), 1000, null, 2).get("id").asText();
        buyThroughSandbox(reader, bookId);
        String track = firstTrackId(reader, bookId);
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), reader)).andExpect(status().isNoContent());

        long now = System.currentTimeMillis();
        JsonNode saved = saveProgress(reader, bookId, track, 12_345, false, now - 5_000);
        assertThat(saved.get("applied").asBoolean()).isTrue();

        // "Another device" signs in as the same reader and finds the position (also inside the manifest).
        Session secondDevice = new Session(reader.userId(), reader.email(), reader.accessToken(), reader.refreshToken());
        JsonNode restored = read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), secondDevice))
                .andExpect(status().isOk()).andReturn());
        assertThat(restored.get("positionMs").asLong()).isEqualTo(12_345);
        assertThat(restored.get("trackId").asText()).isEqualTo(track);
        JsonNode manifest = read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), secondDevice)).andReturn());
        assertThat(manifest.get("progress").get("positionMs").asLong()).isEqualTo(12_345);

        // Conflict resolution: the newest listening wins, whichever request arrives last.
        JsonNode stale = saveProgress(reader, bookId, track, 1_000, false, now - 60_000);
        assertThat(stale.get("applied").asBoolean()).isFalse();
        assertThat(stale.get("progress").get("positionMs").asLong()).isEqualTo(12_345);
        JsonNode newer = saveProgress(reader, bookId, track, 20_000, false, now);
        assertThat(newer.get("applied").asBoolean()).isTrue();
        assertThat(read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), reader)).andReturn())
                .get("positionMs").asLong()).isEqualTo(20_000);

        // Completion is stored; a client clock far in the future is clamped rather than trusted.
        JsonNode done = saveProgress(reader, bookId, track, 59_000, true, now + 10 * 24 * 3_600_000L);
        assertThat(done.get("progress").get("completed").asBoolean()).isTrue();
        assertThat(done.get("progress").get("updatedAt").asLong()).isLessThan(now + 6 * 60_000L);
        JsonNode afterFuture = saveProgress(reader, bookId, track, 30_000, false, now + 1_000);
        assertThat(afterFuture.get("applied").asBoolean()).as("the clamped future timestamp (now + 5 min) still outranks honest saves before it").isFalse();

        // Positions beyond the track are clamped to its length (+ tolerance).
        String second = read(mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andReturn())
                .get("tracks").get(1).get("id").asText();
        JsonNode clamped = saveProgress(reader, bookId, second, 99_999_999, false, now + 10 * 24 * 3_600_000L);
        assertThat(clamped.get("progress").get("positionMs").asLong()).isLessThanOrEqualTo(120_000 + 5_000);

        // History lists the book.
        JsonNode history = read(mvc.perform(authed(get("/v1/me/listening"), reader)).andExpect(status().isOk()).andReturn());
        assertThat(history.get("items")).hasSize(1);
        assertThat(history.get("items").get(0).get("bookId").asText()).isEqualTo(bookId);
    }

    @Test
    void progressIsPrivateValidatedAndRequiresOwnership() throws Exception {
        Session admin = registerAdmin();
        Session alice = register();
        Session mallory = register();
        String bookId = publishedBook(admin, unique("PrivProg"), 1000, null, 1).get("id").asText();
        String otherBook = publishedBook(admin, unique("OtherProg"), 1000, null, 1).get("id").asText();
        buyThroughSandbox(alice, bookId);
        buyThroughSandbox(alice, otherBook);
        String track = firstTrackId(alice, bookId);
        String foreignTrack = firstTrackId(alice, otherBook);
        saveProgress(alice, bookId, track, 5_000, false, null);

        // Mallory owns nothing: she cannot read or write Alice's progress.
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), mallory)).andExpect(status().isForbidden());
        mvc.perform(authed(put("/v1/books/" + bookId + "/audio/progress"), mallory).contentType(MediaType.APPLICATION_JSON)
                .content("{\"trackId\":\"" + track + "\",\"positionMs\":1}")).andExpect(status().isForbidden());
        assertThat(read(mvc.perform(authed(get("/v1/me/listening"), mallory)).andReturn()).get("items")).isEmpty();

        // A track of another book is rejected; so are negative positions.
        mvc.perform(authed(put("/v1/books/" + bookId + "/audio/progress"), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"trackId\":\"" + foreignTrack + "\",\"positionMs\":1}")).andExpect(status().isUnprocessableEntity())
                .andExpect(jsonPath("$.code").value("INVALID_TRACK"));
        mvc.perform(authed(put("/v1/books/" + bookId + "/audio/progress"), alice).contentType(MediaType.APPLICATION_JSON)
                .content("{\"trackId\":\"" + track + "\",\"positionMs\":-5}")).andExpect(status().isUnprocessableEntity());

        // After a refund the audio and progress endpoints close too.
        jdbc.update("update entitlements set status = 'REVOKED' where user_id = ? and book_id = ?::uuid", alice.userId(), bookId);
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio/progress"), alice)).andExpect(status().isForbidden());
    }
}
