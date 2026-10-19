package com.mid.varagh.core.data.annotation

import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.pdf.PdfRenderer
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.os.Process
import android.util.Log
import com.mid.varagh.core.data.store.ProtectedStore
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.EmbeddedPdf
import com.mid.varagh.core.domain.repository.PdfAnnotationWriter
import com.mid.varagh.core.model.PageAnnotation
import com.tom_roush.pdfbox.android.PDFBoxResourceLoader
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.io.File
import java.io.FileNotFoundException
import java.io.IOException
import java.security.MessageDigest
import javax.inject.Inject

/**
 * Replaces a personal book's PDF with a copy that has the reader's annotations embedded.
 *
 * Replacing a user's file is the riskiest thing this app does, so it is done defensively:
 *  1. the original is copied to private storage first (and kept until the end);
 *  2. the edited PDF is produced in a temporary file and must open in PdfRenderer with the same
 *     number of pages before the original is touched;
 *  3. the original is overwritten in place, then read back and compared by SHA-256;
 *  4. if any step after (2) fails, the original bytes are written back.
 * The app must already hold write access to the document ([VaraghException.WriteAccessRequired]
 * otherwise); this class never asks for it and never writes to a protected store book.
 */
class PdfBoxAnnotationWriter @Inject constructor(
    @ApplicationContext private val context: Context,
) : PdfAnnotationWriter {

    private val embedder = PdfAnnotationEmbedder()

    override suspend fun embed(fileUri: String, annotations: List<PageAnnotation>): EmbeddedPdf = withContext(Dispatchers.IO) {
        val uri = Uri.parse(fileUri)
        if (uri.authority == ProtectedStore.authority(context)) throw VaraghException.ProtectedContent()
        if (!canWrite(uri)) throw VaraghException.WriteAccessRequired()
        PDFBoxResourceLoader.init(context)

        val work = File(context.cacheDir, "annotate").apply { mkdirs() }
        val original = File(work, "original.pdf")
        val edited = File(work, "edited.pdf")
        val backup = File(File(context.filesDir, "annotation_backups").apply { mkdirs() }, "${uri.toString().hashCode()}.pdf")
        try {
            copyTo(uri, original)
            if (original.length() > MAX_BYTES) throw VaraghException.InvalidFile(IOException("PDF is too large to edit"))
            val pages = try {
                embedder.embed(original, edited, annotations)
            } catch (e: Exception) {
                throw VaraghException.InvalidFile(e)
            }
            if (pageCountOf(edited) != pages) throw VaraghException.InvalidFile(IOException("Edited PDF did not verify"))
            val editedSha = sha256(edited)

            original.copyTo(backup, overwrite = true)
            try {
                overwrite(uri, edited)
                if (sha256Of(uri) != editedSha) throw IOException("The saved file did not read back correctly")
            } catch (e: Exception) {
                Log.w(TAG, "Saving failed, restoring the original", e)
                runCatching { overwrite(uri, backup) }.onFailure { Log.e(TAG, "Restoring the original failed; backup kept", it) }
                throw if (e is VaraghException) e else VaraghException.FileUnavailable(e)
            }
            backup.delete()
            EmbeddedPdf(editedSha, pages)
        } finally {
            original.delete()
            edited.delete()
        }
    }

    private fun canWrite(uri: Uri): Boolean = when (uri.scheme) {
        "file" -> uri.path?.let { File(it).canWrite() } == true
        "content" -> context.contentResolver.persistedUriPermissions.any { it.uri == uri && it.isWritePermission } ||
            context.checkUriPermission(uri, Process.myPid(), Process.myUid(), Intent.FLAG_GRANT_WRITE_URI_PERMISSION) ==
            PackageManager.PERMISSION_GRANTED
        else -> false
    }

    private fun copyTo(uri: Uri, target: File) {
        try {
            val input = context.contentResolver.openInputStream(uri) ?: throw VaraghException.FileUnavailable()
            input.use { i -> target.outputStream().use { o -> i.copyTo(o, BUFFER) } }
        } catch (e: FileNotFoundException) {
            throw VaraghException.FileUnavailable(e)
        } catch (e: SecurityException) {
            throw VaraghException.FileUnavailable(e)
        }
    }

    /** "wt" truncates and rewrites the document in place. */
    private fun overwrite(uri: Uri, source: File) {
        val output = try {
            context.contentResolver.openOutputStream(uri, "wt")
        } catch (e: SecurityException) {
            throw VaraghException.WriteAccessRequired()
        } ?: throw VaraghException.FileUnavailable()
        output.use { o -> source.inputStream().use { it.copyTo(o, BUFFER) } }
    }

    private fun pageCountOf(file: File): Int =
        ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY).use { pfd -> PdfRenderer(pfd).use { it.pageCount } }

    private fun sha256(file: File): String = digest { buffer -> file.inputStream().use { buffer(it) } }

    private fun sha256Of(uri: Uri): String = digest { read ->
        (context.contentResolver.openInputStream(uri) ?: throw VaraghException.FileUnavailable()).use { read(it) }
    }

    private fun digest(feed: ((java.io.InputStream) -> Unit) -> Unit): String {
        val digest = MessageDigest.getInstance("SHA-256")
        feed { input ->
            val buffer = ByteArray(BUFFER)
            while (true) {
                val n = input.read(buffer)
                if (n < 0) break
                digest.update(buffer, 0, n)
            }
        }
        return digest.digest().joinToString("") { "%02x".format(it) }
    }

    private companion object {
        const val TAG = "VaraghAnnotations"
        const val BUFFER = 64 * 1024
        const val MAX_BYTES = 300L * 1024 * 1024
    }
}
