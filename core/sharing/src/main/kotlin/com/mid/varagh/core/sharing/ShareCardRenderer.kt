package com.mid.varagh.core.sharing

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Path
import android.graphics.RectF
import android.graphics.Typeface
import android.net.Uri
import android.text.Layout
import android.text.StaticLayout
import android.text.TextPaint
import android.text.TextUtils
import androidx.core.content.FileProvider
import androidx.core.content.res.ResourcesCompat
import com.mid.varagh.core.designsystem.R as DesignR
import com.mid.varagh.core.designsystem.theme.BrandColors
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.io.File
import javax.inject.Inject
import kotlin.math.roundToInt

/** Already-localized text for the "I'm reading" card (resolved in the UI so the in-app language is respected). */
data class ShareCardText(
    val eyebrow: String,
    val title: String,
    val author: String?,
    val progressLabel: String,
    val readerName: String?,
    val appName: String,
)

/** Square is the original 1080x1350 card; Story is 1080x1920 (9:16) with room for Instagram's own bars. */
enum class ShareFormat(val width: Int, val height: Int, val key: String) {
    Square(1080, 1350, "square"),
    Story(1080, 1920, "story"),
}

/** The footer of the newer cards: the logo, "I read with Varagh" and where to get the app. */
data class ShareFooter(val tagline: String, val link: String)

/** What a card says. All text is localized by the caller (Persian digits, Solar Hijri dates). */
sealed interface ShareCard {
    /** For analytics: reading, finished, streak, year. */
    val type: String

    data class Reading(val text: ShareCardText, val coverPath: String?, val progress: Float) : ShareCard {
        override val type = "reading"
    }

    /** "I finished this book": [statLine] like "۱۲ روز، ۸ ساعت مطالعه", [dateLine] like "تمام شد در ۲۹ مهر ۱۴۰۴". */
    data class Finished(
        val eyebrow: String,
        val title: String,
        val author: String?,
        val coverPath: String?,
        val statLine: String,
        val dateLine: String,
    ) : ShareCard {
        override val type = "finished"
    }

    /** "A 30-day streak": the big [number] and a [caption] under it. */
    data class Streak(val eyebrow: String, val number: String, val caption: String) : ShareCard {
        override val type = "streak"
    }

    /** The last slide of the year in review: a few (value, label) pairs and one [highlight] sentence. */
    data class YearSummary(val eyebrow: String, val stats: List<Pair<String, String>>, val highlight: String?) : ShareCard {
        override val type = "year"
    }
}

/** Draws share images on a Canvas (offline, Vazirmatn) and exposes them through the app's FileProvider. */
class ShareCardRenderer @Inject constructor(
    @ApplicationContext private val context: Context,
) {
    /** The original entry point: the "I'm reading" card in the square format, unchanged. */
    suspend fun render(text: ShareCardText, coverPath: String?, progress: Float): Uri =
        render(ShareCard.Reading(text, coverPath, progress), ShareFormat.Square, null)

    suspend fun render(card: ShareCard, format: ShareFormat, footer: ShareFooter?): Uri = withContext(Dispatchers.Default) {
        val bitmap = renderBitmap(card, format, footer)
        try {
            val dir = File(context.cacheDir, SHARE_DIR).apply { mkdirs() }
            val file = File(dir, "varagh-${card.type}-${format.key}.png")
            file.outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }
            FileProvider.getUriForFile(context, "${context.packageName}$AUTHORITY_SUFFIX", file)
        } finally {
            bitmap.recycle()
        }
    }

    /** The image itself (the caller recycles it). Used by [render], the gallery export and the screenshot tests. */
    fun renderBitmap(card: ShareCard, format: ShareFormat, footer: ShareFooter?): Bitmap {
        val bitmap = Bitmap.createBitmap(format.width, format.height, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        if (card is ShareCard.Reading && format == ShareFormat.Square) {
            drawReadingSquare(canvas, card.text, card.coverPath, card.progress.coerceIn(0f, 1f))
        } else {
            drawCard(canvas, card, format, footer)
        }
        return bitmap
    }

    // ---------------------------------------------------------------- the original square "I'm reading" card

    private fun drawReadingSquare(canvas: Canvas, text: ShareCardText, coverPath: String?, progress: Float) {
        val width = ShareFormat.Square.width
        val height = ShareFormat.Square.height
        val regular = font(DesignR.font.vazirmatn_regular)
        val bold = font(DesignR.font.vazirmatn_bold)
        canvas.drawColor(BACKGROUND)

        // Eyebrow + app name
        var y = 120f
        y = drawText(canvas, text.eyebrow, bold, 48f, MUTED, y, width) + 40f

        // Cover with rounded corners and a soft shadow
        val coverWidth = 520f
        y = drawCover(canvas, coverPath, text.title, bold, RectF((width - coverWidth) / 2f, y, (width + coverWidth) / 2f, y + coverWidth / COVER_ASPECT)) + 64f

        // Title / author
        y = drawText(canvas, text.title, bold, 64f, Color.WHITE, y, width, maxLines = 3) + 16f
        text.author?.takeIf { it.isNotBlank() }?.let { y = drawText(canvas, it, regular, 44f, MUTED, y, width, maxLines = 2) + 16f }

        // Progress bar
        y += 24f
        y = drawProgress(canvas, progress, text.progressLabel, 180f, width - 180f, y, TRACK, ACCENT) + 24f
        drawText(canvas, text.progressLabel, regular, 40f, MUTED, y, width)

        // Footer
        val footer = listOfNotNull(text.readerName?.takeIf { it.isNotBlank() }, text.appName).joinToString(" · ")
        drawText(canvas, footer, bold, 40f, MUTED, height - 120f, width)
    }

    // ---------------------------------------------------------------- the newer cards, square and story

    private fun drawCard(canvas: Canvas, card: ShareCard, format: ShareFormat, footer: ShareFooter?) {
        val w = format.width
        val h = format.height
        val story = format == ShareFormat.Story
        val regular = font(DesignR.font.vazirmatn_regular)
        val bold = font(DesignR.font.vazirmatn_bold)
        canvas.drawColor(BrandColors.NightCard)

        // Instagram draws its own bars over the top and bottom ~250 px of a story: keep them empty.
        val top = if (story) STORY_SAFE + 60f else 96f
        val footerTop = if (story) h - STORY_SAFE - FOOTER_HEIGHT else h - FOOTER_HEIGHT - 48f
        val text = BrandColors.NightText
        val muted = BrandColors.NightSlate

        when (card) {
            is ShareCard.Reading -> {
                var y = drawText(canvas, card.text.eyebrow, bold, 48f, muted, top, w) + 48f
                // the cover gets whatever the text leaves above the footer
                val below = 64f + textHeight(card.text.title, bold, 64f, w, 3) + 16f +
                    (card.text.author?.takeIf { it.isNotBlank() }?.let { textHeight(it, regular, 44f, w, 2) + 24f } ?: 0f) +
                    16f + 18f + 24f + textHeight(card.text.progressLabel, regular, 40f, w, 1)
                val coverWidth = coverWidthFor(if (story) 560f else 440f, footerTop - 48f - y - below)
                y = drawCover(canvas, card.coverPath, card.text.title, bold, RectF((w - coverWidth) / 2f, y, (w + coverWidth) / 2f, y + coverWidth / COVER_ASPECT)) + 64f
                y = drawText(canvas, card.text.title, bold, 64f, text, y, w, maxLines = 3) + 16f
                card.text.author?.takeIf { it.isNotBlank() }?.let { y = drawText(canvas, it, regular, 44f, muted, y, w, maxLines = 2) + 24f }
                y = drawProgress(canvas, card.progress.coerceIn(0f, 1f), card.text.progressLabel, 200f, w - 200f, y + 16f, BrandColors.NightField, BrandColors.GreenOnDark) + 24f
                drawText(canvas, card.text.progressLabel, regular, 40f, muted, y, w)
            }
            is ShareCard.Finished -> {
                var y = drawText(canvas, card.eyebrow, bold, 52f, BrandColors.GreenOnDark, top, w) + 48f
                val below = 56f + textHeight(card.title, bold, 62f, w, 3) + 12f +
                    (card.author?.takeIf { it.isNotBlank() }?.let { textHeight(it, regular, 42f, w, 2) + 36f } ?: 0f) +
                    44f * 2f + 28f + textHeight(card.dateLine, regular, 40f, w, 1)
                val coverWidth = coverWidthFor(if (story) 520f else 400f, footerTop - 48f - y - below)
                y = drawCover(canvas, card.coverPath, card.title, bold, RectF((w - coverWidth) / 2f, y, (w + coverWidth) / 2f, y + coverWidth / COVER_ASPECT)) + 56f
                y = drawText(canvas, card.title, bold, 62f, text, y, w, maxLines = 3) + 12f
                card.author?.takeIf { it.isNotBlank() }?.let { y = drawText(canvas, it, regular, 42f, muted, y, w, maxLines = 2) + 36f }
                y = drawPill(canvas, card.statLine, bold, 44f, y, w) + 28f
                drawText(canvas, card.dateLine, regular, 40f, muted, y, w)
            }
            is ShareCard.Streak -> {
                var y = drawText(canvas, card.eyebrow, bold, 52f, muted, top, w) + if (story) 140f else 60f
                val ring = if (story) 300f else 240f
                val cx = w / 2f
                val cy = y + ring
                val ringPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
                    style = Paint.Style.STROKE
                    strokeWidth = 28f
                    color = BrandColors.GreenOnDark
                }
                canvas.drawCircle(cx, cy, ring, ringPaint)
                val number = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
                    typeface = bold
                    textSize = if (card.number.length > 2) ring * 0.95f else ring * 1.15f
                    color = text
                    textAlign = Paint.Align.CENTER
                }
                canvas.drawText(card.number, cx, cy - (number.descent() + number.ascent()) / 2f, number)
                y = cy + ring + 72f
                drawText(canvas, card.caption, bold, 58f, text, y, w, maxLines = 3)
            }
            is ShareCard.YearSummary -> {
                var y = drawText(canvas, card.eyebrow, bold, 60f, BrandColors.GreenOnDark, top, w, maxLines = 2) + if (story) 80f else 40f
                val columns = 2
                val gap = 32f
                val boxW = (w - 2 * 96f - gap) / columns
                val boxH = if (story) 250f else 190f
                card.stats.take(6).chunked(columns).forEach { row ->
                    row.forEachIndexed { i, (value, label) ->
                        // reading order follows the text direction: the first stat on the right in Persian
                        val rtl = isRtl(label + value)
                        val col = if (rtl) columns - 1 - i else i
                        val left = 96f + col * (boxW + gap)
                        val box = RectF(left, y, left + boxW, y + boxH)
                        canvas.drawRoundRect(box, CORNER, CORNER, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = BrandColors.NightField })
                        drawTextInBox(canvas, value, bold, if (story) 84f else 64f, text, box, top = box.top + boxH * 0.16f)
                        drawTextInBox(canvas, label, regular, if (story) 34f else 30f, muted, box, top = box.top + boxH * 0.62f)
                    }
                    y += boxH + gap
                }
                card.highlight?.let { drawText(canvas, it, bold, 50f, text, y + 24f, w, maxLines = 3) }
            }
        }
        drawFooter(canvas, footer, w, footerTop, regular, bold)
    }

    /** The «واو سبز» mark, "I read with Varagh" and the link, centred above the bottom safe area. */
    private fun drawFooter(canvas: Canvas, footer: ShareFooter?, width: Int, top: Float, regular: Typeface, bold: Typeface) {
        val size = 112f
        BrandMark.draw(canvas, (width - size) / 2f, top, size)
        if (footer == null) return
        var y = drawText(canvas, footer.tagline, bold, 44f, BrandColors.NightText, top + size + 20f, width) + 8f
        drawText(canvas, footer.link, regular, 34f, BrandColors.NightSlate, y, width)
    }

    // ---------------------------------------------------------------- drawing helpers

    private fun drawCover(canvas: Canvas, coverPath: String?, title: String, bold: Typeface, rect: RectF): Float {
        val shadow = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.BLACK
            alpha = 90
            setShadowLayer(40f, 0f, 16f, Color.BLACK)
        }
        canvas.drawRoundRect(rect, CORNER, CORNER, shadow)
        val clip = Path().apply { addRoundRect(rect, CORNER, CORNER, Path.Direction.CW) }
        canvas.save()
        canvas.clipPath(clip)
        val cover = coverPath?.let { runCatching { BitmapFactory.decodeFile(it) }.getOrNull() }
        if (cover != null) {
            canvas.drawBitmap(cover, null, rect, Paint(Paint.FILTER_BITMAP_FLAG))
            cover.recycle()
        } else {
            canvas.drawColor(PLACEHOLDER)
            drawTextIn(canvas, title, bold, 44f, Color.WHITE, rect)
        }
        canvas.restore()
        return rect.bottom
    }

    /** Returns the bottom of the bar. RTL-friendly: fills from the right when the label is Persian. */
    private fun drawProgress(canvas: Canvas, progress: Float, label: String, left: Float, right: Float, y: Float, trackColor: Int, fillColor: Int): Float {
        val track = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = trackColor }
        val fill = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = fillColor }
        canvas.drawRoundRect(RectF(left, y, right, y + 18f), 9f, 9f, track)
        if (progress > 0f) {
            val fillWidth = (right - left) * progress
            val fillRect = if (isRtl(label)) RectF(right - fillWidth, y, right, y + 18f) else RectF(left, y, left + fillWidth, y + 18f)
            canvas.drawRoundRect(fillRect, 9f, 9f, fill)
        }
        return y + 18f
    }

    /** A rounded green-outlined label centred at [top]; returns its bottom. */
    private fun drawPill(canvas: Canvas, value: String, typeface: Typeface, size: Float, top: Float, width: Int): Float {
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            this.typeface = typeface
            textSize = size
            color = BrandColors.NightText
        }
        val textWidth = paint.measureText(value).coerceAtMost(width - 2f * SIDE_MARGIN - 80f)
        val rect = RectF((width - textWidth) / 2f - 40f, top, (width + textWidth) / 2f + 40f, top + size * 2f)
        canvas.drawRoundRect(rect, rect.height() / 2f, rect.height() / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = BrandColors.NightField })
        canvas.drawRoundRect(rect, rect.height() / 2f, rect.height() / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 4f
            color = BrandColors.GreenOnDark
        })
        drawTextInBox(canvas, value, typeface, size, BrandColors.NightText, rect, top = rect.top + (rect.height() - size * 1.45f) / 2f)
        return rect.bottom
    }

    /** The widest cover up to [preferred] whose height fits in [availableHeight] (never smaller than a thumbnail). */
    private fun coverWidthFor(preferred: Float, availableHeight: Float): Float =
        (availableHeight * COVER_ASPECT).coerceIn(MIN_COVER_WIDTH, preferred)

    private fun textHeight(value: String, typeface: Typeface, size: Float, width: Int, maxLines: Int): Float =
        textLayout(value, typeface, size, Color.WHITE, width - 2 * SIDE_MARGIN, maxLines).height.toFloat()

    private fun textLayout(value: String, typeface: Typeface, size: Float, color: Int, width: Int, maxLines: Int): StaticLayout {
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            this.typeface = typeface
            textSize = size
            this.color = color
        }
        return StaticLayout.Builder.obtain(value, 0, value.length, paint, width)
            .setAlignment(Layout.Alignment.ALIGN_CENTER)
            .setMaxLines(maxLines)
            .setEllipsize(TextUtils.TruncateAt.END)
            .build()
    }

    /** Centred multi-line text starting at [top]; returns the bottom y. */
    private fun drawText(
        canvas: Canvas,
        value: String,
        typeface: Typeface,
        size: Float,
        color: Int,
        top: Float,
        width: Int,
        maxLines: Int = 1,
    ): Float {
        val layout = textLayout(value, typeface, size, color, width - 2 * SIDE_MARGIN, maxLines)
        canvas.save()
        canvas.translate(SIDE_MARGIN.toFloat(), top)
        layout.draw(canvas)
        canvas.restore()
        return top + layout.height
    }

    private fun drawTextInBox(canvas: Canvas, value: String, typeface: Typeface, size: Float, color: Int, box: RectF, top: Float) {
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            this.typeface = typeface
            textSize = size
            this.color = color
        }
        val layout = StaticLayout.Builder.obtain(value, 0, value.length, paint, (box.width() - 24f).roundToInt())
            .setAlignment(Layout.Alignment.ALIGN_CENTER)
            .setMaxLines(1)
            .setEllipsize(TextUtils.TruncateAt.END)
            .build()
        canvas.save()
        canvas.translate(box.left + 12f, top)
        layout.draw(canvas)
        canvas.restore()
    }

    private fun drawTextIn(canvas: Canvas, value: String, typeface: Typeface, size: Float, color: Int, rect: RectF) {
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            this.typeface = typeface
            textSize = size
            this.color = color
        }
        val layout = StaticLayout.Builder.obtain(value, 0, value.length, paint, (rect.width() - 64f).roundToInt())
            .setAlignment(Layout.Alignment.ALIGN_CENTER)
            .setMaxLines(5)
            .setEllipsize(TextUtils.TruncateAt.END)
            .build()
        canvas.save()
        canvas.translate(rect.left + 32f, rect.centerY() - layout.height / 2f)
        layout.draw(canvas)
        canvas.restore()
    }

    private fun isRtl(text: String): Boolean = text.any {
        val d = Character.getDirectionality(it)
        d == Character.DIRECTIONALITY_RIGHT_TO_LEFT_ARABIC || d == Character.DIRECTIONALITY_RIGHT_TO_LEFT
    }

    private fun font(id: Int): Typeface = ResourcesCompat.getFont(context, id) ?: Typeface.DEFAULT

    internal companion object {
        const val SIDE_MARGIN = 96
        const val COVER_ASPECT = 0.7f
        const val MIN_COVER_WIDTH = 220f
        const val CORNER = 36f
        const val STORY_SAFE = 250f
        const val FOOTER_HEIGHT = 250f
        const val SHARE_DIR = "share"
        const val AUTHORITY_SUFFIX = ".share"

        // The original card's colours, kept so the square "I'm reading" image does not change.
        val BACKGROUND = Color.rgb(0x1C, 0x1C, 0x1C)
        val PLACEHOLDER = Color.rgb(0x3A, 0x3A, 0x3A)
        val MUTED = Color.rgb(0xB8, 0xB8, 0xB8)
        val TRACK = Color.rgb(0x3A, 0x3A, 0x3A)
        val ACCENT = Color.rgb(0x3E, 0xE0, 0x3A)
    }
}

/** The «واو سبز» logo drawn with paths (same geometry as branding/varagh-icon.svg, a 180-unit box). */
object BrandMark {
    fun draw(canvas: Canvas, left: Float, top: Float, size: Float) {
        val s = size / 180f
        canvas.save()
        canvas.translate(left, top)
        canvas.scale(s, s)
        canvas.drawRoundRect(RectF(0f, 0f, 180f, 180f), 40f, 40f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = BrandColors.Charcoal })
        canvas.translate(8f, -8f)
        val stroke = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 13f
            strokeCap = Paint.Cap.ROUND
            color = BrandColors.Snow
        }
        canvas.drawCircle(110f, 66f, 20f, stroke)
        val tail = Path().apply {
            moveTo(130f, 66f)
            cubicTo(130f, 118f, 120f, 150f, 78f, 150f)
            cubicTo(58f, 150f, 44f, 144f, 34f, 134f)
        }
        canvas.drawPath(tail, stroke)
        canvas.restore()
    }
}
