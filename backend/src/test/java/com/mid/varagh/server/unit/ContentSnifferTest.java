package com.mid.varagh.server.unit;

import com.mid.varagh.server.media.ContentSniffer;
import com.mid.varagh.server.media.ContentSniffer.Type;
import org.junit.jupiter.api.Test;

import java.nio.charset.StandardCharsets;

import static org.assertj.core.api.Assertions.assertThat;

class ContentSnifferTest {

    private static byte[] ascii(String s) {
        return s.getBytes(StandardCharsets.ISO_8859_1);
    }

    @Test
    void recognisesDocumentsImagesAndAudioByMagicBytes() {
        assertThat(ContentSniffer.sniff(ascii("%PDF-1.7\n..."))).contains(Type.PDF);
        assertThat(ContentSniffer.sniff(ascii("\n\n   %PDF-1.4"))).as("PDFs may start with whitespace").contains(Type.PDF);
        assertThat(ContentSniffer.sniff(new byte[]{(byte) 0xFF, (byte) 0xD8, (byte) 0xFF, (byte) 0xE0, 0})).contains(Type.JPEG);
        assertThat(ContentSniffer.sniff(new byte[]{(byte) 0x89, 'P', 'N', 'G', 13, 10, 26, 10, 0})).contains(Type.PNG);
        assertThat(ContentSniffer.sniff(ascii("RIFF\0\0\0\0WEBPVP8 "))).contains(Type.WEBP);
        assertThat(ContentSniffer.sniff(ascii("RIFF\0\0\0\0WAVEfmt "))).contains(Type.WAV);
        assertThat(ContentSniffer.sniff(ascii("ID3\u0003\0\0\0\0\0\0"))).contains(Type.MP3);
        assertThat(ContentSniffer.sniff(new byte[]{(byte) 0xFF, (byte) 0xFB, (byte) 0x90, 0, 0})).contains(Type.MP3);
        assertThat(ContentSniffer.sniff(new byte[]{(byte) 0xFF, (byte) 0xF1, 0x50, (byte) 0x80, 0})).contains(Type.AAC);
        assertThat(ContentSniffer.sniff(ascii("\0\0\0 ftypM4A \0\0\0\0"))).contains(Type.M4A);
        assertThat(ContentSniffer.sniff(ascii("OggS\0\u0002"))).contains(Type.OGG);
        assertThat(ContentSniffer.sniff(ascii("fLaC\0\0\0\"" ))).contains(Type.FLAC);
    }

    @Test
    void rejectsEverythingElse() {
        assertThat(ContentSniffer.sniff(ascii("MZ\u0090\0\u0003\0\0\0"))).as("Windows executable").isEmpty();
        assertThat(ContentSniffer.sniff(ascii("#!/bin/sh\nrm -rf /"))).isEmpty();
        assertThat(ContentSniffer.sniff(ascii("<html><script>alert(1)</script>"))).isEmpty();
        assertThat(ContentSniffer.sniff(ascii("PK\u0003\u0004"))).as("zip/docx/apk").isEmpty();
        assertThat(ContentSniffer.sniff(new byte[0])).isEmpty();
        assertThat(ContentSniffer.sniff(null)).isEmpty();
        byte[] latePdfMarker = new byte[3000];
        System.arraycopy(ascii("%PDF-1.4"), 0, latePdfMarker, 2000, 8);
        assertThat(ContentSniffer.sniff(latePdfMarker)).as("marker beyond the first KB").isEmpty();
    }
}
