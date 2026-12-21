package com.mid.varagh.feature.audio

import android.content.Context
import android.net.Uri
import androidx.media3.common.MediaItem
import androidx.media3.common.Player
import androidx.media3.common.PlaybackException
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.ByteArrayDataSource
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.source.DefaultMediaSourceFactory
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.model.*
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class OfflinePlaybackTest {
    @Test fun savedRecordingPlaysAfterReopenWithoutNetwork() = runBlocking {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val auth = object : AuthRepository {
            override val authState = MutableStateFlow<AuthState>(AuthState.SignedIn("listener", "reader"))
            override suspend fun login(email: String, password: String) = error("unused")
            override suspend fun register(username: String, email: String, password: String) = error("unused")
            override suspend fun logout() { authState.value = AuthState.SignedOut }
        }
        val samples = 16000
        val wav = ByteBuffer.allocate(44 + samples).order(ByteOrder.LITTLE_ENDIAN).apply {
            put("RIFF".toByteArray()); putInt(36 + samples); put("WAVEfmt ".toByteArray()); putInt(16)
            putShort(1); putShort(1); putInt(8000); putInt(16000); putShort(2); putShort(16)
            put("data".toByteArray()); putInt(samples)
        }.array()
        val online = OkHttpClient.Builder().addInterceptor {
            Response.Builder().request(it.request()).protocol(Protocol.HTTP_1_1).code(200).message("OK")
                .body(wav.toResponseBody()).build()
        }.build()
        val id = java.util.UUID.randomUUID().toString()
        val book = AudioManifest(id, 1000, listOf(AudioTrack("track", 0, "Track", 1000, "https://example.invalid/track", emptyList())), null)
        OfflineAudio(context, online, auth).save(book, "Saved recording")
        val offline = OfflineAudio(context, OkHttpClient.Builder().addInterceptor { error("Unexpected network request") }.build(), auth)
        val uri = Uri.parse(offline.manifest(id).tracks.single().streamUrl)
        val source = OfflineSource(offline, ByteArrayDataSource(byteArrayOf(0)))
        try {
            assertEquals(4L, source.open(DataSpec.Builder().setUri(uri).setPosition(8).setLength(4).build()))
            val bytes = ByteArray(4)
            assertEquals(4, source.read(bytes, 0, 4))
            assertEquals("WAVE", String(bytes))
        } finally { source.close() }
        val done = CountDownLatch(1)
        var failure: PlaybackException? = null
        lateinit var player: ExoPlayer
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        instrumentation.runOnMainSync {
            player = ExoPlayer.Builder(context).setMediaSourceFactory(DefaultMediaSourceFactory(DataSource.Factory {
                OfflineSource(offline, ByteArrayDataSource(byteArrayOf(0)))
            })).build()
            player.addListener(object : Player.Listener {
                override fun onPlayerError(error: PlaybackException) { failure = error; done.countDown() }
                override fun onPlaybackStateChanged(state: Int) { if (state == Player.STATE_ENDED) done.countDown() }
            })
            player.setMediaItem(MediaItem.fromUri(uri))
            player.prepare()
            player.play()
        }
        try { assertTrue(done.await(25, TimeUnit.SECONDS)); assertNull(failure) }
        finally { instrumentation.runOnMainSync { player.release() } }
        auth.logout()
        assertTrue(runCatching { offline.open(uri).close() }.isFailure)
    }
}
