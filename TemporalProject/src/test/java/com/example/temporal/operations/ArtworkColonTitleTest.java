package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class ArtworkColonTitleTest {
    @Test void stripsColonAndAllFollowingTitleTextInBothFormats() {
        for (boolean poster : new boolean[]{false, true}) {
            String prompt = ManualDesignPrompt.build("The Sea: Hidden journey: Volume 2", "Author", "English", poster);
            assertTrue(prompt.contains("Title: “The Sea”"));
            assertFalse(prompt.contains("Hidden journey"));
            assertFalse(prompt.contains("Volume 2"));
            assertTrue(prompt.contains("Author: “Author”"));
            String persian = ManualDesignPrompt.build("دریا : سفر پنهان", "نویسنده", "Persian", poster);
            assertTrue(persian.contains("Title: “دریا”"));
            assertFalse(persian.contains("سفر پنهان"));
            String wide = ManualDesignPrompt.build("دریا：سفر پنهان", "نویسنده", "Persian", poster);
            assertTrue(wide.contains("Title: “دریا”"));
            assertFalse(wide.contains("سفر پنهان"));
        }
    }

    @Test void keepsPlainTitlesAndExistingSemicolonRule() {
        for (boolean poster : new boolean[]{false, true}) {
            var plain = ManualDesignPrompt.build("The Sea", "Author", "English", poster);
            assertTrue(plain.contains("Title: “The Sea”"));
            var previous = ManualDesignPrompt.build("The Sea; A journey", "Author", "English", poster);
            assertTrue(previous.contains("Title: “The Sea”"));
            assertTrue(previous.contains("Subtitle for scene context only: A journey"));
            assertFalse(previous.substring(previous.indexOf("Visible text in")).contains("A journey"));
        }
    }

    @Test void emptyMainTitleIsRejectedInsteadOfPrintingSubtitle() {
        assertThrows(IllegalArgumentException.class,
                () -> ManualDesignPrompt.build(": Subtitle", "Author", "English", false));
    }
}
