package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class BookLayoutTest {
    @Test void removesOnlyTrailingEditorialMaterial() {
        String story="پایان نمایشنامه.\n".repeat(12).strip();
        assertEquals(story,BookLayout.clean(story+"\r\n\r\n**یادداشت‌های رونویس**\r\nخطاهای حروف‌چینی"));
        assertEquals(story,BookLayout.clean(story+"\n   Transcriber’s Notes\n\nTranscribed from ..."));
        assertEquals(story+"\nیادداشت‌های نویسنده\nپایان",BookLayout.clean(story+"\nیادداشت‌های نویسنده\nپایان"));
    }

    @Test void dialogueIsEscapedAndVerseLinesStaySeparate() {
        String html=BookLayout.paragraphs("مری—سلام <متن>\n\n(می‌رود.)\n\nیک\nدو");
        assertTrue(html.contains("<b>مری"));
        assertTrue(html.contains("&lt;متن&gt;"));
        assertTrue(html.contains("class='direction'"));
        assertTrue(html.contains("یک<br>دو"));
    }
}
