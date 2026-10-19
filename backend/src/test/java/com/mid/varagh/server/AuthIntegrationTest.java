package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.web.servlet.MvcResult;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

class AuthIntegrationTest extends IntegrationTest {

    @Test
    void registerLoginAndProfile() throws Exception {
        Session s = register();
        mvc.perform(authed(get("/v1/me"), s)).andExpect(status().isOk())
                .andExpect(jsonPath("$.id").value(s.userId().toString()))
                .andExpect(jsonPath("$.passwordHash").doesNotExist())
                .andExpect(jsonPath("$.password").doesNotExist());

        mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"" + s.email() + "\",\"password\":\"correct horse battery\"}"))
                .andExpect(status().isOk()).andExpect(jsonPath("$.accessToken").isString());
    }

    @Test
    void wrongPasswordAndUnknownEmailAreIndistinguishable() throws Exception {
        Session s = register();
        MvcResult wrong = mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"" + s.email() + "\",\"password\":\"not the password\"}"))
                .andExpect(status().isUnauthorized()).andReturn();
        MvcResult unknown = mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"email\":\"nobody@example.com\",\"password\":\"not the password\"}"))
                .andExpect(status().isUnauthorized()).andReturn();
        assertThat(wrong.getResponse().getContentAsString()).isEqualTo(unknown.getResponse().getContentAsString());
    }

    @Test
    void duplicateEmailAndInvalidInputAreRejected() throws Exception {
        Session s = register();
        mvc.perform(post("/v1/auth/register").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"username\":\"someoneelse\",\"email\":\"" + s.email().toUpperCase() + "\",\"password\":\"correct horse battery\"}"))
                .andExpect(status().isConflict()).andExpect(jsonPath("$.code").value("EMAIL_TAKEN"));
        mvc.perform(post("/v1/auth/register").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"username\":\"Bad Name!\",\"email\":\"x@example.com\",\"password\":\"short\"}"))
                .andExpect(status().isUnprocessableEntity()).andExpect(jsonPath("$.code").value("VALIDATION_FAILED"));
    }

    @Test
    void protectedEndpointsRequireAToken() throws Exception {
        mvc.perform(get("/v1/me")).andExpect(status().isUnauthorized()).andExpect(jsonPath("$.code").value("UNAUTHORIZED"));
        mvc.perform(get("/v1/me").header("Authorization", "Bearer garbage")).andExpect(status().isUnauthorized());
    }

    @Test
    void refreshRotatesAndReuseRevokesTheSession() throws Exception {
        Session s = register();
        MvcResult first = mvc.perform(post("/v1/auth/refresh").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"refreshToken\":\"" + s.refreshToken() + "\"}"))
                .andExpect(status().isOk()).andReturn();
        JsonNode rotated = read(first);
        String newRefresh = rotated.get("refreshToken").asText();
        assertThat(newRefresh).isNotEqualTo(s.refreshToken());

        // Replaying the old token is treated as theft: it fails and kills the whole family...
        mvc.perform(post("/v1/auth/refresh").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"refreshToken\":\"" + s.refreshToken() + "\"}"))
                .andExpect(status().isUnauthorized());
        // ...including the legitimate, newer token.
        mvc.perform(post("/v1/auth/refresh").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"refreshToken\":\"" + newRefresh + "\"}"))
                .andExpect(status().isUnauthorized());
    }

    @Test
    void logoutRevokesRefreshToken() throws Exception {
        Session s = register();
        mvc.perform(post("/v1/auth/logout").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"refreshToken\":\"" + s.refreshToken() + "\"}"))
                .andExpect(status().isNoContent());
        mvc.perform(post("/v1/auth/refresh").contentType(MediaType.APPLICATION_JSON)
                        .content("{\"refreshToken\":\"" + s.refreshToken() + "\"}"))
                .andExpect(status().isUnauthorized());
    }

    @Test
    void adminEndpointsAreForbiddenToOrdinaryUsers() throws Exception {
        Session user = register();
        mvc.perform(authed(get("/v1/admin/books"), user)).andExpect(status().isForbidden());
        mvc.perform(get("/v1/admin/books")).andExpect(status().isUnauthorized());
    }
}
