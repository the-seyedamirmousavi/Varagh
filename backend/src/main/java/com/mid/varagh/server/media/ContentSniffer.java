package com.mid.varagh.server.media;

import java.nio.charset.StandardCharsets;
import java.util.Optional;
import java.util.Set;

/**
 * Identifies uploads by their magic bytes. The client-declared Content-Type and file name are
 * never trusted; the stored content type always comes from here.
 */
public final class ContentSniffer {
    private ContentSniffer() {
    }

    public enum Type {
        PDF("application/pdf"),
        MP3("audio/mpeg"),
        AAC("audio/aac"),
        M4A("audio/mp4"),
        OGG("audio/ogg"),
        FLAC("audio/flac"),
        WAV("audio/wav"),
        JPEG("image/jpeg"),
        PNG("image/png"),
        WEBP("image/webp");

        public final String mime;

        Type(String mime) {
            this.mime = mime;
        }
    }

    public static final Set<Type> AUDIO = Set.of(Type.MP3, Type.AAC, Type.M4A, Type.OGG, Type.FLAC, Type.WAV);
    public static final Set<Type> IMAGE = Set.of(Type.JPEG, Type.PNG, Type.WEBP);

    public static Optional<Type> sniff(byte[] head) {
        if (head == null || head.length < 4) {
            return Optional.empty();
        }
        int pdfAt = indexOf(head, "%PDF-");
        if (pdfAt >= 0 && pdfAt < 1024) {
            return Optional.of(Type.PDF);
        }
        if (u(head, 0) == 0xFF && u(head, 1) == 0xD8 && u(head, 2) == 0xFF) {
            return Optional.of(Type.JPEG);
        }
        if (head.length >= 8 && u(head, 0) == 0x89 && head[1] == 'P' && head[2] == 'N' && head[3] == 'G'
                && u(head, 4) == 0x0D && u(head, 5) == 0x0A && u(head, 6) == 0x1A && u(head, 7) == 0x0A) {
            return Optional.of(Type.PNG);
        }
        if (head.length >= 12 && startsWith(head, 0, "RIFF")) {
            if (startsWith(head, 8, "WEBP")) {
                return Optional.of(Type.WEBP);
            }
            if (startsWith(head, 8, "WAVE")) {
                return Optional.of(Type.WAV);
            }
        }
        if (startsWith(head, 0, "OggS")) {
            return Optional.of(Type.OGG);
        }
        if (startsWith(head, 0, "fLaC")) {
            return Optional.of(Type.FLAC);
        }
        if (head.length >= 8 && startsWith(head, 4, "ftyp")) {
            return Optional.of(Type.M4A);
        }
        if (startsWith(head, 0, "ID3")) {
            return Optional.of(Type.MP3);
        }
        if (u(head, 0) == 0xFF && (u(head, 1) & 0xE0) == 0xE0) {
            int layer = (u(head, 1) >> 1) & 0x03;
            int version = (u(head, 1) >> 3) & 0x03;
            if (layer == 0 && (u(head, 1) & 0xF0) == 0xF0) {
                return Optional.of(Type.AAC); // ADTS
            }
            if (layer != 0 && version != 1) {
                return Optional.of(Type.MP3); // raw MPEG audio frame
            }
        }
        return Optional.empty();
    }

    private static int u(byte[] b, int i) {
        return b[i] & 0xFF;
    }

    private static boolean startsWith(byte[] b, int offset, String ascii) {
        byte[] expected = ascii.getBytes(StandardCharsets.US_ASCII);
        if (b.length < offset + expected.length) {
            return false;
        }
        for (int i = 0; i < expected.length; i++) {
            if (b[offset + i] != expected[i]) {
                return false;
            }
        }
        return true;
    }

    private static int indexOf(byte[] b, String ascii) {
        byte[] needle = ascii.getBytes(StandardCharsets.US_ASCII);
        outer:
        for (int i = 0; i <= b.length - needle.length; i++) {
            for (int j = 0; j < needle.length; j++) {
                if (b[i + j] != needle[j]) {
                    continue outer;
                }
            }
            return i;
        }
        return -1;
    }
}
