package com.example.temporal.services;

import com.example.temporal.models.Task;
import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.web.client.RestClient;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.http.MediaType;

import java.nio.file.Path;
import java.util.concurrent.atomic.AtomicInteger;
import static org.junit.jupiter.api.Assertions.*;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class TextBatchTest {
    @Test void descriptionRetryIsBoundedAndPreservesPositions() throws Exception {
        var input = JSON.createArrayNode();
        for (int i = 0; i < 20; i++) input.addObject().put("n",i+1).put("title","کتاب " + i);
        var calls = new AtomicInteger();
        var values = new String[20];
        TextBatch.retryDescriptions(input, values, small -> {
            var rows = JSON.readTree(small);
            assertEquals(10,rows.size());
            assertEquals(1,rows.get(0).get("n").asInt());
            if (calls.incrementAndGet() == 1) throw new java.io.IOException("bad output");
            var reply = JSON.createObjectNode();
            reply.putArray("results").addObject().put("n",1).put("text","داستان سفر یک خانواده در دل دریا و ماجراهای آن‌ها.");
            return reply;
        });
        assertEquals(2,calls.get());
        assertNull(values[0]);
        assertNotNull(values[10]);
        assertNull(values[11]);
    }
    private static final ObjectMapper JSON = new ObjectMapper();

    @Test void authorBylineExcludesDatesAndLatinText() {
        assertTrue(TextBatch.validAuthor("فرانسیس هاجسون برنت"));
        assertFalse(TextBatch.validAuthor("فرانسیس هاجسون برنت، ۱۸۴۹-۱۹۲۴"));
        assertFalse(TextBatch.validAuthor("Burnett, Frances Hodgson, 1849-1924"));
    }

    @Test void refusesMissingDuplicateAndWrongLanguage() throws Exception {
        var reply = JSON.readTree("""
                {"results":[{"n":1,"text":"دریا"},{"n":2,"text":"متن"},{"n":2,"text":"تکرار"},
                {"n":3,"text":"Book"},{"n":5,"text":"خارج"}]}
                """);
        assertArrayEquals(new String[]{"دریا",null,null,null}, TextBatch.parse(reply,4,true));
    }

    @Test void fiveHundredBooksUseThirtyFiveCallsAndResumeWithoutRegeneration(@TempDir Path dir) throws Exception {
        var builder = RestClient.builder();
        var server = MockRestServiceServer.bindTo(builder).build();
        var reply = JSON.createObjectNode();
        var rows = reply.putArray("results");
        for (int n=1;n<=50;n++) rows.addObject().put("n",n).put("text","دریا");
        var response = JSON.createObjectNode();
        response.putArray("choices").addObject().put("finish_reason","stop").putObject("message").put("content",reply.toString());
        server.expect(org.springframework.test.web.client.ExpectedCount.times(10), request -> {})
                .andRespond(withSuccess(response.toString(), MediaType.APPLICATION_JSON));
        rows.removeAll();
        for (int n=1;n<=20;n++) rows.addObject().put("n",n).put("text","داستان سفر یک خانواده در دل دریا و ماجراهای آن‌ها.");
        ((com.fasterxml.jackson.databind.node.ObjectNode)response.at("/choices/0/message")).put("content",reply.toString());
        server.expect(org.springframework.test.web.client.ExpectedCount.times(25), request -> {})
                .andRespond(withSuccess(response.toString(), MediaType.APPLICATION_JSON));
        var api = builder.build();
        var models = new ModelRouter(dir.resolve("settings.json").toString(),"codex","","","","") {
            @Override public Target plan(String stage) { return new Target("local","test",api,null); }
        };
        var calls = new AtomicInteger();
        var receiver = new TaskReceiver(RestClient.builder(),new TaskQueue(),
                "http://localhost","test",10,"http://localhost",false,false,false) {
            @Override JsonNode submitBatch(Object body) {
                var items = ((JsonNode) body).path("items");
                assertEquals(1, ((JsonNode) body).at("/models/TRANSLATE_TITLE/version").asInt());
                assertEquals("fa", ((JsonNode) body).at("/models/WRITE_STORE_DESCRIPTION/language").asText());
                assertEquals(500,items.size());
                assertEquals("دریا",items.path("499").path("TRANSLATE_TITLE").asText());
                assertTrue(items.path("499").path("WRITE_STORE_DESCRIPTION").asText().startsWith("داستان"));
                calls.incrementAndGet();
                return JSON.createObjectNode().put("completed",500).put("failed",0);
            }
        };
        var data = JSON.readTree("""
                {"id":"lease","commandId":"command","type":"TEXT_BATCH","targetLanguage":"fa","stages":["TRANSLATE_TITLE","WRITE_STORE_DESCRIPTION"],
                "book":{"id":"b3d8947a-7713-415c-8a7a-e6dfde84642f"},"metadataContext":{"items":[]}}
                """);
        var list = (com.fasterxml.jackson.databind.node.ArrayNode) data.at("/metadataContext/items");
        for (int i=0;i<500;i++) list.addObject().put("id",""+i).put("title","The Sea").putArray("stages").add("TRANSLATE_TITLE").add("WRITE_STORE_DESCRIPTION");
        var task = JSON.treeToValue(data,Task.class);
        for (int i=0;i<2;i++) {
            var batch = new TextBatch(task,receiver,models,dir.resolve("batch.json"));
            for (var stage : task.stages()) batch.operation(stage).process();
        }
        server.verify();
        assertEquals(2,calls.get());
    }
}
