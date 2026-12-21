package com.mid.varagh.feature.audio.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.compose.composable
import com.mid.varagh.feature.audio.AudioPlayerScreenRoute
import kotlinx.serialization.Serializable

/** The player of one audiobook; [title], [author] and [coverUrl] show at once while the parts load. */
@Serializable
data class AudioPlayerRoute(val bookId: String, val title: String, val author: String? = null, val coverUrl: String? = null, val offline: Boolean = false,
    val resumeTrackId: String? = null, val resumePositionMs: Long = 0, val resumeUpdatedAt: Long = 0)

fun NavController.navigateToAudioPlayer(bookId: String, title: String, author: String?, coverUrl: String?) =
    navigate(AudioPlayerRoute(bookId, title, author, coverUrl)) { launchSingleTop = true }

fun NavGraphBuilder.audioScreens(onBack: () -> Unit) {
    composable<AudioPlayerRoute> { AudioPlayerScreenRoute(onBack = onBack) }
}
