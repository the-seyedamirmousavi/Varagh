package com.mid.varagh.feature.settings.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.NavOptions
import androidx.navigation.compose.composable
import com.mid.varagh.feature.settings.SettingsScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object SettingsRoute

fun NavController.navigateToSettings(navOptions: NavOptions? = null) = navigate(SettingsRoute, navOptions)

fun NavGraphBuilder.settingsScreens(
    onBack: (() -> Unit)? = null,
    onSignIn: (() -> Unit)? = null,
    /** Opens the feedback dialog (server builds); the row is hidden when null. */
    onSendFeedback: (() -> Unit)? = null,
) {
    composable<SettingsRoute> {
        SettingsScreenRoute(onBack = onBack, onSignIn = onSignIn, onSendFeedback = onSendFeedback)
    }
}
