package com.mid.varagh.core.model

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class BookProtectionTest {

    private fun book(uri: String) = Book(1, "t", null, uri, "h", 10, null, 0, null, null, ReadingStatus.READING, null, null)

    @Test
    fun `only files in the private store directory are protected`() {
        assertTrue(book("file:///data/user/0/com.mid.varagh/files/purchased/x.pdf").isStoreDownload)
        assertFalse(book("content://com.android.externalstorage.documents/document/primary%3ADocuments%2Fbook.pdf").isStoreDownload)
        assertTrue(book("content://com.mid.varagh.protected/varagh-protected/abc-123.vpdf").isStoreDownload)
        assertFalse(book("content://media/external/file/42").isStoreDownload)
        // A personal file that merely has "purchased" in its name is not protected.
        assertFalse(book("content://docs/document/purchased.pdf").isStoreDownload)
        assertFalse(book("file:///sdcard/Documents/purchased-notes.pdf").isStoreDownload)
    }
}
