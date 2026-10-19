package com.mid.varagh.core.data.store

import android.content.ContentProvider
import android.content.ContentValues
import android.database.Cursor
import android.database.MatrixCursor
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.provider.OpenableColumns
import java.io.File
import java.io.FileNotFoundException
import java.io.IOException

/**
 * Serves protected books to the app itself. It is `exported="false"` and grants no URI permissions,
 * so only this app can open its URIs; the reader, hashing and cover rendering therefore keep using
 * plain ContentResolver calls and do not know about encryption.
 *
 * Opening decrypts into a private temporary file, opens a read-only descriptor and deletes the file
 * right away: the plaintext then exists only behind that open descriptor (nothing remains on disk,
 * not even if the process dies), and PdfRenderer gets the seekable descriptor it needs.
 */
class ProtectedContentProvider : ContentProvider() {

    private val crypto by lazy { ProtectedFileCrypto(AndroidKeystoreKeyWrapper()) }

    override fun onCreate(): Boolean = true

    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        val context = context ?: throw FileNotFoundException()
        if (mode != "r") throw SecurityException("Protected books are read-only")
        val source = ProtectedStore.resolve(context, uri) ?: throw FileNotFoundException()
        val tmpDir = File(context.noBackupFilesDir, TMP_DIR).apply { mkdirs() }
        val tmp = File.createTempFile("book", ".pdf", tmpDir) // createTempFile needs a prefix of at least 3 characters
        try {
            tmp.outputStream().use { crypto.decrypt(source, it) }
            return ParcelFileDescriptor.open(tmp, ParcelFileDescriptor.MODE_READ_ONLY)
        } catch (e: IOException) {
            throw FileNotFoundException("Protected book could not be opened")
        } finally {
            tmp.delete() // the open descriptor keeps the data readable; the name is gone immediately
        }
    }

    override fun query(uri: Uri, projection: Array<out String>?, selection: String?, selectionArgs: Array<out String>?, sortOrder: String?): Cursor? {
        val context = context ?: return null
        val file = ProtectedStore.resolve(context, uri) ?: return null
        val size = runCatching { crypto.plainLength(file) }.getOrDefault(0L)
        val columns = projection ?: arrayOf(OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE)
        return MatrixCursor(columns).apply {
            addRow(columns.map { column ->
                when (column) {
                    OpenableColumns.DISPLAY_NAME -> file.name
                    OpenableColumns.SIZE -> size
                    else -> null
                }
            })
        }
    }

    override fun getType(uri: Uri): String = "application/pdf"
    override fun insert(uri: Uri, values: ContentValues?): Uri? = throw UnsupportedOperationException()
    override fun update(uri: Uri, values: ContentValues?, selection: String?, selectionArgs: Array<out String>?): Int =
        throw UnsupportedOperationException()
    override fun delete(uri: Uri, selection: String?, selectionArgs: Array<out String>?): Int = throw UnsupportedOperationException()

    private companion object {
        const val TMP_DIR = "protected_tmp"
    }
}
