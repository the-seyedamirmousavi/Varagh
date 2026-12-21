package com.example.temporal.operations;

import com.example.temporal.workflows.WorkflowDiagram;

public class BuildFinalBookOperation extends BaseOperation {
    public static final int VERSION = 11;
    public static final String STAGE = "BUILD_FINAL_BOOK";
    public static final String PROMPT = """
            Assemble the supplied cover, colophon, chapters, and verified contents into the final edition. Preserve all text and use the correct reading direction and fonts. Do not rewrite the prose.
            """;

    private final ProductionContext context;

    private final java.util.function.Supplier<com.example.temporal.services.ModelRouter.Target> translator;

    public BuildFinalBookOperation(ProductionContext context, java.util.function.Supplier<com.example.temporal.services.ModelRouter.Target> translator) {
        super(STAGE, context.originalPersian() || ("fa".equalsIgnoreCase(context.language())
                && PersianPoetry.category(context.task().metadataContext())) ? VERSION+1 : VERSION, context.language());
        this.translator = translator;
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var text = context.originalPersian() ? java.nio.file.Files.readString(context.requireFile("source.txt"))
                    : !context.originalPersian() && WorkflowDiagram.reviewed(context.task())
                    ? java.nio.file.Files.readString(context.requireFile("reviewed.txt")) : context.bookText(translator);
            context.requireFile(CoverTypography.STORE_COVER);
            if (!java.nio.file.Files.isRegularFile(context.file("colophon.json"))) {
                new BuildColophonOperation(context.task().book(), context.language(), context.task().targetEdition(),
                        context.file("colophon.json"), context.originalPersian()).process();
            }
            var colophon = new com.fasterxml.jackson.databind.ObjectMapper().readTree(
                    java.nio.file.Files.readString(context.file("colophon.json")));
            if (text.isBlank()) {
                throw new IllegalStateException("Final book needs translated text");
            }
            String language = context.language();
            if ("fa".equalsIgnoreCase(language.split("[-_]")[0])) {
                var labels=context.display();
                var info = new java.util.HashMap<String,String>();
                for (String key : java.util.List.of("heading","originalTitle","publication","extent",
                        "languages","subject","isbn","cataloguing","lcc","ddc","nationalId","translator")) {
                    if (colophon.path(key).isTextual()) info.put(key,colophon.path(key).asText());
                }
                if (!context.originalPersian() && context.task().book()!=null && context.task().book().title()!=null)
                    info.putIfAbsent("originalTitle",context.task().book().title());
                context.renderPdf(BookLayout.persian(context.workspace(),labels.path("title").asText(),
                        labels.path("author").asText(),
                        colophon.path("edition").asText(),text,context.originalPersian(),PersianPoetry.category(context.task().metadataContext()),info));
                return;
            }
            String direction = java.util.Set.of("fa", "ar", "he", "ur").contains(language.split("-")[0]) ? "rtl" : "ltr";
            String html = """
                    <!doctype html><html lang="%s" dir="%s"><meta charset="utf-8">
                    <style>
                    @page {size:A4; margin:18mm} @page cover {size:A4; margin:0}
                    body {margin:0; font:13pt Tahoma,Arial,sans-serif; line-height:1.75}
                    .cover {page:cover; break-after:page; display:block; width:210mm; height:297mm; object-fit:contain}
                    .colophon {break-after:page} article {white-space:pre-wrap; overflow-wrap:anywhere}
                    </style><img class="cover" src="cover.jpg" alt="">
                    <section class="colophon"><h1>%s</h1><p>%s</p><p>Translator: %s</p><p>%s</p><p>%s</p></section>
                    <article>%s</article></html>
                    """.formatted(escape(language), direction, escape(context.display().path("title").asText()),
                    escape(context.display().path("author").asText()), escape(colophon.path("translator").asText()),
                    escape(colophon.path("source").asText()),
                    escape(colophon.path("edition").asText()), BookLayout.paragraphs(BookContents.organize(text,context.display().path("title").asText(),context.display().path("author").asText())));
            context.renderPdf(BookContents.insert(html,false));
        });
    }

    private static String escape(String text) {
        return text.replace("&", "&amp;").replace("<", "&lt;")
                .replace(">", "&gt;").replace("\"", "&quot;");
    }
}
