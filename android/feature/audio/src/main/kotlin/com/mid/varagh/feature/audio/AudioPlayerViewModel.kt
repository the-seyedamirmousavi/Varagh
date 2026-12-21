package com.mid.varagh.feature.audio

import android.content.ComponentName
import android.content.Context
import androidx.core.content.ContextCompat
import androidx.core.net.toUri
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.session.MediaController
import androidx.media3.session.SessionToken
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.AudiobookRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AudioManifest
import com.mid.varagh.feature.audio.navigation.AudioPlayerRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import javax.inject.Inject
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException

/** When the sleep timer stops playback: after some minutes, or at the end of the current chapter. */
sealed interface SleepTimer {
    data class Minutes(val minutes: Int, val endsAt: Long) : SleepTimer
    data object EndOfChapter : SleepTimer
}

data class AudioPlayerUiState(
    val title: String,
    val author: String?,
    val coverUrl: String?,
    val loading: Boolean = true,
    val error: Throwable? = null,
    val playbackError: Boolean = false,
    val saving: Boolean = false,
    val downloadPercent: Int = 0,
    val saved: Boolean = false,
    val saveFailed: Boolean = false,
    val chapters: List<ChapterEntry> = emptyList(),
    val currentChapter: Int = -1,
    /** Position and length of the current chapter (what the seek bar shows). */
    val chapterPositionMs: Long = 0,
    val chapterDurationMs: Long = 0,
    /** 0..1 of the whole book. */
    val bookProgress: Float = 0f,
    val isPlaying: Boolean = false,
    val buffering: Boolean = false,
    val speed: Float = 1f,
    val sleepTimer: SleepTimer? = null,
    /** Minutes left on a timed sleep timer, for the chip. */
    val sleepMinutesLeft: Int? = null,
) {
    val chapter: ChapterEntry? get() = chapters.getOrNull(currentChapter)
    val hasNext: Boolean get() = currentChapter in 0 until chapters.lastIndex
    val hasPrevious: Boolean get() = chapters.isNotEmpty()
}

@HiltViewModel
class AudioPlayerViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val audiobooks: AudiobookRepository,
    private val analytics: Analytics,
    private val archive: OfflineAudio,
) : ViewModel() {

    private val route = savedStateHandle.toRoute<AudioPlayerRoute>()
    private val bookId = route.bookId

    private val _state = MutableStateFlow(AudioPlayerUiState(route.title, route.author, route.coverUrl))
    val state: StateFlow<AudioPlayerUiState> = _state.asStateFlow()

    private var controller: MediaController? = null
    private var chapters = AudioChapters(emptyList())
    private var manifest: AudioManifest? = null
    private var sleepJob: Job? = null
    private var sleepChapter = -1

    private val listener = object : Player.Listener {
        override fun onPlayerError(error: PlaybackException) {
            _state.update { it.copy(playbackError = true) }
        }

        override fun onEvents(player: Player, events: Player.Events) = refresh()
    }

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(loading = true, error = null) }
            try {
                val book = if (route.offline) archive.manifest(bookId).copy(progress = audiobooks.savedProgress(bookId)) else audiobooks.manifest(bookId)
                manifest = book
                chapters = AudioChapters(book.tracks)
                val c = controller ?: connect().also {
                    controller = it
                    it.addListener(listener)
                }
                // Already playing this book (opened again from the notification or the store): just show it.
                val activeItem = c.currentMediaItem?.mediaMetadata?.extras
                if (activeItem?.getString(AudioPlaybackService.EXTRA_BOOK_ID) != bookId ||
                    activeItem?.getBoolean(AudioPlaybackService.EXTRA_AUDIO_OFFLINE) != route.offline
                ) {
                    startBook(c, book)
                } else if (route.resumeTrackId != null) {
                    c.play()
                }
                _state.update { it.copy(loading = false, saved = route.offline, chapters = chapters.entries) }
                analytics.track(AnalyticsEvents.AUDIO_OPENED, SCREEN, mapOf("book_id" to bookId, "title" to route.title))
                tick()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e) }
            }
        }
    }

    private fun startBook(c: MediaController, book: AudioManifest) {
        val items = book.tracks.map { track ->
            MediaItem.Builder()
                .setMediaId(track.id)
                .setUri(track.streamUrl)
                .setMediaMetadata(
                    MediaMetadata.Builder()
                        .setTitle(track.title)
                        .setArtist(route.author ?: route.title)
                        .setAlbumTitle(route.title)
                        .setArtworkUri(route.coverUrl?.toUri())
                        .setExtras(AudioPlaybackService.extras(bookId, route.offline))
                        .build(),
                )
                .build()
        }
        // Resume where the listener stopped (a finished book starts again from the beginning).
        val bookmark = route.resumeTrackId?.let { track ->
            com.mid.varagh.core.model.ListeningProgress(bookId, track, route.resumePositionMs, false, route.resumeUpdatedAt)
        }
        val progress = if (bookmark != null && (book.progress?.updatedAt ?: 0L) <= bookmark.updatedAt) bookmark else book.progress
        val saved = progress?.takeIf { !it.completed }
        val savedIndex = saved?.trackId?.let { id -> book.tracks.indexOfFirst { it.id == id } } ?: -1
        if (savedIndex >= 0) c.setMediaItems(items, savedIndex, saved!!.positionMs) else c.setMediaItems(items, 0, 0)
        c.prepare()
        c.play()
    }

    /** Keeps the seek bar moving while the screen is shown. */
    private fun tick() {
        viewModelScope.launch {
            while (isActive) {
                refresh()
                delay(TICK_MS)
            }
        }
    }

    private fun refresh() {
        val c = controller ?: return
        val trackIndex = c.currentMediaItemIndex
        val position = c.currentPosition.coerceAtLeast(0)
        val index = chapters.current(trackIndex, position)
        val chapter = chapters.entries.getOrNull(index)
        val total = manifest?.totalDurationMs?.takeIf { it > 0 } ?: manifest?.tracks?.sumOf { it.durationMs } ?: 0
        val before = manifest?.tracks?.take(trackIndex)?.sumOf { it.durationMs } ?: 0
        // "End of chapter" sleep timer: the chapter changed, so stop here.
        if (_state.value.sleepTimer == SleepTimer.EndOfChapter && sleepChapter >= 0 && index != sleepChapter) {
            c.pause()
            clearSleep()
        }
        _state.update {
            it.copy(
                currentChapter = index,
                chapterPositionMs = chapter?.let { ch -> (position - ch.startMs).coerceIn(0, ch.durationMs) } ?: position,
                chapterDurationMs = chapter?.durationMs ?: c.duration.coerceAtLeast(0),
                bookProgress = if (total > 0) ((before + position).toFloat() / total).coerceIn(0f, 1f) else 0f,
                isPlaying = c.isPlaying,
                buffering = c.playbackState == Player.STATE_BUFFERING,
                speed = c.playbackParameters.speed,
                playbackError = it.playbackError && c.playerError != null,
                sleepMinutesLeft = (it.sleepTimer as? SleepTimer.Minutes)?.let { t ->
                    ((t.endsAt - System.currentTimeMillis()) / 60_000 + 1).toInt().coerceAtLeast(1)
                },
            )
        }
    }

    fun saveOffline() {
        val book = manifest ?: return
        if (_state.value.saving || _state.value.saved) return
        _state.update { it.copy(saving = true, saveFailed = false, downloadPercent = 0) }
        viewModelScope.launch {
            try {
                archive.save(book, route.title) { percent -> _state.update { it.copy(downloadPercent = percent) } }
                _state.update { it.copy(saved = true) }
            } catch (e: CancellationException) { throw e }
            catch (_: Exception) { _state.update { it.copy(saveFailed = true) } }
            finally { _state.update { it.copy(saving = false) } }
        }
    }

    fun playPause() {
        val c = controller ?: return
        if (c.playerError != null) {
            c.prepare()
            c.play()
        } else if (c.isPlaying) c.pause() else {
            if (c.playbackState == Player.STATE_ENDED) c.seekTo(0, 0)
            c.play()
        }
        refresh()
    }

    fun nextChapter() = jump(chapters.next(controllerTrack(), controllerPosition()))

    fun previousChapter() = jump(chapters.previous(controllerTrack(), controllerPosition()))

    fun jumpTo(index: Int) = jump(chapters.entries.getOrNull(index))

    fun skipBack() {
        controller?.seekBack()
        refresh()
    }

    fun skipForward() {
        controller?.seekForward()
        refresh()
    }

    /** The seek bar was released at [fraction] of the current chapter. */
    fun seekInChapter(fraction: Float) {
        val c = controller ?: return
        val chapter = _state.value.chapter ?: return
        c.seekTo(chapter.trackIndex, chapter.startMs + (chapter.durationMs * fraction.coerceIn(0f, 1f)).toLong())
        refresh()
    }

    fun cycleSpeed() {
        val c = controller ?: return
        val next = SPEEDS.firstOrNull { it > c.playbackParameters.speed + 0.01f } ?: SPEEDS.first()
        c.setPlaybackSpeed(next)
        refresh()
    }

    fun setSleepTimer(minutes: Int?) {
        sleepJob?.cancel()
        sleepChapter = -1
        when {
            minutes == null -> clearSleep()
            minutes <= 0 -> {
                sleepChapter = _state.value.currentChapter
                _state.update { it.copy(sleepTimer = SleepTimer.EndOfChapter, sleepMinutesLeft = null) }
            }
            else -> {
                val endsAt = System.currentTimeMillis() + minutes * 60_000L
                _state.update { it.copy(sleepTimer = SleepTimer.Minutes(minutes, endsAt)) }
                sleepJob = viewModelScope.launch {
                    delay(minutes * 60_000L)
                    controller?.pause()
                    clearSleep()
                }
            }
        }
    }

    private fun clearSleep() {
        sleepJob?.cancel()
        sleepChapter = -1
        _state.update { it.copy(sleepTimer = null, sleepMinutesLeft = null) }
    }

    private fun jump(target: ChapterEntry?) {
        val c = controller ?: return
        target ?: return
        c.seekTo(target.trackIndex, target.startMs)
        if (!c.isPlaying) c.play()
        refresh()
    }

    private fun controllerTrack() = controller?.currentMediaItemIndex ?: 0

    private fun controllerPosition() = controller?.currentPosition ?: 0

    private suspend fun connect(): MediaController = suspendCancellableCoroutine { cont ->
        val token = SessionToken(context, ComponentName(context, AudioPlaybackService::class.java))
        val future = MediaController.Builder(context, token).buildAsync()
        future.addListener(
            { runCatching { future.get() }.onSuccess { cont.resume(it) }.onFailure { cont.resumeWithException(it) } },
            ContextCompat.getMainExecutor(context),
        )
        cont.invokeOnCancellation { MediaController.releaseFuture(future) }
    }

    /** Leaving the screen does not stop the book: the service keeps playing, only this connection closes. */
    override fun onCleared() {
        controller?.removeListener(listener)
        controller?.release()
        controller = null
    }

    companion object {
        val SPEEDS = listOf(0.75f, 1f, 1.25f, 1.5f, 1.75f, 2f)
        private const val TICK_MS = 250L
        private const val SCREEN = "audio_player"
    }
}
