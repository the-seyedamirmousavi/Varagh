package com.example.temporal.operations;

public class TranslateOperation extends BaseOperation {
    public static final int VERSION = 5;
    public static final String STAGE = "TRANSLATE";
    public static final String PROMPT = """
            Translate the complete literary passage into natural idiomatic prose in the requested language.
            Keep the narrator's tone, irony, chronology, agency, names, numbers, dialogue, titles, verse lines and lists.
            Join soft line wraps in prose. Preserve paragraph breaks. Do not summarize or add notes. Return only the translation.
            """;

    private final ProductionContext context;

    public TranslateOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var source = context.file("source.txt");
            String original = java.nio.file.Files.readString(source);
            if (original.isBlank()) throw new IllegalStateException("Source text is empty");
            String sourceLanguage = context.task().sourceLanguage();
            if (sourceLanguage == null) sourceLanguage = context.task().originalLanguage();
            if (sourceLanguage == null && context.task().book().languages() != null
                    && !context.task().book().languages().isEmpty()) sourceLanguage = context.task().book().languages().getFirst();
            var output = context.file("translation.txt");
            boolean review = context.task().stages().contains("QUALITY_CONTROL");
            boolean restore = context.task().processDefinitions()!=null
                    && context.task().processDefinitions().path("restoreTranslation").asBoolean(false);
            boolean protectedEdition = restore || context.task().processDefinitions()!=null
                    && context.task().processDefinitions().path("reuseTranslationOnly").asBoolean();
            if (!protectedEdition && context.language().equalsIgnoreCase(sourceLanguage)) {
                java.nio.file.Files.copy(source, output, java.nio.file.StandardCopyOption.REPLACE_EXISTING);
                if (!review) context.archive("translation.txt");
                return;
            }
            if (!context.preview() && "READER_PREPARATION".equals(context.task().type())) {

                var receipts = context.backend().get().uri(context.bookUrl()+"/studio-stage-results")
                        .retrieve().body(com.fasterxml.jackson.databind.JsonNode.class);
                if (receipts == null || !receipts.path("signatures").isArray())
                    throw new java.io.IOException("Cannot verify translation history");
                for (var receipt : receipts.path("signatures"))
                    if ("TRANSLATE".equals(receipt.path("stage").asText())
                            && context.language().equalsIgnoreCase(receipt.path("language").asText()))
                        throw new java.io.IOException("Prior translation unavailable. Retranslation disabled.");
                if (new StudioArchive(context).hasTranslation())
                    throw new java.io.IOException("Archive exists without a matching receipt. Retranslation disabled.");
            }
            if (protectedEdition) throw new java.io.IOException("Signed Persian draft required");
            var archive = new ArchivedTranslation(original,"");
            var boundaries = TranslationEngine.current.translate(context,original,archive,restore,this::reportProgress);
            var partial = context.file("translation.partial");
            java.nio.file.Files.move(partial, output, java.nio.file.StandardCopyOption.REPLACE_EXISTING);
            var index = new QualityControlOperation.Index(context.sha256(source), context.sha256(output), boundaries);
            context.saveJson("segments.json", new com.fasterxml.jackson.databind.ObjectMapper().valueToTree(index));
            new StudioArchive(context).complete();
            if (!review) context.archive("translation.txt");
        });
    }
}
