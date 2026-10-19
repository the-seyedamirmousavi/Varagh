package com.mid.varagh.server;

import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.context.TestPropertySource;

import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** The same server with the switches turned the other way: login mandatory, other methods off. */
@TestPropertySource(properties = {
        "varagh.auth.login-required=true",
        "varagh.auth.phone-login-enabled=false",
        "varagh.auth.oidc-login-enabled=false",
        "varagh.auth.password-login-enabled=false"
})
class LoginRequiredIntegrationTest extends IntegrationTest {

    @Test
    void freeBooksNeedAnAccountWhenLoginIsRequired() throws Exception {
        Session admin = registerAdminDirect();
        String free = publishedBook(admin, unique("Free"), 0, samplePdf(1024), 0).get("id").asText();
        mvc.perform(get("/v1/books/" + free + "/content")).andExpect(status().isUnauthorized());
        mvc.perform(authed(get("/v1/books/" + free + "/content"), admin)).andExpect(status().isOk());
    }

    @Test
    void disabledMethodsAnswerNotFoundAndAreAbsentFromTheConfig() throws Exception {
        mvc.perform(get("/v1/config")).andExpect(status().isOk())
                .andExpect(jsonPath("$.loginRequired").value(true))
                .andExpect(jsonPath("$.loginMethods.phone").value(false))
                .andExpect(jsonPath("$.loginMethods.oidc").value(false))
                .andExpect(jsonPath("$.loginMethods.password").value(false))
                .andExpect(jsonPath("$.oidcProviders").isEmpty());
        mvc.perform(post("/v1/auth/phone/request").contentType(MediaType.APPLICATION_JSON).content("{\"phone\":\"09123456789\"}"))
                .andExpect(status().isNotFound()).andExpect(jsonPath("$.code").value("LOGIN_METHOD_DISABLED"));
        mvc.perform(post("/v1/auth/oidc").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"provider\":\"testidp\",\"idToken\":\"x.y.z\"}"))
                .andExpect(status().isNotFound()).andExpect(jsonPath("$.code").value("LOGIN_METHOD_DISABLED"));
        mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"a@example.com\",\"password\":\"whatever123\"}"))
                .andExpect(status().isNotFound()).andExpect(jsonPath("$.code").value("LOGIN_METHOD_DISABLED"));
    }

    /**
     * With password sign-in switched off the register/login endpoints are closed, so the admin is
     * created in the database and given a token through the same service the endpoints use.
     */
    private Session registerAdminDirect() {
        var now = java.time.Instant.now();
        var admin = new com.mid.varagh.server.user.User();
        String name = unique("a").toLowerCase();
        admin.setEmail(name + "@example.com");
        admin.setUsername(name);
        admin.setRoles(java.util.EnumSet.of(com.mid.varagh.server.user.Role.USER, com.mid.varagh.server.user.Role.ADMIN));
        admin.setCreatedAt(now);
        admin.setUpdatedAt(now);
        users.saveAndFlush(admin);
        var response = authService.issueFor(admin, "test");
        return new Session(admin.getId(), admin.getEmail(), response.accessToken(), response.refreshToken());
    }

    @org.springframework.beans.factory.annotation.Autowired
    private com.mid.varagh.server.user.AuthService authService;
}
