package com.mid.varagh.ui

import android.graphics.Bitmap
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.library.varaghHighlights
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/** The first-run introduction. Screenshots with -Pvaragh.writeScreenshots. */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class IntroScreenTest {

    @get:Rule
    val rule = createComposeRule()

    private val remote = FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false)

    private fun shot(name: String) {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        rule.waitForIdle()
        File(dir, "$name.png").outputStream().use { rule.onRoot().captureToImage().asAndroidBitmap().compress(Bitmap.CompressFormat.PNG, 100, it) }
    }

    private fun show(onDone: () -> Unit) {
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                VaraghTheme { IntroScreen(remote, onDone) }
            }
        }
    }

    @Test
    fun theReaderPagesThroughToTheEndAndStarts() {
        var done = 0
        show { done++ }
        rule.onNodeWithText("به ورق خوش آمدید").assertExists()
        rule.onNodeWithTag("intro_logo").assertExists() // the real logo, the white و on charcoal
        shot("intro-welcome")
        val pages = (varaghHighlights(remote).size + 2) / 3
        repeat(pages) { rule.onNodeWithTag("intro_next").performClick() }
        rule.onNodeWithTag("intro_skip").assertDoesNotExist()
        rule.onNodeWithText("کتاب‌های چندزبانه").assertDoesNotExist() // the last page shows the last highlights
        rule.onNodeWithTag("intro_start").performClick()
        assertEquals(1, done)
    }

    @Test
    fun skipLeavesAtOnce() {
        var done = 0
        show { done++ }
        rule.onNodeWithTag("intro_skip").performClick()
        assertEquals(1, done)
    }

    @Test
    fun theStoreBuildTellsAboutPodcastsAndManyLanguages() {
        val titles = varaghHighlights(remote).map { it.title }
        assertTrue(com.mid.varagh.feature.library.R.string.library_tip_listen_title in titles)
        assertTrue(com.mid.varagh.feature.library.R.string.library_tip_languages_title in titles)
        // An offline build has no store, so it says nothing about it.
        assertTrue(varaghHighlights(FeatureFlags.Offline).none { it.title == com.mid.varagh.feature.library.R.string.library_tip_store_title })
    }
}
