package com.mid.varagh.core.sharing

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.BlurMaskFilter
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Path
import android.graphics.RadialGradient
import android.graphics.Rect
import android.graphics.RectF
import android.graphics.Shader
import android.graphics.SweepGradient
import android.graphics.Typeface
import android.net.Uri
import android.text.Layout
import android.text.StaticLayout
import android.text.TextPaint
import android.text.TextUtils
import androidx.core.content.FileProvider
import androidx.core.content.res.ResourcesCompat
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import com.mid.varagh.core.designsystem.R as DesignR
import com.mid.varagh.core.designsystem.theme.BrandColors
import com.mid.varagh.core.domain.repository.PremiumRepository
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.io.File
import javax.inject.Inject
import kotlin.math.max
import kotlin.math.min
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

/** Square is 1080x1350 (a feed post); Story is 1080x1920 (9:16) with room for Instagram's own bars. */
enum class ShareFormat(val width: Int, val height: Int, val key: String) {
    Square(1080, 1350, "square"),
    Story(1080, 1920, "story"),
}

/**
 * The footer: the logo, "I read with Varagh" and a QR code of [link] (where to get the app), with [scanHint]
 * ("scan to get Varagh") under the tagline. [memberBadge] ("Varagh Gold member") crowns a gold member's card.
 */
data class ShareFooter(val tagline: String, val link: String, val scanHint: String = "", val memberBadge: String = "")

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

/**
 * Draws share images on a Canvas (offline, Vazirmatn) and exposes them through the app's FileProvider.
 *
 * The look: a light, colourful background (the book's own cover blurred, or soft brand-colour light when there is
 * no cover), a frosted-glass panel with dark text on it, and a footer with the logo and a QR code of the app link.
 * A gold member's cards are the gold edition of the same: charcoal and gold, dark glass, a gold "member" badge, so
 * what they post shows it.
 */
class ShareCardRenderer @Inject constructor(
    @ApplicationContext private val context: Context,
    private val premium: PremiumRepository,
) {
    /** Gold while this installation is a gold member. */
    private fun isGoldMember(): Boolean = premium.offer.value?.status?.active == true

    /** The "I'm reading" card in the square format, without a footer. */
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
    fun renderBitmap(card: ShareCard, format: ShareFormat, footer: ShareFooter?, gold: Boolean = isGoldMember()): Bitmap {
        val look = if (gold) Look.GOLD_EDITION else Look.STANDARD
        val bitmap = renderBackground(card, format, gold)
        val canvas = Canvas(bitmap)
        val panel = panelRect(format)
        drawGlass(canvas, panel, look)
        val inner = RectF(panel.left + PANEL_PADDING, panel.top + PANEL_PADDING, panel.right - PANEL_PADDING, panel.bottom - PANEL_PADDING)
        if (gold) {
            val badge = footer?.memberBadge?.takeIf { it.isNotBlank() } ?: context.getString(R.string.share_gold_member)
            drawMemberBadge(canvas, badge, panel)
        }
        val footerTop = if (footer != null) inner.bottom - FOOTER_HEIGHT else inner.bottom - MARK_ONLY_HEIGHT
        drawContent(canvas, card, format, RectF(inner.left, inner.top + if (gold) GOLD_BADGE_ROOM else 0f, inner.right, footerTop - CONTENT_FOOTER_GAP), look)
        if (footer != null) drawFooter(canvas, footer, RectF(inner.left, footerTop, inner.right, inner.bottom), look)
        else BrandMark.draw(canvas, inner.centerX() - MARK_ONLY_SIZE / 2f, inner.bottom - MARK_ONLY_SIZE, MARK_ONLY_SIZE)
        return bitmap
    }

    /** The background alone (no panel, no text): what Instagram's own bars may cover at the top and bottom of a story. */
    internal fun renderBackground(card: ShareCard, format: ShareFormat, gold: Boolean = false): Bitmap {
        val bitmap = Bitmap.createBitmap(format.width, format.height, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val cover = when (card) {
            is ShareCard.Reading -> card.coverPath
            is ShareCard.Finished -> card.coverPath
            else -> null
        }?.let(::decode)
        if (cover != null) {
            drawCoverBackground(canvas, cover, format, gold)
            cover.recycle()
        } else if (gold) {
            drawGoldBackground(canvas, format)
        } else {
            drawBrandBackground(canvas, format, if (card is ShareCard.Streak) WARM else COOL)
        }
        return bitmap
    }

    // ---------------------------------------------------------------- background and glass

    /** The cover, centre-cropped, blurred to soft colour fields and lightened to a pastel. */
    private fun drawCoverBackground(canvas: Canvas, cover: Bitmap, format: ShareFormat, gold: Boolean) {
        val smallW = format.width / BLUR_DOWNSCALE
        val smallH = format.height / BLUR_DOWNSCALE
        val small = Bitmap.createBitmap(smallW, smallH, Bitmap.Config.ARGB_8888)
        Canvas(small).drawBitmap(cover, centerCrop(cover.width, cover.height, smallW, smallH), Rect(0, 0, smallW, smallH), Paint(Paint.FILTER_BITMAP_FLAG))
        val pixels = IntArray(smallW * smallH)
        small.getPixels(pixels, 0, smallW, 0, 0, smallW, smallH)
        repeat(3) { boxBlur(pixels, smallW, smallH, BLUR_RADIUS) }
        small.setPixels(pixels, 0, smallW, 0, 0, smallW, smallH)
        canvas.drawBitmap(small, null, Rect(0, 0, format.width, format.height), Paint(Paint.FILTER_BITMAP_FLAG or Paint.ANTI_ALIAS_FLAG))
        val luminance = pixels.map { luminance(it) }.average()
        small.recycle()
        if (gold) { // the cover's colours under a deep charcoal veil, lit by gold
            canvas.drawColor(Color.argb(if (luminance > 0.5) 200 else 175, 0x1C, 0x1B, 0x1F))
            goldGlows(canvas, format)
            return
        }
        // Dark covers get more light, so the glass and dark text stay readable on every book.
        val veil = if (luminance < 0.35) 0.42f else if (luminance < 0.6) 0.30f else 0.18f
        canvas.drawColor(Color.argb((veil * 255).roundToInt(), 255, 255, 255))
        glow(canvas, format.width * 0.12f, format.height * 0.10f, format.width * 0.7f, Color.argb(90, 255, 255, 255))
    }

    /** Soft light in the brand colours for cards without a cover. */
    private fun drawBrandBackground(canvas: Canvas, format: ShareFormat, palette: IntArray) {
        val w = format.width.toFloat()
        val h = format.height.toFloat()
        canvas.drawPaint(Paint().apply { shader = LinearGradient(0f, 0f, w, h, palette[0], palette[1], Shader.TileMode.CLAMP) })
        glow(canvas, w * 0.10f, h * 0.16f, w * 0.75f, palette[2])
        glow(canvas, w * 0.95f, h * 0.48f, w * 0.70f, palette[3])
        glow(canvas, w * 0.22f, h * 0.88f, w * 0.75f, palette[4])
    }

    /** Charcoal with warm gold light, for a gold member's cards without a cover. */
    private fun drawGoldBackground(canvas: Canvas, format: ShareFormat) {
        val w = format.width.toFloat()
        val h = format.height.toFloat()
        canvas.drawPaint(Paint().apply { shader = LinearGradient(0f, 0f, w, h, NIGHT_SOFT, NIGHT, Shader.TileMode.CLAMP) })
        goldGlows(canvas, format)
    }

    private fun goldGlows(canvas: Canvas, format: ShareFormat) {
        val w = format.width.toFloat()
        val h = format.height.toFloat()
        glow(canvas, w * 0.08f, h * 0.10f, w * 0.80f, Color.argb(110, 0xE2, 0xB8, 0x5C))
        glow(canvas, w * 0.98f, h * 0.55f, w * 0.65f, Color.argb(70, 0xFF, 0xE7, 0xA6))
        glow(canvas, w * 0.20f, h * 0.95f, w * 0.80f, Color.argb(90, 0xA9, 0x79, 0x2A))
    }

    private fun glow(canvas: Canvas, cx: Float, cy: Float, radius: Float, color: Int) {
        val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            shader = RadialGradient(cx, cy, radius, color, color and 0x00FFFFFF, Shader.TileMode.CLAMP)
        }
        canvas.drawCircle(cx, cy, radius, paint)
    }

    /**
     * Frosted glass: a soft shadow, translucent white, a light sheen at the top and a bright hairline edge. The gold
     * edition is dark glass with a gold sheen and a gold edge.
     */
    private fun drawGlass(canvas: Canvas, panel: RectF, look: Look) {
        val shadow = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = if (look.gold) Color.argb(90, 0, 0, 0) else Color.argb(46, 20, 40, 30)
            maskFilter = BlurMaskFilter(50f, BlurMaskFilter.Blur.NORMAL)
        }
        canvas.drawRoundRect(RectF(panel.left + 10f, panel.top + 24f, panel.right - 10f, panel.bottom + 24f), PANEL_CORNER, PANEL_CORNER, shadow)
        canvas.drawRoundRect(panel, PANEL_CORNER, PANEL_CORNER, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = look.glass })
        val sheen = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            shader = LinearGradient(0f, panel.top, 0f, panel.top + panel.height() * 0.45f, look.sheen, look.sheen and 0x00FFFFFF, Shader.TileMode.CLAMP)
        }
        canvas.drawRoundRect(panel, PANEL_CORNER, PANEL_CORNER, sheen)
        canvas.drawRoundRect(panel, PANEL_CORNER, PANEL_CORNER, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = if (look.gold) 4f else 3f
            if (look.gold) {
                shader = LinearGradient(panel.left, panel.top, panel.right, panel.bottom, intArrayOf(GOLD_LIGHT, GOLD_DEEP, GOLD, GOLD_LIGHT), null, Shader.TileMode.CLAMP)
            } else {
                color = Color.argb(230, 255, 255, 255)
            }
        })
    }

    /** "عضو طلایی ورق" in a gold ribbon riding on the top edge of the panel. */
    private fun drawMemberBadge(canvas: Canvas, label: String, panel: RectF) {
        val paint = textPaint(font(DesignR.font.vazirmatn_bold), 36f, NIGHT)
        val value = "✦  $label  ✦"
        val textWidth = paint.measureText(value).coerceAtMost(panel.width() - 160f)
        val height = 78f
        val rect = RectF(panel.centerX() - textWidth / 2f - 46f, panel.top - height / 2f, panel.centerX() + textWidth / 2f + 46f, panel.top + height / 2f)
        // a small, low shadow: on a story it must stay clear of Instagram's top bar
        canvas.drawRoundRect(RectF(rect.left + 6f, rect.top + 12f, rect.right - 6f, rect.bottom + 10f), height / 2f, height / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.argb(110, 0, 0, 0)
            maskFilter = BlurMaskFilter(10f, BlurMaskFilter.Blur.NORMAL)
        })
        canvas.drawRoundRect(rect, height / 2f, height / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            shader = LinearGradient(rect.left, rect.top, rect.right, rect.bottom, intArrayOf(GOLD_LIGHT, GOLD, GOLD_DEEP), null, Shader.TileMode.CLAMP)
        })
        drawCentredLine(canvas, value, paint, rect)
    }

    private fun panelRect(format: ShareFormat): RectF = if (format == ShareFormat.Story) {
        // Instagram draws its own bars over the top and bottom ~250 px of a story: the panel stays clear of them.
        // Its soft shadow (blur ~50 px, 24 px lower) must stay out of them too.
        RectF(PANEL_MARGIN, STORY_SAFE + 50f, format.width - PANEL_MARGIN, format.height - STORY_SAFE - 90f)
    } else {
        RectF(PANEL_MARGIN, PANEL_MARGIN, format.width - PANEL_MARGIN, format.height - PANEL_MARGIN)
    }

    // ---------------------------------------------------------------- content

    /** One piece of the vertical layout: its height, and how to draw it at a given top. */
    private class Block(val height: Float, val draw: (Canvas, Float) -> Unit)

    private fun drawContent(canvas: Canvas, card: ShareCard, format: ShareFormat, area: RectF, look: Look) {
        val story = format == ShareFormat.Story
        val regular = font(DesignR.font.vazirmatn_regular)
        val bold = font(DesignR.font.vazirmatn_bold)
        val width = area.width()
        val blocks = mutableListOf<Block>()
        fun gap(h: Float) = blocks.add(Block(h) { _, _ -> })
        fun text(value: String, typeface: Typeface, size: Float, color: Int, maxLines: Int) {
            val layout = textLayout(value, typeface, size, color, width.roundToInt(), maxLines)
            blocks.add(Block(layout.height.toFloat()) { c, top -> drawLayout(c, layout, area.left, top) })
        }

        when (card) {
            is ShareCard.Reading, is ShareCard.Finished -> {
                val eyebrow = if (card is ShareCard.Reading) card.text.eyebrow else (card as ShareCard.Finished).eyebrow
                val title = if (card is ShareCard.Reading) card.text.title else (card as ShareCard.Finished).title
                val author = if (card is ShareCard.Reading) card.text.author else (card as ShareCard.Finished).author
                val coverPath = if (card is ShareCard.Reading) card.coverPath else (card as ShareCard.Finished).coverPath
                blocks.add(chip(eyebrow, bold, area, check = card is ShareCard.Finished, look))
                gap(if (story) 40f else 32f)
                val coverIndex = blocks.size
                gap(if (story) 44f else 32f)
                text(title, bold, if (story) 62f else 56f, look.ink, 2)
                author?.takeIf { it.isNotBlank() }?.let {
                    gap(8f)
                    text(it, regular, if (story) 40f else 36f, look.subtle, 1)
                }
                gap(if (story) 34f else 28f)
                if (card is ShareCard.Reading) {
                    val progress = card.progress.coerceIn(0f, 1f)
                    val barWidth = min(width, 640f)
                    blocks.add(Block(BAR_HEIGHT) { c, top -> drawProgress(c, progress, card.text.progressLabel, area.centerX() - barWidth / 2f, area.centerX() + barWidth / 2f, top, look) })
                    gap(18f)
                    text(card.text.progressLabel, regular, 36f, look.subtle, 1)
                } else {
                    card as ShareCard.Finished
                    blocks.add(pill(card.statLine, bold, if (story) 40f else 36f, area, look))
                    gap(18f)
                    text(card.dateLine, regular, 34f, look.subtle, 1)
                }
                // The cover takes what the text leaves, up to a comfortable size.
                val used = blocks.sumOf { it.height.toDouble() }.toFloat()
                val coverHeight = (area.height() - used).coerceIn(MIN_COVER_HEIGHT, if (story) 720f else 520f)
                val coverWidth = coverHeight * COVER_ASPECT
                blocks.add(coverIndex, Block(coverHeight) { c, top ->
                    drawCover(c, coverPath, title, bold, RectF(area.centerX() - coverWidth / 2f, top, area.centerX() + coverWidth / 2f, top + coverHeight))
                })
            }
            is ShareCard.Streak -> {
                blocks.add(chip(card.eyebrow, bold, area, check = false, look))
                gap(if (story) 70f else 44f)
                val radius = if (story) 250f else 190f
                blocks.add(Block(radius * 2f + 34f) { c, top -> drawRing(c, card.number, bold, area.centerX(), top + 17f + radius, radius, look) })
                gap(if (story) 64f else 40f)
                text(card.caption, bold, if (story) 56f else 50f, look.ink, 2)
            }
            is ShareCard.YearSummary -> {
                text(card.eyebrow, bold, if (story) 58f else 50f, look.accent, 2)
                gap(if (story) 56f else 36f)
                val columns = 2
                val tileGap = 28f
                val tileW = (width - tileGap) / columns
                val tileH = if (story) 230f else 170f
                val rows = card.stats.take(6).chunked(columns)
                rows.forEachIndexed { r, row ->
                    blocks.add(Block(tileH) { c, top ->
                        row.forEachIndexed { i, (value, label) ->
                            // reading order follows the text: the first stat on the right in Persian
                            val col = if (isRtl(label + value)) columns - 1 - i else i
                            val left = area.left + col * (tileW + tileGap)
                            drawTile(c, RectF(left, top, left + tileW, top + tileH), value, label, bold, regular, story, look)
                        }
                    })
                    if (r < rows.lastIndex) gap(tileGap)
                }
                card.highlight?.let {
                    gap(if (story) 56f else 34f)
                    text(it, bold, if (story) 46f else 40f, look.ink, 3)
                }
            }
        }

        // Centre the whole column in the space above the footer.
        var y = area.top + max(0f, (area.height() - blocks.sumOf { it.height.toDouble() }.toFloat()) / 2f)
        blocks.forEach {
            it.draw(canvas, y)
            y += it.height
        }
    }

    /** A small rounded label in brand green (gold, for a gold member), centred; [check] adds a tick for "finished". */
    private fun chip(value: String, typeface: Typeface, area: RectF, check: Boolean, look: Look): Block {
        val paint = textPaint(typeface, 38f, look.chipInk)
        val label = if (check) "✓  $value" else value
        val textWidth = paint.measureText(label).coerceAtMost(area.width() - 80f)
        val height = 80f
        return Block(height) { c, top ->
            val rect = RectF(area.centerX() - textWidth / 2f - 40f, top, area.centerX() + textWidth / 2f + 40f, top + height)
            c.drawRoundRect(rect, height / 2f, height / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
                if (look.gold) shader = LinearGradient(rect.left, rect.top, rect.right, rect.bottom, GOLD_LIGHT, GOLD, Shader.TileMode.CLAMP)
                else color = look.chipFill
            })
            drawCentredLine(c, label, paint, rect)
        }
    }

    /** A rounded label with a hairline in the accent colour, centred. */
    private fun pill(value: String, typeface: Typeface, size: Float, area: RectF, look: Look): Block {
        val paint = textPaint(typeface, size, look.ink)
        val textWidth = paint.measureText(value).coerceAtMost(area.width() - 80f)
        val height = size * 2.1f
        return Block(height) { c, top ->
            val rect = RectF(area.centerX() - textWidth / 2f - 44f, top, area.centerX() + textWidth / 2f + 44f, top + height)
            c.drawRoundRect(rect, height / 2f, height / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = look.pillFill })
            c.drawRoundRect(rect, height / 2f, height / 2f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
                style = Paint.Style.STROKE
                strokeWidth = 3f
                color = look.line
            })
            drawCentredLine(c, value, paint, rect)
        }
    }

    private fun drawRing(canvas: Canvas, number: String, bold: Typeface, cx: Float, cy: Float, radius: Float, look: Look) {
        canvas.drawCircle(cx, cy, radius - 30f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = look.ringFill })
        canvas.drawCircle(cx, cy, radius, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 34f
            color = look.track
        })
        canvas.drawCircle(cx, cy, radius, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 34f
            shader = SweepGradient(cx, cy, look.ring, null)
        })
        val paint = textPaint(bold, if (number.length > 2) radius * 0.82f else radius * 1.0f, look.number).apply { textAlign = Paint.Align.CENTER }
        canvas.drawText(number, cx, cy - (paint.descent() + paint.ascent()) / 2f, paint)
    }

    private fun drawTile(canvas: Canvas, rect: RectF, value: String, label: String, bold: Typeface, regular: Typeface, story: Boolean, look: Look) {
        canvas.drawRoundRect(rect, 34f, 34f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = look.tile })
        canvas.drawRoundRect(rect, 34f, 34f, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 2f
            color = look.tileEdge
        })
        val valuePaint = textPaint(bold, if (story) 80f else 62f, look.number)
        val labelPaint = textPaint(regular, if (story) 32f else 28f, look.subtle)
        drawCentredLine(canvas, value, valuePaint, RectF(rect.left, rect.top, rect.right, rect.top + rect.height() * 0.64f))
        drawCentredLine(canvas, label, labelPaint, RectF(rect.left, rect.top + rect.height() * 0.56f, rect.right, rect.bottom - rect.height() * 0.08f))
    }

    // ---------------------------------------------------------------- footer

    /** The logo, the tagline and "scan to get Varagh" on one side; the QR code of the app link on the other. */
    private fun drawFooter(canvas: Canvas, footer: ShareFooter, area: RectF, look: Look) {
        canvas.drawLine(area.left, area.top, area.right, area.top, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            strokeWidth = 2f
            color = look.divider
        })
        val rtl = isRtl(footer.tagline + footer.scanHint)
        val top = area.top + 34f
        val qrSize = area.bottom - top
        val qrRect = if (rtl) RectF(area.left, top, area.left + qrSize, area.bottom) else RectF(area.right - qrSize, top, area.right, area.bottom)
        drawQr(canvas, footer.link, qrRect)

        val markSize = 104f
        val markLeft = if (rtl) area.right - markSize else area.left
        val markTop = top + (qrSize - markSize) / 2f
        BrandMark.draw(canvas, markLeft, markTop, markSize)
        val textLeft = if (rtl) qrRect.right + 28f else area.left + markSize + 28f
        val textRight = if (rtl) area.right - markSize - 28f else qrRect.left - 28f
        val textWidth = (textRight - textLeft).roundToInt()
        val bold = font(DesignR.font.vazirmatn_bold)
        val regular = font(DesignR.font.vazirmatn_regular)
        val tagline = textLayout(footer.tagline, bold, 40f, look.ink, textWidth, 1, Layout.Alignment.ALIGN_NORMAL)
        val hint = footer.scanHint.takeIf { it.isNotBlank() }?.let { textLayout(it, regular, 30f, look.subtle, textWidth, 2, Layout.Alignment.ALIGN_NORMAL) }
        val blockHeight = tagline.height + (hint?.let { it.height + 6f } ?: 0f)
        var y = top + (qrSize - blockHeight) / 2f
        drawLayout(canvas, tagline, textLeft, y)
        y += tagline.height + 6f
        hint?.let { drawLayout(canvas, it, textLeft, y) }
    }

    /** A real, scannable QR code: dark modules on a white rounded tile with a quiet zone. */
    private fun drawQr(canvas: Canvas, link: String, rect: RectF) {
        canvas.drawRoundRect(rect, 28f, 28f, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.WHITE })
        val matrix = runCatching {
            QRCodeWriter().encode(
                link, BarcodeFormat.QR_CODE, 0, 0,
                mapOf(EncodeHintType.MARGIN to 0, EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M, EncodeHintType.CHARACTER_SET to "UTF-8"),
            )
        }.getOrNull() ?: return
        val modules = Bitmap.createBitmap(matrix.width, matrix.height, Bitmap.Config.ARGB_8888)
        for (x in 0 until matrix.width) for (y in 0 until matrix.height) modules.setPixel(x, y, if (matrix[x, y]) INK else Color.WHITE)
        val quiet = rect.width() * 0.09f
        // Whole pixels per module, so every module has the same size and the code scans reliably.
        val module = ((rect.width() - 2 * quiet) / matrix.width).toInt().coerceAtLeast(1)
        val size = module * matrix.width
        val left = (rect.centerX() - size / 2f).roundToInt()
        val top = (rect.centerY() - size / 2f).roundToInt()
        canvas.drawBitmap(modules, null, Rect(left, top, left + size, top + size), Paint()) // no filtering: crisp edges
        modules.recycle()
    }

    // ---------------------------------------------------------------- drawing helpers

    private fun drawCover(canvas: Canvas, coverPath: String?, title: String, bold: Typeface, rect: RectF) {
        val shadow = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.argb(70, 10, 20, 15)
            maskFilter = BlurMaskFilter(40f, BlurMaskFilter.Blur.NORMAL)
        }
        canvas.drawRoundRect(RectF(rect.left + 6f, rect.top + 22f, rect.right - 6f, rect.bottom + 22f), COVER_CORNER, COVER_CORNER, shadow)
        val clip = Path().apply { addRoundRect(rect, COVER_CORNER, COVER_CORNER, Path.Direction.CW) }
        canvas.save()
        canvas.clipPath(clip)
        val cover = coverPath?.let(::decode)
        if (cover != null) {
            canvas.drawBitmap(cover, centerCrop(cover.width, cover.height, rect.width().roundToInt(), rect.height().roundToInt()), rect, Paint(Paint.FILTER_BITMAP_FLAG))
            cover.recycle()
        } else {
            canvas.drawPaint(Paint().apply { shader = LinearGradient(rect.left, rect.top, rect.right, rect.bottom, GREEN, TEAL, Shader.TileMode.CLAMP) })
            val layout = textLayout(title, bold, 44f, Color.WHITE, (rect.width() - 64f).roundToInt(), 5)
            drawLayout(canvas, layout, rect.left + 32f, rect.centerY() - layout.height / 2f)
        }
        canvas.restore()
        canvas.drawRoundRect(rect, COVER_CORNER, COVER_CORNER, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            style = Paint.Style.STROKE
            strokeWidth = 4f
            color = Color.argb(200, 255, 255, 255)
        })
    }

    /** RTL-friendly: fills from the right when the label is Persian. */
    private fun drawProgress(canvas: Canvas, progress: Float, label: String, left: Float, right: Float, top: Float, look: Look) {
        val r = BAR_HEIGHT / 2f
        canvas.drawRoundRect(RectF(left, top, right, top + BAR_HEIGHT), r, r, Paint(Paint.ANTI_ALIAS_FLAG).apply { color = look.barTrack })
        if (progress <= 0f) return
        val fillWidth = max((right - left) * progress, BAR_HEIGHT)
        val fill = if (isRtl(label)) RectF(right - fillWidth, top, right, top + BAR_HEIGHT) else RectF(left, top, left + fillWidth, top + BAR_HEIGHT)
        canvas.drawRoundRect(fill, r, r, Paint(Paint.ANTI_ALIAS_FLAG).apply {
            shader = LinearGradient(fill.left, 0f, fill.right, 0f, look.bar[0], look.bar[1], Shader.TileMode.CLAMP)
        })
    }

    private fun textPaint(typeface: Typeface, size: Float, color: Int) = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
        this.typeface = typeface
        textSize = size
        this.color = color
    }

    private fun textLayout(
        value: String,
        typeface: Typeface,
        size: Float,
        color: Int,
        width: Int,
        maxLines: Int,
        alignment: Layout.Alignment = Layout.Alignment.ALIGN_CENTER,
    ): StaticLayout = StaticLayout.Builder.obtain(value, 0, value.length, textPaint(typeface, size, color), width.coerceAtLeast(1))
        .setAlignment(alignment)
        .setMaxLines(maxLines)
        .setEllipsize(TextUtils.TruncateAt.END)
        .build()

    private fun drawLayout(canvas: Canvas, layout: StaticLayout, left: Float, top: Float) {
        canvas.save()
        canvas.translate(left, top)
        layout.draw(canvas)
        canvas.restore()
    }

    /** One line, ellipsized to the box and centred in it both ways. */
    private fun drawCentredLine(canvas: Canvas, value: String, paint: TextPaint, box: RectF) {
        val layout = StaticLayout.Builder.obtain(value, 0, value.length, paint, (box.width() - 24f).roundToInt().coerceAtLeast(1))
            .setAlignment(Layout.Alignment.ALIGN_CENTER)
            .setMaxLines(1)
            .setEllipsize(TextUtils.TruncateAt.END)
            .build()
        drawLayout(canvas, layout, box.left + 12f, box.centerY() - layout.height / 2f)
    }

    private fun decode(path: String): Bitmap? = runCatching { BitmapFactory.decodeFile(path) }.getOrNull()

    private fun isRtl(text: String): Boolean = text.any {
        val d = Character.getDirectionality(it)
        d == Character.DIRECTIONALITY_RIGHT_TO_LEFT_ARABIC || d == Character.DIRECTIONALITY_RIGHT_TO_LEFT
    }

    private fun font(id: Int): Typeface = ResourcesCompat.getFont(context, id) ?: Typeface.DEFAULT

    /** The colours of a card: the usual light glass, or the gold edition for gold members. */
    internal class Look(
        val gold: Boolean,
        val ink: Int,
        val subtle: Int,
        val accent: Int,
        val number: Int,
        val glass: Int,
        val sheen: Int,
        val tile: Int,
        val tileEdge: Int,
        val line: Int,
        val track: Int,
        val barTrack: Int,
        val ringFill: Int,
        val pillFill: Int,
        val divider: Int,
        val chipFill: Int,
        val chipInk: Int,
        val ring: IntArray,
        val bar: IntArray,
    ) {
        companion object {
            val STANDARD: Look = Look(
                gold = false, ink = INK, subtle = SUBTLE, accent = GREEN_DEEP, number = INK,
                glass = Color.argb(158, 255, 255, 255), sheen = Color.argb(110, 255, 255, 255),
                tile = Color.argb(170, 255, 255, 255), tileEdge = Color.argb(220, 255, 255, 255), line = GREEN,
                track = Color.argb(40, 31, 181, 31), barTrack = Color.argb(22, 30, 35, 41), ringFill = Color.argb(150, 255, 255, 255),
                pillFill = Color.argb(205, 255, 255, 255), divider = Color.argb(26, 30, 35, 41),
                chipFill = Color.argb(36, 31, 181, 31), chipInk = GREEN_DEEP,
                ring = intArrayOf(GREEN, TEAL, AMBER, GREEN), bar = intArrayOf(TEAL, GREEN),
            )
            val GOLD_EDITION: Look = Look(
                gold = true, ink = Color.WHITE, subtle = Color.argb(185, 255, 255, 255), accent = GOLD_LIGHT, number = GOLD_LIGHT,
                glass = Color.argb(150, 0x1C, 0x1B, 0x1F), sheen = Color.argb(46, 0xFF, 0xE7, 0xA6),
                tile = Color.argb(120, 0x10, 0x10, 0x12), tileEdge = Color.argb(150, 0xE2, 0xB8, 0x5C), line = GOLD,
                track = Color.argb(60, 0xE2, 0xB8, 0x5C), barTrack = Color.argb(60, 0xE2, 0xB8, 0x5C), ringFill = Color.argb(140, 0x10, 0x10, 0x12),
                pillFill = Color.argb(140, 0x10, 0x10, 0x12), divider = Color.argb(70, 0xE2, 0xB8, 0x5C),
                chipFill = GOLD, chipInk = NIGHT,
                ring = intArrayOf(GOLD_LIGHT, GOLD, GOLD_DEEP, GOLD, GOLD_LIGHT), bar = intArrayOf(GOLD_DEEP, GOLD_LIGHT),
            )
        }
    }

    internal companion object {
        const val GOLD_BADGE_ROOM = 34f
        const val COVER_ASPECT = 0.7f
        const val MIN_COVER_HEIGHT = 300f
        const val COVER_CORNER = 26f
        const val PANEL_MARGIN = 60f
        const val PANEL_PADDING = 56f
        const val PANEL_CORNER = 64f
        const val STORY_SAFE = 250f
        const val FOOTER_HEIGHT = 230f
        const val CONTENT_FOOTER_GAP = 40f
        const val MARK_ONLY_SIZE = 88f
        const val MARK_ONLY_HEIGHT = 120f
        const val BAR_HEIGHT = 22f
        const val BLUR_DOWNSCALE = 40
        const val BLUR_RADIUS = 3
        const val SHARE_DIR = "share"
        const val AUTHORITY_SUFFIX = ".share"

        val INK: Int = Color.rgb(0x1E, 0x23, 0x29)
        val SUBTLE: Int = Color.rgb(0x5A, 0x63, 0x6E)
        val GREEN: Int = BrandColors.Green
        val GREEN_DEEP: Int = Color.rgb(0x12, 0x86, 0x1A)
        val TEAL: Int = Color.rgb(0x12, 0xA5, 0x94)
        val AMBER: Int = Color.rgb(0xFF, 0xB0, 0x3A)

        // the gold membership
        val GOLD: Int = Color.rgb(0xE2, 0xB8, 0x5C)
        val GOLD_LIGHT: Int = Color.rgb(0xFF, 0xE7, 0xA6)
        val GOLD_DEEP: Int = Color.rgb(0xA9, 0x79, 0x2A)
        val NIGHT: Int = Color.rgb(0x1C, 0x1B, 0x1F)
        val NIGHT_SOFT: Int = Color.rgb(0x3A, 0x33, 0x2A)

        /** Base gradient (2 colours) and three glows: green/blue for most cards, warmer for streaks. */
        val COOL = intArrayOf(
            Color.rgb(0xEC, 0xF8, 0xF0), Color.rgb(0xE8, 0xF0, 0xFF),
            Color.argb(120, 0x1F, 0xB5, 0x1F), Color.argb(110, 0x5A, 0xA9, 0xFF), Color.argb(110, 0xFF, 0xB3, 0x8A),
        )
        val WARM = intArrayOf(
            Color.rgb(0xFF, 0xF4, 0xE8), Color.rgb(0xEE, 0xF9, 0xF1),
            Color.argb(130, 0xFF, 0x9F, 0x43), Color.argb(110, 0x1F, 0xB5, 0x1F), Color.argb(110, 0xFF, 0x6F, 0x91),
        )

        /** The part of a [srcW]x[srcH] image that fills a [dstW]x[dstH] box without distortion. */
        fun centerCrop(srcW: Int, srcH: Int, dstW: Int, dstH: Int): Rect {
            val scale = min(srcW.toFloat() / dstW, srcH.toFloat() / dstH)
            val w = (dstW * scale).roundToInt()
            val h = (dstH * scale).roundToInt()
            val left = (srcW - w) / 2
            val top = (srcH - h) / 2
            return Rect(left, top, left + w, top + h)
        }

        /** One horizontal + vertical box-blur pass over ARGB pixels (three passes look like a Gaussian). */
        fun boxBlur(pixels: IntArray, w: Int, h: Int, radius: Int) {
            val tmp = IntArray(pixels.size)
            fun pass(src: IntArray, dst: IntArray, length: Int, lines: Int, at: (line: Int, i: Int) -> Int) {
                for (line in 0 until lines) {
                    for (i in 0 until length) {
                        var a = 0
                        var r = 0
                        var g = 0
                        var b = 0
                        for (k in -radius..radius) {
                            val p = src[at(line, (i + k).coerceIn(0, length - 1))]
                            a += p ushr 24
                            r += (p shr 16) and 0xFF
                            g += (p shr 8) and 0xFF
                            b += p and 0xFF
                        }
                        val n = 2 * radius + 1
                        dst[at(line, i)] = ((a / n) shl 24) or ((r / n) shl 16) or ((g / n) shl 8) or (b / n)
                    }
                }
            }
            pass(pixels, tmp, w, h) { y, x -> y * w + x }
            pass(tmp, pixels, h, w) { x, y -> y * w + x }
        }

        fun luminance(argb: Int): Double =
            (0.2126 * ((argb shr 16) and 0xFF) + 0.7152 * ((argb shr 8) and 0xFF) + 0.0722 * (argb and 0xFF)) / 255.0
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
