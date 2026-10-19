package com.mid.varagh.feature.reader.annotations

import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import kotlin.math.abs

/**
 * Pure geometry of the annotation tools (normalised page coordinates), kept free of Compose so it
 * can be unit-tested.
 */
internal object AnnotationGeometry {

    /** Height of one line of text as a fraction of the page height; used by the marker tool. */
    const val LINE_HEIGHT = 0.024f

    /** A stroke thinner than this (in either direction) is a tap, not a drag. */
    const val DRAG_THRESHOLD = 0.01f

    /**
     * Turns a finger stroke into one band per line of text: points whose height differs from the
     * current band by more than half a line start a new band. A highlight or underline drawn by
     * dragging along text therefore follows the lines instead of covering a big rectangle.
     */
    fun bandsFromStroke(points: List<NormalizedPoint>, lineHeight: Float = LINE_HEIGHT): List<NormalizedRect> {
        if (points.isEmpty()) return emptyList()
        val bands = mutableListOf<MutableList<NormalizedPoint>>()
        for (p in points) {
            val current = bands.lastOrNull()
            if (current == null || abs(p.y - current.map { it.y }.average().toFloat()) > lineHeight * 0.75f) {
                bands += mutableListOf(p)
            } else {
                current += p
            }
        }
        return bands.mapNotNull { band ->
            val minX = band.minOf { it.x }
            val maxX = band.maxOf { it.x }
            val centre = band.map { it.y }.average().toFloat()
            if (maxX - minX < DRAG_THRESHOLD) return@mapNotNull null // a flick, not a line
            NormalizedRect(
                left = minX.coerceIn(0f, 1f),
                top = (centre - lineHeight / 2).coerceIn(0f, 1f),
                right = maxX.coerceIn(0f, 1f),
                bottom = (centre + lineHeight / 2).coerceIn(0f, 1f),
            )
        }
    }

    /** Whether a stroke moved far enough to count as a drag. */
    fun isDrag(points: List<NormalizedPoint>): Boolean {
        if (points.size < 2) return false
        val width = points.maxOf { it.x } - points.minOf { it.x }
        val height = points.maxOf { it.y } - points.minOf { it.y }
        return width > DRAG_THRESHOLD || height > DRAG_THRESHOLD
    }

    /** Thins a stroke by dropping points closer than [minDistance] to the previous kept one. */
    fun simplify(points: List<NormalizedPoint>, minDistance: Float = 0.002f): List<NormalizedPoint> {
        if (points.size <= 2) return points
        val kept = mutableListOf(points.first())
        for (i in 1 until points.lastIndex) {
            val last = kept.last()
            if (abs(points[i].x - last.x) + abs(points[i].y - last.y) >= minDistance) kept += points[i]
        }
        kept += points.last()
        return kept
    }
}
