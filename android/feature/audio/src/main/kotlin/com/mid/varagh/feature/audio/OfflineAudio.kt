package com.mid.varagh.feature.audio

import android.content.Context
import android.net.Uri
import androidx.media3.common.C
import androidx.media3.common.util.UnstableApi
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.TransferListener
import com.google.crypto.tink.KeyTemplates
import com.google.crypto.tink.RegistryConfiguration
import com.google.crypto.tink.StreamingAead
import com.google.crypto.tink.integration.android.AndroidKeysetManager
import com.google.crypto.tink.streamingaead.StreamingAeadConfig
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.model.*
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.File
import java.io.IOException
import java.nio.ByteBuffer
import java.nio.channels.SeekableByteChannel
import java.security.MessageDigest
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.*
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONArray
import org.json.JSONObject

@Singleton
class OfflineAudio @Inject constructor(
    @ApplicationContext private val context: Context,
    private val http: OkHttpClient,
    private val auth: AuthRepository,
) {
    private val lock = Mutex()
    private val revision = MutableStateFlow(0)
    private val crypto by lazy {
        StreamingAeadConfig.register()
        AndroidKeysetManager.Builder().withSharedPref(context, "audio_keys", "private_audio")
            .withKeyTemplate(KeyTemplates.get("AES256_GCM_HKDF_1MB"))
            .withMasterKeyUri("android-keystore://varagh_offline_audio")
            .build().keysetHandle.getPrimitive(RegistryConfiguration.get(), StreamingAead::class.java)
    }
    private fun hash(value: String) = MessageDigest.getInstance("SHA-256").digest(value.toByteArray()).joinToString("") { "%02x".format(it) }
    private fun scope(state: AuthState) = when (state) {
        is AuthState.SignedIn -> hash("account:" + state.userId.takeIf { it.isNotBlank() }.orEmpty().ifEmpty { throw IOException("Account unavailable") })
        else -> hash("guest")
    }
    private fun folder(owner: String) = File(context.noBackupFilesDir, "audio/$owner")
    val titles = combine(auth.authState, revision) { state, _ ->
        runCatching { folder(scope(state)).listFiles().orEmpty().mapNotNull { entry ->
            File(entry, "index").takeIf { it.isFile }?.let { JSONObject(it.readText()).let { j -> j.getString("id") to j.getString("title") } }
        }.sortedBy { it.second } }.getOrDefault(emptyList())
    }.flowOn(Dispatchers.IO)

    suspend fun save(book: AudioManifest, title: String, onProgress: (Int) -> Unit = {}) = withContext(Dispatchers.IO) {
        lock.withLock {
            require(book.tracks.isNotEmpty())
            val owner = scope(auth.authState.first())
            val parent = folder(owner).apply { mkdirs() }
            val id = hash(book.bookId)
            val dest = File(parent, id)
            if (File(dest, "index").isFile) {
                onProgress(100)
                return@withLock
            }
            var reported = -1
            fun report(percent: Int) {
                if (percent > reported) {
                    reported = percent
                    onProgress(percent)
                }
            }
            report(0)
            val tmp = File(parent, "$id.partial")
            tmp.mkdirs()
            try {
                val list = JSONArray()
                book.tracks.forEachIndexed { index, track ->
                    ensureActive()
                    check(scope(auth.authState.first()) == owner)
                    val uri = "varagh-audio://local/$owner/$id/$index"
                    http.newCall(Request.Builder().url(track.streamUrl).build()).execute().use { response ->
                        if (!response.isSuccessful) throw IOException("HTTP ${response.code}")
                        crypto.newEncryptingStream(File(tmp, index.toString()).outputStream(), uri.toByteArray()).use { output ->
                            val input = response.body.byteStream()
                            val buffer = ByteArray(65536)
                            val expected = response.body.contentLength()
                            var bytes = 0L
                            while (true) {
                                ensureActive()
                                val n = input.read(buffer)
                                if (n == -1) break
                                output.write(buffer, 0, n)
                                bytes += n
                                if (expected > 0) {
                                    val part = (bytes.toDouble() / expected).coerceIn(0.0, 1.0)
                                    report(((index + part) * 100 / book.tracks.size).toInt().coerceAtMost(99))
                                }
                            }
                            if (expected >= 0 && bytes != expected) throw IOException("Incomplete audio download")
                        }
                    }
                    report(((index + 1) * 100 / book.tracks.size).coerceAtMost(99))
                    val chapters = JSONArray()
                    track.chapters.forEach { chapters.put(JSONArray().put(it.title).put(it.startMs)) }
                    list.put(JSONObject().put("id", track.id).put("title",track.title).put("duration",track.durationMs)
                        .put("position",track.position).put("uri",uri).put("chapters",chapters))
                }
                check(scope(auth.authState.first()) == owner)
                File(tmp,"index").writeText(JSONObject().put("id",book.bookId).put("title",title).put("tracks",list).toString())
                check(tmp.renameTo(dest))
                revision.value++
                report(100)
            } finally { if (tmp.exists()) tmp.deleteRecursively() }
        }
    }

    suspend fun manifest(id: String): AudioManifest = withContext(Dispatchers.IO) {
        val index = File(File(folder(scope(auth.authState.first())),hash(id)),"index")
        val entries = JSONObject(index.readText()).getJSONArray("tracks")
        val tracks = List(entries.length()) { n ->
            val t = entries.getJSONObject(n)
            val chapters = t.getJSONArray("chapters")
            AudioTrack(t.getString("id"),t.getInt("position"),t.getString("title"),t.getLong("duration"),t.getString("uri"),
                List(chapters.length()) { i -> chapters.getJSONArray(i).let { AudioChapter(it.getString(0),it.getLong(1)) } })
        }
        AudioManifest(id,tracks.sumOf { it.durationMs },tracks,null)
    }

    internal fun open(uri: Uri): SeekableByteChannel {
        val parts = uri.pathSegments
        val owner = runBlocking { scope(auth.authState.first()) }
        if (parts.size != 3 || parts[0] != owner || !parts[1].matches(Regex("[0-9a-f]{64}")) || parts[2].toIntOrNull() == null) throw IOException("Unavailable")
        val input = File(File(folder(owner),parts[1]),parts[2]).inputStream()
        try { return crypto.newSeekableDecryptingChannel(input.channel,uri.toString().toByteArray()) }
        catch (e: Exception) { input.close(); throw IOException(e) }
    }
}

@UnstableApi
internal class OfflineSource(private val archive: OfflineAudio, private val upstream: DataSource) : DataSource {
    private var channel: SeekableByteChannel? = null
    private var local: Uri? = null
    private var remaining = 0L
    override fun addTransferListener(listener: TransferListener) = upstream.addTransferListener(listener)
    override fun getUri(): Uri? = local ?: upstream.uri
    override fun open(spec: DataSpec): Long {
        if (spec.uri.scheme != "varagh-audio") return upstream.open(spec)
        local = spec.uri
        val file = archive.open(spec.uri)
        channel = file
        // Tink selects the decryption key on the first read, before size or seeking is available.
        file.read(ByteBuffer.allocate(1))
        file.position(spec.position)
        remaining = (file.size() - spec.position).coerceAtLeast(0)
        if (spec.length >= 0) remaining = minOf(remaining,spec.length)
        return remaining
    }
    override fun read(buffer: ByteArray, offset: Int, length: Int): Int {
        val file = channel ?: return upstream.read(buffer,offset,length)
        if (length == 0) return 0
        if (remaining == 0L) return C.RESULT_END_OF_INPUT
        val n = file.read(ByteBuffer.wrap(buffer,offset,minOf(length.toLong(),remaining).toInt()))
        if (n > 0) remaining -= n
        return n
    }
    override fun close() {
        try { if (local == null) upstream.close() else channel?.close() }
        finally { local = null; channel = null }
    }
}
