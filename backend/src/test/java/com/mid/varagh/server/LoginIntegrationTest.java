package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.web.servlet.ResultActions;

import java.util.Map;
import java.util.concurrent.atomic.AtomicInteger;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Phone + SMS sign-in, OpenID Connect sign-in, the public config and anonymous access to free books. */
class LoginIntegrationTest extends IntegrationTest {
    private static final AtomicInteger PHONES = new AtomicInteger();

    @AfterEach
    void gatewayBackUp() {
        TestIdentity.smsDown = false;
    }

    /** [local] is the Iranian national form (0912...), [e164] the canonical one. */
    private record Phone(String local, String e164) {
    }

    private static Phone newPhone() {
        String digits = String.format("%09d", (PHONES.incrementAndGet() * 7919L + System.nanoTime() % 1_000_000L) % 1_000_000_000L);
        return new Phone("09" + digits, "+989" + digits);
    }

    private ResultActions requestCode(String phone) throws Exception {
        return mvc.perform(post("/v1/auth/phone/request").contentType(MediaType.APPLICATION_JSON)
                .content(json.writeValueAsString(Map.of("phone", phone))));
    }

    private ResultActions verify(String phone, String code) throws Exception {
        return mvc.perform(post("/v1/auth/phone/verify").contentType(MediaType.APPLICATION_JSON)
                .content(json.writeValueAsString(Map.of("phone", phone, "code", code))));
    }

    private void skipCooldown(String e164) {
        jdbc.update("update otp_challenges set created_at = created_at - interval '5 minutes' where phone = ?", e164);
    }

    // ---------------------------------------------------------------- phone

    @Test
    void phoneSignInCreatesTheAccountOnFirstUseAndFindsItAfterwards() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        String code = TestIdentity.lastCode(phone.e164());
        assertThat(code).hasSize(6).containsOnlyDigits();

        // the reader may type the number differently and use Persian digits for the code
        String persianCode = code.chars().mapToObj(c -> String.valueOf((char) ('۰' + (c - '0')))).reduce("", String::concat);
        JsonNode first = read(verify(phone.e164(), persianCode).andExpect(status().isOk())
                .andExpect(jsonPath("$.accessToken").isString()).andExpect(jsonPath("$.refreshToken").isString()).andReturn());
        String userId = first.get("user").get("id").asText();
        assertThat(first.get("user").get("username")).isNotNull();

        Session s = new Session(java.util.UUID.fromString(userId), "", first.get("accessToken").asText(), first.get("refreshToken").asText());
        mvc.perform(authed(get("/v1/me"), s)).andExpect(status().isOk()).andExpect(jsonPath("$.id").value(userId));

        skipCooldown(phone.e164());
        requestCode(phone.e164()).andExpect(status().isNoContent());
        verify(phone.local(), TestIdentity.lastCode(phone.e164())).andExpect(status().isOk())
                .andExpect(jsonPath("$.user.id").value(userId));
    }

    @Test
    void aCodeWorksOnceOnly() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        String code = TestIdentity.lastCode(phone.e164());
        verify(phone.local(), code).andExpect(status().isOk());
        verify(phone.local(), code).andExpect(status().isUnauthorized()).andExpect(jsonPath("$.code").value("INVALID_CODE"));
    }

    @Test
    void askingAgainTooSoonIsRefused() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        requestCode(phone.local()).andExpect(status().isTooManyRequests()).andExpect(jsonPath("$.code").value("OTP_TOO_SOON"));
    }

    @Test
    void dailyLimitStopsSmsBombing() throws Exception {
        Phone phone = newPhone();
        for (int i = 0; i < 10; i++) {
            jdbc.update("insert into otp_challenges (id, phone, code_hash, created_at, expires_at, attempts) "
                    + "values (gen_random_uuid(), ?, 'x', now() - interval '2 hours', now() - interval '2 hours', 0)", phone.e164());
        }
        requestCode(phone.local()).andExpect(status().isTooManyRequests()).andExpect(jsonPath("$.code").value("OTP_DAILY_LIMIT"));
    }

    @Test
    void guessingIsStoppedAfterAFewAttempts() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        String code = TestIdentity.lastCode(phone.e164());
        String wrong = code.equals("111111") ? "222222" : "111111";
        for (int i = 0; i < 5; i++) {
            verify(phone.local(), wrong).andExpect(status().isUnauthorized()).andExpect(jsonPath("$.code").value("INVALID_CODE"));
        }
        verify(phone.local(), wrong).andExpect(status().isTooManyRequests()).andExpect(jsonPath("$.code").value("OTP_TOO_MANY_ATTEMPTS"));
        // the burned code cannot be used any more, not even the right one
        verify(phone.local(), code).andExpect(status().isUnauthorized());
    }

    @Test
    void anExpiredCodeIsRejected() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        jdbc.update("update otp_challenges set expires_at = now() - interval '1 second' where phone = ?", phone.e164());
        verify(phone.local(), TestIdentity.lastCode(phone.e164())).andExpect(status().isUnauthorized());
    }

    @Test
    void invalidNumbersAndCodesAreRejectedWithoutTouchingTheGateway() throws Exception {
        requestCode("12345").andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("INVALID_PHONE"));
        requestCode("not a number").andExpect(status().isUnprocessableEntity());
        verify("09123456789", "abc").andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("VALIDATION_FAILED"));
    }

    @Test
    void anUndeliveredCodeDoesNotStartTheCooldown() throws Exception {
        Phone phone = newPhone();
        TestIdentity.smsDown = true;
        requestCode(phone.local()).andExpect(status().isBadGateway()).andExpect(jsonPath("$.code").value("SMS_UNAVAILABLE"));
        TestIdentity.smsDown = false;
        requestCode(phone.local()).andExpect(status().isNoContent());
    }

    @Test
    void storedCodesAreHashed() throws Exception {
        Phone phone = newPhone();
        requestCode(phone.local()).andExpect(status().isNoContent());
        String stored = jdbc.queryForObject("select code_hash from otp_challenges where phone = ?", String.class, phone.e164());
        assertThat(stored).hasSize(64).doesNotContain(TestIdentity.lastCode(phone.e164()));
    }

    // ---------------------------------------------------------------- OpenID Connect

    private ResultActions oidc(String provider, String token, String nonce) throws Exception {
        Map<String, String> body = nonce == null ? Map.of("provider", provider, "idToken", token)
                : Map.of("provider", provider, "idToken", token, "nonce", nonce);
        return mvc.perform(post("/v1/auth/oidc").contentType(MediaType.APPLICATION_JSON).content(json.writeValueAsString(body)));
    }

    @Test
    void oidcCreatesAnAccountAndRecognisesItNextTime() throws Exception {
        String sub = unique("sub");
        String email = unique("oidc") + "@example.com";
        String token = TestIdentity.idToken(sub, email, true, "test-client", Map.of("name", "Reader One"));
        JsonNode first = read(oidc("testidp", token, null).andExpect(status().isOk()).andExpect(jsonPath("$.accessToken").isString()).andReturn());
        JsonNode second = read(oidc("testidp", TestIdentity.idToken(sub, email, true, "test-client", Map.of()), null)
                .andExpect(status().isOk()).andReturn());
        assertThat(second.get("user").get("id").asText()).isEqualTo(first.get("user").get("id").asText());
        assertThat(first.get("user").get("displayName").asText()).isEqualTo("Reader One");
    }

    @Test
    void oidcJoinsAnExistingAccountByVerifiedEmailOnly() throws Exception {
        Session existing = register();
        String viaVerified = read(oidc("testidp", TestIdentity.idToken(unique("s"), existing.email(), true, "test-client", Map.of()), null)
                .andExpect(status().isOk()).andReturn()).get("user").get("id").asText();
        assertThat(viaVerified).isEqualTo(existing.userId().toString());

        // an e-mail the provider did not verify must never take over somebody's account
        Session victim = register();
        String viaUnverified = read(oidc("testidp", TestIdentity.idToken(unique("s"), victim.email(), false, "test-client", Map.of()), null)
                .andExpect(status().isOk()).andReturn()).get("user").get("id").asText();
        assertThat(viaUnverified).isNotEqualTo(victim.userId().toString());
    }

    @Test
    void oidcWorksWithoutAnEmailClaim() throws Exception {
        oidc("testidp", TestIdentity.idToken(unique("s"), null, false, "test-client", Map.of()), null).andExpect(status().isOk());
    }

    @Test
    void oidcRejectsBadTokens() throws Exception {
        String good = TestIdentity.idToken(unique("s"), null, false, "test-client", Map.of("nonce", "n-1"));
        oidc("testidp", TestIdentity.idToken(unique("s"), null, false, "someone-elses-app", Map.of()), null)
                .andExpect(status().isUnauthorized()).andExpect(jsonPath("$.code").value("INVALID_ID_TOKEN"));
        oidc("testidp", TestIdentity.idToken(unique("s"), null, false, "test-client", Map.of("iss", "https://evil.example")), null)
                .andExpect(status().isUnauthorized());
        oidc("testidp", TestIdentity.idToken(unique("s"), null, false, "test-client", Map.of("exp", java.util.Date.from(java.time.Instant.now().minusSeconds(3600)))), null)
                .andExpect(status().isUnauthorized());
        oidc("testidp", good.substring(0, good.length() - 4) + "AAAA", null).andExpect(status().isUnauthorized());
        oidc("testidp", "not.a.jwt", null).andExpect(status().isUnauthorized());
        oidc("testidp", good, "other-nonce").andExpect(status().isUnauthorized());
        oidc("testidp", good, "n-1").andExpect(status().isOk());
    }

    @Test
    void oidcRejectsUnknownProviders() throws Exception {
        oidc("nope", TestIdentity.idToken("s", null, false, "test-client", Map.of()), null)
                .andExpect(status().isNotFound()).andExpect(jsonPath("$.code").value("UNKNOWN_PROVIDER"));
    }

    // ---------------------------------------------------------------- config

    @Test
    void configIsPublicAndSaysLoginIsOptionalByDefault() throws Exception {
        mvc.perform(get("/v1/config")).andExpect(status().isOk())
                .andExpect(jsonPath("$.loginRequired").value(false))
                .andExpect(jsonPath("$.loginMethods.phone").value(true))
                .andExpect(jsonPath("$.loginMethods.password").value(true))
                .andExpect(jsonPath("$.loginMethods.oidc").value(true))
                .andExpect(jsonPath("$.oidcProviders[0].id").value("testidp"))
                .andExpect(jsonPath("$.oidcProviders[0].clientId").value("test-client"))
                .andExpect(jsonPath("$.oidcProviders[0].scopes[0]").value("openid"));
    }

    // ---------------------------------------------------------------- free books without an account

    @Test
    void freeBooksAreOpenToAnonymousReadersButNothingElseIs() throws Exception {
        Session admin = registerAdmin();
        byte[] pdf = samplePdf(2048);
        String free = publishedBook(admin, unique("Free"), 0, pdf, 1).get("id").asText();
        String paid = publishedBook(admin, unique("Paid"), 5000, samplePdf(2048), 0).get("id").asText();
        String draft = adminCreateBook(admin, unique("Draft"), 0).get("id").asText();
        adminUploadPdf(admin, draft, samplePdf(1024));

        mvc.perform(get("/v1/books/" + free + "/content")).andExpect(status().isOk());
        mvc.perform(get("/v1/books/" + free + "/audio")).andExpect(status().isOk()).andExpect(jsonPath("$.progress").doesNotExist());
        String stream = read(mvc.perform(get("/v1/books/" + free + "/audio")).andReturn()).get("tracks").get(0).get("streamUrl").asText();
        mvc.perform(get(java.net.URI.create(stream).getPath())).andExpect(status().isOk());

        mvc.perform(get("/v1/books/" + paid + "/content")).andExpect(status().isUnauthorized());
        mvc.perform(get("/v1/books/" + draft + "/content")).andExpect(status().isNotFound());
        mvc.perform(get("/v1/books/" + free + "/audio/progress")).andExpect(status().isUnauthorized());

        Session reader = register();
        mvc.perform(authed(get("/v1/books/" + paid + "/content"), reader)).andExpect(status().isForbidden());
        mvc.perform(authed(get("/v1/books/" + free + "/content"), reader)).andExpect(status().isOk());
    }
}
