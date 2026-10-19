package com.mid.varagh.core.data.store

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.core.stringSetPreferencesKey
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.NewBook
import com.mid.varagh.core.model.PurchasedBook
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withContext
import okhttp3.OkHttpClient
import okhttp3.Request
import java.io.File
import java.io.FileOutputStream
import java.io.IOException
import java.io.OutputStream
import java.security.MessageDigest
import javax.inject.Inject

/**
 * Downloads purchased PDFs and keeps them as ordinary library books, so the existing reader opens
 * them unchanged, while making sure the file cannot leave the app:
 *
 * 1. the download is authenticated (the shared OkHttp client adds the bearer token), resumable with
 *    HTTP Range, and verified against the SHA-256 the server announced;
 * 2. the verified PDF is encrypted with a per-file key wrapped by the Android Keystore
 *    ([ProtectedFileCrypto]) and the plaintext is deleted;
 * 3. the library book points at a content URI of the app's private, non-exported provider.
 *
 * Downloads we made are remembered in DataStore so a refund can remove exactly those local copies
 * ([reconcile]); a PDF the reader imported themselves is never touched.
 */
class PurchasedContentRepositoryImpl @Inject constructor(
    @ApplicationContext private val context: Context,
    private val client: OkHttpClient,
    private val flags: FeatureFlags,
    private val books: BookRepository,
    private val files: BookFileRepository,
    private val store: DataStore<Preferences>,
) : PurchasedContentRepository {

    private val crypto = ProtectedFileCrypto(AndroidKeystoreKeyWrapper())
    private val dir: File get() = ProtectedStore.directory(context)

    private data class Entry(val localBookId: Long, val path: String, val sha256: String) {
        val isLegacyPlain: Boolean get() = !path.endsWith(".${ProtectedStore.EXTENSION}")
    }

    private fun key(bookId: String) = stringPreferencesKey("$PREFIX$bookId")

    private fun parse(value: String): Entry? = value.split('|', limit = 3).takeIf { it.size == 3 }?.let {
        Entry(it[0].toLongOrNull() ?: return null, it[2], it[1])
    }

    private suspend fun entry(bookId: String): Entry? = store.data.first()[key(bookId)]?.let(::parse)

    private suspend fun remember(bookId: String, entry: Entry) {
        store.edit { it[key(bookId)] = "${entry.localBookId}|${entry.sha256}|${entry.path}" }
    }

    override suspend fun openPdf(book: PurchasedBook, onProgress: (Float) -> Unit): Long = open(book, onProgress, free = false)

    override suspend fun openFreePdf(book: PurchasedBook, onProgress: (Float) -> Unit): Long = open(book, onProgress, free = true)

    private suspend fun open(book: PurchasedBook, onProgress: (Float) -> Unit, free: Boolean): Long = withContext(Dispatchers.IO) {
        val id = book.book.id
        val sha = book.pdfSha256 ?: throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")

        entry(id)?.let { known ->
            if (known.sha256 == sha && File(known.path).isFile) {
                val local = books.getBook(known.localBookId)
                if (local != null) {
                    if (known.isLegacyPlain) protectLegacy(id, known)
                    return@withContext local.id
                }
            }
        }
        val target = File(dir, "$id-${sha.take(16)}.${ProtectedStore.EXTENSION}")
        if (!target.isFile) download(id, sha, target, book.pdfSizeBytes, onProgress)

        val uri = ProtectedStore.uriFor(context, target).toString()
        val info = files.inspect(uri) // proves it is a readable PDF and hashes the decrypted content again
        if (info.fileHash != sha) {
            target.delete()
            throw VaraghException.CorruptDownload()
        }
        books.findByHash(sha)?.let { existing ->
            // The reader already has this exact PDF in their library: keep theirs, drop our duplicate copy.
            if (existing.fileUri != uri) target.delete()
            return@withContext existing.id
        }
        val localId = books.addBook(
            NewBook(
                title = book.book.title,
                author = book.book.author,
                fileUri = uri,
                fileHash = sha,
                pageCount = info.pageCount,
                coverPath = files.renderCover(uri, sha),
            ),
        )
        remember(id, Entry(localId, target.absolutePath, sha))
        if (free) store.edit { it[FREE_IDS] = (it[FREE_IDS] ?: emptySet()) + id }
        localId
    }

    private suspend fun download(bookId: String, sha: String, target: File, expectedSize: Long?, onProgress: (Float) -> Unit) {
        val part = File(target.parentFile, "$bookId-${sha.take(16)}.part")
        val url = flags.apiBaseUrl.let { if (it.endsWith("/")) it else "$it/" } + "books/$bookId/content"
        var restarted = false
        while (true) {
            val offset = if (part.isFile) part.length() else 0L
            val request = Request.Builder().url(url).apply {
                if (offset > 0) {
                    header("Range", "bytes=$offset-")
                    header("If-Range", "\"$sha\"") // if the file changed, the server sends it whole instead
                }
            }.build()
            val call = client.newCall(request)
            val handle = currentCoroutineContext()[Job]?.invokeOnCompletion { call.cancel() }
            try {
                call.execute().use { response ->
                    when {
                        response.code == 416 && !restarted -> { // our partial file does not fit: start over
                            part.delete()
                            restarted = true
                            return@use
                        }
                        response.code == 401 -> throw VaraghException.Unauthorized()
                        response.code == 403 -> throw VaraghException.Forbidden("NOT_ENTITLED")
                        response.code == 404 -> throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")
                        !response.isSuccessful -> throw VaraghException.Server(response.code)
                    }
                    val append = response.code == 206 && offset > 0
                    val start = if (append) offset else 0L
                    val total = expectedSize ?: (start + response.body.contentLength()).takeIf { response.body.contentLength() > 0 }
                    var done = start
                    response.body.byteStream().use { input ->
                        FileOutputStream(part, append).use { output ->
                            val buffer = ByteArray(64 * 1024)
                            while (true) {
                                currentCoroutineContext().ensureActive()
                                val read = input.read(buffer)
                                if (read < 0) break
                                output.write(buffer, 0, read)
                                done += read
                                if (total != null && total > 0) onProgress((done.toFloat() / total).coerceIn(0f, 1f))
                            }
                        }
                    }
                    if (sha256(part) != sha) {
                        part.delete()
                        throw VaraghException.CorruptDownload()
                    }
                    // Only now, with a verified file, does it become protected content; the plaintext is removed.
                    try {
                        crypto.encrypt(part, target)
                    } finally {
                        part.delete()
                    }
                    onProgress(1f)
                    return
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException) {
                throw e
            } catch (e: IOException) {
                throw VaraghException.Network(e)
            } finally {
                handle?.dispose()
            }
        }
    }

    /**
     * Encrypts a download made before protection existed (a plain file in the private directory),
     * re-points its library book at the protected copy, and removes the plaintext only after the
     * encrypted copy has been proven to decrypt to the same SHA-256.
     */
    private suspend fun protectLegacy(bookId: String, entry: Entry) {
        val plain = File(entry.path)
        if (!plain.isFile || plain.parentFile?.canonicalFile != dir.canonicalFile) return
        val target = File(dir, plain.nameWithoutExtension + "." + ProtectedStore.EXTENSION)
        if (!target.isFile) crypto.encrypt(plain, target)
        val digest = MessageDigest.getInstance("SHA-256")
        crypto.decrypt(target, object : OutputStream() {
            override fun write(b: Int) = digest.update(b.toByte())
            override fun write(b: ByteArray, off: Int, len: Int) = digest.update(b, off, len)
        })
        if (digest.digest().toHex() != entry.sha256) {
            target.delete()
            return // keep the plain file; try again next time
        }
        books.updateFileUri(entry.localBookId, ProtectedStore.uriFor(context, target).toString())
        remember(bookId, Entry(entry.localBookId, target.absolutePath, entry.sha256))
        plain.delete()
    }

    override suspend fun protectLegacyDownloads() = withContext(Dispatchers.IO) {
        for ((preferenceKey, value) in store.data.first().asMap()) {
            if (!preferenceKey.name.startsWith(PREFIX)) continue
            val entry = (value as? String)?.let(::parse) ?: continue
            if (entry.isLegacyPlain) {
                runCatching { protectLegacy(preferenceKey.name.removePrefix(PREFIX), entry) }
            }
        }
    }

    override suspend fun reconcile(owned: Collection<PurchasedBook>) = withContext(Dispatchers.IO) {
        // Free books fetched without an account have no purchase record; they are the reader's to keep.
        val ownedIds = owned.map { it.book.id }.toSet() + store.data.first()[FREE_IDS].orEmpty()
        for ((preferenceKey, value) in store.data.first().asMap()) {
            if (!preferenceKey.name.startsWith(PREFIX)) continue
            val bookId = preferenceKey.name.removePrefix(PREFIX)
            if (bookId in ownedIds) continue
            val entry = (value as? String)?.let(::parse) ?: continue
            books.deleteBook(entry.localBookId)
            File(entry.path).takeIf { it.canonicalFile.parentFile == dir.canonicalFile }?.delete()
            store.edit { it.remove(stringPreferencesKey(preferenceKey.name)) }
        }
    }

    private fun sha256(file: File): String {
        val digest = MessageDigest.getInstance("SHA-256")
        file.inputStream().use { input ->
            val buffer = ByteArray(64 * 1024)
            while (true) {
                val read = input.read(buffer)
                if (read < 0) break
                digest.update(buffer, 0, read)
            }
        }
        return digest.digest().toHex()
    }

    private fun ByteArray.toHex() = joinToString("") { "%02x".format(it) }

    private companion object {
        const val PREFIX = "purchased_download_"
        val FREE_IDS = stringSetPreferencesKey("free_download_ids")
    }
}
