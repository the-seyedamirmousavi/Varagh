package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.security.PasswordService;
import com.mid.varagh.server.user.Role;
import com.mid.varagh.server.user.User;
import com.mid.varagh.server.user.UserRepository;
import io.zonky.test.db.postgres.embedded.EmbeddedPostgres;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.boot.test.autoconfigure.web.servlet.AutoConfigureMockMvc;
import org.springframework.boot.test.context.SpringBootTest;
import org.springframework.http.MediaType;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.mock.web.MockMultipartFile;
import org.springframework.security.crypto.password.PasswordEncoder;
import org.springframework.test.context.ActiveProfiles;
import org.springframework.test.context.DynamicPropertyRegistry;
import org.springframework.test.context.DynamicPropertySource;
import org.springframework.test.web.servlet.MockMvc;
import org.springframework.test.web.servlet.MvcResult;
import org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder;

import java.io.IOException;
import java.net.URI;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.time.Instant;
import java.util.EnumSet;
import java.util.List;
import java.util.Map;
import java.util.UUID;
import java.util.concurrent.atomic.AtomicInteger;

import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.multipart;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/**
 * Boots the whole application against a real (embedded) PostgreSQL so the Flyway migrations, the
 * constraints and the locking behave exactly as in production. One server and one Spring context
 * are shared by all test classes; tests use unique data instead of cleaning tables.
 */
@SpringBootTest
@AutoConfigureMockMvc
@ActiveProfiles("test")
@org.springframework.context.annotation.Import(TestIdentity.class)
public abstract class IntegrationTest {

    private static final String EXTERNAL_DB = System.getProperty("varagh.test.jdbcUrl");
    private static final EmbeddedPostgres POSTGRES;
    protected static final Path STORAGE;
    private static final AtomicInteger SEQ = new AtomicInteger();

    static {
        try {
            POSTGRES = EXTERNAL_DB == null ? EmbeddedPostgres.builder().start() : null;
            STORAGE = Files.createTempDirectory("varagh-test-storage");
        } catch (IOException e) {
            throw new ExceptionInInitializerError(e);
        }
    }

    @DynamicPropertySource
    static void properties(DynamicPropertyRegistry registry) {
        registry.add("spring.datasource.url", () -> EXTERNAL_DB != null ? EXTERNAL_DB : POSTGRES.getJdbcUrl("postgres", "postgres"));
        if (EXTERNAL_DB != null) {
            registry.add("varagh.test.cleanSchema", () -> "true");
        }
        registry.add("spring.datasource.username", () -> "postgres");
        registry.add("spring.datasource.password", () -> "");
        registry.add("varagh.storage.root", STORAGE::toString);
    }

    @Autowired
    protected MockMvc mvc;
    @Autowired
    protected ObjectMapper json;
    @Autowired
    protected UserRepository users;
    @Autowired
    protected PasswordEncoder passwordEncoder;
    @Autowired
    protected JdbcTemplate jdbc;

    protected static String unique(String prefix) {
        return prefix + SEQ.incrementAndGet() + Long.toString(System.nanoTime() % 100000, 36);
    }

    // ---- accounts ----

    public record Session(UUID userId, String email, String accessToken, String refreshToken) {
        public String bearer() {
            return "Bearer " + accessToken;
        }
    }

    protected Session register() throws Exception {
        String name = unique("u").toLowerCase();
        String email = name + "@example.com";
        MvcResult result = mvc.perform(post("/v1/auth/register").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"username\":\"" + name + "\",\"email\":\"" + email + "\",\"password\":\"correct horse battery\"}"))
                .andExpect(status().isOk()).andReturn();
        JsonNode body = json.readTree(result.getResponse().getContentAsString());
        return new Session(UUID.fromString(body.get("user").get("id").asText()), email,
                body.get("accessToken").asText(), body.get("refreshToken").asText());
    }

    /** Creates an ADMIN directly in the database (there is no API to self-promote) and signs in. */
    protected Session registerAdmin() throws Exception {
        String name = unique("a").toLowerCase();
        String email = name + "@example.com";
        Instant now = Instant.now();
        User admin = new User();
        admin.setEmail(email);
        admin.setUsername(name);
        admin.setPasswordHash(new PasswordService(passwordEncoder).hash("admin password 123"));
        admin.setRoles(EnumSet.of(Role.USER, Role.ADMIN));
        admin.setCreatedAt(now);
        admin.setUpdatedAt(now);
        users.saveAndFlush(admin);
        MvcResult result = mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"" + email + "\",\"password\":\"admin password 123\"}"))
                .andExpect(status().isOk()).andReturn();
        JsonNode body = json.readTree(result.getResponse().getContentAsString());
        return new Session(admin.getId(), email, body.get("accessToken").asText(), body.get("refreshToken").asText());
    }

    protected JsonNode read(MvcResult result) throws Exception {
        return json.readTree(result.getResponse().getContentAsString());
    }

    protected MockHttpServletRequestBuilder authed(MockHttpServletRequestBuilder builder, Session session) {
        return builder.header("Authorization", session.bearer());
    }

    protected MvcResult getJson(String url, Session session) throws Exception {
        MockHttpServletRequestBuilder request = get(url);
        if (session != null) {
            request = authed(request, session);
        }
        return mvc.perform(request).andReturn();
    }

    // ---- content fixtures ----

    /** The smallest thing the sniffer accepts as a PDF, padded to [size] bytes. */
    protected static byte[] samplePdf(int size) {
        byte[] bytes = new byte[Math.max(size, 16)];
        byte[] header = "%PDF-1.4\n%test\n".getBytes(StandardCharsets.US_ASCII);
        System.arraycopy(header, 0, bytes, 0, header.length);
        for (int i = header.length; i < bytes.length; i++) {
            bytes[i] = (byte) ('a' + (i % 26));
        }
        return bytes;
    }

    /** An "MP3": an ID3 tag header followed by deterministic filler. */
    protected static byte[] sampleMp3(int size) {
        byte[] bytes = new byte[Math.max(size, 16)];
        byte[] header = {'I', 'D', '3', 3, 0, 0, 0, 0, 0, 0};
        System.arraycopy(header, 0, bytes, 0, header.length);
        for (int i = header.length; i < bytes.length; i++) {
            bytes[i] = (byte) (i % 251);
        }
        return bytes;
    }

    protected static byte[] samplePng() {
        return new byte[]{(byte) 0x89, 'P', 'N', 'G', 0x0D, 0x0A, 0x1A, 0x0A, 0, 0, 0, 0, 'I', 'E', 'N', 'D'};
    }

    protected JsonNode adminCreateBook(Session admin, String title, long price) throws Exception {
        String body = json.writeValueAsString(Map.of("title", title, "author", "Author of " + title,
                "description", "Description of " + title, "language", "fa", "pageCount", 120, "priceAmount", price,
                "priceCurrency", "IRR", "categories", List.of(), "tags", List.of("test")));
        return read(mvc.perform(authed(post("/v1/admin/books"), admin).contentType(MediaType.APPLICATION_JSON).content(body))
                .andExpect(status().isCreated()).andReturn());
    }

    protected JsonNode adminUploadPdf(Session admin, String bookId, byte[] bytes) throws Exception {
        return read(mvc.perform(authed(multipart("/v1/admin/books/" + bookId + "/content")
                        .file(new MockMultipartFile("file", "book.pdf", "application/pdf", bytes)), admin))
                .andExpect(status().isOk()).andReturn());
    }

    protected JsonNode adminAddTrack(Session admin, String bookId, String title, long durationMs, byte[] audio,
                                     String chaptersJson) throws Exception {
        var request = multipart("/v1/admin/books/" + bookId + "/audio/tracks")
                .file(new MockMultipartFile("file", "track.mp3", "audio/mpeg", audio))
                .param("title", title).param("durationMs", Long.toString(durationMs));
        if (chaptersJson != null) {
            request.param("chapters", chaptersJson);
        }
        return read(mvc.perform(authed(request, admin)).andExpect(status().isOk()).andReturn());
    }

    protected void adminEnableAudiobook(Session admin, String bookId, boolean enabled) throws Exception {
        mvc.perform(authed(put("/v1/admin/books/" + bookId + "/audiobook"), admin)
                        .contentType(MediaType.APPLICATION_JSON).content("{\"enabled\":" + enabled + "}"))
                .andExpect(status().isOk());
    }

    protected void adminPublish(Session admin, String bookId) throws Exception {
        mvc.perform(authed(post("/v1/admin/books/" + bookId + "/publish"), admin)).andExpect(status().isOk());
    }

    /** A published book; pass null/0 to leave the PDF or the audiobook out. */
    protected JsonNode publishedBook(Session admin, String title, long price, byte[] pdf, int audioTracks) throws Exception {
        JsonNode book = adminCreateBook(admin, title, price);
        String id = book.get("id").asText();
        if (pdf != null) {
            adminUploadPdf(admin, id, pdf);
        }
        for (int i = 1; i <= audioTracks; i++) {
            adminAddTrack(admin, id, "Track " + i, 60_000L * i, sampleMp3(4096 + i), null);
        }
        if (audioTracks > 0) {
            adminEnableAudiobook(admin, id, true);
        }
        adminPublish(admin, id);
        return read(mvc.perform(authed(get("/v1/admin/books/" + id), admin)).andExpect(status().isOk()).andReturn());
    }

    // ---- purchase flow through the sandbox gateway ----

    /** Order, payment, the user pays on the simulated gateway, the browser returns. Returns the order id. */
    protected String buyThroughSandbox(Session user, String bookId) throws Exception {
        String orderId = createOrder(user, bookId).get("id").asText();
        payOrder(user, orderId);
        return orderId;
    }

    protected JsonNode createOrder(Session user, String bookId) throws Exception {
        return read(mvc.perform(authed(post("/v1/orders"), user).contentType(MediaType.APPLICATION_JSON)
                        .content("{\"bookId\":\"" + bookId + "\"}"))
                .andExpect(status().is2xxSuccessful()).andReturn());
    }

    /** Starts a payment and returns the gateway reference (the part of paymentUrl after /pay/). */
    protected String startPayment(Session user, String orderId) throws Exception {
        JsonNode initiation = read(mvc.perform(authed(post("/v1/orders/" + orderId + "/payments"), user)
                        .contentType(MediaType.APPLICATION_JSON).content("{}"))
                .andExpect(status().isOk()).andReturn());
        String url = initiation.get("paymentUrl").asText();
        return url.substring(url.lastIndexOf('/') + 1);
    }

    /** The user presses "Pay" on the gateway page; returns the callback path + query the browser is sent to. */
    protected String payAtGateway(String reference) throws Exception {
        String location = mvc.perform(post("/v1/payments/sandbox/pay/" + reference + "/complete").param("result", "pay"))
                .andExpect(status().isSeeOther()).andReturn().getResponse().getHeader("Location");
        URI uri = URI.create(location);
        return uri.getPath() + "?" + uri.getRawQuery();
    }

    /** Start, pay at the gateway and let the browser hit the callback. Returns the gateway reference. */
    protected String payOrder(Session user, String orderId) throws Exception {
        String reference = startPayment(user, orderId);
        mvc.perform(get(payAtGateway(reference))).andExpect(status().isOk());
        return reference;
    }

    protected String orderStatus(Session user, String orderId) throws Exception {
        return read(mvc.perform(authed(get("/v1/orders/" + orderId), user)).andExpect(status().isOk()).andReturn())
                .get("status").asText();
    }
}
