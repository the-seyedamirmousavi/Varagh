package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class ArchivedTranslationTest {
    @Test void lettersAreTranslatedWithoutBorrowingTheFirstChapter() {
        String source="Letter 1\r\nLetter 2\r\nChapter 1\r\nGeneva\r\nChapter 2\r\nScience";
        var archive=new ArchivedTranslation(source,"---\nlang: fa\n---\n## فصل یک\nژنو\n## فصل دو\nدانش");
        int a=source.indexOf("Chapter 1"),b=source.indexOf("Chapter 2");
        assertEquals(a,archive.limit(0,source.length()));
        assertEquals("",archive.hint(0,a,source.length()));
        assertTrue(archive.hint(a,b,source.length()).contains("ژنو"));
        assertFalse(archive.hint(a,b,source.length()).contains("دانش"));
        assertTrue(archive.hint(b,source.length(),source.length()).contains("دانش"));
    }
}
