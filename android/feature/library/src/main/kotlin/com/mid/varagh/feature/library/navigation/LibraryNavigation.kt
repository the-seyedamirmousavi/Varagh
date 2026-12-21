package com.mid.varagh.feature.library.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.NavOptions
import androidx.navigation.compose.composable
import com.mid.varagh.feature.library.LibraryScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object LibraryRoute

fun NavController.navigateToLibrary(navOptions: NavOptions? = null) = navigate(LibraryRoute, navOptions)

fun NavGraphBuilder.libraryScreen(
    onOpenBook: (bookId: Long) -> Unit,
    onOpenBookDetails: (bookId: Long) -> Unit,
    onOpenStore: (() -> Unit)? = null,
    podcasts: @androidx.compose.runtime.Composable () -> List<com.mid.varagh.feature.library.LibraryPodcast> = { emptyList() },
    audioShortcut: @androidx.compose.runtime.Composable () -> (@androidx.compose.runtime.Composable () -> Unit)? = { null },
    onOpenYearReview: (year: Int) -> Unit = {},
    onOpenPreparation: ((String) -> Unit)? = null,
) {
    composable<LibraryRoute> {
        LibraryScreenRoute(
            onOpenBook = onOpenBook, onOpenDetails = onOpenBookDetails, onOpenYearReview = onOpenYearReview,
            onOpenStore = onOpenStore, audioShortcut = audioShortcut, podcasts = podcasts,
            onOpenPreparation = onOpenPreparation,
        )
    }
}
