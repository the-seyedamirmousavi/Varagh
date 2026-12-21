package com.mid.varagh.core.sharing

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.google.zxing.BinaryBitmap
import com.google.zxing.DecodeHintType
import com.google.zxing.RGBLuminanceSource
import com.google.zxing.common.HybridBinarizer
import com.google.zxing.qrcode.QRCodeReader
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumStatus
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/**
 * Size and safe areas of every card, drawn for real (Robolectric native graphics). With
 * `-Pvaragh.writeScreenshots` the sample images are also written to docs/screenshots/.
 */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34])
class ShareCardRendererTest {

    @get:Rule
    val temp = TemporaryFolder()

    /** The membership the renderer sees: not a member unless a test says so. */
    private val membership = MutableStateFlow<PremiumOffer?>(null)
    private val renderer = ShareCardRenderer(ApplicationProvider.getApplicationContext(), object : PremiumRepository {
        override val offer: StateFlow<PremiumOffer?> = membership
        override suspend fun refresh() = Unit
        override suspend fun giftCelebrated(since: Long) = true
        override suspend fun markGiftCelebrated(since: Long) = Unit
        override suspend fun purchase(planId: String, method: PaymentMethod): String = error("not in tests")
    })
    private val link = "https://cafebazaar.ir/app/com.mid.varagh"
    private val footer = ShareFooter("با ورق می‌خوانم", link, "اسکن کن و ورق را بگیر", "عضو طلایی ورق")

    private val coverPath: String by lazy { drawCover() }

    private fun drawCover(): String {
        val bitmap = Bitmap.createBitmap(700, 1000, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        // a colourful "sunset" cover, like many real ones, to show the background taking the book's colours
        canvas.drawPaint(Paint().apply {
            shader = LinearGradient(0f, 0f, 0f, 1000f, intArrayOf(0xFF2B1E6B.toInt(), 0xFFC2416B.toInt(), 0xFFFF9A4D.toInt()), null, Shader.TileMode.CLAMP)
        })
        canvas.drawCircle(350f, 640f, 150f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = 0xFFFFD27A.toInt() })
        canvas.drawRect(0f, 760f, 700f, 1000f, Paint().apply { color = 0xFF1B1440.toInt() })
        val ink = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.argb(60, 255, 255, 255) }
        canvas.drawCircle(560f, 180f, 90f, ink)
        val file = temp.newFile("cover.png")
        file.outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
        return file.path
    }

    private val reading get() = ShareCard.Reading(
        ShareCardText("دارم می‌خوانم", "صد سال تنهایی", "گابریل گارسیا مارکز", "۶۴٪ خوانده شده", null, "ورق"),
        coverPath,
        0.64f,
    )
    private val finished get() = ShareCard.Finished(
        eyebrow = "این کتاب را تمام کردم",
        title = "صد سال تنهایی",
        author = "گابریل گارسیا مارکز",
        coverPath = coverPath,
        statLine = "در ۱۲ روز، با ۸ ساعت مطالعه",
        dateLine = "تمام شد در ۲۹ مهر ۱۴۰۵",
    )
    private val streak = ShareCard.Streak("زنجیرهٔ مطالعه", "۳۰", "روز پشت سر هم خواندم")
    private val year = ShareCard.YearSummary(
        eyebrow = "سالِ ورقیِ من، ۱۴۰۴",
        stats = listOf("۱۴" to "کتاب تمام شد", "۹۶" to "ساعت مطالعه", "۴٬۲۱۰" to "صفحه", "۲۳" to "روز پشت سر هم"),
        highlight = "کتاب سال: «صد سال تنهایی»",
    )
    private val yearEnglish = ShareCard.YearSummary(
        eyebrow = "My Varagh year · 1404",
        stats = listOf("14" to "books finished", "96" to "hours of reading", "4,210" to "pages", "23" to "days in a row"),
        highlight = "Book of the year: “One Hundred Years of Solitude”",
    )

    @Test
    fun everyCardHasTheSizeOfItsFormat() {
        listOf(reading, finished, streak, year).forEach { card ->
            ShareFormat.entries.forEach { format ->
                val bitmap = renderer.renderBitmap(card, format, footer)
                assertEquals("${card.type} ${format.key} width", format.width, bitmap.width)
                assertEquals("${card.type} ${format.key} height", format.height, bitmap.height)
                bitmap.recycle()
            }
        }
        assertEquals(1080, ShareFormat.Story.width)
        assertEquals(1920, ShareFormat.Story.height)
        assertEquals(1350, ShareFormat.Square.height)
    }

    @Test
    fun theStoryKeepsInstagramsBarsEmpty() {
        listOf(reading, finished, streak, year).forEach { card ->
            val bitmap = renderer.renderBitmap(card, ShareFormat.Story, footer)
            val background = renderer.renderBackground(card, ShareFormat.Story)
            // the top and bottom ~250 px show nothing but the background (Instagram puts its own bars there)
            for (y in listOf(10, 120, 249, 1920 - 249, 1920 - 120, 1920 - 10)) {
                for (x in 0 until 1080 step 12) assertEquals("${card.type} at ($x,$y)", background.getPixel(x, y), bitmap.getPixel(x, y))
            }
            // ... and the card itself is drawn in the middle
            assertTrue((300 until 1600 step 10).any { y -> (0 until 1080 step 20).any { x -> bitmap.getPixel(x, y) != background.getPixel(x, y) } })
            bitmap.recycle()
            background.recycle()
        }
    }

    @Test
    fun theQrCodeOnTheCardScansToTheAppLink() {
        listOf(reading to ShareFormat.Square, finished to ShareFormat.Story, yearEnglish to ShareFormat.Story).forEach { (card, format) ->
            val bitmap = renderer.renderBitmap(card, format, footer)
            val pixels = IntArray(bitmap.width * bitmap.height)
            bitmap.getPixels(pixels, 0, bitmap.width, 0, 0, bitmap.width, bitmap.height)
            val image = BinaryBitmap(HybridBinarizer(RGBLuminanceSource(bitmap.width, bitmap.height, pixels)))
            val result = QRCodeReader().decode(image, mapOf(DecodeHintType.TRY_HARDER to true))
            assertEquals("${card.type} ${format.key}", link, result.text)
            bitmap.recycle()
        }
    }

    @Test
    fun aGoldMembersCardsAreTheGoldEdition() {
        listOf(reading, finished, streak, year).forEach { card ->
            ShareFormat.entries.forEach { format ->
                val standard = renderer.renderBitmap(card, format, footer)
                membership.value = PremiumOffer(PremiumStatus(active = true))
                val gold = renderer.renderBitmap(card, format, footer)
                membership.value = null
                // dark glass instead of light: the middle of the panel is much darker
                val y = format.height / 2
                val goldLight = (100 until 980 step 40).map { ShareCardRenderer.luminance(gold.getPixel(it, y)) }.average()
                val standardLight = (100 until 980 step 40).map { ShareCardRenderer.luminance(standard.getPixel(it, y)) }.average()
                assertTrue("${card.type} ${format.key}: gold $goldLight vs $standardLight", goldLight < standardLight - 0.2)
                standard.recycle()
                gold.recycle()
            }
        }
    }

    @Test
    fun goldStoriesKeepInstagramsBarsEmptyAndTheQrScans() {
        listOf(reading, streak, year).forEach { card ->
            val bitmap = renderer.renderBitmap(card, ShareFormat.Story, footer, gold = true)
            val background = renderer.renderBackground(card, ShareFormat.Story, gold = true)
            for (y in listOf(10, 120, 249, 1920 - 249, 1920 - 120, 1920 - 10)) {
                for (x in 0 until 1080 step 12) assertEquals("${card.type} at ($x,$y)", background.getPixel(x, y), bitmap.getPixel(x, y))
            }
            val pixels = IntArray(bitmap.width * bitmap.height)
            bitmap.getPixels(pixels, 0, bitmap.width, 0, 0, bitmap.width, bitmap.height)
            val image = BinaryBitmap(HybridBinarizer(RGBLuminanceSource(bitmap.width, bitmap.height, pixels)))
            assertEquals(link, QRCodeReader().decode(image, mapOf(DecodeHintType.TRY_HARDER to true)).text)
            bitmap.recycle()
            background.recycle()
        }
    }

    @Test
    fun theBackgroundIsLightNotDark() {
        listOf(reading, streak, year).forEach { card ->
            val background = renderer.renderBackground(card, ShareFormat.Story)
            val samples = (0 until 1920 step 97).flatMap { y -> (0 until 1080 step 97).map { x -> background.getPixel(x, y) } }
            val average = samples.map { ShareCardRenderer.luminance(it) }.average()
            assertTrue("${card.type} background luminance $average", average > 0.55)
            background.recycle()
        }
    }

    @Test
    fun writeSampleImages() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        val samples = listOf(
            "share-reading-square" to (reading to ShareFormat.Square),
            "share-reading-story" to (reading to ShareFormat.Story),
            "share-finished-story" to (finished to ShareFormat.Story),
            "share-finished-square" to (finished to ShareFormat.Square),
            "share-streak-story" to (streak to ShareFormat.Story),
            "share-year-summary-story" to (year to ShareFormat.Story),
            "share-year-summary-story-en" to (yearEnglish to ShareFormat.Story),
        )
        samples.forEach { (name, sample) ->
            val (card, format) = sample
            val footerFor = if (card === yearEnglish) ShareFooter("I read with Varagh", link, "Scan to get Varagh", "Varagh Gold member") else footer
            listOf(false, true).forEach { gold ->
                val bitmap = renderer.renderBitmap(card, format, footerFor, gold)
                File(dir, "$name${if (gold) "-gold" else ""}.png").outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
                bitmap.recycle()
            }
        }
    }
}
