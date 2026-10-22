package com.mid.varagh.core.sharing

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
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

    private val renderer = ShareCardRenderer(ApplicationProvider.getApplicationContext())
    private val footer = ShareFooter("با ورق می‌خوانم", "cafebazaar.ir/app/com.mid.varagh")

    private val coverPath: String by lazy { drawCover() }

    private fun drawCover(): String {
        val bitmap = Bitmap.createBitmap(700, 1000, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        canvas.drawPaint(Paint().apply { shader = LinearGradient(0f, 0f, 700f, 1000f, 0xFF1FB51F.toInt(), 0xFF0E4F2E.toInt(), Shader.TileMode.CLAMP) })
        val ink = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.argb(70, 255, 255, 255) }
        canvas.drawCircle(520f, 260f, 180f, ink)
        canvas.drawCircle(160f, 760f, 240f, ink)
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
        listOf(finished, streak, year).forEach { card ->
            val bitmap = renderer.renderBitmap(card, ShareFormat.Story, footer)
            val background = bitmap.getPixel(10, 10)
            // the top and bottom ~250 px carry nothing but the background
            for (y in listOf(20, 120, 230, 1920 - 230, 1920 - 120, 1920 - 20)) {
                for (x in 0 until 1080 step 12) assertEquals("${card.type} at ($x,$y)", background, bitmap.getPixel(x, y))
            }
            // ... and something is drawn in the middle
            assertTrue((300 until 1600 step 10).any { y -> (0 until 1080 step 20).any { x -> bitmap.getPixel(x, y) != background } })
            bitmap.recycle()
        }
    }

    @Test
    fun theSquareReadingCardIsUnchangedByTheNewFormats() {
        val old = renderer.renderBitmap(ShareCard.Reading(reading.text, null, 0.5f), ShareFormat.Square, null)
        val story = renderer.renderBitmap(ShareCard.Reading(reading.text, null, 0.5f), ShareFormat.Story, footer)
        assertEquals(1350, old.height)
        assertNotEquals(old.getPixel(5, 5), story.getPixel(5, 5)) // the original card keeps its own background
        old.recycle()
        story.recycle()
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
            val footerFor = if (card === yearEnglish) ShareFooter("I read with Varagh", footer.link) else footer
            val bitmap = renderer.renderBitmap(card, format, if (card is ShareCard.Reading && format == ShareFormat.Square) null else footerFor)
            File(dir, "$name.png").outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
            bitmap.recycle()
        }
    }
}
