package com.example.temporal.operations;

public class BuildPosterOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "BUILD_POSTER";
    private final ProductionContext context;

    public BuildPosterOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var raw = context.file(PosterCompression.RAW_POSTER);
            var store = context.file(PosterCompression.STORE_POSTER);
            String prompt=context.designPrompt(true);
            if (context.manual()!=null) context.image(prompt,"1536x864",PosterCompression.RAW_POSTER);
            else TranslationEngine.retry(() -> {
                context.image(prompt,"1536x864",PosterCompression.RAW_POSTER);
                return null;
            });
            PosterCompression.compress(raw, store);
            java.nio.file.Files.deleteIfExists(raw);
            if (!context.task().stages().contains("PUBLISH")) context.upload("/posters", PosterCompression.STORE_POSTER, false);
        });
    }
}
