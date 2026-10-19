package com.mid.varagh.core.model

import kotlin.math.hypot

// Reader annotations (layer 3). All geometry is normalised to the page as the reader shows it:
// x and y run 0..1 from the top-left corner, so annotations stay correct at any zoom or screen size.

/** What the reader's annotation toolbar can do. ERASER removes an annotation; it never creates one. */
enum class AnnotationTool { HIGHLIGHT, UNDERLINE, PEN, NOTE, ERASER }

enum class AnnotationKind { HIGHLIGHT, UNDERLINE, PEN, NOTE }

/** The four colours of every tool, chosen to stay readable on all reading themes. */
enum class AnnotationColor(val argb: Long) {
    YELLOW(0xFFFFEB3B),
    GREEN(0xFF69F0AE),
    BLUE(0xFF40C4FF),
    PINK(0xFFFF80AB),
}

data class NormalizedPoint(val x: Float, val y: Float)

data class NormalizedRect(val left: Float, val top: Float, val right: Float, val bottom: Float) {
    val width: Float get() = right - left
    val height: Float get() = bottom - top

    fun contains(p: NormalizedPoint, margin: Float = 0f): Boolean =
        p.x >= left - margin && p.x <= right + margin && p.y >= top - margin && p.y <= bottom + margin

    fun intersects(other: NormalizedRect): Boolean =
        left < other.right && other.left < right && top < other.bottom && other.top < bottom

    companion object {
        /** The rectangle spanning two corners given in any order. */
        fun of(a: NormalizedPoint, b: NormalizedPoint) =
            NormalizedRect(minOf(a.x, b.x), minOf(a.y, b.y), maxOf(a.x, b.x), maxOf(a.y, b.y))
    }
}

/**
 * One annotation on one page.
 *  - HIGHLIGHT / UNDERLINE: [rects], one per line of text;
 *  - PEN: [strokes] (each a polyline) drawn [strokeWidth] wide (a fraction of the page width);
 *  - NOTE: a [point] with the note's [text].
 */
data class PageAnnotation(
    val id: String,
    val page: Int,
    val kind: AnnotationKind,
    val color: AnnotationColor,
    val rects: List<NormalizedRect> = emptyList(),
    val strokes: List<List<NormalizedPoint>> = emptyList(),
    val strokeWidth: Float = 0f,
    val point: NormalizedPoint? = null,
    val text: String? = null,
    val createdAt: Long,
) {
    init {
        require(page >= 0) { "page must be zero or more" }
        when (kind) {
            AnnotationKind.HIGHLIGHT, AnnotationKind.UNDERLINE -> require(rects.isNotEmpty()) { "$kind needs at least one rectangle" }
            AnnotationKind.PEN -> require(strokes.any { it.size >= 2 }) { "a pen annotation needs a stroke of two or more points" }
            AnnotationKind.NOTE -> require(point != null && !text.isNullOrBlank()) { "a note needs a position and text" }
        }
    }

    /** Whether the eraser at [p] touches this annotation. [tolerance] is in normalised units. */
    fun isHitBy(p: NormalizedPoint, tolerance: Float = HIT_TOLERANCE): Boolean = when (kind) {
        AnnotationKind.HIGHLIGHT, AnnotationKind.UNDERLINE -> rects.any { it.contains(p, tolerance / 2) }
        AnnotationKind.NOTE -> point?.let { hypot(it.x - p.x, it.y - p.y) <= tolerance * 2 } == true
        AnnotationKind.PEN -> strokes.any { stroke ->
            stroke.zipWithNext().any { (a, b) -> distanceToSegment(p, a, b) <= tolerance + strokeWidth / 2 }
        }
    }

    companion object {
        const val HIT_TOLERANCE = 0.02f

        private fun distanceToSegment(p: NormalizedPoint, a: NormalizedPoint, b: NormalizedPoint): Float {
            val dx = b.x - a.x
            val dy = b.y - a.y
            val lengthSquared = dx * dx + dy * dy
            if (lengthSquared == 0f) return hypot(p.x - a.x, p.y - a.y)
            val t = (((p.x - a.x) * dx + (p.y - a.y) * dy) / lengthSquared).coerceIn(0f, 1f)
            return hypot(p.x - (a.x + t * dx), p.y - (a.y + t * dy))
        }
    }
}
