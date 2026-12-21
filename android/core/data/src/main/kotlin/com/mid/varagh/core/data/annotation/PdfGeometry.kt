package com.mid.varagh.core.data.annotation

/**
 * Converts between the reader's normalised page coordinates (0..1 from the top-left corner of the
 * page as displayed, i.e. after /Rotate) and PDF user space (points, origin at the bottom-left of
 * the page's unrotated crop box). Pure maths, tested without Android.
 */
internal object PdfGeometry {

    data class Point(val x: Float, val y: Float)

    /**
     * @param cropWidth/cropHeight the crop box size of the page, unrotated, in points
     * @param rotation the page's /Rotate value (any multiple of 90; negatives and > 360 are normalised)
     * @return the point relative to the crop box's lower-left corner
     */
    fun toUserSpace(nx: Float, ny: Float, cropWidth: Float, cropHeight: Float, rotation: Int): Point {
        val turned = ((rotation % 360) + 360) % 360
        val displayedWidth = if (turned == 90 || turned == 270) cropHeight else cropWidth
        val displayedHeight = if (turned == 90 || turned == 270) cropWidth else cropHeight
        val dx = nx * displayedWidth
        val dy = ny * displayedHeight
        return when (turned) {
            90 -> Point(dy, dx)
            180 -> Point(displayedWidth - dx, dy)
            270 -> Point(displayedHeight - dy, displayedWidth - dx)
            else -> Point(dx, displayedHeight - dy)
        }
    }

    /** The displayed size of a page in points. */
    fun displayedSize(cropWidth: Float, cropHeight: Float, rotation: Int): Pair<Float, Float> {
        val turned = ((rotation % 360) + 360) % 360
        return if (turned == 90 || turned == 270) cropHeight to cropWidth else cropWidth to cropHeight
    }
}
