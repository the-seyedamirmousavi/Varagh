package com.mid.varagh.core.designsystem.theme

import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color

/**
 * The gold membership's look ("اشتراک طلایی"): gold on the brand's charcoal, the same in light and dark theme. Used
 * wherever a gold member should see (and show) that they are one: the profile, the year in review, share cards.
 */
object GoldColors {
    val Gold = Color(0xFFE2B85C)
    val GoldLight = Color(0xFFFFE7A6)
    val GoldDeep = Color(0xFFA9792A)
    val Night = Color(0xFF1C1B1F)
    val NightSoft = Color(0xFF3A332A)
    val ring = Brush.sweepGradient(listOf(GoldLight, Gold, GoldDeep, Gold, GoldLight))
    val gold = Brush.linearGradient(listOf(GoldLight, Gold, GoldDeep))
    val night = Brush.linearGradient(listOf(NightSoft, Night, Night))
}
