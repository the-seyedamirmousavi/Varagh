package com.mid.varagh.core.model

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class AnnotationsTest {

    private val color = AnnotationColor.YELLOW

    @Test
    fun `annotations must carry the data of their kind`() {
        val invalid = listOf<() -> Unit>(
            { PageAnnotation("1", 0, AnnotationKind.HIGHLIGHT, color, createdAt = 0) },
            { PageAnnotation("1", 0, AnnotationKind.PEN, color, strokes = listOf(listOf(NormalizedPoint(0f, 0f))), createdAt = 0) },
            { PageAnnotation("1", 0, AnnotationKind.NOTE, color, point = NormalizedPoint(0f, 0f), text = "  ", createdAt = 0) },
            { PageAnnotation("1", -1, AnnotationKind.NOTE, color, point = NormalizedPoint(0f, 0f), text = "x", createdAt = 0) },
        )
        for (build in invalid) {
            assertTrue(runCatching(build).exceptionOrNull() is IllegalArgumentException)
        }
    }

    @Test
    fun `the eraser hits what is under the finger and nothing else`() {
        val highlight = PageAnnotation("h", 0, AnnotationKind.HIGHLIGHT, color, rects = listOf(NormalizedRect(0.2f, 0.2f, 0.6f, 0.25f)), createdAt = 0)
        assertTrue(highlight.isHitBy(NormalizedPoint(0.4f, 0.22f)))
        assertFalse(highlight.isHitBy(NormalizedPoint(0.4f, 0.5f)))

        val pen = PageAnnotation(
            "p", 0, AnnotationKind.PEN, color,
            strokes = listOf(listOf(NormalizedPoint(0.1f, 0.1f), NormalizedPoint(0.5f, 0.1f))), strokeWidth = 0.004f, createdAt = 0,
        )
        assertTrue(pen.isHitBy(NormalizedPoint(0.3f, 0.11f)))
        assertFalse(pen.isHitBy(NormalizedPoint(0.3f, 0.3f)))

        val note = PageAnnotation("n", 0, AnnotationKind.NOTE, color, point = NormalizedPoint(0.7f, 0.7f), text = "x", createdAt = 0)
        assertTrue(note.isHitBy(NormalizedPoint(0.71f, 0.69f)))
        assertFalse(note.isHitBy(NormalizedPoint(0.2f, 0.2f)))
    }

    @Test
    fun `rectangles from two corners are normalised`() {
        val rect = NormalizedRect.of(NormalizedPoint(0.8f, 0.9f), NormalizedPoint(0.2f, 0.1f))
        assertEquals(listOf(0.2f, 0.1f, 0.8f, 0.9f), listOf(rect.left, rect.top, rect.right, rect.bottom))
    }
}
