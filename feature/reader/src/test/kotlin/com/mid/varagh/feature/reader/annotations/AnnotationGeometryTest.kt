package com.mid.varagh.feature.reader.annotations

import com.mid.varagh.core.model.NormalizedPoint
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class AnnotationGeometryTest {

    private fun line(y: Float, from: Float, to: Float, steps: Int = 10) =
        (0..steps).map { NormalizedPoint(from + (to - from) * it / steps, y) }

    @Test
    fun `dragging along one line makes one band as wide as the drag`() {
        val bands = AnnotationGeometry.bandsFromStroke(line(0.3f, 0.2f, 0.7f))
        assertEquals(1, bands.size)
        assertEquals(0.2f, bands[0].left, 0.001f)
        assertEquals(0.7f, bands[0].right, 0.001f)
        assertEquals(AnnotationGeometry.LINE_HEIGHT, bands[0].height, 0.001f)
        assertEquals(0.3f, (bands[0].top + bands[0].bottom) / 2, 0.001f)
    }

    @Test
    fun `dragging over several lines makes one band per line`() {
        val stroke = line(0.30f, 0.2f, 0.8f) + line(0.34f, 0.8f, 0.1f) + line(0.40f, 0.1f, 0.5f)
        val bands = AnnotationGeometry.bandsFromStroke(stroke)
        assertEquals(3, bands.size)
        assertTrue(bands[0].top < bands[1].top && bands[1].top < bands[2].top)
    }

    @Test
    fun `a flick or a tap makes no band and stays inside the page`() {
        assertTrue(AnnotationGeometry.bandsFromStroke(emptyList()).isEmpty())
        assertTrue(AnnotationGeometry.bandsFromStroke(listOf(NormalizedPoint(0.5f, 0.5f), NormalizedPoint(0.502f, 0.5f))).isEmpty())
        val edge = AnnotationGeometry.bandsFromStroke(line(0.001f, -0.2f, 1.3f)).single()
        assertTrue(edge.left >= 0f && edge.right <= 1f && edge.top >= 0f && edge.bottom <= 1f)
    }

    @Test
    fun `drag detection and simplification`() {
        assertFalse(AnnotationGeometry.isDrag(listOf(NormalizedPoint(0.5f, 0.5f))))
        assertFalse(AnnotationGeometry.isDrag(listOf(NormalizedPoint(0.5f, 0.5f), NormalizedPoint(0.503f, 0.503f))))
        assertTrue(AnnotationGeometry.isDrag(listOf(NormalizedPoint(0.5f, 0.5f), NormalizedPoint(0.6f, 0.5f))))

        val dense = (0..1000).map { NormalizedPoint(it / 1000f, 0.5f) }
        val simple = AnnotationGeometry.simplify(dense)
        assertTrue(simple.size < dense.size / 2)
        assertEquals(dense.first(), simple.first())
        assertEquals(dense.last(), simple.last())
    }
}
