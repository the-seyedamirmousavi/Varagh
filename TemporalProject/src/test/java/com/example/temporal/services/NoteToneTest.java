package com.example.temporal.services;

import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class NoteToneTest {
    @Test void flagsBookishPhrasingWithoutMatchingInsideWords() {
        assertTrue(TextBatch.formalNote("شهرزاد قصه را قطع می‌کند."));
        assertTrue(TextBatch.formalNote("نمی‌خواهد قصه تمام شود."));
        assertFalse(TextBatch.formalNote("چرا شهرزاد قصه رو درست سر جای هیجان‌انگیزش ول می‌کنه؟"));
    }
}
