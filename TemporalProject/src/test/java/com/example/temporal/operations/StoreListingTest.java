package com.example.temporal.operations;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import com.example.temporal.services.ModelRouter;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.mock.http.client.MockClientHttpRequest;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;

import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.Map;

import static org.junit.jupiter.api.Assertions.*;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.*;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class StoreListingTest {
    @Test void artworkUsesOnlyTheMainTitleWithoutChangingTheCatalogue(@TempDir Path temp) throws Exception {
        var titles = Map.of("fa", "باغ مخفی ؛ داستان یک دوستی; بخش اول", "en", "The Secret Garden; A story of friendship");
        var book = new Book("id", titles.get("en"), "Burnett", titles, List.of("en"), 113, 0);
        for (String lang : titles.keySet()) {
            var task = new Task("lease","AUTO_ART",null,null,false,List.of("BUILD_COVER","BUILD_POSTER"),
                    0,null,"en",lang,"en",true,List.of(),null,null,book);
            var context = new ProductionContext(task,temp,lang,null,null,null,null,null,true,file->{},null);
            for (boolean poster : List.of(false,true)) {
                String prompt = context.designPrompt(poster);
                String visible = prompt.substring(prompt.indexOf("Visible text in"));
                assertTrue(visible.contains(lang.equals("fa") ? "Title: “باغ مخفی”" : "Title: “The Secret Garden”"));
                assertFalse(visible.contains("داستان یک دوستی") || visible.contains("A story of friendship"));
                assertEquals(titles.get(lang),task.book().titles().get(lang));
                assertEquals(titles.get("en"),task.book().title());
            }
        }
    }

    @Test void persianArtworkUsesTheRequestedLayouts() {
        for (boolean poster : List.of(false,true)) {
            var prompt = ManualDesignPrompt.build("خسرو و شیرین","نظامی گنجوی","Persian",poster);
            assertTrue(prompt.startsWith("Create a new image from scratch using only the text below. Generate one PNG image, "
                    + (poster ? "1536x864" : "1024x1536") + " pixels."));
            assertTrue(prompt.contains("Visible text in Persian only, in this order:\nTitle: “خسرو و شیرین”\nAuthor: “نظامی گنجوی”"));
            assertTrue(prompt.contains("Naskh-inspired"));
            assertTrue(prompt.contains(poster ? "40–50%" : "70%"));
            assertEquals(!poster, prompt.contains("Keep both lower corners quiet"));
            assertTrue(prompt.contains("Sasanian"));
            assertTrue(prompt.contains("free of flowers, vines, leaves and botanical scrollwork"));
        }
    }

    @Test void romanceComesFromAssignedCategoriesOnly(@TempDir Path temp) throws Exception {
        var book = new Book("id","خسرو و شیرین","نظامی گنجوی",Map.of(),List.of("fa"),0,0);
        var metadata = new com.fasterxml.jackson.databind.ObjectMapper().createObjectNode();
        metadata.putArray("categories").addObject().put("slug","pg-romance");
        var task = new Task("lease","STANDARDIZE","job",null,true,List.of("BUILD_COVER","BUILD_POSTER"),
                0,null,"fa","fa","fa",true,List.of(),null,metadata,book);
        var context = new ProductionContext(task,temp,"fa",null,null,null,null,null,true,file->{},null);
        assertTrue(context.designPrompt(false).contains("Only for a love story or love poetry"));
        metadata.putArray("assignedCategories").add("pg-romance");
        for (boolean poster : List.of(false,true)) {
            String prompt = context.designPrompt(poster);
            assertTrue(prompt.contains("This is a romance."));
            assertTrue(prompt.contains("lush flowers") && prompt.contains("tenderness and longing"));
            assertTrue(prompt.contains("clear of faces, lettering and frame"));
        }
    }

    @Test void externalArtworkUsesOnlyTheCompactBrief(@TempDir Path temp) throws Exception {
        var book = new Book("id","دیوان حافظ","حافظ شیرازی",Map.of(),List.of("fa"),0,0);
        var task = new Task("lease","STANDARDIZE","job",null,true,List.of("BUILD_COVER","BUILD_POSTER"),
                0,null,"fa","fa","fa",true,List.of(),null,null,book);
        Files.writeString(temp.resolve("source.txt"),"private excerpt".repeat(1500));
        var prompts = new java.util.ArrayList<String>();
        var context = new ProductionContext(task,temp,"fa",null,null,null,null,null,true,file->{},
                (prompt,size,path)-> {
                    prompts.add(prompt);
                    boolean poster = size.equals("1536x864");
                    var fixture = new java.awt.image.BufferedImage(poster ? 160 : 100, poster ? 90 : 150,
                            java.awt.image.BufferedImage.TYPE_INT_RGB);
                    javax.imageio.ImageIO.write(fixture, "png", path.toFile());
                });
        new BuildCoverArtOperation(context).process();
        new BuildPosterOperation(context).process();
        assertTrue(prompts.getFirst().contains("vertical book cover, 2:3"));
        assertTrue(prompts.getLast().contains("horizontal literary poster, 16:9"));
        for (String prompt : prompts) {
            assertTrue(prompt.contains("دیوان حافظ") && prompt.contains("حافظ شیرازی"));
            assertTrue(prompt.contains("unique motif"));
            assertTrue(prompt.length() >= 1400 && prompt.length() < 2800);
            assertFalse(prompt.contains("Gutenberg") || prompt.contains("excerpt") || prompt.contains("{{"));
        }
        var auto = new ProductionContext(task,temp,"fa",null,null,null,null,null,true,file->{},null);
        assertEquals(prompts.getFirst(), auto.designPrompt(false));
        assertEquals(prompts.getLast(), auto.designPrompt(true));
        assertFalse(ManualDesignPrompt.build("The Sea",null,"English",true).contains("Author:"));
    }

    @Test void artworkUsesPersianTitleAndPrimaryCoverWithScopedSignature(@TempDir Path temp) throws Exception {
        var builder = RestClient.builder().baseUrl("https://mock.example");
        var server = MockRestServiceServer.bindTo(builder).build();
        var book = new Book("id","The Sea","Author",Map.of("en","The Sea"),List.of("en"),0,12);
        var task = new Task("lease","STORE_LISTING","job",null,true,
                List.of("TRANSLATE_TITLE","BUILD_COVER"),0,null,"en","fa","en",true,List.of(),null,null,book);
        var target = new ModelRouter.Target("mock","small",null,null);
        var context = new ProductionContext(task,temp,"fa",builder.build(),"/book",null,target,null,false,file->{},null);
        Files.writeString(temp.resolve("titles.json"),"{\"titles\":{\"fa\":\"دریا\"}}");
        assertTrue(context.designPrompt(false).contains("Title: “دریا”"));
        Files.writeString(temp.resolve("cover.jpg"),"fixture");
        server.expect(requestTo("https://mock.example/book/cover"))
                .andExpect(request -> assertFalse(((MockClientHttpRequest)request).getBodyAsString().contains("name=\"language\"")))
                .andRespond(withSuccess());
        server.expect(requestTo("https://mock.example/book/studio-stage-results"))
                .andExpect(jsonPath("$.version").value(1))
                .andExpect(jsonPath("$.algorithm").value("varagh-store-job"))
                .andExpect(jsonPath("$.language").value("fa"))
                .andExpect(jsonPath("$.edition").value(0)).andRespond(withSuccess());
        context.upload("/cover","cover.jpg",false);
        context.sign(new BuildCoverOperation(context),List.of("cover.jpg"));
        server.verify();
    }

    @Test void languageIsPromptOnlyAndUploadsAreBounded(@TempDir Path temp) throws Exception {
        var context = new ProductionContext(null,temp,"fa",null,null,null,null,null,false,file->{},null);
        for (boolean poster : List.of(false,true)) {
            var prompt = ManualDesignPrompt.build("Madame Bovary","Gustave Flaubert","Persian",poster);
            assertTrue(prompt.contains("Visible text in Persian only"));
            assertTrue(prompt.contains("translate the title"));
            assertTrue(prompt.contains("Alençon"));
        }
        assertTrue(ArtworkFrame.brief("ماجراهای هاکلبری فین").contains("riverboat"));
        assertTrue(ArtworkFrame.brief("بیست هزار فرسنگ زیر دریا").contains("wave crests"));
        Files.write(temp.resolve("cover.jpg"),new byte[125*1024+1]);
        Files.write(temp.resolve("poster.jpg"),new byte[250*1024+1]);
        assertThrows(java.io.IOException.class,() -> context.upload("/cover","cover.jpg",false));
        assertThrows(java.io.IOException.class,() -> context.upload("/posters","poster.jpg",false));
    }

    @Test void uncertainArtworkUsesBoundedBookFactsWithoutAnotherRequest(@TempDir Path temp) throws Exception {
        var book = new Book("id","The Door",null,Map.of(),List.of("en"),1,0);
        var metadata = new com.fasterxml.jackson.databind.ObjectMapper().createObjectNode();
        metadata.putObject("descriptions").put("fa","other language").put("en","Quiet room " + "x".repeat(700) + "tail");
        metadata.putArray("assignedCategories").add("mystery");
        metadata.putArray("categories").addObject().put("slug","unassigned");
        var task = new Task("lease","STANDARDIZE","job",null,true,List.of("BUILD_COVER","BUILD_POSTER"),
                1,null,"en","en","en",true,List.of(),null,metadata,book);
        var context = new ProductionContext(task,temp,"en",null,null,null,null,null,true,file->{},null);
        for (boolean poster : List.of(false,true)) {
            var prompt = context.designPrompt(poster);
            assertTrue(prompt.contains("symbolic still life") && prompt.contains("Never invent characters"));
            assertTrue(prompt.contains("mystery") && prompt.contains("Quiet room"));
            assertFalse(prompt.contains("other language") || prompt.contains("unassigned") || prompt.contains("xxxxxtail"));
        }
        Files.writeString(temp.resolve("categories.json"),"{\"categories\":[\"romance\"]}");
        Files.writeString(temp.resolve("store-description.json"),"{\"descriptions\":{\"en\":\"New premise\"}}");
        assertTrue(context.designPrompt(false).contains("New premise"));
        assertTrue(context.designPrompt(true).contains("This is a romance."));
        Files.writeString(temp.resolve("store-description.json"),"{");
        assertTrue(context.designPrompt(false).contains("Quiet room"));
    }

    @Test void synopsisPrefersTheBooksLanguageAndEndsAtASentence(@TempDir Path temp) throws Exception {
        var book = new Book("id","سایه",null,Map.of(),List.of("fa"),1,0);
        var metadata = new com.fasterxml.jackson.databind.ObjectMapper().createObjectNode();
        var descriptions = metadata.putObject("descriptions");
        descriptions.put("fa", "<p>در کوهستان،   گروهی گم شده‌اند.</p> چه کسی فانوس را می‌بیند؟ " + "ادامه ".repeat(120));
        var task = new Task("lease","STANDARDIZE","job",null,true,List.of("BUILD_COVER","BUILD_POSTER"),
                1,null,"fa","fa","fa",true,List.of(),null,metadata,book);
        var context = new ProductionContext(task,temp,"fa",null,null,null,null,null,true,file->{},null);
        Files.writeString(temp.resolve("store-description.json"),"{\"descriptions\":{\"en\":\"English fallback\"}}");
        for (boolean poster : List.of(false,true)) {
            String prompt = context.designPrompt(poster);
            assertTrue(prompt.contains("در کوهستان، گروهی گم شده‌اند. چه کسی فانوس را می‌بیند؟"));
            assertTrue(prompt.contains("Use the synopsis above"));
            assertFalse(prompt.contains("ادامه") || prompt.contains("English fallback") || prompt.contains("golden light"));
        }
        descriptions.removeAll();
        assertTrue(context.designPrompt(false).contains("English fallback"));
        Files.writeString(temp.resolve("store-description.json"),"{}");
        assertTrue(context.designPrompt(false).contains("silently recall its premise"));
    }
}
