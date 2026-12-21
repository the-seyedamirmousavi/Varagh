package com.mid.varagh.feature.library

import androidx.annotation.StringRes
import androidx.compose.ui.graphics.vector.ImageVector
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.model.FeatureFlags

/** One thing Varagh does, told in the library's «با ورق چه می‌توانید بکنید؟» and in the first-run introduction. */
data class VaraghHighlight(val icon: ImageVector, @StringRes val title: Int, @StringRes val body: Int)

/** What this build can do: the store, listening and many-language books only where there is a server behind it. */
fun varaghHighlights(flags: FeatureFlags): List<VaraghHighlight> = buildList {
    if (flags.isStoreEnabled) {
        add(VaraghHighlight(VaraghIcons.Store, R.string.library_tip_store_title, R.string.library_tip_store_body))
        add(VaraghHighlight(VaraghIcons.Headphones, R.string.library_tip_listen_title, R.string.library_tip_listen_body))
        add(VaraghHighlight(VaraghIcons.Language, R.string.library_tip_languages_title, R.string.library_tip_languages_body))
    }
    if (flags.isVoicesEnabled) {
        add(VaraghHighlight(VaraghIcons.Mic, R.string.library_tip_voices_title, R.string.library_tip_voices_body))
    }
    add(VaraghHighlight(VaraghIcons.Import, R.string.library_tip_import_title, R.string.library_tip_import_body))
    add(VaraghHighlight(VaraghIcons.Annotate, R.string.library_tip_notes_title, R.string.library_tip_notes_body))
    add(VaraghHighlight(VaraghIcons.ReadingTheme, R.string.library_tip_themes_title, R.string.library_tip_themes_body))
    add(VaraghHighlight(VaraghIcons.Streak, R.string.library_tip_streak_title, R.string.library_tip_streak_body))
    add(VaraghHighlight(VaraghIcons.Share, R.string.library_tip_share_title, R.string.library_tip_share_body))
}
