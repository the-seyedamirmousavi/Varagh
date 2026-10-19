package com.mid.varagh.core.data

import android.graphics.Bitmap
import android.graphics.pdf.PdfRenderer
import android.os.ParcelFileDescriptor
import androidx.test.platform.app.InstrumentationRegistry
import com.mid.varagh.core.data.annotation.PdfAnnotationEmbedder
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import com.tom_roush.pdfbox.android.PDFBoxResourceLoader
import com.tom_roush.pdfbox.pdmodel.PDDocument
import com.tom_roush.pdfbox.pdmodel.PDPage
import com.tom_roush.pdfbox.pdmodel.PDPageContentStream
import com.tom_roush.pdfbox.pdmodel.common.PDRectangle
import com.tom_roush.pdfbox.pdmodel.font.PDType1Font
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * Does THIS phone's PdfRenderer draw the annotations we embed? If not, a saved highlight is in the file
 * but looks lost when the book is opened again.
 */
class EmbeddedAnnotationRenderDeviceTest {

    private fun render(file: File): Bitmap = ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY).use { pfd ->
        PdfRenderer(pfd).use { r ->
            r.openPage(0).use { page ->
                val bmp = Bitmap.createBitmap(page.width, page.height, Bitmap.Config.ARGB_8888)
                bmp.eraseColor(android.graphics.Color.WHITE)
                page.render(bmp, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY)
                bmp
            }
        }
    }

    private fun coloured(bmp: Bitmap): Int {
        var n = 0
        for (y in 0 until bmp.height step 2) for (x in 0 until bmp.width step 2) {
            val p = bmp.getPixel(x, y)
            val r = android.graphics.Color.red(p)
            val g = android.graphics.Color.green(p)
            val b = android.graphics.Color.blue(p)
            if (r > 200 && g > 200 && b < 140) n++ // yellow-ish
        }
        return n
    }

    @Test
    fun embeddedHighlightIsDrawnByPdfRenderer() {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        PDFBoxResourceLoader.init(context)
        val dir = File(context.cacheDir, "annot-render").apply { mkdirs() }
        val source = File(dir, "source.pdf")
        PDDocument().use { doc ->
            val page = PDPage(PDRectangle.A4)
            doc.addPage(page)
            PDPageContentStream(doc, page).use { cs ->
                cs.beginText()
                cs.setFont(PDType1Font.HELVETICA, 14f)
                cs.newLineAtOffset(72f, 700f)
                cs.showText("The quick brown fox jumps over the lazy dog")
                cs.endText()
            }
            doc.save(source)
        }
        val edited = File(dir, "edited.pdf")
        val annotation = PageAnnotation(
            id = "a1", page = 0, kind = AnnotationKind.HIGHLIGHT, color = AnnotationColor.YELLOW,
            rects = listOf(NormalizedRect(0.1f, 0.1f, 0.9f, 0.14f)), createdAt = 1L,
        )
        PdfAnnotationEmbedder().embed(source, edited, listOf(annotation))

        val before = coloured(render(source))
        val after = coloured(render(edited))
        android.util.Log.i("AnnotRender", "yellowish pixels before=$before after=$after")
        assertTrue("PdfRenderer on this device does not draw embedded highlights (before=$before after=$after)", after > before + 500)
    }
}
