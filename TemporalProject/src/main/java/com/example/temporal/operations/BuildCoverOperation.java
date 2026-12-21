package com.example.temporal.operations;

public class BuildCoverOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "BUILD_COVER";
    public static final String PROMPT = """
            Compose a legible portrait cover from the prepared artwork and approved title and author. Use the requested language and direction. Keep type within safe margins.
            """;

    private final ProductionContext context;

    public BuildCoverOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            if (context.task().stages().contains("APPLY_COVER_TEMPLATE")) {
                context.requireFile(CoverTypography.STORE_COVER);
            } else {
                new BuildCoverArtOperation(context).process();
                new ApplyCoverTemplateOperation(context).process();
            }
            if (!context.task().stages().contains("PUBLISH")) context.upload("/cover", CoverTypography.STORE_COVER, false);
        });
    }
}
