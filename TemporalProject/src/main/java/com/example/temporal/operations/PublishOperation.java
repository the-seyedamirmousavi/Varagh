package com.example.temporal.operations;

public class PublishOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "PUBLISH";
    public static final String PROMPT = """
            Verify the book, language, edition, reservation, and expected files before publishing. Report success only when the server confirms the final result.
            """;

    private final ProductionContext context;

    public PublishOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            context.requireFile("book.pdf");
            context.requireFile(CoverTypography.STORE_COVER);
            // Resume older workspaces without regenerating the poster.
            if (!java.nio.file.Files.isRegularFile(context.file(PosterCompression.STORE_POSTER))) {
                PosterCompression.compress(context.requireFile(PosterCompression.RAW_POSTER),
                        context.file(PosterCompression.STORE_POSTER));
                java.nio.file.Files.deleteIfExists(context.file(PosterCompression.RAW_POSTER));
            }
            context.requireFile(PosterCompression.STORE_POSTER);
            boolean primary = context.language().equalsIgnoreCase(context.originalLanguage());
            context.upload(primary ? "/content" : "/editions", "book.pdf", !primary);
            context.upload("/cover", CoverTypography.STORE_COVER, false);
            context.upload("/posters", PosterCompression.STORE_POSTER, false);
            context.publish();
        });
    }
}
