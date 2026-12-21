package com.mid.varagh.core.data.voices

import com.mid.varagh.core.network.VoicesApi
import kotlinx.coroutines.delay
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.RequestBody.Companion.toRequestBody
import retrofit2.HttpException
import java.io.File
import java.io.IOException
import java.io.RandomAccessFile
import java.util.UUID

/**
 * Sends a big file (a recorded chapter) in pieces, so a slow or shaky mobile line costs one piece, not the whole
 * recording: every piece is retried on its own, and an upload that was interrupted (the screen closed, the app killed)
 * goes on where the server says it stopped, because the same file always gets the same upload id. Returns the token
 * the form then names as "file__upload"; null when the server is too old to take pieces (send the file whole then).
 */
internal class PieceUploader(
    private val api: VoicesApi,
    private val pieceBytes: Int = PIECE_BYTES,
    private val retryDelayMs: Long = 1_500,
) {
    suspend fun upload(file: File, onProgress: (Float) -> Unit): String? {
        val length = file.length()
        val total = ((length + pieceBytes - 1) / pieceBytes).toInt().coerceAtLeast(1)
        val upload = uploadId(file)
        var index = 0
        var token: String? = null
        RandomAccessFile(file, "r").use { raf ->
            while (index < total) {
                val start = index.toLong() * pieceBytes
                val size = minOf(pieceBytes.toLong(), length - start).coerceAtLeast(0).toInt()
                val bytes = ByteArray(size)
                raf.seek(start)
                raf.readFully(bytes)
                var attempt = 0
                while (true) {
                    try {
                        val r = api.uploadChunk(upload, index, total, file.name, bytes.toRequestBody(OCTET))
                        token = r.token
                        index = maxOf(r.received, index + 1)
                        break
                    } catch (e: HttpException) {
                        when {
                            e.code() == 404 && index == 0 -> return null // an older server: no pieces
                            e.code() == 409 -> { // the server has a different number of pieces: go on from there
                                val (received, t) = conflict(e) ?: throw e
                                token = t ?: token
                                index = received
                                break
                            }
                            e.code() >= 500 && attempt < MAX_ATTEMPTS -> delay(retryDelayMs * ++attempt)
                            else -> throw e
                        }
                    } catch (e: IOException) {
                        if (attempt >= MAX_ATTEMPTS) throw e
                        delay(retryDelayMs * ++attempt)
                    }
                }
                onProgress((index.toFloat() / total).coerceIn(0f, 1f))
            }
        }
        return token
    }

    private fun conflict(e: HttpException): Pair<Int, String?>? = runCatching {
        val body = e.response()?.errorBody()?.string() ?: return null
        val o = json.parseToJsonElement(body).jsonObject
        o.getValue("received").jsonPrimitive.int to o["token"]?.jsonPrimitive?.content
    }.getOrNull()

    companion object {
        /** Well under the server's 4 MB limit for a piece. */
        const val PIECE_BYTES = 2 * 1024 * 1024
        private const val MAX_ATTEMPTS = 6
        private val OCTET = "application/octet-stream".toMediaType()
        private val json = Json { ignoreUnknownKeys = true }

        /** The same recording always gets the same id, so a second try continues the first one. */
        fun uploadId(file: File): String =
            UUID.nameUUIDFromBytes("${file.absolutePath}|${file.length()}|${file.lastModified()}".toByteArray()).toString()
    }
}
