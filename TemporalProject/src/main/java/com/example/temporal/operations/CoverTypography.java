package com.example.temporal.operations;

import javax.imageio.ImageIO;
import java.awt.Color;
import java.awt.RenderingHints;
import java.awt.image.BufferedImage;
import java.io.IOException;
import java.nio.file.Path;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.EncodeHintType;
import com.google.zxing.WriterException;
import com.google.zxing.qrcode.QRCodeWriter;

final class CoverTypography {
    static final String STORE_COVER = "cover.jpg";
    private static final String WEBSITE_URL = "https://varagh.m-id.ir";
    private static final int STORE_COVER_WIDTH = 600;
    static final long MAX_BYTES = 125L * 1024;

    private CoverTypography() {}

    static void brand(Path source, Path destination) throws IOException {
        var art = ImageIO.read(source.toFile());
        if (art == null) throw new IOException("Invalid artwork " + source.getFileName());
        compressStoreCover(branded(art), destination);
    }

    static BufferedImage branded(BufferedImage art) throws IOException {
        BufferedImage logo;
        try (var asset = CoverTypography.class.getResourceAsStream("/branding/varagh-logo.png")) {
            if (asset == null || (logo = ImageIO.read(asset)) == null) throw new IOException("Varagh logo is unavailable");
        }

        int width = art.getWidth();
        int height = art.getHeight();
        int margin = Math.max(1, width / 24);
        int qrSize = width / 6;
        int logoSize = width / 11;
        var image = new BufferedImage(width, height, BufferedImage.TYPE_INT_RGB);
        var graphics = image.createGraphics();
        try {
            graphics.drawImage(art, 0, 0, null);
            graphics.setRenderingHint(RenderingHints.KEY_INTERPOLATION, RenderingHints.VALUE_INTERPOLATION_BICUBIC);
            var qr = new QRCodeWriter().encode(WEBSITE_URL, BarcodeFormat.QR_CODE, qrSize, qrSize,
                    java.util.Map.of(EncodeHintType.MARGIN, 4));
            int left = width - margin - qr.getWidth();
            int top = height - margin - qr.getHeight();
            int gap = Math.max(1, width / 60);
            graphics.drawImage(logo, left - gap - logoSize, top + (qr.getHeight() - logoSize) / 2,
                    logoSize, logoSize, null);
            graphics.setColor(Color.WHITE);
            graphics.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON);
            int cornerDiameter = qrSize / 5;
            graphics.fillRoundRect(left, top, qr.getWidth(), qr.getHeight(), cornerDiameter, cornerDiameter);
            graphics.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_OFF);
            graphics.setColor(Color.BLACK);
            for (int y = 0; y < qr.getHeight(); y++) {
                for (int x = 0; x < qr.getWidth(); x++) {
                    if (qr.get(x, y)) graphics.fillRect(left + x, top + y, 1, 1);
                }
            }
        } catch (WriterException error) {
            throw new IOException("Cannot encode the website URL as a QR code", error);
        } finally {
            graphics.dispose();
        }
        return image;
    }

    static void compressStoreCover(Path source, Path destination) throws IOException {
        var cover = ImageIO.read(source.toFile());
        if (cover == null) throw new IOException("Invalid cover " + source.getFileName());
        compressStoreCover(cover, destination);
    }

    private static void compressStoreCover(BufferedImage cover, Path destination) throws IOException {
        ArtworkCompression.jpeg(cover, destination, STORE_COVER_WIDTH, 900, MAX_BYTES, .76f, .68f);
    }
}
