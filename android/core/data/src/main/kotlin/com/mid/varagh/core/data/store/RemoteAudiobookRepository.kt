package com.mid.varagh.core.data.store

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AudiobookRepository
import com.mid.varagh.core.model.AudioChapter
import com.mid.varagh.core.model.AudioManifest
import com.mid.varagh.core.model.AudioTrack
import com.mid.varagh.core.model.ListeningProgress
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.ListeningProgressDto
import com.mid.varagh.core.network.model.ProgressRequest
import kotlinx.coroutines.flow.first
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Audiobook manifests from the server, and where the listener stopped. The position is written on the phone on
 * every tick ([recordProgress], no network) so listening resumes even offline, and pushed to the server now and
 * then ([syncProgress]); the newer of the two wins when a book is opened again.
 */
@Singleton
class RemoteAudiobookRepository @Inject constructor(
    private val api: VaraghApi,
    private val store: DataStore<Preferences>,
    private val time: TimeProvider,
) : AudiobookRepository {

    /** A saved position and whether the server already has it. */
    private data class Saved(val progress: ListeningProgress, val synced: Boolean)

    private fun key(bookId: String) = stringPreferencesKey("$PREFIX$bookId")

    private fun encode(s: Saved) = with(s.progress) { listOf(trackId.orEmpty(), positionMs, completed, updatedAt, s.synced).joinToString("|") }

    private fun decode(bookId: String, value: String): Saved? {
        val p = value.split('|')
        if (p.size != 5) return null
        return Saved(
            ListeningProgress(bookId, p[0].ifEmpty { null }, p[1].toLongOrNull() ?: return null, p[2].toBoolean(), p[3].toLongOrNull() ?: 0L),
            p[4].toBoolean(),
        )
    }

    private suspend fun saved(bookId: String): Saved? = store.data.first()[key(bookId)]?.let { decode(bookId, it) }

    private suspend fun save(bookId: String, saved: Saved) {
        store.edit { it[key(bookId)] = encode(saved) }
    }

    override suspend fun manifest(bookId: String): AudioManifest {
        val dto = apiCall { api.audioManifest(bookId) }
        val server = dto.progress?.toModel()
        val local = saved(bookId)
        // The newest position wins; a newer server position also becomes this phone's.
        val progress = when {
            local == null -> server
            server == null || local.progress.updatedAt >= server.updatedAt -> local.progress
            else -> server.also { save(bookId, Saved(it, synced = true)) }
        }
        return AudioManifest(
            bookId = dto.bookId,
            totalDurationMs = dto.totalDurationMs,
            tracks = dto.tracks.sortedBy { it.position }.map { t ->
                AudioTrack(t.id, t.position, t.title, t.durationMs, t.streamUrl, t.chapters.map { AudioChapter(it.title, it.startMs) })
            },
            progress = progress,
        )
    }

    override suspend fun savedProgress(bookId: String): ListeningProgress? = saved(bookId)?.progress

    override suspend fun recordProgress(bookId: String, trackId: String, positionMs: Long, completed: Boolean) {
        save(bookId, Saved(ListeningProgress(bookId, trackId, positionMs.coerceAtLeast(0), completed, time.nowMillis()), synced = false))
    }

    override suspend fun syncProgress(bookId: String): Boolean = syncProgress(bookId, 0)

    /** Sends the position, and [listenedMs] played since the last time (see RoutingAudiobookRepository). */
    suspend fun syncProgress(bookId: String, listenedMs: Long): Boolean {
        val local = saved(bookId) ?: return true
        if (local.synced && listenedMs <= 0) return true // a synced position is sent again only to report listening
        val trackId = local.progress.trackId ?: return true
        return try {
            val result = apiCall {
                api.saveAudioProgress(bookId, ProgressRequest(trackId, local.progress.positionMs, local.progress.completed, local.progress.updatedAt, listenedMs))
            }
            // Not applied: the server had a newer position (another device); keep that one.
            save(bookId, if (result.applied) local.copy(synced = true) else Saved(result.progress.toModel(), synced = true))
            true
        } catch (e: VaraghException.Network) {
            false // offline: stays queued
        } catch (e: VaraghException) {
            // Listening to a free book without an account: the position simply stays on this phone.
            save(bookId, local.copy(synced = true))
            true
        }
    }

    override suspend fun syncAllPending() {
        val pending = store.data.first().asMap().keys.map { it.name }.filter { it.startsWith(PREFIX) }.map { it.removePrefix(PREFIX) }
        for (bookId in pending) {
            if (!syncProgress(bookId)) return // offline: try again later
        }
    }

    private fun ListeningProgressDto.toModel() = ListeningProgress(bookId, trackId, positionMs, completed, updatedAt)

    private companion object {
        const val PREFIX = "audio_progress_"
    }
}
