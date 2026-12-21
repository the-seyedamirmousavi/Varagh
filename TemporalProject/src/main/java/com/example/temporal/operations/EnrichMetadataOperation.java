package com.example.temporal.operations;

public class EnrichMetadataOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "ENRICH_METADATA";
    public static final String PROMPT = """
            Extract factual title, author, source language, and publication details from the supplied source. Return structured JSON. Keep uncertain values null and never invent metadata.
            """;

    private final ProductionContext context;

    public EnrichMetadataOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var data = context.askJson(PROMPT + " Provide verified title in the target language, author transliterated into the target language, and shortTitle (at most 45 characters). Use the keys title, author, shortTitle. Use a localized equivalent when the author is anonymous.", context.bookFacts());
            String title = data.path("title").asText("");
            if (title.isBlank() || title.length() > 300 || data.path("shortTitle").asText("").isBlank()) {
                throw new IllegalStateException("Metadata model returned no usable title");
            }
            context.saveJson("display.json", data);
            context.metadata(this, java.util.Map.of("titles", java.util.Map.of(context.language(), title)));
        });
    }
}
