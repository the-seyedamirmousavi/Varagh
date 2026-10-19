package com.mid.varagh.server;

import org.junit.jupiter.api.Test;
import org.springframework.http.MediaType;
import org.springframework.test.context.TestPropertySource;

import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.header;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

@TestPropertySource(properties = {
        "varagh.security.rate-limit.auth-per-minute=3",
        "varagh.security.rate-limit.callback-per-minute=2"})
class RateLimitIntegrationTest extends IntegrationTest {

    @Test
    void credentialEndpointsAreThrottledPerClient() throws Exception {
        String body = "{\"email\":\"nobody@example.com\",\"password\":\"wrong password\"}";
        for (int i = 0; i < 3; i++) {
            mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON).content(body))
                    .andExpect(status().isUnauthorized());
        }
        mvc.perform(post("/v1/auth/login").contentType(MediaType.APPLICATION_JSON).content(body))
                .andExpect(status().isTooManyRequests()).andExpect(header().string("Retry-After", "60"))
                .andExpect(jsonPath("$.code").value("RATE_LIMITED"));
        // The same budget covers registration and refresh from this client.
        mvc.perform(post("/v1/auth/refresh").contentType(MediaType.APPLICATION_JSON).content("{\"refreshToken\":\"x\"}"))
                .andExpect(status().isTooManyRequests());
    }

    @Test
    void gatewayCallbacksAreThrottledToo() throws Exception {
        for (int i = 0; i < 2; i++) {
            mvc.perform(org.springframework.test.web.servlet.request.MockMvcRequestBuilders
                    .get("/v1/payments/callback/sandbox").param("ref", "SBX-none")).andExpect(status().isOk());
        }
        mvc.perform(org.springframework.test.web.servlet.request.MockMvcRequestBuilders
                .get("/v1/payments/callback/sandbox").param("ref", "SBX-none")).andExpect(status().isTooManyRequests());
    }
}
