package com.example.temporal.operations;

public class BuildCoverArtOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "BUILD_COVER_ART";
    private final ProductionContext context;

    public BuildCoverArtOperation(ProductionContext context) {
        super(STAGE, VERSION, context.language());
        this.context = context;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> context.image(context.designPrompt(false), "1024x1536", "cover-art.png"));
    }
}
