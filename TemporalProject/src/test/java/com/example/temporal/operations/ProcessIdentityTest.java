package com.example.temporal.operations;

import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class ProcessIdentityTest {
    private static BaseOperation stage(int version, String language) {
        return new BaseOperation("BUILD_POSTER", version, language) {
            protected void execute() {}
        };
    }

    @Test void rejectsMissingIdentityBeforeProcessing() {
        assertThrows(IllegalArgumentException.class, () -> stage(0, "fa"));
        assertThrows(IllegalArgumentException.class, () -> stage(-1, "fa"));
        assertThrows(IllegalArgumentException.class, () -> stage(1, null));
        assertThrows(IllegalArgumentException.class, () -> stage(1, ""));
    }

    @Test void normalizedIdentityKeepsProcessVersionAndRegion() {
        var operation = stage(3,"PT_br");
        assertEquals("pt-BR", operation.getLanguage());
        assertEquals(3, operation.getVersion());
        assertEquals("BUILD_POSTER", operation.getStage());
    }
}
