package com.mid.varagh.ui

import androidx.compose.foundation.border
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import coil3.compose.AsyncImage
import java.io.File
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
import androidx.compose.runtime.setValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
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
import androidx.navigation.compose.dialog
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import androidx.navigation.navOptions
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.motion.VaraghMotion
import com.mid.varagh.core.designsystem.theme.VaraghDimens
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.audio.navigation.audioScreens
import com.mid.varagh.feature.audio.navigation.navigateToAudioPlayer
import com.mid.varagh.feature.history.navigation.historyScreens
import com.mid.varagh.feature.history.navigation.navigateToBookDetail
import com.mid.varagh.feature.history.navigation.navigateToYearArchive
import com.mid.varagh.feature.history.navigation.navigateToYearReview
import com.mid.varagh.feature.library.navigation.LibraryRoute
import com.mid.varagh.feature.library.navigation.libraryScreen
import com.mid.varagh.feature.profile.navigation.navigateToProfileEdit
import com.mid.varagh.feature.social.PublicProfileScreenRoute
import com.mid.varagh.feature.profile.navigation.navigateToProfileSetup
import com.mid.varagh.feature.profile.navigation.profileScreen
import com.mid.varagh.feature.reader.navigation.ReaderRoute
import com.mid.varagh.feature.reader.navigation.navigateToReader
import com.mid.varagh.feature.reader.navigation.readerScreen
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfFlowHost
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfNudgeCard
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfViewModel
import com.mid.varagh.feature.settings.navigation.settingsScreens
import com.mid.varagh.feature.profile.GoldGiftDialog
import com.mid.varagh.feature.social.ReadersOfBookSection
import com.mid.varagh.feature.social.navigation.navigateToCoreading
import com.mid.varagh.feature.social.navigation.navigateToLeaderboard
import com.mid.varagh.feature.social.navigation.navigateToLogin
import com.mid.varagh.feature.social.navigation.navigateToFollowers
import com.mid.varagh.feature.social.navigation.navigateToPublicProfile
import com.mid.varagh.feature.social.navigation.socialScreens
import com.mid.varagh.feature.store.navigation.navigateToStoreBook
import com.mid.varagh.feature.store.navigation.storeScreens
import com.mid.varagh.feature.settings.navigation.navigateToSettings
import com.mid.varagh.feature.voices.navigation.navigateToStudio
import com.mid.varagh.feature.profile.GoldPurchaseOverlay
import com.mid.varagh.feature.profile.CreatorPageSlots
import com.mid.varagh.feature.voices.page.BecomeCreatorCard
import com.mid.varagh.feature.voices.page.MyPageHeader
import com.mid.varagh.feature.voices.page.MyPageWorks
import com.mid.varagh.feature.voices.navigation.navigateToVoice
import com.mid.varagh.feature.voices.navigation.navigateToVoiceEditor
import com.mid.varagh.feature.voices.navigation.voicesScreens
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
    /** Store books to show (a tapped notification from the panel). */
    openCoreadingRequests: kotlinx.coroutines.flow.Flow<String> = kotlinx.coroutines.flow.emptyFlow(),
    openStoreBookRequests: kotlinx.coroutines.flow.Flow<String> = kotlinx.coroutines.flow.emptyFlow(),
    /** Recordings to show (a creator's notification about likes and comments). */
    openVoiceRequests: kotlinx.coroutines.flow.Flow<String> = kotlinx.coroutines.flow.emptyFlow(),
    openAudioRequests: kotlinx.coroutines.flow.Flow<com.mid.varagh.feature.audio.navigation.AudioPlayerRoute> = kotlinx.coroutines.flow.emptyFlow(),
    /** The "make Varagh the default PDF app" flow (activity-scoped); null in tests. */
    defaultPdf: DefaultPdfViewModel? = null,
    /** Celebrations and the after-reading suggestion (activity-scoped); null in tests. */
    moments: ReadingMomentsViewModel? = null,
    /** Debug builds can open this year's report outside its Esfand/Farvardin window. */
    showDebugYearPreview: Boolean = false,
    /** The welcome gift of gold (activity-scoped); null in tests. */
    gift: GoldGiftViewModel? = null,
    /** The survey and Settings ‹ send feedback › (activity-scoped); null in tests. */
    feedback: FeedbackViewModel? = null,
    /** The first-run guide to complete the profile is due (not done or skipped yet, profile incomplete). */
    profileSetupDue: Boolean = false,
    /** The reader's photo for the profile tab (signed in, or a build without accounts); null: the usual icon. */
    profilePhoto: String? = null,
) {
    val openLogin: () -> Unit = { if (featureFlags.isAuthEnabled) navController.navigateToLogin() }
    val destinations = remember(featureFlags) { TopLevelDestination.visible(featureFlags) }
    val backStackEntry by navController.currentBackStackEntryAsState()
    val currentDestination = backStackEntry?.destination
    LaunchedEffect(openBookRequests) {
        openBookRequests.collect {
            moments?.onExternalBook(it)
            navController.navigateToReader(it)
        }
    }
    LaunchedEffect(openCoreadingRequests) {
        openCoreadingRequests.collect { navController.navigateToTopLevel(TopLevelDestination.HISTORY) }
    }
    LaunchedEffect(openStoreBookRequests) {
        openStoreBookRequests.collect { navController.navigateToStoreBook(it) }
    }
    LaunchedEffect(openVoiceRequests) {
        openVoiceRequests.collect { navController.navigateToVoice(it) }
    }
    LaunchedEffect(openAudioRequests) {
        openAudioRequests.collect { route ->
            navController.navigate(route) { launchSingleTop = true }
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
    // The guide opens once per launch, over a tab (never over a book opened from another app).
    var showGoldPurchase by rememberSaveable { mutableStateOf(false) }
    if (showGoldPurchase) {
        GoldPurchaseOverlay(onSignIn = openLogin, onDismiss = { showGoldPurchase = false })
    }
    var setupOffered by rememberSaveable { mutableStateOf(false) }
    val onATab = currentDestination != null && destinations.any { currentDestination.isOnTopLevel(it) }
    LaunchedEffect(profileSetupDue, onATab) {
        if (profileSetupDue && onATab && !setupOffered) {
            setupOffered = true
            navController.navigateToProfileSetup()
        }
    }

    Scaffold(
        contentWindowInsets = WindowInsets(0),
        bottomBar = {
            if (showBottomBar) {
                VaraghBottomBar(
                    destinations = destinations,
                    showInteractions = featureFlags.isSocialEnabled,
                    profilePhoto = profilePhoto,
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
                    podcasts = {
                        if (featureFlags.isVoicesEnabled) com.mid.varagh.feature.audio.libraryPodcasts { route ->
                            navController.navigate(route) { launchSingleTop = true }
                        }.map { com.mid.varagh.feature.library.LibraryPodcast(it.id, it.title, it.cover, it.completed, it.downloaded, it.downloadPercent, it.failed, it.action) } else emptyList()
                    },
                    audioShortcut = {
                        if (featureFlags.isStoreEnabled) com.mid.varagh.feature.audio.rememberResumeAudioShortcut { route ->
                            navController.navigate(route) { launchSingleTop = true }
                        } else null
                    },
                    onOpenBook = { navController.navigateToReader(it) },
                    onOpenBookDetails = navController::navigateToBookDetail,
                    onOpenStore = if (featureFlags.isStoreEnabled) {
                        { navController.navigateToTopLevel(TopLevelDestination.STORE) }
                    } else null,
                    onOpenYearReview = { navController.navigateToYearReview(it, "library") },
                    onOpenPreparation = { navController.navigateToStoreBook(it) },
                )
                readerScreen(
                    onBack = navController::popBackStack,
                    highlights = if (featureFlags.isSocialEnabled) { book, page, edition, selected, number, dismiss ->
                        com.mid.varagh.feature.social.PublicHighlightDiscussion(book, page, edition, selected, number, dismiss, openLogin, navController::navigateToPublicProfile)
                    } else null,
                )
                historyScreens(
                    interactions = if (featureFlags.isSocialEnabled) {
                        { com.mid.varagh.feature.social.InteractionsScreen(
                            onCoreadingBook = { navController.navigateToCoreading(it) },
                            onVoice = { navController.navigateToVoice(it) },
                            onReader = navController::navigateToPublicProfile,
                            onSignIn = openLogin,
                            onBook = { navController.navigateToStoreBook(it) },
                            onRead = { id, page -> navController.navigateToReader(id, page) },
                        ) }
                    } else null,
                    onOpenBookDetail = navController::navigateToBookDetail,
                    onRead = { id, page -> navController.navigateToReader(id, page) },
                    onBack = navController::popBackStack,
                    readersOfBook = if (featureFlags.isSocialEnabled) {
                        { remoteId ->
                            ReadersOfBookSection(
                                remoteId, onCoreading = { navController.navigateToCoreading(remoteId) },
                                onOpenReader = navController::navigateToPublicProfile,
                                onSignIn = if (featureFlags.isAuthEnabled) openLogin else null,
                            )
                        }
                    } else {
                        null
                    },
                    onOpenYearArchive = navController::navigateToYearArchive,
                    onOpenYearReview = navController::navigateToYearReview,
                    showDebugYearPreview = showDebugYearPreview,
                    onOpenLeaderboard = if (featureFlags.isStoreEnabled) ({ navController.navigateToLeaderboard() }) else null,
                )
                profileScreen(
                    onSignIn = openLogin,
                    onSettings = if (featureFlags.isVoicesEnabled) ({ navController.navigateToSettings() }) else null,
                    onBusiness = if (featureFlags.isVoicesEnabled) ({ navController.navigateToStudio() }) else null,
                    // one profile: the creator's page (business mode) is drawn into it, and recording starts here
                    creatorPage = if (featureFlags.isVoicesEnabled) {
                        CreatorPageSlots(
                            header = { MyPageHeader(onNew = { navController.navigateToVoiceEditor() }, onSeeAsListener = navController::navigateToPublicProfile) },
                            works = {
                                MyPageWorks(onActivityWork = { navController.navigate(com.mid.varagh.feature.voices.navigation.VoiceDetailRoute(it, feedback = true)) }, onOpenWork = { w -> if (w.status == "PUBLISHED") navController.navigateToVoice(w.id) else navController.navigateToVoiceEditor(w.id) })
                            },
                            become = { BecomeCreatorCard(onStart = { navController.navigateToStudio() }) },
                        )
                    } else {
                        null
                    },
                    onCompleteProfile = navController::navigateToProfileSetup,
                    onSetupClosed = { navController.popBackStack() },
                    signedInProfile = if (featureFlags.isPublicProfileEnabled) {
                        { username, openGold ->
                            PublicProfileScreenRoute(
                                onBack = null,
                                ownUsername = username,
                                onOpenGold = openGold,
                                businessDetails = { com.mid.varagh.feature.voices.BusinessCardView(it, inProfileHeader = true) },
                                onPublishBook = { navController.navigate(PublishBookRoute) },
                                onOpenFollowers = navController::navigateToFollowers,
                                onPublishVoice = if (featureFlags.isVoicesEnabled) ({ navController.navigateToVoiceEditor() }) else null,

                                onEditProfile = navController::navigateToProfileEdit,
                                onSettings = { navController.navigateToSettings() },
                                onReadHighlight = { id, page -> navController.navigateToReader(id, page) },
                                onOpenStoreBook = if (featureFlags.isStoreEnabled) ({ navController.navigateToStoreBook(it) }) else null,
                                onOpenVoice = if (featureFlags.isVoicesEnabled) ({ navController.navigateToVoice(it) }) else null,
                            )
                        }
                    } else null,
                )
                dialog<PublishBookRoute> {
                    PublishBookDialog(onClose = { navController.popBackStack() })
                }
                socialScreens(featureFlags, navController, businessDetails = { com.mid.varagh.feature.voices.BusinessCardView(it, inProfileHeader = true) }, onEditProfile = navController::navigateToProfileEdit, onOpenVoice = { navController.navigateToVoice(it) }, onOpenStoreBook = { navController.navigateToStoreBook(it) }, onReadHighlight = { id, page -> navController.navigateToReader(id, page) })
                settingsScreens(
                    onBack = if (featureFlags.isVoicesEnabled) ({ navController.popBackStack() }) else null,
                    onSignIn = openLogin,
                    onSendFeedback = feedback?.takeIf { featureFlags.isStoreEnabled }?.let { vm -> { vm.openFromSettings() } },
                )
                voicesScreens(
                    onGetGold = { showGoldPurchase = true },
                    onOpenProfile = navController::navigateToPublicProfile,
                    featureFlags = featureFlags,
                    navController = navController,
                    onSignIn = openLogin,
                    onListen = navController::navigateToAudioPlayer,
                )
                storeScreens(
                    readersOfBook = if (featureFlags.isSocialEnabled && featureFlags.isPublicProfileEnabled) {
                        { id -> ReadersOfBookSection(
                            id, onCoreading = { navController.navigateToCoreading(id) },
                            onOpenReader = navController::navigateToPublicProfile,
                            onSignIn = if (featureFlags.isAuthEnabled) openLogin else null,
                        ) }
                    } else null,
                    onOpenBookDetails = navController::navigateToBookDetail,
                    onReviewAuthor = { if (featureFlags.isPublicProfileEnabled) navController.navigateToPublicProfile(it) },
                    featureFlags = featureFlags,
                    navController = navController,
                    onOpenReader = { navController.navigateToReader(it) },
                    onSignIn = openLogin,
                    onGetGold = { showGoldPurchase = true },
                    onListen = navController::navigateToAudioPlayer,
                )
                if (featureFlags.isStoreEnabled) audioScreens(onBack = navController::popBackStack)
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
            if (feedback != null && !onReader) {
                val ask by feedback.state.collectAsStateWithLifecycle()
                ask?.let { FeedbackDialog(it, onSend = feedback::send, onDismiss = feedback::dismiss) }
            }
            if (gift != null && !onReader) {
                val welcome by gift.gift.collectAsStateWithLifecycle()
                welcome?.let { GoldGiftDialog(it, onDismiss = gift::onDismissed) }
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
    profilePhoto: String? = null,
    showInteractions: Boolean = false,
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
                val label = stringResource(destination.label(showInteractions))
                val iconScale by animateFloatAsState(
                    targetValue = if (selected) 1.12f else 1f,
                    animationSpec = VaraghMotion.Bouncy,
                    label = "navIcon",
                )
                NavigationBarItem(
                    selected = selected,
                    onClick = { onNavigate(destination) },
                    icon = {
                        val scaled = Modifier.graphicsLayer {
                            scaleX = iconScale
                            scaleY = iconScale
                        }
                        if (destination == TopLevelDestination.PROFILE && profilePhoto != null) {
                            // the reader's own face on their tab; a ring when it is the open one
                            AsyncImage(
                                model = File(profilePhoto),
                                contentDescription = null,
                                contentScale = ContentScale.Crop,
                                modifier = scaled
                                    .size(26.dp)
                                    .clip(CircleShape)
                                    .border(if (selected) 2.dp else 1.dp, if (selected) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.outlineVariant, CircleShape)
                                    .testTag("nav_profile_photo"),
                            )
                        } else {
                            Icon(
                                imageVector = destination.icon(showInteractions, selected),
                                contentDescription = null,
                                modifier = scaled,
                            )
                        }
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
    if (currentDestination.isOnTopLevel(destination)) return
    if (destination == TopLevelDestination.LIBRARY && popBackStack<LibraryRoute>(inclusive = false, saveState = true)) return
    navigate(
        destination.route,
        navOptions {
            popUpTo(graph.findStartDestination().id) { saveState = true }
            launchSingleTop = true
            restoreState = true
        },
    )
}
