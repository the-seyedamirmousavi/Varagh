package com.mid.varagh.ui

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.scaleIn
import androidx.compose.animation.scaleOut
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.navigation.NavDestination
import androidx.navigation.NavDestination.Companion.hasRoute
import androidx.navigation.NavDestination.Companion.hierarchy
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.NavHostController
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import androidx.navigation.navOptions
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.motion.VaraghMotion
import com.mid.varagh.core.designsystem.theme.VaraghDimens
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.history.navigation.historyScreens
import com.mid.varagh.feature.history.navigation.navigateToBookDetail
import com.mid.varagh.feature.history.navigation.navigateToYearArchive
import com.mid.varagh.feature.history.navigation.navigateToYearReview
import com.mid.varagh.feature.library.navigation.LibraryRoute
import com.mid.varagh.feature.library.navigation.libraryScreen
import com.mid.varagh.feature.profile.navigation.profileScreen
import com.mid.varagh.feature.reader.navigation.ReaderRoute
import com.mid.varagh.feature.reader.navigation.navigateToReader
import com.mid.varagh.feature.reader.navigation.readerScreen
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfFlowHost
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfNudgeCard
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfViewModel
import com.mid.varagh.feature.settings.navigation.settingsScreens
import com.mid.varagh.feature.social.ReadersOfBookSection
import com.mid.varagh.feature.social.navigation.navigateToLogin
import com.mid.varagh.feature.social.navigation.navigateToPublicProfile
import com.mid.varagh.feature.social.navigation.socialScreens
import com.mid.varagh.feature.store.navigation.storeScreens
import com.mid.varagh.navigation.TopLevelDestination

@Composable
fun VaraghApp(
    featureFlags: FeatureFlags,
    navController: NavHostController = rememberNavController(),
    /** Called with a stable screen name whenever the reader lands on a new screen (usage analytics). */
    onScreenViewed: (String) -> Unit = {},
    /** Richer form of [onScreenViewed]: where the reader came from, how often they were here and how long they stayed before. */
    onScreenChanged: (ScreenChange) -> Unit = {},
    /** A bottom-bar tab was tapped (tab, from, reselect). */
    onTabSelected: (tab: String, from: String?, reselect: Boolean) -> Unit = { _, _, _ -> },
    /** Library ids of PDFs opened from outside the app ("Open with"); each is shown in the reader. */
    openBookRequests: kotlinx.coroutines.flow.Flow<Long> = kotlinx.coroutines.flow.emptyFlow(),
    /** The "make Varagh the default PDF app" flow (activity-scoped); null in tests. */
    defaultPdf: DefaultPdfViewModel? = null,
    /** Celebrations and the after-reading suggestion (activity-scoped); null in tests. */
    moments: ReadingMomentsViewModel? = null,
    /** Debug builds can open this year's report outside its Esfand/Farvardin window. */
    showDebugYearPreview: Boolean = false,
) {
    val destinations = remember(featureFlags) { TopLevelDestination.visible(featureFlags) }
    val backStackEntry by navController.currentBackStackEntryAsState()
    val currentDestination = backStackEntry?.destination
    LaunchedEffect(openBookRequests) {
        openBookRequests.collect {
            moments?.onExternalBook(it)
            navController.navigateToReader(it)
        }
    }
    // Nothing is offered over the open book; leaving the reader is when celebrations and suggestions appear.
    val onReader = currentDestination?.hasRoute(ReaderRoute::class) == true
    LaunchedEffect(onReader, moments) { moments?.onReaderVisible(onReader) }
    val tracker = remember { ScreenTracker() }
    LaunchedEffect(currentDestination?.route) {
        currentDestination?.route?.let { route ->
            val name = screenName(route)
            onScreenViewed(name)
            tracker.enter(name, System.currentTimeMillis())?.let(onScreenChanged)
        }
    }
    // The reader is immersive: no bottom bar.
    val showBottomBar = currentDestination == null ||
        destinations.any { currentDestination.isOnTopLevel(it) }

    Scaffold(
        contentWindowInsets = WindowInsets(0),
        bottomBar = {
            if (showBottomBar) {
                VaraghBottomBar(
                    destinations = destinations,
                    isSelected = { currentDestination.isOnTopLevel(it) },
                    onNavigate = {
                        onTabSelected(screenNameOfTab(it), tracker.current, currentDestination.isOnTopLevel(it))
                        navController.navigateToTopLevel(it)
                    },
                )
            }
        },
    ) { padding ->
        Box(
            Modifier
                .fillMaxSize()
                .padding(padding)
                .consumeWindowInsets(padding),
        ) {
            NavHost(
                navController = navController,
                startDestination = LibraryRoute,
                enterTransition = { fadeIn(tween(240)) + scaleIn(tween(240), initialScale = 0.97f) },
                exitTransition = { fadeOut(tween(160)) },
                popEnterTransition = { fadeIn(tween(240)) + scaleIn(tween(240), initialScale = 1.03f) },
                popExitTransition = { fadeOut(tween(160)) + scaleOut(tween(160), targetScale = 0.97f) },
            ) {
                libraryScreen(
                    onOpenBook = { navController.navigateToReader(it) },
                    onOpenBookDetails = navController::navigateToBookDetail,
                    onOpenYearReview = { navController.navigateToYearReview(it, "library") },
                )
                readerScreen(onBack = navController::popBackStack)
                historyScreens(
                    onOpenBookDetail = navController::navigateToBookDetail,
                    onRead = { id, page -> navController.navigateToReader(id, page) },
                    onBack = navController::popBackStack,
                    readersOfBook = if (featureFlags.isSocialEnabled) {
                        { remoteId -> ReadersOfBookSection(remoteId, onOpenReader = navController::navigateToPublicProfile) }
                    } else {
                        null
                    },
                    onOpenYearArchive = navController::navigateToYearArchive,
                    onOpenYearReview = navController::navigateToYearReview,
                    showDebugYearPreview = showDebugYearPreview,
                )
                profileScreen(
                    onOpenBook = { navController.navigateToReader(it) },
                    onOpenLibrary = { navController.navigateToTopLevel(TopLevelDestination.LIBRARY) },
                    onSignIn = { if (featureFlags.isAuthEnabled) navController.navigateToLogin() },
                )
                socialScreens(featureFlags, navController)
                settingsScreens()
                storeScreens(
                    featureFlags = featureFlags,
                    navController = navController,
                    onOpenReader = { navController.navigateToReader(it) },
                    onSignIn = { if (featureFlags.isAuthEnabled) navController.navigateToLogin() },
                )
            }
            if (defaultPdf != null) {
                DefaultPdfFlowHost(defaultPdf)
                val nudge by defaultPdf.nudge.collectAsStateWithLifecycle()
                nudge?.let {
                    DefaultPdfNudgeCard(
                        nudge = it,
                        onYes = defaultPdf::onNudgeAccepted,
                        onLater = defaultPdf::onNudgeLater,
                        onNeverAsk = defaultPdf::onNudgeNeverAsk,
                        modifier = Modifier
                            .align(Alignment.BottomCenter)
                            .padding(VaraghSpacing.ScreenGutter),
                    )
                }
            }
            if (moments != null) {
                val request by moments.nudgeRequest.collectAsStateWithLifecycle()
                LaunchedEffect(request) {
                    val trigger = request ?: return@LaunchedEffect
                    defaultPdf?.offerNudge(trigger)
                    moments.onNudgeHandled()
                }
                val celebration by moments.celebration.collectAsStateWithLifecycle()
                celebration?.let { CelebrationHost(it, moments, featureFlags.shareLink, featureFlags.facebookAppId) }
            }
        }
    }
}

private fun screenNameOfTab(destination: TopLevelDestination): String = screenName(destination.routeClass.java.name)

/** One move between screens, as reported to usage analytics. */
data class ScreenChange(val screen: String, val from: String?, val visit: Int, val secondsOnFrom: Long?)

/** Remembers the current screen, when it was entered and how often each screen was visited since the app opened. */
internal class ScreenTracker {
    var current: String? = null
        private set
    private var enteredAt = 0L
    private val visits = mutableMapOf<String, Int>()

    /** Returns the change, or null when [screen] is the one already shown. */
    fun enter(screen: String, now: Long): ScreenChange? {
        if (screen == current) return null
        val from = current
        val seconds = if (from == null) null else ((now - enteredAt) / 1000).coerceAtLeast(0)
        val visit = (visits[screen] ?: 0) + 1
        visits[screen] = visit
        current = screen
        enteredAt = now
        return ScreenChange(screen, from, visit, seconds)
    }
}

/**
 * "com.mid.varagh.feature.library.navigation.LibraryRoute" (with or without arguments) becomes "library";
 * "BookDetailRoute" becomes "book_detail". Names are stable analytics keys, so keep route classes named *Route.
 */
internal fun screenName(route: String): String {
    val simple = route.substringBefore('/').substringBefore('?').substringAfterLast('.').removeSuffix("Route")
    return simple.replace(Regex("([a-z0-9])([A-Z])"), "$1_$2").lowercase().ifBlank { "unknown" }
}

@Composable
internal fun VaraghBottomBar(
    destinations: List<TopLevelDestination>,
    isSelected: (TopLevelDestination) -> Boolean,
    onNavigate: (TopLevelDestination) -> Unit,
    modifier: Modifier = Modifier,
) {
    val colors = NavigationBarItemDefaults.colors(
        selectedIconColor = MaterialTheme.colorScheme.onSurface,
        selectedTextColor = MaterialTheme.colorScheme.onSurface,
        indicatorColor = MaterialTheme.colorScheme.surfaceVariant,
        unselectedIconColor = MaterialTheme.colorScheme.onSurfaceVariant,
        unselectedTextColor = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    // Floating white rounded bar over the grey canvas, as in FitSho.
    Surface(
        modifier = modifier
            .testTag("bottom_bar")
            .navigationBarsPadding()
            .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small),
        shape = MaterialTheme.shapes.large,
        color = MaterialTheme.colorScheme.surface,
        shadowElevation = VaraghDimens.BarElevation,
    ) {
        NavigationBar(
            containerColor = MaterialTheme.colorScheme.surface,
            tonalElevation = 0.dp,
            windowInsets = WindowInsets(0),
        ) {
            destinations.forEach { destination ->
                val selected = isSelected(destination)
                val label = stringResource(destination.labelRes)
                val iconScale by animateFloatAsState(
                    targetValue = if (selected) 1.12f else 1f,
                    animationSpec = VaraghMotion.Bouncy,
                    label = "navIcon",
                )
                NavigationBarItem(
                    selected = selected,
                    onClick = { onNavigate(destination) },
                    icon = {
                        Icon(
                            imageVector = if (selected) destination.selectedIcon else destination.unselectedIcon,
                            contentDescription = null,
                            modifier = Modifier.graphicsLayer {
                                scaleX = iconScale
                                scaleY = iconScale
                            },
                        )
                    },
                    label = {
                        Text(label, fontWeight = if (selected) FontWeight.Bold else FontWeight.Normal)
                    },
                    colors = colors,
                    modifier = Modifier.testTag("nav_${destination.name.lowercase()}"),
                )
            }
        }
    }
}

private fun NavDestination?.isOnTopLevel(destination: TopLevelDestination): Boolean =
    this?.hierarchy?.any { it.hasRoute(destination.routeClass) } == true

private fun NavHostController.navigateToTopLevel(destination: TopLevelDestination) {
    navigate(
        destination.route,
        navOptions {
            popUpTo(graph.findStartDestination().id) { saveState = true }
            launchSingleTop = true
            restoreState = true
        },
    )
}
