package com.example.temporal.operations;

public class ApplyCoverTemplateOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "APPLY_COVER_TEMPLATE";
    private final ProductionContext context;

    public ApplyCoverTemplateOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            var raw = context.file("cover-art.png");
            CoverTypography.brand(raw, context.file(CoverTypography.STORE_COVER));
            if (!context.task().stages().contains("BUILD_COVER_ART")) java.nio.file.Files.deleteIfExists(raw);
            if (!context.task().stages().contains("PUBLISH")
                    && !context.task().stages().contains("BUILD_COVER")) context.upload("/cover", CoverTypography.STORE_COVER, false);
        });
    }
}
