package com.mid.varagh.core.data.annotation

import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.PageAnnotation
import com.tom_roush.pdfbox.cos.COSArray
import com.tom_roush.pdfbox.cos.COSDictionary
import com.tom_roush.pdfbox.cos.COSFloat
import com.tom_roush.pdfbox.cos.COSName
import com.tom_roush.pdfbox.io.MemoryUsageSetting
import com.tom_roush.pdfbox.pdmodel.PDAppearanceContentStream
import com.tom_roush.pdfbox.pdmodel.PDDocument
import com.tom_roush.pdfbox.pdmodel.PDPageContentStream
import com.tom_roush.pdfbox.pdmodel.PDPage
import com.tom_roush.pdfbox.pdmodel.common.PDRectangle
import com.tom_roush.pdfbox.pdmodel.graphics.blend.BlendMode
import com.tom_roush.pdfbox.pdmodel.graphics.color.PDColor
import com.tom_roush.pdfbox.pdmodel.graphics.color.PDDeviceRGB
import com.tom_roush.pdfbox.pdmodel.graphics.state.PDExtendedGraphicsState
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotation
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotationText
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotationTextMarkup
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAnnotationUnknown
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAppearanceDictionary
import com.tom_roush.pdfbox.pdmodel.interactive.annotation.PDAppearanceStream
import java.io.File
import kotlin.math.abs
import kotlin.math.max

/**
 * Writes the reader's annotations into a PDF. Highlights, underlines and pen strokes are drawn INTO the
 * page content (a highlight is a multiply-blended fill, so the text underneath stays dark): Android's own
 * PdfRenderer ignores annotation objects, so annotation-style marks would be saved in the file and still
 * vanish when the book is opened again in this app. Drawn marks show in every viewer. Sticky notes stay
 * real "Text" annotations, because their value is the text they carry (the app also remembers them, see
 * SaveAnnotationsUseCase). File-to-file and free of Android IO, which keeps it testable.
 */
internal class PdfAnnotationEmbedder {

    /** Returns the page count of the written document. Throws on password-protected or damaged input. */
    fun embed(input: File, output: File, annotations: List<PageAnnotation>): Int {
        // Temp-file backed: a big book must not need a heap as large as the file.
        PDDocument.load(input, MemoryUsageSetting.setupTempFileOnly()).use { document ->
            check(!document.isEncrypted) { "Encrypted PDFs cannot be edited" }
            val pageCount = document.numberOfPages
            val byPage = annotations.filter { it.page in 0 until pageCount }.groupBy { it.page }
            for ((pageIndex, onThisPage) in byPage) {
                val marks = onThisPage.filter { it.kind != AnnotationKind.NOTE }
                if (marks.isNotEmpty()) draw(document, document.getPage(pageIndex), marks)
            }
            for (annotation in annotations) {
                if (annotation.page !in 0 until pageCount || annotation.kind != AnnotationKind.NOTE) continue
                val page = document.getPage(annotation.page)
                val created = note(page, annotation)
                created.setPrinted(true)
                created.setAnnotationName(annotation.id)
                // getAnnotations() is a fresh wrapper when the page has no /Annots yet, so set it back explicitly.
                val onPage = page.annotations
                onPage.add(created)
                page.annotations = onPage
            }
            document.save(output)
            return pageCount
        }
    }

    private class Crop(page: PDPage) {
        val box: PDRectangle = page.cropBox
        val rotation: Int = page.rotation

        fun point(nx: Float, ny: Float): PdfGeometry.Point {
            val p = PdfGeometry.toUserSpace(nx, ny, box.width, box.height, rotation)
            return PdfGeometry.Point(box.lowerLeftX + p.x, box.lowerLeftY + p.y)
        }

        /** Rotation-aware size of one normalised unit horizontally, in points. */
        fun displayedWidth(): Float = PdfGeometry.displayedSize(box.width, box.height, rotation).first

        fun displayedHeight(): Float = PdfGeometry.displayedSize(box.width, box.height, rotation).second
    }

    private fun rgb(annotation: PageAnnotation): FloatArray {
        val argb = annotation.color.argb
        return floatArrayOf(((argb shr 16) and 0xFF) / 255f, ((argb shr 8) and 0xFF) / 255f, (argb and 0xFF) / 255f)
    }

    private fun boundingBox(points: List<PdfGeometry.Point>, pad: Float = 0f): PDRectangle {
        val left = points.minOf { it.x } - pad
        val bottom = points.minOf { it.y } - pad
        val right = points.maxOf { it.x } + pad
        val top = points.maxOf { it.y } + pad
        return PDRectangle(left, bottom, max(right - left, 1f), max(top - bottom, 1f))
    }

    /** Appends the marks to the page's content, after everything already there. */
    private fun draw(document: PDDocument, page: PDPage, marks: List<PageAnnotation>) {
        val crop = Crop(page)
        val multiply = PDExtendedGraphicsState().apply { setBlendMode(BlendMode.MULTIPLY) }
        PDPageContentStream(document, page, PDPageContentStream.AppendMode.APPEND, true, true).use { cs ->
            for (a in marks) {
                val c = rgb(a)
                when (a.kind) {
                    AnnotationKind.HIGHLIGHT -> {
                        cs.saveGraphicsState()
                        cs.setGraphicsStateParameters(multiply)
                        cs.setNonStrokingColor(c[0], c[1], c[2])
                        for (r in a.rects) {
                            val tl = crop.point(r.left, r.top)
                            val tr = crop.point(r.right, r.top)
                            val br = crop.point(r.right, r.bottom)
                            val bl = crop.point(r.left, r.bottom)
                            cs.moveTo(tl.x, tl.y)
                            cs.lineTo(tr.x, tr.y)
                            cs.lineTo(br.x, br.y)
                            cs.lineTo(bl.x, bl.y)
                            cs.closePath()
                            cs.fill()
                        }
                        cs.restoreGraphicsState()
                    }
                    AnnotationKind.UNDERLINE -> {
                        cs.saveGraphicsState()
                        cs.setStrokingColor(c[0], c[1], c[2])
                        for (r in a.rects) {
                            val bl = crop.point(r.left, r.bottom)
                            val br = crop.point(r.right, r.bottom)
                            cs.setLineWidth(max(abs(r.height) * crop.displayedHeight() * 0.1f, 0.8f))
                            cs.moveTo(bl.x, bl.y)
                            cs.lineTo(br.x, br.y)
                            cs.stroke()
                        }
                        cs.restoreGraphicsState()
                    }
                    AnnotationKind.PEN -> {
                        cs.saveGraphicsState()
                        cs.setStrokingColor(c[0], c[1], c[2])
                        cs.setLineWidth(max(a.strokeWidth * crop.displayedWidth(), 0.5f))
                        cs.setLineCapStyle(1)
                        cs.setLineJoinStyle(1)
                        for (stroke in a.strokes.filter { it.size >= 2 }) {
                            val pts = stroke.map { crop.point(it.x, it.y) }
                            cs.moveTo(pts.first().x, pts.first().y)
                            pts.drop(1).forEach { cs.lineTo(it.x, it.y) }
                            cs.stroke()
                        }
                        cs.restoreGraphicsState()
                    }
                    AnnotationKind.NOTE -> Unit
                }
            }
        }
    }

    private fun textMarkup(document: PDDocument, page: PDPage, a: PageAnnotation, subtype: String): PDAnnotation {
        val crop = Crop(page)
        val quads = ArrayList<Float>()
        val corners = ArrayList<PdfGeometry.Point>()
        for (r in a.rects) {
            // PDF reading order of the four corners: top-left, top-right, bottom-left, bottom-right.
            val tl = crop.point(r.left, r.top)
            val tr = crop.point(r.right, r.top)
            val bl = crop.point(r.left, r.bottom)
            val br = crop.point(r.right, r.bottom)
            listOf(tl, tr, bl, br).forEach { quads += it.x; quads += it.y; corners += it }
        }
        return PDAnnotationTextMarkup(subtype).apply {
            setQuadPoints(quads.toFloatArray())
            setRectangle(boundingBox(corners))
            setColor(PDColor(rgb(a), PDDeviceRGB.INSTANCE))
            constructAppearances(document)
        }
    }

    private fun ink(document: PDDocument, page: PDPage, a: PageAnnotation): PDAnnotation {
        val crop = Crop(page)
        val widthPt = max(a.strokeWidth * crop.displayedWidth(), 0.5f)
        val strokes = a.strokes.filter { it.size >= 2 }.map { stroke -> stroke.map { crop.point(it.x, it.y) } }
        val rect = boundingBox(strokes.flatten(), pad = widthPt)
        val color = rgb(a)

        val inkList = COSArray()
        strokes.forEach { stroke ->
            inkList.add(COSArray().also { row -> stroke.forEach { row.add(COSFloat(it.x)); row.add(COSFloat(it.y)) } })
        }
        val dictionary = COSDictionary().apply {
            setItem(COSName.TYPE, COSName.ANNOT)
            setItem(COSName.SUBTYPE, COSName.getPDFName("Ink"))
            setItem(COSName.getPDFName("InkList"), inkList)
            setItem(COSName.BS, COSDictionary().apply { setItem(COSName.W, COSFloat(widthPt)) })
        }
        val annotation = PDAnnotationUnknown(dictionary).apply {
            setRectangle(rect)
            setColor(PDColor(color, PDDeviceRGB.INSTANCE))
        }
        // An explicit appearance, so every viewer draws the stroke exactly as the reader showed it.
        val appearance = PDAppearanceStream(document).apply {
            bBox = rect
            resources = com.tom_roush.pdfbox.pdmodel.PDResources()
        }
        PDAppearanceContentStream(appearance).use { cs ->
            cs.setStrokingColor(color[0], color[1], color[2])
            cs.setLineWidth(widthPt)
            cs.setLineCapStyle(1)
            cs.setLineJoinStyle(1)
            strokes.forEach { stroke ->
                cs.moveTo(stroke.first().x, stroke.first().y)
                stroke.drop(1).forEach { cs.lineTo(it.x, it.y) }
                cs.stroke()
            }
        }
        annotation.appearance = PDAppearanceDictionary().apply { setNormalAppearance(appearance) }
        return annotation
    }

    private fun note(page: PDPage, a: PageAnnotation): PDAnnotation {
        val crop = Crop(page)
        val anchor = crop.point(a.point!!.x, a.point!!.y)
        val size = 20f
        return PDAnnotationText().apply {
            contents = a.text
            setName(PDAnnotationText.NAME_COMMENT)
            setColor(PDColor(rgb(a), PDDeviceRGB.INSTANCE))
            setRectangle(PDRectangle(anchor.x, anchor.y - size, size, size))
            setNoZoom(true)
            setNoRotate(true)
        }
    }
}
