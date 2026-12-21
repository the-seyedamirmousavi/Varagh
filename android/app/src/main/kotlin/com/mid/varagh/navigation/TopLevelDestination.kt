package com.mid.varagh.navigation

import androidx.annotation.StringRes
import androidx.compose.ui.graphics.vector.ImageVector
import com.mid.varagh.R
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.history.navigation.HistoryRoute
import com.mid.varagh.feature.library.navigation.LibraryRoute
import com.mid.varagh.feature.profile.navigation.ProfileRoute
import com.mid.varagh.feature.settings.navigation.SettingsRoute
import com.mid.varagh.feature.social.navigation.SocialRoute
import com.mid.varagh.feature.store.navigation.StoreRoute
import com.mid.varagh.feature.voices.navigation.VoicesRoute
import kotlin.reflect.KClass

/** Bottom-bar destinations. [requiresRemote] ones are dropped when the backend switch is off. */
enum class TopLevelDestination(
    val route: Any,
    val routeClass: KClass<*>,
    val selectedIcon: ImageVector,
    val unselectedIcon: ImageVector,
    @param:StringRes val labelRes: Int,
    val requiresRemote: Boolean = false,
    /** Shown only when «صداها» (accounts + server) are on. */
    val requiresVoices: Boolean = false,
    /** Hidden when «صداها» are on: the bar holds five tabs, and this one moves into the profile. */
    val hiddenWithVoices: Boolean = false,
    /** Built and kept, but not offered in this version. */
    val shownInThisVersion: Boolean = true,
) {
    LIBRARY(LibraryRoute, LibraryRoute::class, VaraghIcons.Library, VaraghIcons.LibraryOutlined, R.string.nav_library),
    STORE(
        StoreRoute, StoreRoute::class, VaraghIcons.Store, VaraghIcons.StoreOutlined, R.string.nav_store,
        requiresRemote = true,
    ),
    VOICES(
        VoicesRoute, VoicesRoute::class, VaraghIcons.Mic, VaraghIcons.Mic, R.string.nav_voices,
        requiresRemote = true, requiresVoices = true,
    ),
    HISTORY(HistoryRoute, HistoryRoute::class, VaraghIcons.History, VaraghIcons.HistoryOutlined, R.string.nav_history),
    SOCIAL(
        SocialRoute, SocialRoute::class, VaraghIcons.Social, VaraghIcons.SocialOutlined, R.string.nav_social,
        requiresRemote = true,
        shownInThisVersion = false, // the readers tab is not part of 1.1; flip this to bring it back
    ),
    PROFILE(ProfileRoute, ProfileRoute::class, VaraghIcons.Profile, VaraghIcons.ProfileOutlined, R.string.nav_profile),
    SETTINGS(SettingsRoute, SettingsRoute::class, VaraghIcons.Settings, VaraghIcons.SettingsOutlined, R.string.nav_settings, hiddenWithVoices = true),
    ;

    fun label(showInteractions: Boolean): Int =
        if (this == HISTORY && showInteractions) R.string.nav_interactions else labelRes

    fun icon(showInteractions: Boolean, selected: Boolean): ImageVector =
        if (this == HISTORY && showInteractions) {
            if (selected) VaraghIcons.Like else VaraghIcons.LikeOutlined
        } else if (selected) selectedIcon else unselectedIcon

    companion object {
        fun visible(flags: FeatureFlags): List<TopLevelDestination> =
            entries.filter {
                it.shownInThisVersion && (!it.requiresRemote || flags.isStoreEnabled) &&
                    (!it.requiresVoices || flags.isVoicesEnabled) && !(it.hiddenWithVoices && flags.isVoicesEnabled)
            }
    }
}
