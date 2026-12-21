package com.example.temporal.operations;

import javax.imageio.ImageIO;
import java.io.IOException;
import java.nio.file.Path;

public class PreparePdfCoverOperation extends BaseOperation {
    public static final int VERSION = 1;
    public static final String STAGE = "PREPARE_PDF_COVER";
    private final Path cover;

    public PreparePdfCoverOperation(Path cover, String language) {
        super(STAGE, VERSION, language);
        this.cover = cover;
    }

    @Override
    protected void execute() {
        ProductionContext.run(() -> {
            if (ImageIO.read(cover.toFile()) == null) throw new IOException("Invalid JPEG cover for PDF");
        });
    }
}
