package com.mid.varagh.core.designsystem.theme

import androidx.compose.ui.graphics.toArgb

/**
 * The brand palette as plain ARGB ints, for drawing outside Compose (share images on a Canvas). The same values
 * as the theme: no colour is defined here.
 */
object BrandColors {
    /** Buttons and the logo's background. */
    val Charcoal: Int = com.mid.varagh.core.designsystem.theme.Charcoal.toArgb()

    /** The green of "owned", success and the logo's dot (on light backgrounds). */
    val Green: Int = com.mid.varagh.core.designsystem.theme.Green.toArgb()

    /** The same green as shown on dark backgrounds. */
    val GreenOnDark: Int = GreenDark.toArgb()
    val Snow: Int = com.mid.varagh.core.designsystem.theme.Snow.toArgb()
    val NightCanvas: Int = com.mid.varagh.core.designsystem.theme.NightCanvas.toArgb()
    val NightCard: Int = com.mid.varagh.core.designsystem.theme.NightCard.toArgb()
    val NightField: Int = com.mid.varagh.core.designsystem.theme.NightField.toArgb()
    val NightText: Int = com.mid.varagh.core.designsystem.theme.NightText.toArgb()
    val NightSlate: Int = com.mid.varagh.core.designsystem.theme.NightSlate.toArgb()
}
