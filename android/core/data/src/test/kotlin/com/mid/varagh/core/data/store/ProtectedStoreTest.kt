package com.mid.varagh.core.data.store

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ProtectedStoreTest {

    @Test
    fun `only plain protected-file names are accepted`() {
        assertEquals("abc-123.vpdf", ProtectedStore.fileNameOrNull("abc-123.vpdf"))
        assertEquals("0b9f-1.2.vpdf", ProtectedStore.fileNameOrNull("0b9f-1.2.vpdf"))
        for (bad in listOf("../x.vpdf", "a/b.vpdf", "a\b.vpdf", "x.pdf", "x.vpdf.part", "..vpdf", "a..b.vpdf", "", ".vpdf", "a b.vpdf", "x%2f.vpdf", "x.vpdf/")) {
            assertNull(bad, ProtectedStore.fileNameOrNull(bad))
        }
    }
}
