package com.mid.varagh.core.data.voices

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.data.store.RemoteAudiobookRepository
import com.mid.varagh.core.domain.repository.AudiobookRepository
import com.mid.varagh.core.model.AudioManifest
import com.mid.varagh.core.model.AudioTrack
import com.mid.varagh.core.model.ListeningProgress
import com.mid.varagh.core.network.VoicesApi
import com.mid.varagh.core.network.model.ListenRequest
import com.mid.varagh.core.network.auth.TokenStore
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.CancellationException
import java.util.concurrent.ConcurrentHashMap
import javax.inject.Inject
import javax.inject.Singleton

/**
 * The audiobook player plays store audiobooks and readers' recordings alike. A recording's id is "voice:<id>": its
 * chapters become the player's tracks, and what the player reports becomes listening time sent to the server (which
 * counts listeners and completions). Store audiobooks go to [RemoteAudiobookRepository] as before, with the
 * time listened since the last save beside the position (the server's listening accounts: what gold members hear).
 */
@Singleton
class RoutingAudiobookRepository @Inject constructor(
    private val store: RemoteAudiobookRepository,
    private val voices: VoicesApi,
    private val tokens: TokenStore,
) : AudiobookRepository {

    /** What the player said last, per recording or book, and how much listening is not reported yet. */
    private class Tracker(var trackId: String?, var positionMs: Long, var at: Long, var unreportedMs: Long = 0, var completed: Boolean = false)

    private val syncMutex = Mutex()
    private val trackers = ConcurrentHashMap<String, Tracker>()

    override suspend fun manifest(bookId: String): AudioManifest {
        val voiceId = voiceId(bookId) ?: return store.manifest(bookId)
        val detail = apiCall { voices.voice(voiceId) }
        val tracks = detail.chapters.filter { it.streamUrl != null }.map { AudioTrack(it.id, it.position, it.title, it.durationMs, it.streamUrl!!, emptyList()) }
        val progress = detail.progress?.let { ListeningProgress(bookId, it.chapterId, it.positionMs, it.completed, 0L) }
        return AudioManifest(bookId, tracks.sumOf { it.durationMs }, tracks, progress)
    }

    override suspend fun savedProgress(bookId: String): ListeningProgress? =
        if (voiceId(bookId) == null) store.savedProgress(bookId) else trackers[bookId]?.let { ListeningProgress(bookId, it.trackId, it.positionMs, it.completed, it.at) }

    override suspend fun recordProgress(bookId: String, trackId: String, positionMs: Long, completed: Boolean) {
        track(bookId, trackId, positionMs, completed)
        if (voiceId(bookId) == null) store.recordProgress(bookId, trackId, positionMs, completed)
    }

    private fun track(bookId: String, trackId: String, positionMs: Long, completed: Boolean) {
        val now = System.currentTimeMillis()
        val t = trackers.getOrPut(bookId) { Tracker(trackId, positionMs, now) }
        // listening time is what the position moved forward on the same chapter, never more than the clock did
        if (t.trackId == trackId && positionMs > t.positionMs) {
            t.unreportedMs += minOf(positionMs - t.positionMs, (now - t.at + 2_000).coerceAtLeast(0))
        }
        t.trackId = trackId
        t.positionMs = positionMs
        t.at = now
        t.completed = t.completed || completed
    }

    override suspend fun syncProgress(bookId: String): Boolean = syncMutex.withLock { syncTrackedProgress(bookId) }

    private suspend fun syncTrackedProgress(bookId: String): Boolean {
        val voiceId = voiceId(bookId)
        if (voiceId == null) {
            val t = trackers[bookId]
            val listened = t?.unreportedMs ?: 0
            return store.syncProgress(bookId, listened).also { ok -> if (ok && t != null) t.unreportedMs -= listened }
        }
        val t = trackers[bookId] ?: return true
        if (tokens.current() == null) {
            trackers.remove(bookId, t)
            return true
        }
        val listened = t.unreportedMs
        return try {
            apiCall { voices.listen(voiceId, ListenRequest(t.trackId, t.positionMs, listened, t.completed)) }
            t.unreportedMs -= listened
            true
        } catch (e: CancellationException) {
            throw e
        } catch (_: com.mid.varagh.core.domain.VaraghException.Unauthorized) {
            trackers.remove(bookId, t)
            true
        } catch (_: Exception) {
            false
        }
    }

    override suspend fun syncAllPending() {
        store.syncAllPending()
        trackers.filter { (id, t) -> voiceId(id) != null || t.unreportedMs > 0 }.keys.forEach { syncProgress(it) }
    }

    companion object {
        const val PREFIX = "voice:"

        fun voiceId(bookId: String): String? = bookId.takeIf { it.startsWith(PREFIX) }?.removePrefix(PREFIX)
    }
}
