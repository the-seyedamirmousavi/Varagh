package com.mid.varagh.core.data.store

import android.content.Context
import android.graphics.pdf.PdfRenderer
import android.net.Uri
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.security.MessageDigest
import java.util.UUID
import android.graphics.pdf.PdfDocument as PdfWriter

/**
 * Proves on a real device what JVM tests cannot: the Android Keystore wrapper, the app-private
 * provider and PdfRenderer work together, nothing in plaintext stays on disk, and traversal URIs
 * resolve to nothing. Run with `./gradlew :core:data:connectedDebugAndroidTest`.
 */
@RunWith(AndroidJUnit4::class)
class ProtectedStoreDeviceTest {

    private val context: Context = ApplicationProvider.getApplicationContext()
    private val created = mutableListOf<File>()
    private val crypto = ProtectedFileCrypto(AndroidKeystoreKeyWrapper())

    @Before
    fun clean() = Unit

    @After
    fun cleanup() = created.forEach { it.delete() }

    private fun generatedPdf(pages: Int): File {
        val file = File(context.cacheDir, "gen-${UUID.randomUUID()}.pdf").also { created += it }
        val writer = PdfWriter()
        repeat(pages) { index ->
            val page = writer.startPage(PdfWriter.PageInfo.Builder(300, 400, index + 1).create())
            page.canvas.drawText("page ${index + 1}", 40f, 60f, android.graphics.Paint())
            writer.finishPage(page)
        }
        file.outputStream().use(writer::writeTo)
        writer.close()
        return file
    }

    private fun protect(plain: File): Pair<File, Uri> {
        val target = File(ProtectedStore.directory(context), "test-${UUID.randomUUID()}.${ProtectedStore.EXTENSION}").also { created += it }
        crypto.encrypt(plain, target)
        return target to ProtectedStore.uriFor(context, target)
    }

    @Test
    fun theReaderCanOpenAnEncryptedBookThroughTheProvider() {
        val plain = generatedPdf(3)
        val (protectedFile, uri) = protect(plain)
        assertFalse("ciphertext must not start with a PDF header", protectedFile.readBytes().copyOf(8).decodeToString().contains("%PDF"))

        context.contentResolver.openFileDescriptor(uri, "r")!!.use { pfd ->
            PdfRenderer(pfd).use { renderer ->
                assertEquals(3, renderer.pageCount)
                renderer.openPage(0).use { assertEquals(300, it.width) }
            }
        }
        val digest = MessageDigest.getInstance("SHA-256")
        context.contentResolver.openInputStream(uri)!!.use { input ->
            val buffer = ByteArray(8192)
            while (true) { val n = input.read(buffer); if (n < 0) break; digest.update(buffer, 0, n) }
        }
        assertTrue(digest.digest().contentEquals(MessageDigest.getInstance("SHA-256").digest(plain.readBytes())))
    }

    @Test
    fun noPlaintextRemainsOnDiskAfterOpening() {
        val (_, uri) = protect(generatedPdf(1))
        context.contentResolver.openFileDescriptor(uri, "r")!!.use { }
        val leftovers = File(context.noBackupFilesDir, "protected_tmp").list().orEmpty()
        assertTrue("temporary plaintext files left behind: ${leftovers.toList()}", leftovers.isEmpty())
    }

    @Test
    fun theProviderIsReadOnlyAndRejectsTraversal() {
        val (_, uri) = protect(generatedPdf(1))
        val writable = runCatching { context.contentResolver.openFileDescriptor(uri, "rw") }
        assertTrue("write access must be refused", writable.isFailure)
        val traversal = Uri.parse("content://${ProtectedStore.authority(context)}/varagh-protected/..%2F..%2Ffiles%2Fdatastore")
        assertNull(ProtectedStore.resolve(context, traversal))
        assertNull(ProtectedStore.resolve(context, Uri.parse("content://other.authority/varagh-protected/x.vpdf")))
    }
}
