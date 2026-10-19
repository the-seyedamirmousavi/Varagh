package com.mid.varagh.core.data.annotation

import org.junit.Assert.assertEquals
import org.junit.Test

class PdfGeometryTest {

    private fun map(nx: Float, ny: Float, rotation: Int) = PdfGeometry.toUserSpace(nx, ny, cropWidth = 100f, cropHeight = 200f, rotation = rotation)

    private fun assertPoint(expectedX: Float, expectedY: Float, actual: PdfGeometry.Point) {
        assertEquals(expectedX, actual.x, 0.001f)
        assertEquals(expectedY, actual.y, 0.001f)
    }

    @Test
    fun `unrotated page maps the displayed top-left to the page top-left`() {
        assertPoint(0f, 200f, map(0f, 0f, 0))
        assertPoint(100f, 0f, map(1f, 1f, 0))
        assertPoint(50f, 100f, map(0.5f, 0.5f, 0))
    }

    @Test
    fun `rotated 90 clockwise maps the displayed top-left to the original bottom-left`() {
        assertPoint(0f, 0f, map(0f, 0f, 90))
    }

    @Test
    fun `every rotation maps the four displayed corners onto the four original corners`() {
        val corners = listOf(0f to 0f, 1f to 0f, 0f to 1f, 1f to 1f)
        val expected = mapOf(
            0 to listOf(0f to 200f, 100f to 200f, 0f to 0f, 100f to 0f),
            90 to listOf(0f to 0f, 0f to 200f, 100f to 0f, 100f to 200f),
            180 to listOf(100f to 0f, 0f to 0f, 100f to 200f, 0f to 200f),
            270 to listOf(100f to 200f, 100f to 0f, 0f to 200f, 0f to 0f),
        )
        for ((rotation, points) in expected) {
            corners.zip(points).forEach { (corner, want) ->
                val got = map(corner.first, corner.second, rotation)
                assertEquals("rotation $rotation corner $corner x", want.first, got.x, 0.001f)
                assertEquals("rotation $rotation corner $corner y", want.second, got.y, 0.001f)
            }
        }
    }

    @Test
    fun `odd rotation values are normalised`() {
        assertPoint(map(0.3f, 0.7f, 90).x, map(0.3f, 0.7f, 90).y, map(0.3f, 0.7f, 450))
        assertPoint(map(0.3f, 0.7f, 270).x, map(0.3f, 0.7f, 270).y, map(0.3f, 0.7f, -90))
        assertEquals(200f to 100f, PdfGeometry.displayedSize(100f, 200f, 90))
        assertEquals(100f to 200f, PdfGeometry.displayedSize(100f, 200f, 180))
    }
}
