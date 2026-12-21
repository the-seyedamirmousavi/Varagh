package com.mid.varagh.feature.audio

import android.graphics.Bitmap
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File
import java.util.Locale

/** The audiobook player: its buttons do what they say. With `-Pvaragh.writeScreenshots` it saves how it looks. */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class AudioPlayerScreenTest {

    @get:Rule
    val rule = createComposeRule()

    private val chapters = (1..12).map { ChapterEntry(it - 1, 0, "فصل $it: ${listOf("آغاز سفر", "شهر باران", "نامه‌ای از دور", "خانهٔ قدیمی")[it % 4]}", (18 + it) * 60_000L) }

    private val state = AudioPlayerUiState(
        title = "صد سال تنهایی",
        author = "گابریل گارسیا مارکز",
        coverUrl = null,
        loading = false,
        chapters = chapters,
        currentChapter = 2,
        chapterPositionMs = 7 * 60_000 + 32_000,
        chapterDurationMs = 21 * 60_000,
        bookProgress = 0.18f,
        isPlaying = true,
        speed = 1.25f,
    )

    private val calls = mutableListOf<String>()

    private fun show() {
        rule.setContent {
            // as on the phone: Persian lays out right to left
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                VaraghTheme {
                    AudioPlayerScreen(
                        state = state,
                        onBack = { calls += "back" },
                        onRetry = {},
                        onPlayPause = { calls += "playPause" },
                        onNext = { calls += "next" },
                        onPrevious = { calls += "previous" },
                        onSkipBack = { calls += "back10" },
                        onSkipForward = { calls += "forward30" },
                        onSeek = { calls += "seek" },
                        onSpeed = { calls += "speed" },
                        onSleep = { calls += "sleep:$it" },
                        onChapter = { calls += "chapter:$it" },
                    )
                }
            }
        }
    }

    @Test
    fun theControlsDoWhatTheySay() {
        show()
        rule.onNodeWithText("فصل ۳ از ۱۲", substring = true).assertExists()
        rule.onNodeWithTag("audio_play").performClick()
        rule.onNodeWithContentDescription("فصل بعدی").performClick()
        rule.onNodeWithContentDescription("فصل قبلی").performClick()
        rule.onNodeWithContentDescription("۱۰ ثانیه عقب").performClick()
        rule.onNodeWithContentDescription("۳۰ ثانیه جلو").performClick()
        rule.onNodeWithText("پایان همین فصل").assertDoesNotExist()
        assertEquals(listOf("playPause", "next", "previous", "back10", "forward30"), calls)

        // the chapter list opens and jumps
        rule.onNodeWithText("فصل‌ها").performClick()
        rule.onNodeWithTag("audio_chapter_list").assertExists()
        rule.onNodeWithText("فصل 5: شهر باران").performClick()
        assertEquals("chapter:4", calls.last())
    }

    @Test
    fun timesUseTheLanguagesDigits() {
        assertEquals("۷:۳۲", formatTime(7 * 60_000 + 32_000, Locale.forLanguageTag("fa")))
        assertEquals("1:05:09", formatTime(3_909_000, Locale.ENGLISH))
    }

    @Test
    fun writeScreenshots() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        show()
        rule.waitForIdle()
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "audio-player.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }
}
