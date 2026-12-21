package com.mid.varagh.feature.audio

import android.app.PendingIntent
import android.content.Intent
import android.os.Bundle
import androidx.annotation.OptIn
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.Player
import androidx.media3.common.util.UnstableApi
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.source.DefaultMediaSourceFactory
import androidx.media3.session.MediaSession
import androidx.media3.session.MediaSessionService
import com.mid.varagh.core.domain.repository.AudiobookRepository
import dagger.hilt.android.AndroidEntryPoint
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import okhttp3.OkHttpClient
import javax.inject.Inject

/**
 * Plays audiobooks in the background: the system shows the notification and lock-screen controls of the media
 * session, headphones and Bluetooth buttons work, and playback pauses when headphones are unplugged or another
 * app takes the audio focus. Where the listener is gets saved every few seconds and on every pause.
 */
@AndroidEntryPoint
class AudioPlaybackService : MediaSessionService() {

    @Inject lateinit var okHttpClient: OkHttpClient

    @Inject lateinit var audiobooks: AudiobookRepository

    @Inject lateinit var archive: OfflineAudio
    @Inject lateinit var recentAudio: RecentAudio
    @Inject lateinit var auth: com.mid.varagh.core.domain.repository.AuthRepository

    private var session: MediaSession? = null
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private var lastAccount: com.mid.varagh.core.model.AuthState? = null
    private var ticker: Job? = null
    private var playedBook: String? = null

    private fun updateSessionActivity(item: MediaItem?) {
        val active = session ?: return
        playerIntent(item)?.let(active::setSessionActivity)
    }

    private fun playerIntent(item: MediaItem?): PendingIntent? {
        val launch = packageManager.getLaunchIntentForPackage(packageName) ?: return null
        launch.addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        val metadata = item?.mediaMetadata
        val extras = metadata?.extras
        val bookId = extras?.getString(EXTRA_BOOK_ID)
        if (!bookId.isNullOrBlank()) {
            launch.action = ACTION_OPEN_AUDIO
            launch.putExtra(EXTRA_BOOK_ID, bookId)
            launch.putExtra(EXTRA_AUDIO_TITLE, metadata?.albumTitle?.toString() ?: bookId)
            launch.putExtra(EXTRA_AUDIO_AUTHOR, metadata?.artist?.toString())
            launch.putExtra(EXTRA_AUDIO_COVER, metadata?.artworkUri?.toString())
            launch.putExtra(EXTRA_AUDIO_OFFLINE, extras?.getBoolean(EXTRA_AUDIO_OFFLINE) ?: false)
        }
        return PendingIntent.getActivity(this, 0, launch, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
    }

    @OptIn(UnstableApi::class)
    override fun onCreate() {
        super.onCreate()
        val player = ExoPlayer.Builder(this)
            // The app's HTTP client: the reader's token for paid books, the same timeouts and headers as everything else.
            .setMediaSourceFactory(DefaultMediaSourceFactory(androidx.media3.datasource.DataSource.Factory { OfflineSource(archive, OkHttpDataSource.Factory(okHttpClient).createDataSource()) }))
            .setAudioAttributes(
                AudioAttributes.Builder().setUsage(C.USAGE_MEDIA).setContentType(C.AUDIO_CONTENT_TYPE_SPEECH).build(),
                /* handleAudioFocus = */ true,
            )
            .setHandleAudioBecomingNoisy(true)
            .setWakeMode(C.WAKE_MODE_NETWORK)
            .setSeekBackIncrementMs(SKIP_BACK_MS)
            .setSeekForwardIncrementMs(SKIP_FORWARD_MS)
            .build()
        scope.launch {
            auth.authState.collect { state ->
                if (lastAccount != null && RecentAudio.accountKey(lastAccount) != RecentAudio.accountKey(state)) {
                    playedBook = null
                    player.stop()
                    player.clearMediaItems()
                }
                lastAccount = state
            }
        }
        player.addListener(object : Player.Listener {
            override fun onIsPlayingChanged(isPlaying: Boolean) {
                if (isPlaying) {
                    rememberPlayback(player, playing = true)
                    startTicker(player)
                } else {
                    ticker?.cancel()
                    save(player, sync = true)
                }
            }

            override fun onMediaItemTransition(mediaItem: MediaItem?, reason: Int) {
                updateSessionActivity(mediaItem)
                if (player.isPlaying) rememberPlayback(player, playing = true)
                save(player, sync = false)
            }

            override fun onPlaybackStateChanged(state: Int) {
                if (state == Player.STATE_ENDED) save(player, sync = true, completed = true)
            }
        })
        session = MediaSession.Builder(this, player).apply { playerIntent(null)?.let(::setSessionActivity) }.build()
    }

    override fun onGetSession(controllerInfo: MediaSession.ControllerInfo): MediaSession? = session?.takeIf { controllerInfo.packageName == packageName || controllerInfo.isTrusted }

    /** Swiped away from recents while paused: nothing left to do. While playing, keep playing. */
    override fun onTaskRemoved(rootIntent: Intent?) {
        val player = session?.player
        if (player == null || !player.playWhenReady || player.mediaItemCount == 0) stopSelf()
    }

    override fun onDestroy() {
        session?.player?.let { save(it, sync = true) }
        session?.run {
            player.release()
            release()
        }
        session = null
        scope.cancel()
        super.onDestroy()
    }

    private fun startTicker(player: Player) {
        ticker?.cancel()
        ticker = scope.launch {
            while (isActive) {
                delay(SAVE_EVERY_MS)
                save(player, sync = false)
            }
        }
    }

    private fun save(player: Player, sync: Boolean, completed: Boolean = false) {
        val item = player.currentMediaItem ?: return
        val bookId = item.mediaMetadata.extras?.getString(EXTRA_BOOK_ID) ?: return
        val trackId = item.mediaId.takeIf { it.isNotEmpty() } ?: return
        val position = player.currentPosition
        rememberPlayback(player, playing = player.isPlaying, completed = completed)
        scope.launch(Dispatchers.IO) {
            runCatching {
                audiobooks.recordProgress(bookId, trackId, position, completed)
                if (sync) audiobooks.syncProgress(bookId)
            }
        }
    }

    private fun rememberPlayback(player: Player, playing: Boolean, completed: Boolean = false) {
        val account = RecentAudio.accountKey(lastAccount) ?: return
        val item = player.currentMediaItem ?: return
        val metadata = item.mediaMetadata
        val book = metadata.extras?.getString(EXTRA_BOOK_ID) ?: return
        val title = metadata.albumTitle?.toString()?.takeIf(String::isNotBlank) ?: return
        if (playing) playedBook = book
        if (playedBook != book) return
        if (completed || player.playbackState == Player.STATE_ENDED) {
            recentAudio.complete(account, book)
            playedBook = null
        } else {
            recentAudio.save(account, AudioBookmark(book, title, metadata.artworkUri?.toString(),
                item.mediaId, player.currentPosition.coerceAtLeast(0), System.currentTimeMillis()))
        }
    }

    companion object {
        const val EXTRA_BOOK_ID = "varagh.bookId"
        const val SKIP_BACK_MS = 10_000L
        const val SKIP_FORWARD_MS = 30_000L
        private const val SAVE_EVERY_MS = 5_000L

        const val ACTION_OPEN_AUDIO = "com.mid.varagh.OPEN_AUDIO"
        const val EXTRA_AUDIO_TITLE = "varagh.audioTitle"
        const val EXTRA_AUDIO_AUTHOR = "varagh.audioAuthor"
        const val EXTRA_AUDIO_COVER = "varagh.audioCover"
        const val EXTRA_AUDIO_OFFLINE = "varagh.audioOffline"

        fun extras(bookId: String, offline: Boolean) = Bundle().apply {
            putString(EXTRA_BOOK_ID, bookId)
            putBoolean(EXTRA_AUDIO_OFFLINE, offline)
        }
    }
}
