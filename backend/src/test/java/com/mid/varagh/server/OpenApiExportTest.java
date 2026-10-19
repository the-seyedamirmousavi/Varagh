package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import org.junit.jupiter.api.Test;

import java.nio.file.Files;
import java.nio.file.Path;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Keeps the generated OpenAPI document honest and exports it to target/openapi.json. */
class OpenApiExportTest extends IntegrationTest {

    @Test
    void theApiDocumentCoversTheWholeSurface() throws Exception {
        String raw = mvc.perform(get("/v3/api-docs")).andExpect(status().isOk()).andReturn().getResponse()
                .getContentAsString();
        JsonNode spec = json.readTree(raw);
        JsonNode paths = spec.get("paths");
        for (String expected : new String[]{
                "/v1/auth/login", "/v1/auth/register", "/v1/auth/refresh", "/v1/auth/logout",
                "/v1/books", "/v1/books/{id}", "/v1/books/featured", "/v1/books/recent", "/v1/books/{id}/access",
                "/v1/books/{id}/content", "/v1/books/{id}/audio", "/v1/books/{id}/audio/tracks/{trackId}/stream",
                "/v1/books/{id}/audio/progress", "/v1/me/purchases", "/v1/me/orders", "/v1/me/listening",
                "/v1/orders", "/v1/orders/{id}", "/v1/orders/{id}/payments", "/v1/payments/callback/{provider}",
                "/v1/payments/webhooks/{provider}", "/v1/admin/books", "/v1/admin/books/{id}/content",
                "/v1/admin/books/{id}/audio/tracks", "/v1/admin/orders/{id}/refund", "/v1/library", "/v1/feed"}) {
            assertThat(paths.has(expected)).as("documented: " + expected).isTrue();
        }
        assertThat(spec.at("/components/securitySchemes/bearerAuth/scheme").asText()).isEqualTo("bearer");
        assertThat(raw).as("the sandbox gateway pages are not part of the public contract").doesNotContain("/payments/sandbox");

        Path out = Path.of("target", "openapi.json");
        Files.createDirectories(out.getParent());
        Files.writeString(out, json.writerWithDefaultPrettyPrinter().writeValueAsString(spec));
    }
}
