package com.example.temporal.operations;

public class WriteStoreDescriptionOperation extends BaseOperation {
    public static final int VERSION = 3;
    public static final String STAGE = "WRITE_STORE_DESCRIPTION";
    public static final String PROMPT = """
            Write a vivid, inviting bookstore introduction in the target language, about 110–160 words in two or three short paragraphs.
            Open inside a scene or dilemma distinctive to this book. Introduce the central people, their relationship,
            what they want and what stands in their way. Let one specific detail convey the mood. Leave the key question open.
            For poetry or nonfiction, draw the reader in with a central image or question instead of inventing a plot.
            Use fluent, approachable prose. No generic praise, sales slogans, headings, quotes, production details or spoilers.
            Use supplied facts and reliable knowledge of the exact work. If uncertain, write less rather than fabricate.
            """;

    private final ProductionContext context;

    public WriteStoreDescriptionOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            String description = context.ask(PROMPT + context.persianPunctuationHint()
                    + " Use the requested language and return only the description.", context.bookFacts(), false);
            if (description.length() > 3000) throw new IllegalStateException("Store description exceeds backend limit");
            context.metadata(this, java.util.Map.of("descriptions", java.util.Map.of(context.language(), description)));
        });
    }
}
