package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.http.HttpMethod;
import org.springframework.http.MediaType;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;

import java.io.UncheckedIOException;
import java.nio.file.Files;
import java.nio.file.Path;

import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.method;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.requestTo;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class PublishOperationTest {
    private static final String BOOK = "https://varagh.example/v1/publish/books/book-id";

    @TempDir
    Path workspace;

    @Test
    void publishesOnlyAfterUploadingPdfCoverAndPoster() throws Exception {
        for (String file : new String[] {"book.pdf", "cover.jpg", "poster.jpg"}) {
            Files.writeString(workspace.resolve(file), "fixture");
        }
        var builder = RestClient.builder();
        var server = MockRestServiceServer.bindTo(builder).build();
        server.expect(requestTo(BOOK)).andExpect(method(HttpMethod.GET))
                .andRespond(withSuccess("{\"language\":\"fa\"}", MediaType.APPLICATION_JSON));
        for (String endpoint : new String[] {"/content", "/cover", "/posters", "/publish"}) {
            var expected = server.expect(requestTo(BOOK + endpoint)).andExpect(method(HttpMethod.POST));
            if (endpoint.equals("/posters")) expected.andExpect(request -> {
                var body = ((org.springframework.mock.http.client.MockClientHttpRequest) request).getBodyAsString();
                org.junit.jupiter.api.Assertions.assertTrue(body.contains("filename=\"poster.jpg\""));
                org.junit.jupiter.api.Assertions.assertTrue(body.toLowerCase(java.util.Locale.ROOT).contains("content-type: image/jpeg"));
            });
            expected.andRespond(withSuccess());
        }

        new PublishOperation(context(builder.build())).process();
        server.verify();
    }

    @Test
    void missingPosterPreventsPartialPublication() throws Exception {
        Files.writeString(workspace.resolve("book.pdf"), "fixture");
        Files.writeString(workspace.resolve("cover.jpg"), "fixture");
        var builder = RestClient.builder();
        var server = MockRestServiceServer.bindTo(builder).build();

        assertThrows(UncheckedIOException.class, () -> new PublishOperation(context(builder.build())).process());
        server.verify();
    }

    private ProductionContext context(RestClient backend) {
        return new ProductionContext(null, workspace, "fa", backend, BOOK, null, null, null, false, file -> {}, null);
    }
}
