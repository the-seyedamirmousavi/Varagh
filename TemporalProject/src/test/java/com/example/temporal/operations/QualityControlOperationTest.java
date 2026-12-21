package com.example.temporal.operations;

import com.example.temporal.models.Task;
import com.example.temporal.services.ModelRouter;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.http.MediaType;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;

import java.io.UncheckedIOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Map;

import static org.junit.jupiter.api.Assertions.*;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.*;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class QualityControlOperationTest {
    @TempDir Path temp;
    final RestClient.Builder builder = RestClient.builder().baseUrl("https://mock.example");
    final MockRestServiceServer server = MockRestServiceServer.bindTo(builder).build();
    final RestClient client = builder.build();
    final Task task = new Task("task","LOCAL_PREVIEW",null,null,false,
            List.of("TRANSLATE","QUALITY_CONTROL","BUILD_FINAL_BOOK"),4,null,
            "en","fa","en",false,List.of(),null,null,null);

    private ProductionContext context(String model) {
        return new ProductionContext(task,temp,"fa",null,null,null,
                new ModelRouter.Target("mock",model,client,null),null,true,file->{},null);
    }

    private void answer(String model, String reply) throws Exception {
        String data = new ObjectMapper().writeValueAsString(Map.of("choices",List.of(Map.of(
                "finish_reason","stop","message",Map.of("content",reply)))));
        server.expect(requestTo("https://mock.example/chat/completions"))
                .andExpect(jsonPath("$.model").value(model))
                .andRespond(withSuccess(data, MediaType.APPLICATION_JSON));
    }

    private void check() {
        new QualityControlOperation(context("reviewer"), () -> fail("unexpected translation")).process();
    }

    @Test void onlyFlaggedSectionsAreRewrittenAndVerified() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"Water. ".repeat(600)+"\n\n"+"Blue. ".repeat(100));
        answer("translator","{\"policy\":\"plain\",\"entries\":[]}");
        answer("translator","آب");
        answer("translator","قرمز");
        answer("reviewer","{\"issues\":[]}");
        answer("reviewer","{\"issues\":[\"Blue was translated as red\"]}");
        answer("reviewer","آبی");
        answer("reviewer","{\"issues\":[]}");
        var old=TranslationEngine.current;
        try {
            new TranslationEngine(new org.springframework.mock.env.MockEnvironment()
                    .withProperty("worker.translation.concurrency","1")
                    .withProperty("worker.translation.max-input-tokens","2500")
                    .withProperty("worker.translation.analysis-samples","1")).activate();
            new TranslateOperation(context("translator")).process();
        } finally { TranslationEngine.current=old; }
        String draft = Files.readString(temp.resolve("translation.txt"));
        check();
        assertEquals(draft.replace("قرمز","آبی"),Files.readString(temp.resolve("reviewed.txt")));
        assertEquals(draft,Files.readString(temp.resolve("translation.txt")));
        server.verify();
    }

    @Test void passingReviewDoesNotCallRepairModel() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"Sea");
        Files.writeString(temp.resolve("translation.txt"),"دریا");
        answer("reviewer","{\"issues\":[]}");
        check();
        assertEquals("دریا",Files.readString(temp.resolve("reviewed.txt")));
        server.verify();
    }

    @Test void unresolvedFindingsBlockFinalText() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"Blue");
        Files.writeString(temp.resolve("translation.txt"),"قرمز");
        answer("reviewer","{\"issues\":[\"incorrect\"]}");
        answer("reviewer","سبز");
        answer("reviewer","{\"issues\":[\"still incorrect\"]}");
        answer("reviewer","سبز");
        answer("reviewer","{\"issues\":[\"still incorrect\"]}");
        answer("reviewer","{\"faithful\":false,\"blocking\":[\"wrong color\"],\"advisory\":[]}");
        assertThrows(UncheckedIOException.class,this::check);
        assertFalse(Files.exists(temp.resolve("reviewed.txt")));
        server.verify();
    }

    @Test void secondPassReceivesUpdatedFindingsAndVerifiesAgain() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"Blue");
        Files.writeString(temp.resolve("translation.txt"),"قرمز");
        answer("reviewer","{\"issues\":[\"incorrect\"]}");
        answer("reviewer","سبز");
        answer("reviewer","{\"issues\":[\"green instead of blue\"]}");
        answer("reviewer","آبی");
        answer("reviewer","{\"issues\":[]}");
        check();
        assertEquals("آبی",Files.readString(temp.resolve("reviewed.txt")));
        server.verify();
    }

    @Test void staleReviewCannotOverwriteChangedText() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"Sea");
        Files.writeString(temp.resolve("translation.txt"),"دریا");
        answer("reviewer","{\"issues\":[]}");
        check();
        Files.writeString(temp.resolve("translation.txt"),"تغییر");
        answer("reviewer","{\"issues\":[\"wrong meaning\"]}");
        answer("reviewer","دریا");
        answer("reviewer","{\"issues\":[]}");
        check();
        assertEquals("دریا",Files.readString(temp.resolve("reviewed.txt")));
        server.verify();
    }

    @Test void quijoteCorrectionReachesPersianLayout() throws Exception {
        Files.writeString(temp.resolve("source.txt"),"¡Vuélvase, desdichado del padre que me engendró!");
        Files.writeString(temp.resolve("translation.txt"),"برگردید، پدر بیچاره‌ام!");
        answer("reviewer","{\"issues\":[\"The speaker is not addressing his father.\"]}");
        answer("reviewer","برگردید! ای وای بر پدری که مرا به دنیا آورد!");
        answer("reviewer","{\"issues\":[]}");
        check();
        var html=BookLayout.persian(temp,"دن‌کیشوت","سروانتس","es","۱",
                Files.readString(temp.resolve("reviewed.txt")),false,false);
        assertTrue(html.contains("ای وای بر پدری"));
        assertFalse(html.contains("پدر بیچاره‌ام"));
        if (System.getProperty("sample.browser") != null) {
            var out = Path.of("target/quijote-preview");
            Files.createDirectories(out);
            Files.copy(temp.resolve("reviewed.txt"),out.resolve("reviewed.txt"),java.nio.file.StandardCopyOption.REPLACE_EXISTING);
            Files.copy(Path.of(System.getProperty("sample.cover")),out.resolve("cover.jpg"),java.nio.file.StandardCopyOption.REPLACE_EXISTING);
            Files.writeString(out.resolve("colophon.json"),"{}");
            Files.writeString(out.resolve("display.json"),"{\"title\":\"دن‌کیشوت\",\"author\":\"سروانتس\"}");
            var preview = new ProductionContext(task,out,"fa",null,null,null,context("reviewer").target(),
                    System.getProperty("sample.browser"),true,file->{},null);
            new BuildFinalBookOperation(preview, () -> fail("unexpected translation")).process();
            assertTrue(Files.size(out.resolve("book.pdf")) > 1000);
            assertTrue(Files.readString(out.resolve("book.html")).contains("ای وای بر پدری"));
        }
        server.verify();
    }

    @Test void parallelTranslationKeepsOrderAndReusesCache() throws Exception {
        String text="First paragraph. ".repeat(120)+"\n\n"+"Second paragraph. ".repeat(100);
        Files.writeString(temp.resolve("source.txt"),text);
        var ready=new java.util.concurrent.CountDownLatch(1);
        var json=new ObjectMapper();
        answer("translator","{\"policy\":\"plain\",\"entries\":[]}");
        server.expect(org.springframework.test.web.client.ExpectedCount.times(2),requestTo("https://mock.example/chat/completions"))
                .andRespond(req->{
                    var body=((org.springframework.mock.http.client.MockClientHttpRequest)req).getBodyAsString();
                    var user=json.readTree(body).at("/messages/1/content").asText();
                    boolean first=json.readTree(user).path("current_source").asText().startsWith("First");
                    if(first) {
                        try { assertTrue(ready.await(3,java.util.concurrent.TimeUnit.SECONDS)); }
                        catch(InterruptedException e){ throw new java.io.IOException(e); }
                    } else ready.countDown();
                    String data=json.writeValueAsString(Map.of("choices",List.of(Map.of(
                            "finish_reason","stop","message",Map.of("content",first?"one":"two")))));
                    return withSuccess(data,MediaType.APPLICATION_JSON).createResponse(req);
                });
        var old=TranslationEngine.current;
        try {
            new TranslationEngine(new org.springframework.mock.env.MockEnvironment()
                    .withProperty("worker.translation.target-input-tokens","1100")
                    .withProperty("worker.translation.max-input-tokens","1600")
                    .withProperty("worker.translation.analysis-samples","1")).activate();
            for(int i=0;i<2;i++){
                new TranslateOperation(context("translator")).process();
                assertEquals(List.of("one","two"), Files.readAllLines(temp.resolve("translation.txt")).stream()
                        .filter(line->!line.isBlank()).toList());
            }
            server.verify();
        } finally { TranslationEngine.current=old; }
    }

    @Test void unicodeCoverageAndStableRanges() {
        var planner=new ChunkPlanner(140,200,20,10,8192,2.5);
        String s=("فصل اول\r\n\r\n👩‍🔬".repeat(90)+"🪐".repeat(701)+"a".repeat(2000)).repeat(10);
        var archive=new ArchivedTranslation(s,"");
        var plan=planner.plan(s,archive,800);
        assertEquals(plan,planner.plan(s,archive,800));
        var rebuilt=new StringBuilder();
        for(var part:plan){
            assertEquals(rebuilt.length(),part.start());
            assertFalse(Character.isLowSurrogate(s.charAt(part.start())));
            String slice=s.substring(part.start(),part.end());
            assertTrue(ChunkPlanner.tokens(slice)<=200);
            assertEquals(part.sourceHash(),ChunkPlanner.hash(slice));
            rebuilt.append(slice);
        }
        assertEquals(s,rebuilt.toString());
    }

    @Test void truncatedResponseIsSplitAndRetainsBothRanges() throws Exception {
        String source="This is a full sentence. ".repeat(20);
        Files.writeString(temp.resolve("source.txt"),source);
        answer("translator","{\"policy\":\"plain\",\"entries\":[]}");
        server.expect(requestTo("https://mock.example/chat/completions"))
                .andRespond(withSuccess("{\"choices\":[{\"finish_reason\":\"length\"}]}",MediaType.APPLICATION_JSON));
        answer("translator","first");
        answer("translator","second");
        new TranslateOperation(context("translator")).process();
        var index=QualityControlOperation.JSON.readValue(temp.resolve("segments.json").toFile(),QualityControlOperation.Index.class);
        assertEquals(2,index.boundaries().size());
        assertEquals(source.length(),index.boundaries().getLast().sourceEnd());
        assertEquals(Files.readString(temp.resolve("translation.txt")).length(),index.boundaries().getLast().translationEnd());
        server.verify();
    }

    @Test void congestionRecoversGradually() {
        var gate=new TranslationEngine.Gate(4);
        gate.congested();
        assertEquals(2,gate.availablePermits());
        for(int i=0;i<10;i++) gate.success();
        assertEquals(3,gate.availablePermits());
    }
}
