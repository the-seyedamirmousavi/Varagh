package com.mid.varagh.feature.audio

import android.content.Context
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.feature.audio.navigation.AudioPlayerRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import java.util.concurrent.TimeUnit
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.combine
import org.json.JSONObject

data class AudioBookmark(
    val bookId: String, val title: String, val coverUrl: String?,
    val trackId: String, val positionMs: Long, val updatedAt: Long,
)

@Singleton
class RecentAudio @Inject constructor(@ApplicationContext context: Context) {
    private val preferences = context.getSharedPreferences("recent_audio", Context.MODE_PRIVATE)
    private val podcastPrefs = context.getSharedPreferences("library_podcasts", Context.MODE_PRIVATE)
    private val changes = MutableStateFlow(0L)

    fun observe(auth: AuthRepository) = auth.authState.combine(changes) { account, _ ->
        accountKey(account)?.let(::read)
    }

    data class Podcast(
        val id: String, val title: String, val cover: String? = null, val completed: Boolean = false,
        val track: String? = null, val position: Long = 0, val updatedAt: Long = 0,
    )

    fun podcasts(auth: AuthRepository) = auth.authState.combine(changes) { account, _ ->
        accountKey(account)?.let { key ->
            val saved = podcasts(key)
            val last = read(key)?.takeIf { it.bookId.startsWith("voice:") }
            if (last == null || saved.any { it.id == last.bookId }) saved
            else listOf(last.toPodcast()) + saved
        }.orEmpty()
    }

    private fun podcasts(account: String): List<Podcast> = runCatching {
        val data = org.json.JSONArray(podcastPrefs.getString(account, "[]"))
        List(data.length()) { index ->
            val item = data.getJSONArray(index)
            Podcast(item.getString(0), item.getString(1), item.optString(2, "").takeIf { it.isNotBlank() },
                item.optBoolean(3), item.optString(4, "").takeIf { it.isNotBlank() }, item.optLong(5), item.optLong(6))
        }
    }.getOrDefault(emptyList())

    private fun AudioBookmark.toPodcast() = Podcast(bookId, title, coverUrl, track = trackId, position = positionMs, updatedAt = updatedAt)

    private fun savePodcast(account: String, podcast: Podcast) {
        val data = org.json.JSONArray()
        (listOf(podcast) + podcasts(account).filterNot { it.id == podcast.id }).forEach { item ->
            data.put(org.json.JSONArray().put(item.id).put(item.title).put(item.cover.orEmpty()).put(item.completed)
                .put(item.track.orEmpty()).put(item.position).put(item.updatedAt))
        }
        podcastPrefs.edit().putString(account, data.toString()).apply()
    }

    private fun read(account: String): AudioBookmark? = preferences.getString(account, null)?.let { raw ->
        runCatching {
            val data = JSONObject(raw)
            AudioBookmark(data.getString("book"), data.getString("title"),
                data.optString("cover").ifBlank { null }, data.getString("track"),
                data.getLong("position"), data.getLong("updated"))
        }.getOrNull()
    }

    fun save(account: String, bookmark: AudioBookmark) {
        if (bookmark.bookId.startsWith("voice:")) savePodcast(account, bookmark.toPodcast())
        val value = JSONObject().put("book", bookmark.bookId).put("title", bookmark.title)
            .put("cover", bookmark.coverUrl).put("track", bookmark.trackId)
            .put("position", bookmark.positionMs).put("updated", bookmark.updatedAt)
        preferences.edit().putString(account, value.toString()).apply()
        changes.value += 1
    }

    fun complete(account: String, bookId: String) {
        podcasts(account).firstOrNull { it.id == bookId }?.let { savePodcast(account, it.copy(completed = true)) }
        if (read(account)?.bookId == bookId) preferences.edit().remove(account).apply()
        changes.value += 1
    }

    companion object {
        fun accountKey(state: AuthState?): String? = when (state) {
            is AuthState.SignedIn -> state.userId.takeIf(String::isNotBlank)
            AuthState.SignedOut -> "guest"
            null -> null
        }
    }
}

@HiltViewModel
class ResumeAudioViewModel @Inject constructor(
    recent: RecentAudio,
    archive: OfflineAudio,
    auth: AuthRepository,
) : ViewModel() {
    val recent = recent.observe(auth)
    val downloads = archive.titles
}

@Composable
fun rememberResumeAudioShortcut(onResume: (AudioPlayerRoute) -> Unit): (@Composable () -> Unit)? {
    val model: ResumeAudioViewModel = androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel()
    val recent by model.recent.collectAsStateWithLifecycle(initialValue = null)
    val downloads by model.downloads.collectAsStateWithLifecycle(emptyList())
    val bookmark = recent ?: return null
    return { ResumeAudioCard(bookmark, downloads.any { it.first == bookmark.bookId }, onResume) }
}

@Composable
private fun ResumeAudioCard(bookmark: AudioBookmark, offline: Boolean, onResume: (AudioPlayerRoute) -> Unit) {
    val label = stringResource(R.string.audio_resume_listening)
    val play = {
        onResume(AudioPlayerRoute(
            bookmark.bookId, bookmark.title, coverUrl = bookmark.coverUrl, offline = offline,
            resumeTrackId = bookmark.trackId, resumePositionMs = bookmark.positionMs, resumeUpdatedAt = bookmark.updatedAt,
        ))
    }
    VaraghCard(
        modifier = Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small),
        contentPadding = PaddingValues(VaraghSpacing.Medium),
    ) {
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), verticalAlignment = Alignment.CenterVertically) {
            com.mid.varagh.core.designsystem.component.PodcastCover(bookmark.title, bookmark.coverUrl, Modifier.width(52.dp))
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text(label, style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Text(bookmark.title, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                val seconds = TimeUnit.MILLISECONDS.toSeconds(bookmark.positionMs)
                Text("%d:%02d".format(seconds / 60, seconds % 60), style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            com.mid.varagh.core.designsystem.component.VaraghPrimaryButton(
                text = stringResource(R.string.audio_resume_action), onClick = play, leadingIcon = VaraghIcons.Play,
            )
        }
    }
}

data class LibraryPodcastAudio(
    val id: String,
    val title: String,
    val cover: String?,
    val completed: Boolean,
    val downloaded: Boolean,
    val downloadPercent: Int?,
    val failed: Boolean,
    val action: () -> Unit,
)

@HiltViewModel
class LibraryPodcastViewModel @Inject constructor(
    private val recent: RecentAudio,
    private val archive: OfflineAudio,
    private val auth: AuthRepository,
    private val audio: com.mid.varagh.core.domain.repository.AudiobookRepository,
) : ViewModel() {
    val podcasts = recent.podcasts(auth)
    val downloads = archive.titles
    val busy = MutableStateFlow(emptyMap<String, Int>())
    val failed = MutableStateFlow(emptySet<String>())

    fun download(id: String, title: String) {
        if (id in busy.value) return
        busy.update { it + (id to 0) }
        failed.value -= id
        viewModelScope.launch {
            try {
                val owner = RecentAudio.accountKey(auth.authState.first())
                val manifest = audio.manifest(id)
                if (RecentAudio.accountKey(auth.authState.first()) == owner) archive.save(manifest, title) { percent ->
                    busy.update { it + (id to percent) }
                }
            } catch (cancelled: kotlinx.coroutines.CancellationException) {
                throw cancelled
            } catch (_: Exception) {
                failed.value += id
            } finally {
                busy.update { it - id }
            }
        }
    }
}

@Composable
fun libraryPodcasts(onPlay: (AudioPlayerRoute) -> Unit): List<LibraryPodcastAudio> {
    val model: LibraryPodcastViewModel = androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel()
    val known by model.podcasts.collectAsStateWithLifecycle(emptyList())
    val downloads by model.downloads.collectAsStateWithLifecycle(emptyList())
    val busy by model.busy.collectAsStateWithLifecycle()
    val failed by model.failed.collectAsStateWithLifecycle()
    val archived = downloads.map { (id, title) -> RecentAudio.Podcast(id, title) }
    return (known + archived).distinctBy { it.id }.map { item ->
        val downloaded = downloads.any { it.first == item.id }
        LibraryPodcastAudio(item.id, item.title, item.cover, item.completed, downloaded, busy[item.id], item.id in failed) {
            if (downloaded) {
                onPlay(AudioPlayerRoute(item.id, item.title, coverUrl = item.cover, offline = true,
                    resumeTrackId = item.track.takeUnless { item.completed },
                    resumePositionMs = item.position, resumeUpdatedAt = item.updatedAt))
            } else model.download(item.id, item.title)
        }
    }
}
