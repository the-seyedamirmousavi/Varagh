package com.mid.varagh.core.data.store

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.core.stringSetPreferencesKey
import com.mid.varagh.core.database.dao.BookDao
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.StoreRepository
import kotlinx.coroutines.delay
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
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
import kotlinx.coroutines.flow.map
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
 *
 * A book can be downloaded in several languages ([PurchasedBook.language]); each one is its own verified,
 * protected file and its own library book. They are remembered as "<bookId>" (the original, the same key as
 * before editions existed) and "<bookId>@<language>".
 */
class PurchasedContentRepositoryImpl @Inject constructor(
    @ApplicationContext private val context: Context,
    private val client: OkHttpClient,
    private val flags: FeatureFlags,
    private val books: BookRepository,
    private val files: BookFileRepository,
    private val store: DataStore<Preferences>,
    private val catalog: StoreRepository,
    private val bookDao: BookDao,
) : PurchasedContentRepository {

    private val downloadLock = Mutex()
    private val refreshLock = Mutex()
    private val crypto = ProtectedFileCrypto(AndroidKeystoreKeyWrapper())
    private val dir: File get() = ProtectedStore.directory(context)

    private data class Entry(val localBookId: Long, val path: String, val sha256: String) {
        val isLegacyPlain: Boolean get() = !path.endsWith(".${ProtectedStore.EXTENSION}")
    }

    /** "<bookId>" for the original edition, "<bookId>@<language>" for a translation. */
    private fun name(bookId: String, language: String?) = if (language == null) bookId else "$bookId@$language"

    private fun key(name: String) = stringPreferencesKey("$PREFIX$name")

    private fun parse(value: String): Entry? = value.split('|', limit = 3).takeIf { it.size == 3 }?.let {
        Entry(it[0].toLongOrNull() ?: return null, it[2], it[1])
    }

    private suspend fun entry(name: String): Entry? = store.data.first()[key(name)]?.let(::parse)

    private suspend fun remember(name: String, entry: Entry) {
        store.edit { it[key(name)] = "${entry.localBookId}|${entry.sha256}|${entry.path}" }
    }

    override suspend fun openPdf(book: PurchasedBook, onProgress: (Float) -> Unit): Long = open(book, onProgress, free = false)

    override suspend fun openFreePdf(book: PurchasedBook, onProgress: (Float) -> Unit): Long = open(book, onProgress, free = true)

    private suspend fun open(book: PurchasedBook, onProgress: (Float) -> Unit, free: Boolean): Long =
        withContext(Dispatchers.IO) { downloadLock.withLock { openLocked(book, onProgress, free) } }

    private suspend fun openLocked(book: PurchasedBook, onProgress: (Float) -> Unit, free: Boolean): Long {
        val id = book.book.id
        val name = name(id, book.language)
        val sha = book.pdfSha256 ?: throw VaraghException.NotFound("PDF", "CONTENT_NOT_AVAILABLE")

        entry(name)?.let { known ->
            if (known.sha256 == sha && File(known.path).isFile) {
                val local = books.getBook(known.localBookId)
                if (local != null) {
                    if (known.isLegacyPlain) protectLegacy(name, known)
                    return local.id
                }
            }
        }
        val target = downloadTarget(book, sha)

        if (!target.isFile) download(id, book.language, sha, target, book.pdfSizeBytes, onProgress)

        val uri = ProtectedStore.uriFor(context, target).toString()
        val info = files.inspect(uri) // proves it is a readable PDF and hashes the decrypted content again
        if (info.fileHash != sha) {
            target.delete()
            throw VaraghException.CorruptDownload()
        }
        books.findByHash(sha)?.let { existing ->
            // The reader already has this exact PDF in their library: keep theirs, drop our duplicate copy.
            if (existing.fileUri != uri) target.delete()
            return existing.id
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
        remember(name, Entry(localId, target.absolutePath, sha))
        if (free) store.edit { it[FREE_IDS] = (it[FREE_IDS] ?: emptySet()) + id }
        return localId
    }

    private fun downloadTarget(book: PurchasedBook, sha: String): File {
        val fileName = listOfNotNull(book.book.id, book.language, sha.take(16)).joinToString("-")
        return File(dir, "$fileName.${ProtectedStore.EXTENSION}")
    }

    override suspend fun refreshDownloadedBooks(): Unit = withContext(Dispatchers.IO) {
        if (!refreshLock.tryLock()) return@withContext
        try {
            val names = store.data.first().asMap().mapNotNull { (pref, value) ->
                pref.name.takeIf { it.startsWith(PREFIX) && value is String }?.removePrefix(PREFIX)
            }.groupBy { it.substringBefore('@') }
            for ((id, editions) in names) {
                try {
                    val detail = catalog.book(id)
                    for (name in editions) {
                        val language = name.substringAfter('@', "")
                        val latest = if (language.isEmpty()) detail.asDownload(0)
                        else detail.editions.firstOrNull { it.language == language && !it.original }?.let { detail.download(it, 0) }
                        if (latest != null) downloadLock.withLock { replaceDownload(name, latest) }
                    }
                } catch (cancelled: CancellationException) {
                    throw cancelled
                } catch (failure: VaraghException.Server) {
                    if (failure.code == 429 || failure.code >= 500) break
                } catch (_: VaraghException.Network) {
                    break
                } catch (_: VaraghException) {
                    // The previous download remains available if access or the new file cannot be verified.
                } catch (_: IOException) {
                    // Keep the existing entry on storage failure.
                }
                delay(750)
            }
        } finally {
            refreshLock.unlock()
        }
    }

    private suspend fun replaceDownload(name: String, latest: PurchasedBook) {
        val known = entry(name) ?: return
        val local = books.getBook(known.localBookId) ?: return
        val sha = latest.pdfSha256?.takeIf { it.matches(Regex("[a-fA-F0-9]{64}")) } ?: return
        if (books.findByHash(sha)?.let { it.id != local.id } == true) return
        val previous = File(known.path)
        if (known.isLegacyPlain || previous.canonicalFile.parentFile != dir.canonicalFile) return
        if (known.sha256 == sha && local.fileHash == sha && previous.isFile) return
        val target = downloadTarget(latest, sha)
        val uri = ProtectedStore.uriFor(context, target).toString()
        if (local.fileUri == uri && local.fileHash == sha && target.isFile) {
            remember(name, Entry(local.id, target.absolutePath, sha))
            return
        }
        if (local.fileUri != ProtectedStore.uriFor(context, previous).toString()) return
        if (!target.isFile) download(latest.book.id, latest.language, sha, target, latest.pdfSizeBytes) {}
        val info = files.inspect(uri)
        if (info.fileHash != sha || info.pageCount <= 0) throw VaraghException.CorruptDownload()
        val cover = files.renderCover(uri, sha)
        if (bookDao.replaceDownloadedFile(local.id, local.fileUri, uri, sha, info.pageCount, cover) != 1) return
        remember(name, Entry(local.id, target.absolutePath, sha))
        if (previous != target) previous.delete()
    }

    private suspend fun download(bookId: String, language: String?, sha: String, target: File, expectedSize: Long?, onProgress: (Float) -> Unit) {
        val part = File(target.parentFile, "${target.nameWithoutExtension}.part")
        val edition = language?.let { "?language=" + java.net.URLEncoder.encode(it, "UTF-8") }.orEmpty()
        val url = flags.apiBaseUrl.let { if (it.endsWith("/")) it else "$it/" } + "books/$bookId/content$edition"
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
    private suspend fun protectLegacy(name: String, entry: Entry) {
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
        remember(name, Entry(entry.localBookId, target.absolutePath, entry.sha256))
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
            // Owning a book covers every language of it.
            val bookId = preferenceKey.name.removePrefix(PREFIX).substringBefore('@')
            if (bookId in ownedIds) continue
            val entry = (value as? String)?.let(::parse) ?: continue
            books.deleteBook(entry.localBookId)
            File(entry.path).takeIf { it.canonicalFile.parentFile == dir.canonicalFile }?.delete()
            store.edit { it.remove(stringPreferencesKey(preferenceKey.name)) }
        }
    }

    override suspend fun downloadedBookId(bookId: String, language: String): Long? = withContext(Dispatchers.IO) {
        val name = if (language.isBlank()) bookId else "$bookId@$language"
        val entry = store.data.first()[key(name)]?.let(::parse) ?: return@withContext null
        entry.localBookId.takeIf { File(entry.path).isFile && books.getBook(it) != null }
    }

    override suspend fun downloadedEditions(bookId: String): Set<String> = withContext(Dispatchers.IO) {
        val found = mutableSetOf<String>()
        for ((preferenceKey, value) in store.data.first().asMap()) {
            val name = preferenceKey.name.takeIf { it.startsWith(PREFIX) }?.removePrefix(PREFIX) ?: continue
            if (name != bookId && !name.startsWith("$bookId@")) continue
            val entry = (value as? String)?.let(::parse) ?: continue
            if (!File(entry.path).isFile || books.getBook(entry.localBookId) == null) continue // removed by the reader
            found += if (name == bookId) PurchasedContentRepository.ORIGINAL else name.substringAfter('@')
        }
        found
    }

    override suspend fun catalogIdForDownload(localBookId: Long): String? =
        store.data.first().asMap().entries.firstNotNullOfOrNull { (preferenceKey, value) ->
            val name = preferenceKey.name.takeIf { it.startsWith(PREFIX) }?.removePrefix(PREFIX)
                ?: return@firstNotNullOfOrNull null
            val entry = (value as? String)?.let(::parse)
            name.substringBefore('@').takeIf { entry?.localBookId == localBookId }
        }

    override fun observeDownloadCatalogIds() = store.data.map { preferences ->
        preferences.asMap().entries.mapNotNull { (preferenceKey, value) ->
            val name = preferenceKey.name.takeIf { it.startsWith(PREFIX) }?.removePrefix(PREFIX)
                ?: return@mapNotNull null
            val entry = (value as? String)?.let(::parse) ?: return@mapNotNull null
            entry.localBookId to name.substringBefore('@')
        }.toMap()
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
