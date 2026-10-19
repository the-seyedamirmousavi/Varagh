package com.mid.varagh.feature.store.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.compose.composable
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.store.StoreBookScreenRoute
import com.mid.varagh.feature.store.StoreScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object StoreRoute

@Serializable
data class StoreBookRoute(val bookId: String)

fun NavController.navigateToStoreBook(bookId: String) = navigate(StoreBookRoute(bookId))

/**
 * Registers the store only when the remote backend is on, so it cannot be reached in the offline
 * build. Opening the reader and signing in are navigation concerns of the app, passed in.
 */
fun NavGraphBuilder.storeScreens(
    featureFlags: FeatureFlags,
    navController: NavController,
    onOpenReader: (Long) -> Unit,
    onSignIn: () -> Unit,
) {
    if (!featureFlags.isStoreEnabled) return
    composable<StoreRoute> {
        StoreScreenRoute(onOpenBook = navController::navigateToStoreBook)
    }
    composable<StoreBookRoute> {
        StoreBookScreenRoute(
            onBack = navController::popBackStack,
            onOpenReader = onOpenReader,
            onSignIn = onSignIn,
        )
    }
}
