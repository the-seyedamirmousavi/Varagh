package com.mid.varagh

import org.junit.Assert.*
import org.junit.Test
import java.io.File

class ReleaseTest {
    private val next = Release(18, "1.4.13", 3, "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad")
    @Test fun versionAndDeferral() {
        assertTrue(next.eligible(17, 17, 100, 1))
        assertFalse(next.eligible(18, 0, 0, 1))
        assertFalse(next.eligible(19, 0, 0, 1))
        assertFalse(next.eligible(17, 18, 100, 99))
        assertTrue(next.eligible(17, 18, 100, 100))
        assertFalse(next.copy(bytes = 0).eligible(17, 0, 0, 1))
        assertFalse(next.copy(sha = "bad").eligible(17, 0, 0, 1))
    }

    @Test fun corruptedOrIncompleteFilesNeverPass() {
        val file = File.createTempFile("update", ".part")
        try {
            next.verifyDownload("abc".byteInputStream(), file) {}
            assertEquals("abc", file.readText())
            for (bad in listOf("ab", "abd", "abcd")) {
                assertTrue(runCatching { next.verifyDownload(bad.byteInputStream(), file) {} }.isFailure)
            }
        } finally { file.delete() }
    }
}
