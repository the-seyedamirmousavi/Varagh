package com.mid.varagh.feature.store

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import android.graphics.Typeface
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeLeft
import androidx.compose.ui.test.swipeRight
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StoreFormat
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/** The poster banner of the store: swiping, tapping, sliding by itself, and a cover for a book without a poster. */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class StoreBannerTest {

    @get:Rule
    val rule = createComposeRule()

    @get:Rule
    val temp = TemporaryFolder()

    private fun book(id: String, title: String, posterUrl: String?) =
        StoreBook(id, title, "نویسنده", null, BookAccessLevel.FREE, hasPdf = true, hasAudiobook = false, audioDurationMs = 0, owned = null, posterUrl = posterUrl)

    private fun poster(name: String, from: Int, to: Int, text: String): String {
        val bitmap = Bitmap.createBitmap(1200, 600, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        canvas.drawPaint(Paint().apply { shader = LinearGradient(0f, 0f, 1200f, 600f, from, to, Shader.TileMode.CLAMP) })
        canvas.drawCircle(960f, 300f, 190f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = 0x55FFFFFF })
        canvas.drawText(text, 80f, 330f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = 0xFFFFFFFF.toInt(); textSize = 96f; typeface = Typeface.DEFAULT_BOLD
        })
        val file = temp.newFile("$name.png")
        file.outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
        return "file:///" + file.absolutePath.replace('\\', '/')
    }

    private fun show(books: List<StoreBook>, autoAdvance: Boolean = false, onOpen: (StoreBook) -> Unit = {}) {
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                StoreBanner(books, onOpen = onOpen, autoAdvance = autoAdvance, modifier = Modifier.padding(16.dp))
            } }
        }
    }

    @Test
    fun swipingAndTappingOpenTheBookOnScreen() {
        val opened = mutableListOf<String>()
        show(listOf(book("a", "اول", null), book("b", "دوم", null), book("c", "سوم", null))) { opened += it.id }
        rule.onNodeWithTag("banner_a").performClick()
        // right to left: the next poster comes from the left
        rule.onNodeWithTag("store_banner").performTouchInput { swipeRight() }
        rule.waitForIdle()
        rule.onNodeWithTag("banner_b").performClick()
        rule.onNodeWithTag("store_banner").performTouchInput { swipeLeft() }
        rule.waitForIdle()
        rule.onNodeWithTag("banner_a").performClick()
        assertEquals(listOf("a", "b", "a"), opened)
    }

    @Test
    fun theBannerMovesOnByItself() {
        val opened = mutableListOf<String>()
        rule.mainClock.autoAdvance = false
        show(listOf(book("a", "اول", null), book("b", "دوم", null)), autoAdvance = true) { opened += it.id }
        rule.mainClock.advanceTimeBy(BANNER_PAGE_MS + 1_000)
        rule.onNodeWithTag("banner_b").performClick()
        assertEquals(listOf("b"), opened)
    }

    @Test
    fun theBannerShowsOnlyOnThePlainStore() {
        val state = StoreUiState(banners = listOf(book("a", "اول", null)))
        assertTrue(state.showBanners)
        assertFalse(state.copy(query = "خیام").showBanners)
        assertFalse(state.copy(format = StoreFormat.AUDIO).showBanners)
        assertFalse(state.copy(category = "poetry").showBanners)
        assertFalse(StoreUiState().showBanners)
    }

    @Test
    fun writeScreenshots() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        show(listOf(book("a", "رباعیات خیام", poster("fa", 0xFF2E1A47.toInt(), 0xFFE07A5F.toInt(), "Varagh · فارسی")), book("b", "باغ کوچک ماه", null)))
        repeat(4) { // let the poster load
            Thread.sleep(700)
            rule.mainClock.advanceTimeBy(100)
            rule.waitForIdle()
        }
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "store-banner.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }
}
