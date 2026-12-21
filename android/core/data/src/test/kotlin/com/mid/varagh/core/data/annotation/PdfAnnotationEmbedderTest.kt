package com.mid.varagh.core.data.annotation

import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import com.tom_roush.pdfbox.pdmodel.PDDocument
import com.tom_roush.pdfbox.pdmodel.PDPage
import com.tom_roush.pdfbox.pdmodel.common.PDRectangle
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotationText
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotationTextMarkup
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import java.io.File

@RunWith(RobolectricTestRunner::class)
class PdfAnnotationEmbedderTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private val embedder = PdfAnnotationEmbedder()

    /** A real two-page PDF: page 0 is A4 upright, page 1 is the same page rotated by 90. */
    private fun samplePdf(): File {
        val file = tmp.newFile("source.pdf")
        PDDocument().use { doc ->
            doc.addPage(PDPage(PDRectangle.A4))
            doc.addPage(PDPage(PDRectangle.A4).apply { rotation = 90 })
            doc.save(file)
        }
        return file
    }

    private fun annotation(kind: AnnotationKind, page: Int, id: String = "id-${kind.name}-$page", build: (PageAnnotation) -> PageAnnotation = { it }): PageAnnotation {
        val base = when (kind) {
            AnnotationKind.HIGHLIGHT, AnnotationKind.UNDERLINE -> PageAnnotation(
                id, page, kind, AnnotationColor.YELLOW,
                rects = listOf(NormalizedRect(0.1f, 0.1f, 0.5f, 0.12f), NormalizedRect(0.1f, 0.13f, 0.4f, 0.15f)), createdAt = 1,
            )
            AnnotationKind.PEN -> PageAnnotation(
                id, page, kind, AnnotationColor.BLUE,
                strokes = listOf(
                    listOf(NormalizedPoint(0.2f, 0.4f), NormalizedPoint(0.3f, 0.45f), NormalizedPoint(0.4f, 0.4f)),
                    listOf(NormalizedPoint(0.6f, 0.6f), NormalizedPoint(0.7f, 0.7f)),
                ),
                strokeWidth = 0.004f, createdAt = 1,
            )
            AnnotationKind.NOTE -> PageAnnotation(id, page, kind, AnnotationColor.PINK, point = NormalizedPoint(0.5f, 0.5f), text = "یادداشت تست ✓", createdAt = 1)
        }
        return build(base)
    }

    private fun contentOf(doc: PDDocument, page: Int): String =
        doc.getPage(page).contents.readBytes().toString(Charsets.ISO_8859_1)

    @Test
    fun `marks are drawn into the page and notes stay real annotations`() {
        val source = samplePdf()
        val output = File(tmp.root, "out.pdf")
        val all = AnnotationKind.entries.map { annotation(it, page = 0) }

        val pages = embedder.embed(source, output, all)

        assertEquals(2, pages)
        PDDocument.load(output).use { doc ->
            // Only the sticky note is an annotation object (a note's value is its text).
            val annots = doc.getPage(0).annotations
            assertEquals(1, annots.size)
            val note = annots.single() as PDAnnotationText
            assertEquals("Text", note.subtype)
            assertEquals("یادداشت تست ✓", note.contents)

            // Highlight, underline and pen are part of the page itself, so every renderer shows them.
            val resources = doc.getPage(0).resources
            val blend = resources.extGStateNames.map { resources.getExtGState(it).blendMode }
            assertTrue("highlight is a multiply-blended fill", blend.any { it == com.tom_roush.pdfbox.pdmodel.graphics.blend.BlendMode.MULTIPLY })
            val ops = contentOf(doc, 0)
            assertTrue("underline and pen are strokes", ops.lines().count { it.trim() == "S" } >= 3)
            assertTrue("the highlight is filled", ops.lines().any { it.trim() == "f" })
        }
    }

    @Test
    fun `annotations on a rotated page land where the reader showed them`() {
        val source = samplePdf()
        val output = File(tmp.root, "rotated.pdf")
        // The reader showed page 1 rotated 90: its displayed size is 841.89 x 595.28.
        val onRotated = annotation(AnnotationKind.NOTE, page = 1) { it.copy(point = NormalizedPoint(0.25f, 0.5f)) }

        embedder.embed(source, output, listOf(onRotated))

        PDDocument.load(output).use { doc ->
            val note = doc.getPage(1).annotations.single()
            // rotation 90: user x = displayed y, user y = displayed x
            val expectedX = 0.5f * 595.28f
            val expectedY = 0.25f * 841.89f
            assertEquals(expectedX, note.rectangle.lowerLeftX, 0.5f)
            assertEquals(expectedY - 20f, note.rectangle.lowerLeftY, 0.5f)
        }
    }

    @Test
    fun `earlier marks are kept and unknown pages are ignored`() {
        val source = samplePdf()
        val first = File(tmp.root, "first.pdf")
        val second = File(tmp.root, "second.pdf")
        embedder.embed(source, first, listOf(annotation(AnnotationKind.HIGHLIGHT, 0)))
        embedder.embed(first, second, listOf(annotation(AnnotationKind.UNDERLINE, 0), annotation(AnnotationKind.NOTE, page = 99)))

        PDDocument.load(second).use { doc ->
            // Both embeds drew into the page content; neither created annotation objects, and page 99 does not exist.
            assertEquals(0, doc.getPage(0).annotations.size)
            assertEquals(0, doc.getPage(1).annotations.size)
            val ops = contentOf(doc, 0)
            assertTrue(ops.lines().any { it.trim() == "f" })
            assertTrue(ops.lines().any { it.trim() == "S" })
        }
    }

    @Test
    fun `a file that is not a PDF is refused instead of damaged`() {
        val notPdf = tmp.newFile("fake.pdf").apply { writeText("hello") }
        val error = runCatching { embedder.embed(notPdf, File(tmp.root, "o.pdf"), listOf(annotation(AnnotationKind.HIGHLIGHT, 0))) }.exceptionOrNull()
        assertNotNull(error)
        assertTrue(!File(tmp.root, "o.pdf").exists())
    }
}
