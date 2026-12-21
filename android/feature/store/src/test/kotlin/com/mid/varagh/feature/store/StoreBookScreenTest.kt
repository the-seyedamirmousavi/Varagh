package com.mid.varagh.feature.store

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.StoreBookDetail
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/**
 * The book page of a book in three languages: picking a language changes what the button does. With
 * `-Pvaragh.writeScreenshots` it also saves how the page looks to docs/screenshots/.
 */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class StoreBookScreenTest {

    @get:Rule
    val rule = createComposeRule()

    @get:Rule
    val temp = TemporaryFolder()

    @Test
    fun genrePickerKeepsUnknownTopicsAndAppliesTogether() {
        val options = listOf(
            com.mid.varagh.core.model.StoreCategory("pg-romance", "عاشقانه"),
            com.mid.varagh.core.model.StoreCategory("pg-crime", "جنایی"),
            com.mid.varagh.core.model.StoreCategory("custom", "موضوع تازه"),
        )
        assertEquals(R.string.genre_other, options.last().genreGroup())
        assertEquals("علمیتخیلی", "علمي‌ تخیلی".genreKey())
        var chosen by mutableStateOf(emptySet<String>())
        rule.setContent { GenrePicker(options, chosen) { chosen = it } }
        rule.onNodeWithText("همه ژانرها").performClick()
        rule.onNodeWithText("داستان و رمان").performClick()
        rule.onNodeWithText("عاشقانه").performClick()
        rule.onNodeWithText("جنایی").performClick()
        rule.runOnIdle { assertEquals(emptySet<String>(), chosen) }
        rule.onNodeWithText("نمایش کتاب‌ها", substring = true).performClick()
        rule.runOnIdle { assertEquals(setOf("pg-romance", "pg-crime"), chosen) }
        rule.onNodeWithText("پاک کردن").performClick()
        rule.runOnIdle { assertEquals(emptySet<String>(), chosen) }
    }

    @Test
    fun genreRulesMatchWordsRatherThanFragments() {
        fun group(slug: String, title: String) = com.mid.varagh.core.model.StoreCategory(slug, title).genreGroup()
        assertEquals(R.string.genre_art, group("custom", "معماری"))
        assertEquals(R.string.genre_art, group("pg-category-architecture-123456789a", "معماری و شهرسازی"))
        assertEquals(R.string.genre_stories, group("custom", "معما و جنایت"))
        assertEquals(R.string.genre_society, group("pg-crime-nonfiction", "Crime Nonfiction"))
        assertEquals(R.string.genre_young, group("pg-children-s-fiction", "Children’s fiction"))
        assertEquals(R.string.genre_stories, group("pg-category-science-fiction-fantasy", "علمی‌تخیلی و فانتزی"))
        assertEquals(R.string.genre_other, group("custom", "فرماندهی"))
    }

    @Test
    fun authorShelfShowsOnlyOtherDistinctBooksAndOpensTheRightOne() {
        val book = com.mid.varagh.core.model.StoreBook("1", "بوستان", "سعدی", null, BookAccessLevel.FREE, true, false, 0, null)
        val other = book.copy(id = "2", title = "گلستان", author = "Saadi")
        val items = otherTitles(listOf(book, other, other), "1")
        assertEquals(listOf(other), items)
        var opened = ""
        rule.setContent {
            BookShelf("دیگر کتاب‌های نویسنده", items, { opened = it })
        }
        rule.onNodeWithText("گلستان").performClick()
        rule.runOnIdle { assertEquals("2", opened) }
    }

    private val editions = listOf(
        BookEdition("fa", "صد سال تنهایی", 420, 3_000_000, "a", original = true),
        BookEdition("en", "One Hundred Years of Solitude", 417, 3_400_000, "b", original = false),
        BookEdition("ar", "مئة عام من العزلة", 431, 3_100_000, "c", original = false),
    )

    private fun cover(): String {
        val bitmap = Bitmap.createBitmap(600, 860, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        canvas.drawPaint(Paint().apply {
            shader = LinearGradient(0f, 0f, 0f, 860f, intArrayOf(0xFF2B1E6B.toInt(), 0xFFC2416B.toInt(), 0xFFFF9A4D.toInt()), null, Shader.TileMode.CLAMP)
        })
        canvas.drawCircle(300f, 560f, 130f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = 0xFFFFD27A.toInt() })
        canvas.drawRect(0f, 660f, 600f, 860f, Paint().apply { color = 0xFF1B1440.toInt() })
        val file = temp.newFile("cover.png")
        file.outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
        return "file:///" + file.absolutePath.replace('\\', '/')
    }

    private fun detail(coverUrl: String?) = StoreBookDetail(
        id = "b", title = "صد سال تنهایی", author = "گابریل گارسیا مارکز",
        description = "داستان هفت نسل از خانوادهٔ بوئندیا در دهکدهٔ خیالی ماکوندو؛ رمانی که واقعیت و افسانه را چنان در هم می‌بافد که خواننده تا صفحهٔ آخر رهایش نمی‌کند. ".repeat(3),
        language = "fa", pageCount = 420, coverUrl = coverUrl, access = BookAccessLevel.FREE, hasPdf = true, hasAudiobook = true,
        audioTrackCount = 12, audioDurationMs = 3_600_000, contentVersion = 1, categories = listOf("رمان"), owned = null,
        editions = editions,
    )

    private fun show(initial: StoreBookUiState, onPrimary: () -> Unit = {}) {
        rule.setContent {
            var state by mutableStateOf(initial)
            // As on the phone: Persian lays out right to left (the test app of a library does not declare RTL support).
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                StoreBookScreen(
                    state = state,
                    onBack = {},
                    onRetry = {},
                    onLanguage = { state = state.copy(selectedLanguage = it) },
                    onPrimary = onPrimary,
                )
            } }
        }
    }

    private fun freeBook(cover: String? = null) = StoreBookUiState(
        detail = detail(cover), loading = false, selectedLanguage = "fa",
        downloaded = setOf(PurchasedContentRepository.ORIGINAL),
    ).let { it.copy(detail = it.detail!!.copy(pdfFile = com.mid.varagh.core.model.PdfFile(3_000_000, "a"))) }

    @Test
    fun pickingALanguageChangesWhatTheButtonDoes() {
        var pressed = 0
        show(freeBook()) { pressed++ }
        // Persian is already downloaded: the current UI offers to continue reading.
        rule.onNodeWithText("ادامهٔ خواندن").assertExists()
        rule.onNodeWithTag("language_fa").assertIsSelected()

        rule.onNodeWithTag("language_en").performClick()
        rule.onNodeWithTag("language_en").assertIsSelected()
        rule.onNodeWithText("افزودن به کتابخانه · انگلیسی").assertExists()
        // the hero shows the title in that language (as does the English card)
        rule.onNodeWithTag("store_hero_title").assertTextContains("One Hundred Years of Solitude")
        rule.onNodeWithTag("language_en").assertTextContains("One Hundred Years of Solitude")
        rule.onNodeWithTag("store_primary").performClick()
        assertEquals(1, pressed)
    }

    @Test
    fun missingEditionShowsGoldOnlyActionForGuest() {
        val state = freeBook()
        val book = requireNotNull(state.detail).copy(requestableLanguages = listOf("fr", "de", "en", "fa"))
        val guest = state.copy(detail = book, selectedLanguage = "de")
        assertEquals(listOf("fa", "en", "de", "fr", "ar"), guest.languages)
        show(guest)
        rule.onNodeWithTag("store_primary").assertTextContains("قابلیت ترجمه فقط برای کاربران طلایی است")
    }

    @Test
    fun activePreparationShowsStageAndDisablesTheRequestButton() {
        val state = freeBook()
        val book = requireNotNull(state.detail).copy(requestableLanguages = listOf("fa", "en", "de"))
        show(state.copy(detail = book, selectedLanguage = "de", preparations = mapOf("de" to "BUILD_COVER")))
        rule.onNodeWithTag("store_primary").assertTextContains("در حال ساخت جلد").assertIsNotEnabled()
    }

    @Test
    fun writeScreenshots() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        show(freeBook(cover()).copy(selectedLanguage = "en"))
        Thread.sleep(1500) // let the cover load
        rule.waitForIdle()
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "store-book-languages.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }
}
