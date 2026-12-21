package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import javax.imageio.ImageIO;
import java.awt.image.BufferedImage;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Random;
import static org.junit.jupiter.api.Assertions.*;

class PosterCompressionTest {
    @TempDir Path workspace;

    @Test void writesRealBoundedJpegAndPreservesRawArtwork() throws Exception {
        var image = new BufferedImage(1536, 864, BufferedImage.TYPE_INT_ARGB);
        var random = new Random(7);
        for (int y = 0; y < image.getHeight(); y++) {
            for (int x = 0; x < image.getWidth(); x++) image.setRGB(x, y, random.nextInt() | 0xff000000);
        }
        var source = workspace.resolve(PosterCompression.RAW_POSTER);
        var destination = workspace.resolve(PosterCompression.STORE_POSTER);
        assertTrue(ImageIO.write(image, "png", source.toFile()));
        byte[] before = Files.readAllBytes(source);
        PosterCompression.compress(source, destination);
        byte[] encoded = Files.readAllBytes(destination);
        assertEquals(0xff, encoded[0] & 0xff);
        assertEquals(0xd8, encoded[1] & 0xff);
        assertTrue(encoded.length <= PosterCompression.MAX_BYTES);
        var result = ImageIO.read(destination.toFile());
        assertTrue(result.getWidth() <= 1280 && result.getHeight() <= 720);
        assertEquals(16.0 / 9, (double) result.getWidth() / result.getHeight(), .005);
        assertArrayEquals(before, Files.readAllBytes(source));
    }

    @Test void neverUpscalesSmallArtwork() throws Exception {
        var source = workspace.resolve("small.png");
        var destination = workspace.resolve("small.jpg");
        assertTrue(ImageIO.write(new BufferedImage(320,180,BufferedImage.TYPE_INT_RGB), "png", source.toFile()));
        PosterCompression.compress(source, destination);
        var result = ImageIO.read(destination.toFile());
        assertEquals(320, result.getWidth());
        assertEquals(180, result.getHeight());
    }

    @Test void invalidSourceDoesNotReplaceExistingOutput() throws Exception {
        var source = workspace.resolve("bad.png");
        var destination = workspace.resolve("existing.jpg");
        Files.writeString(source, "invalid image");
        Files.writeString(destination, "existing");
        assertThrows(java.io.IOException.class, () -> PosterCompression.compress(source,destination));
        assertEquals("existing", Files.readString(destination));
    }
}
