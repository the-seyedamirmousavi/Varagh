package com.example.temporal.operations;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.http.MediaType;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;
import java.nio.file.*;
import java.util.*;

import static org.junit.jupiter.api.Assertions.*;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.requestTo;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class ReaderReceiptTest {
    @org.junit.jupiter.params.ParameterizedTest
    @org.junit.jupiter.params.provider.ValueSource(booleans = {true, false})
    void previousLeaseArtworkCanSupplyPdfWithoutModel(boolean standards, @TempDir Path dir) throws Exception {
        var book = new Book("book","Title","Author",Map.of(),List.of("en"),3,1063);
        var task = new Task("lease","READER_PREPARATION",null,null,false,List.of("BUILD_COVER","PUBLISH"),
                4,null,"en","fa","fa",true,null,
                standards ? QualityControlOperation.JSON.valueToTree(Map.of("standardVersions",Map.of("BUILD_COVER",1))) : null,null,book);
        var builder=RestClient.builder();
        var mock=MockRestServiceServer.bindTo(builder).build();
        String url="https://mock.example/v1/publish/books/book";
        var ctx=new ProductionContext(task,dir,"fa",builder.build(),url,null,null,null,false,null,null);
        var img=dir.resolve("original.jpg");
        javax.imageio.ImageIO.write(new java.awt.image.BufferedImage(120,180,1),"jpg",img.toFile());
        var previous=QualityControlOperation.JSON.createObjectNode()
                .put("bookId","book").put("lease","old").put("language","fa").put("stage","BUILD_COVER")
                .put("version",1).put("edition",0).put("algorithm","varagh-standard-build-cover-v1").put("signature","a".repeat(64));
        previous.putObject("files").put("cover.jpg",ctx.sha256(img));
        mock.expect(requestTo(url+"/studio-stage-results"))
                .andRespond(withSuccess("{\"signatures\":["+previous+"]}",MediaType.APPLICATION_JSON));
        mock.expect(requestTo("https://mock.example/v1/books/book/cover?language=fa"))
                .andRespond(withSuccess(Files.readAllBytes(img),MediaType.IMAGE_JPEG));
        mock.expect(requestTo(url+"/studio-stage-results")).andRespond(withSuccess(
                previous.put("lease","lease").put("edition",4).put("version",1).toString(),MediaType.APPLICATION_JSON));
        assertTrue(ctx.signed(new BuildCoverOperation(ctx),List.of("cover.jpg"),false));
        assertEquals(-1L,Files.mismatch(img,dir.resolve("cover.jpg")));
        mock.verify();
    }

    @Test void onlyAcceptMatchingServerReceipt(@TempDir Path dir) throws Exception {
        var book = new Book("book","Title","Author",Map.of(),List.of("en"),0,1063);
        var task = new Task("lease","READER_PREPARATION",null,null,false,List.of("BUILD_COLOPHON"),
                4,null,"en","fa","en",true,null,null,null,book);
        var builder = RestClient.builder();
        var mock = MockRestServiceServer.bindTo(builder).build();
        var ctx = new ProductionContext(task,dir,"fa",builder.build(),"https://mock.example",null,null,null,false,null,null);
        var op = new BuildColophonOperation(book,"fa",4,dir.resolve("colophon.json"));
        op.process();
        var files = List.of("colophon.json");
        var receipt = QualityControlOperation.JSON.createObjectNode()
                .put("bookId","book").put("lease","lease").put("language","fa").put("stage","BUILD_COLOPHON")
                .put("edition",4).put("version",2).put("algorithm","varagh-standard-build-colophon-v2")
                .put("signature","a".repeat(64));
        receipt.putObject("files").put("colophon.json",ctx.sha256(dir.resolve("colophon.json")));
        for (String body : List.of("{}",receipt.deepCopy().put("language","en").toString(),
                receipt.deepCopy().put("version",1).toString(),receipt.toString())) {
            mock.expect(requestTo("https://mock.example/studio-stage-results"))
                    .andRespond(withSuccess(body,MediaType.APPLICATION_JSON));
        }
        for(int i=0;i<3;i++) assertThrows(IllegalStateException.class,()->ctx.sign(op,files));
        ctx.sign(op,files);
        mock.verify();
    }
}
