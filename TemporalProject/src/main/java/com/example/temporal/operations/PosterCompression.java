package com.example.temporal.operations;

import javax.imageio.ImageIO;
import java.io.IOException;
import java.nio.file.Path;

/** Converts raw generated artwork to a compact storefront JPEG. */
final class PosterCompression {
    static final String STORE_POSTER = "poster.jpg";
    static final String RAW_POSTER = "poster.png";
    static final long MAX_BYTES = 250L * 1024;
    private PosterCompression() {}

    static void compress(Path source, Path destination) throws IOException {
        var original = ImageIO.read(source.toFile());
        if (original == null) throw new IOException("Invalid poster image: " + source);
        ArtworkCompression.jpeg(original, destination, 1280, 720, MAX_BYTES, .80f, .68f);
    }
}
