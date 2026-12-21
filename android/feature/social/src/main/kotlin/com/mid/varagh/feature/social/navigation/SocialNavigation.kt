package com.mid.varagh.feature.social.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.NavOptions
import androidx.navigation.compose.composable
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.social.DiscoverScreenRoute
import com.mid.varagh.feature.social.FeedScreenRoute
import com.mid.varagh.feature.social.LeaderboardScreenRoute
import com.mid.varagh.feature.social.LoginScreenRoute
import com.mid.varagh.feature.social.PublicProfileScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object SocialRoute

@Serializable
data class CoreadingRoute(val bookId: String, val invitee: String? = null)

@Serializable
data class CoreadingChatRoute(val groupId: String, val groupName: String, val bookTitle: String, val targetPercent: Int)

fun NavController.navigateToCoreading(bookId: String, invitee: String? = null) = navigate(CoreadingRoute(bookId, invitee))

@Serializable
data object CoreadingInboxRoute

fun NavController.navigateToCoreadingInbox() = navigate(CoreadingInboxRoute) { launchSingleTop = true }

@Serializable
data object DiscoverRoute

@Serializable
data class PublicProfileRoute(val username: String)

@Serializable
data class FollowersRoute(val username: String)

fun NavController.navigateToFollowers(username: String) = navigate(FollowersRoute(username))

@Serializable
data object LoginRoute

@Serializable
data object LeaderboardRoute

fun NavController.navigateToLeaderboard() = navigate(LeaderboardRoute)

fun NavController.navigateToSocial(navOptions: NavOptions? = null) = navigate(SocialRoute, navOptions)

fun NavController.navigateToLogin() = navigate(LoginRoute) { launchSingleTop = true }

fun NavController.navigateToPublicProfile(username: String) = navigate(PublicProfileRoute(username))

/**
 * Registers the social and account destinations only when the remote backend is on, so they can't
 * be reached (not even by a stray deep link) in the offline build.
 */
fun NavGraphBuilder.socialScreens(
    featureFlags: FeatureFlags,
    navController: NavController,
    /** Opens a store book (from a reader's finished books). */
    businessDetails: (@androidx.compose.runtime.Composable (com.mid.varagh.core.model.BusinessCard) -> Unit)? = null,
    onEditProfile: (() -> Unit)? = null,
    onOpenVoice: ((String) -> Unit)? = null,
    onOpenStoreBook: ((String) -> Unit)? = null,
    onReadHighlight: ((Long, Int) -> Unit)? = null,
) {
    // «پرمطالعه‌ترین‌ها» is for everyone, with or without an account: it only needs the server.
    if (featureFlags.isStoreEnabled) {
        composable<LeaderboardRoute> {
            LeaderboardScreenRoute(
                onBack = navController::popBackStack,
                onOpenReader = if (featureFlags.isPublicProfileEnabled) navController::navigateToPublicProfile else null,
                onSignIn = if (featureFlags.isAuthEnabled) navController::navigateToLogin else null,
            )
        }
    }
    if (!featureFlags.isSocialEnabled) return
    composable<CoreadingRoute> {
        com.mid.varagh.feature.social.CoreadingScreen(
            navController::popBackStack, navController::navigateToLogin, navController::navigateToPublicProfile,
            onChat = { group, book -> navController.navigate(CoreadingChatRoute(group.id, group.name, book, (group.target * 100).toInt())) },
        )
    }
    composable<CoreadingChatRoute> {
        com.mid.varagh.feature.social.CoreadingChatScreen(onBack = navController::popBackStack)
    }
    composable<CoreadingInboxRoute> {
        com.mid.varagh.feature.social.CoreadingInboxScreen(
            onBack = navController::popBackStack,
            onBook = { navController.navigateToCoreading(it) },
            onProfile = navController::navigateToPublicProfile,
            onSignIn = navController::navigateToLogin,
        )
    }
    composable<SocialRoute> {
        FeedScreenRoute(
            onOpenReader = navController::navigateToPublicProfile,
            onDiscover = { navController.navigate(DiscoverRoute) },
            onInvitations = navController::navigateToCoreadingInbox,
            onSignIn = navController::navigateToLogin,
        )
    }
    composable<DiscoverRoute> {
        DiscoverScreenRoute(onBack = navController::popBackStack, onOpenReader = navController::navigateToPublicProfile)
    }
    composable<PublicProfileRoute> {
        PublicProfileScreenRoute(
            onBack = navController::popBackStack,
            onSignIn = if (featureFlags.isAuthEnabled) navController::navigateToLogin else null,
            businessDetails = businessDetails,
            onEditProfile = onEditProfile,
            onOpenFollowers = navController::navigateToFollowers,
            onOpenVoice = onOpenVoice,
            onOpenStoreBook = onOpenStoreBook.takeIf { featureFlags.isStoreEnabled },
            onReadHighlight = onReadHighlight,
        )
    }
    composable<FollowersRoute> {
        com.mid.varagh.feature.social.FollowersScreen(
            onBack = navController::popBackStack,
            onOpenProfile = navController::navigateToPublicProfile,
        )
    }
    composable<LoginRoute> {
        LoginScreenRoute(onDone = { navController.popBackStack() })
    }
}
