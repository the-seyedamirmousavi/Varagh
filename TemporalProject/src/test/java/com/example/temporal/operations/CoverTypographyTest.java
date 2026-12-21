package com.example.temporal.operations;

import com.google.zxing.BinaryBitmap;
import com.google.zxing.RGBLuminanceSource;
import com.google.zxing.common.HybridBinarizer;
import com.google.zxing.qrcode.QRCodeReader;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;

import javax.imageio.ImageIO;
import java.awt.image.BufferedImage;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Random;

import static org.junit.jupiter.api.Assertions.*;

class CoverTypographyTest {
    @TempDir
    Path workspace;

    @Test
    void brandsTheCornersAndKeepsTheStoreQrReadable() throws Exception {
        var source = workspace.resolve("cover-art.png");
        var store = workspace.resolve(CoverTypography.STORE_COVER);
        var art = new BufferedImage(1024, 1536, BufferedImage.TYPE_INT_RGB);
        var graphics = art.createGraphics();
        try {
            graphics.setColor(java.awt.Color.GRAY);
            graphics.fillRect(0, 0, art.getWidth(), art.getHeight());
        } finally {
            graphics.dispose();
        }
        assertTrue(ImageIO.write(art, "png", source.toFile()));
        byte[] before = Files.readAllBytes(source);
        CoverTypography.brand(source, store);

        assertArrayEquals(before, Files.readAllBytes(source));
        var jpg = ImageIO.read(store.toFile());
        assertEquals(600, jpg.getWidth());
        assertEquals(900, jpg.getHeight());
        assertEquals(art.getRGB(512, 768), jpg.getRGB(300, 450));
        assertEquals(art.getRGB(8, 8), jpg.getRGB(8, 8));
        var qr = jpg.getSubimage(440, 740, 160, 160);
        int[] pixels = qr.getRGB(0, 0, 160, 160, null, 0, 160);
        var bitmap = new BinaryBitmap(new HybridBinarizer(new RGBLuminanceSource(160, 160, pixels)));
        assertEquals("https://varagh.m-id.ir", new QRCodeReader().decode(bitmap).getText());
    }

    @Test
    void createsALighterJpegAndPreservesThePng() throws Exception {
        Path source = workspace.resolve("cover.png");
        Path optimized = workspace.resolve(CoverTypography.STORE_COVER);
        var image = new BufferedImage(900, 1350, BufferedImage.TYPE_INT_RGB);
        var random = new Random(7);
        for (int y = 0; y < image.getHeight(); y++) {
            for (int x = 0; x < image.getWidth(); x++) image.setRGB(x, y, random.nextInt());
        }
        assertTrue(ImageIO.write(image, "png", source.toFile()));
        byte[] before = Files.readAllBytes(source);

        CoverTypography.compressStoreCover(source, optimized);

        var cover = ImageIO.read(optimized.toFile());
        assertTrue(cover.getWidth() <= 600);
        assertTrue(cover.getHeight() <= 900);
        assertEquals(2.0 / 3, (double) cover.getWidth() / cover.getHeight(), .005);
        assertTrue(Files.size(optimized) <= CoverTypography.MAX_BYTES);
        assertTrue(Files.size(optimized) < before.length);
        assertArrayEquals(before, Files.readAllBytes(source));
    }
}
