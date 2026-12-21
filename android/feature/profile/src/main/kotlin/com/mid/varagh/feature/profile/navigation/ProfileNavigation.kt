package com.mid.varagh.feature.profile.navigation

import androidx.compose.runtime.Composable
import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.NavOptions
import androidx.navigation.compose.composable
import com.mid.varagh.feature.profile.CreatorPageSlots
import com.mid.varagh.feature.profile.ProfileScreenRoute
import com.mid.varagh.feature.profile.EditProfileScreenRoute
import com.mid.varagh.feature.profile.setup.ProfileSetupRoute as ProfileSetupScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object ProfileRoute

@Serializable
data object ProfileEditRoute

fun NavController.navigateToProfileEdit() = navigate(ProfileEditRoute) { launchSingleTop = true }

fun NavController.navigateToProfile(navOptions: NavOptions? = null) = navigate(ProfileRoute, navOptions)

/** The first-run guide that completes the reader's profile. */
@Serializable
data object ProfileSetupRoute

fun NavController.navigateToProfileSetup() = navigate(ProfileSetupRoute) { launchSingleTop = true }

/** [onSignIn] is only reachable when the remote backend is on (the account card is hidden otherwise). */
fun NavGraphBuilder.profileScreen(
    onSignIn: () -> Unit,
    /** When Settings is not a tab: a gear in the profile's top bar. */
    onSettings: (() -> Unit)? = null,
    /** Inviting friends towards gold (null when «صداها» are off). */
    onInvite: (() -> Unit)? = null,
    /** Opens the recording studio from the first-run guide (null when «صداها» are off). */
    onBusiness: (() -> Unit)? = null,
    /** The creator's page in the profile (null when «صداها» are off). */
    creatorPage: CreatorPageSlots? = null,
    /** Opens the guide again from the profile's completeness card. */
    onCompleteProfile: () -> Unit = {},
    /** Leaving the guide. */
    onSetupClosed: () -> Unit = {},
    signedInProfile: (@Composable (String, () -> Unit) -> Unit)? = null,
) {
    composable<ProfileRoute> {
        ProfileScreenRoute(
            onSignIn = onSignIn,
            signedInProfile = signedInProfile,
            onSettings = onSettings, onInvite = onInvite, onCompleteProfile = onCompleteProfile, creatorPage = creatorPage,
        )
    }
    composable<ProfileEditRoute> {
        EditProfileScreenRoute(onBack = onSetupClosed)
    }
    composable<ProfileSetupRoute> { ProfileSetupScreenRoute(onClose = onSetupClosed, onCreator = onBusiness) }
}
