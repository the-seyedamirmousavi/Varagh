package com.example.temporal.operations;

import javax.imageio.IIOImage;
import javax.imageio.ImageIO;
import javax.imageio.ImageWriteParam;
import javax.imageio.plugins.jpeg.JPEGImageWriteParam;
import java.awt.Color;
import java.awt.RenderingHints;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.nio.file.AtomicMoveNotSupportedException;

/** Bounded JPEG encoding for storefront artwork, with no external codec dependency. */
final class ArtworkCompression {
    private ArtworkCompression() {}

    static void jpeg(BufferedImage source, Path destination, int maxWidth, int maxHeight,
                     long maxBytes, float preferredQuality, float minimumQuality) throws IOException {
        double scale = Math.min(1d, Math.min((double) maxWidth / source.getWidth(),
                (double) maxHeight / source.getHeight()));
        int width = Math.max(1, (int) Math.round(source.getWidth() * scale));
        int height = Math.max(1, (int) Math.round(source.getHeight() * scale));
        Path target = destination.toAbsolutePath();
        Files.createDirectories(target.getParent());
        Path temp = Files.createTempFile(target.getParent(), "artwork-", ".jpg");
        try {
            for (int attempt = 0; attempt < 8; attempt++) {
                var image = resize(source, width, height);
                for (int step = 0; ; step++) {
                    float quality = Math.max(minimumQuality, preferredQuality - step * .04f);
                    write(image, temp, quality);
                    if (Files.size(temp) <= maxBytes) {
                        try {
                            Files.move(temp, target, StandardCopyOption.ATOMIC_MOVE, StandardCopyOption.REPLACE_EXISTING);
                        } catch (AtomicMoveNotSupportedException unsupported) {
                            Files.move(temp, target, StandardCopyOption.REPLACE_EXISTING);
                        }
                        return;
                    }
                    if (quality == minimumQuality) break;
                }
                width = Math.max(1, (int) Math.floor(width * .90));
                height = Math.max(1, (int) Math.floor(height * .90));
            }
            throw new IOException("Artwork exceeds JPEG budget of " + maxBytes + " bytes: " + destination);
        } finally {
            Files.deleteIfExists(temp);
        }
    }

    private static BufferedImage resize(BufferedImage source, int width, int height) {
        var image = new BufferedImage(width, height, BufferedImage.TYPE_INT_RGB);
        var graphics = image.createGraphics();
        try {
            graphics.setColor(Color.WHITE);
            graphics.fillRect(0, 0, width, height);
            graphics.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            graphics.drawImage(source, 0, 0, width, height, null);
        } finally {
            graphics.dispose();
        }
        return image;
    }

    private static void write(BufferedImage image, Path destination, float quality) throws IOException {
        var writers = ImageIO.getImageWritersByFormatName("jpeg");
        if (!writers.hasNext()) throw new IOException("No JPEG writer available");
        var writer = writers.next();
        try (var bytes = Files.newOutputStream(destination);
             var output = ImageIO.createImageOutputStream(bytes)) {
            writer.setOutput(output);
            var settings = writer.getDefaultWriteParam();
            settings.setCompressionMode(ImageWriteParam.MODE_EXPLICIT);
            settings.setCompressionQuality(quality);
            if (settings instanceof JPEGImageWriteParam jpeg) jpeg.setOptimizeHuffmanTables(true);
            writer.write(null, new IIOImage(image, null, null), settings);
        } finally {
            writer.dispose();
        }
    }
}
