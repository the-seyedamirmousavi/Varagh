package com.mid.varagh.feature.voices.navigation

import androidx.navigation.toRoute
import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.compose.composable
import com.mid.varagh.core.model.FeatureFlags
import androidx.compose.runtime.LaunchedEffect
import com.mid.varagh.feature.voices.ExploreScreenRoute
import com.mid.varagh.feature.voices.VoiceCategoryScreenRoute
import com.mid.varagh.feature.voices.VoiceDetailScreenRoute
import com.mid.varagh.feature.voices.studio.EditorScreenRoute
import com.mid.varagh.feature.voices.studio.RecorderScreenRoute
import com.mid.varagh.feature.voices.studio.StudioScreenRoute
import kotlinx.serialization.Serializable

/** The «صداها» tab: explore readers' recordings. */
@Serializable
data object VoicesRoute

@Serializable
data class VoiceDetailRoute(val id: String, val feedback: Boolean = false)

@Serializable
data class VoiceCategoryRoute(val slug: String)

@Serializable
data class CreatorRoute(val username: String)

/** The reader's own recordings. */
@Serializable
data object StudioRoute

/** One recording in the studio; null = a new one. */
@Serializable
data class StudioEditorRoute(val workId: String? = null)

@Serializable
data class RecorderRoute(val workId: String, val chapterNumber: Int)

/** «دوستانت را بیاور»: the reader's code, link and progress to the next gold reward. */
@Serializable
data object ReferralRoute

fun NavController.navigateToVoice(id: String) = navigate(VoiceDetailRoute(id))
fun NavController.navigateToCreator(username: String) = navigate(CreatorRoute(username))
fun NavController.navigateToStudio() = navigate(StudioRoute) { launchSingleTop = true }
fun NavController.navigateToReferral() = navigate(ReferralRoute) { launchSingleTop = true }

/** A recording in the studio: an existing one, or a new one when [workId] is null. */
fun NavController.navigateToVoiceEditor(workId: String? = null) = navigate(StudioEditorRoute(workId))

/**
 * Registers «صداها» (explore, recordings, creators, the studio and invitations) when accounts and the
 * server are on. Playing ([onListen]) and signing in are the app's navigation, passed in.
 */
fun NavGraphBuilder.voicesScreens(
    featureFlags: FeatureFlags,
    navController: NavController,
    onSignIn: () -> Unit,
    onGetGold: () -> Unit,
    onListen: (id: String, title: String, author: String?, coverUrl: String?) -> Unit,
    onOpenProfile: (String) -> Unit,
) {
    if (!featureFlags.isVoicesEnabled) return
    val back: () -> Unit = { navController.popBackStack() }
    composable<VoicesRoute> {
        ExploreScreenRoute(
            onOpen = navController::navigateToVoice,
            onCreator = onOpenProfile,
            onCategory = { navController.navigate(VoiceCategoryRoute(it)) },
            onInvite = null,
            onSignIn = onSignIn,
        )
    }
    composable<VoiceCategoryRoute> { VoiceCategoryScreenRoute(onBack = back, onOpen = navController::navigateToVoice) }
    composable<VoiceDetailRoute> {
        VoiceDetailScreenRoute(
            feedback = it.toRoute<VoiceDetailRoute>().feedback,
            onSuggestion = navController::navigateToVoice,
            onBack = back,
            onCreator = onOpenProfile,
            onListen = onListen,
            onGetGold = onGetGold,
            onEdit = { navController.navigate(StudioEditorRoute(it)) },
            onSignIn = onSignIn,
        )
    }
    composable<CreatorRoute> { entry ->
        val username = entry.toRoute<CreatorRoute>().username
        LaunchedEffect(username) {
            navController.popBackStack()
            onOpenProfile(username)
        }
    }
    composable<StudioRoute> {
        StudioScreenRoute(
            onBack = back,
            onNew = { navController.navigate(StudioEditorRoute()) },
            onEdit = { navController.navigate(StudioEditorRoute(it)) },
            onBusiness = {},
            onSignIn = onSignIn,
        )
    }
    composable<StudioEditorRoute> {
        EditorScreenRoute(
            onBack = back,
            onRecord = { workId, number -> navController.navigate(RecorderRoute(workId, number)) },
            onListen = onListen,
            onSignIn = onSignIn,
        )
    }
    composable<RecorderRoute> { RecorderScreenRoute(onBack = back, onSignIn = onSignIn) }
}
