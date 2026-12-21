package com.example.temporal.operations;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.http.MediaType;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Map;

import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.*;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class TranslateTitleOperationTest {
    @Test
    void sendsOnlySourceTitleAndSubmitsPersianReceipt(@TempDir Path temp) throws Exception {
        var builder = RestClient.builder().baseUrl("https://test.example");
        var server = MockRestServiceServer.bindTo(builder).build();
        var client = builder.build();
        var book = new Book("id", "The Sea", "Author", Map.of("en", "The Sea"), List.of("en"), 3, 0);
        var task = new Task("lease", "STANDARDIZE", null, null, true, List.of("TRANSLATE_TITLE"),
                3, null, "en", "en", "en", true, List.of(), new ObjectMapper().readTree(
                "{\"standardVersions\":{\"TRANSLATE_TITLE\":1}}"), null, book);
        server.expect(requestTo("https://test.example/chat/completions"))
                .andExpect(jsonPath("$.model").value("gpt-6-luna"))
                .andExpect(jsonPath("$.messages[1].content").value("The Sea"))
                .andRespond(withSuccess("""
                        {"choices":[{"finish_reason":"stop","message":{"content":"دریا"}}]}
                        """, MediaType.APPLICATION_JSON));
        server.expect(requestTo("https://test.example/book/studio-stage-results"))
                .andExpect(jsonPath("$.language").value("fa"))
                .andExpect(jsonPath("$.version").value(1))
                .andExpect(jsonPath("$.metadata.titles.fa").value("دریا"))
                .andExpect(jsonPath("$.model").value("gpt-6-luna"))
                .andExpect(jsonPath("$.algorithm").value("varagh-standard-translate-title-v1"))
                .andRespond(withSuccess());
        var context = new ProductionContext(task, temp, "fa", client, "/book", null,
                new com.example.temporal.services.ModelRouter.Target("openai", "gpt-6-luna", client, null), null, false, file -> {}, null);
        new TranslateTitleOperation(context).process();
        server.verify();
        assertTrue(Files.readString(temp.resolve("titles.json")).contains("دریا"));
    }
}
