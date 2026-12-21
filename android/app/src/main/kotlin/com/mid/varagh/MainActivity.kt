package com.mid.varagh

import android.graphics.Color
import android.os.Bundle
import androidx.activity.SystemBarStyle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.viewModels
import androidx.appcompat.app.AppCompatActivity
import androidx.appcompat.app.AppCompatDelegate
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.core.os.LocaleListCompat
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.domain.usecase.ImportBookUseCase
import com.mid.varagh.core.domain.usecase.ImportResult
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AppLanguage
import com.mid.varagh.core.model.DarkThemeConfig
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.UserPreferences
import com.mid.varagh.core.sharing.GuidePdf
import com.mid.varagh.feature.settings.defaultpdf.DefaultPdfViewModel
import com.mid.varagh.ui.GoldGiftViewModel
import com.mid.varagh.ui.ReadingMomentsViewModel
import com.mid.varagh.ui.VaraghApp
import dagger.hilt.android.AndroidEntryPoint
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.receiveAsFlow
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.stateIn
import com.mid.varagh.core.domain.repository.RegionRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.model.AuthState
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.combine
import com.mid.varagh.core.domain.repository.UserProfileRepository
import kotlinx.coroutines.flow.distinctUntilChanged
import javax.inject.Inject

@HiltViewModel
class MainActivityViewModel @Inject constructor(
    private val userPreferences: UserPreferencesRepository,
    private val importBook: ImportBookUseCase,
    region: RegionRepository,
    auth: AuthRepository,
    profiles: UserProfileRepository,
    featureFlags: FeatureFlags,
    private val inbox: com.mid.varagh.core.domain.repository.InboxRepository,
) : ViewModel() {
    private val audioPlayers = Channel<com.mid.varagh.feature.audio.navigation.AudioPlayerRoute>(Channel.CONFLATED)
    val openedAudio = audioPlayers.receiveAsFlow()
    fun onAudioOpened(route: com.mid.varagh.feature.audio.navigation.AudioPlayerRoute) {
        audioPlayers.trySend(route)
    }

    private val opened = Channel<Long>(Channel.BUFFERED)
    private val storeBooks = Channel<String>(Channel.BUFFERED)

    private val voices = Channel<String>(Channel.BUFFERED)

    /** Store books to show: a tapped notification from the panel can point at one. */
    private val coreadingBooks = Channel<String>(Channel.BUFFERED)
    val openedCoreadingBooks = coreadingBooks.receiveAsFlow()
    val openedStoreBooks: Flow<String> = storeBooks.receiveAsFlow()

    /** Recordings to show: a creator's notification about likes and comments opens theirs. */
    val openedVoices: Flow<String> = voices.receiveAsFlow()

    /** The reader tapped a notification: the panel counts it, and its book or recording (if any) opens. */
    fun onNotificationOpened(messageId: String?, bookId: String?, voiceId: String? = null, coreadingBookId: String? = null) {
        if (!coreadingBookId.isNullOrBlank()) coreadingBooks.trySend(coreadingBookId)
        if (messageId != null) viewModelScope.launch { runCatching { inbox.markOpened(messageId) } }
        if (!bookId.isNullOrBlank()) storeBooks.trySend(bookId)
        if (!voiceId.isNullOrBlank()) voices.trySend(voiceId)
    }

    init {
        // Language and currency follow where the reader is; signing in may tell (the account's country).
        viewModelScope.launch { auth.authState.map { it is AuthState.SignedIn }.distinctUntilChanged().collect { region.refresh() } }
    }

    /** The photo on the profile tab: the reader's own once they have an account (a guest has no photo of their own). */
    val profilePhoto: StateFlow<String?> = combine(auth.authState, profiles.observeProfile()) { state, profile ->
        profile.avatarPath?.takeIf { state is AuthState.SignedIn || !featureFlags.isAuthEnabled }
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), null)

    /** Library ids of PDFs other apps asked us to open; the UI navigates to the reader for each. */
    val openedBooks: Flow<Long> = opened.receiveAsFlow()

    /** Adds the PDF (or finds it, if the reader already has it) and asks the UI to open it. */
    fun openExternalPdf(uri: String) {
        viewModelScope.launch {
            runCatching { importBook(uri) }.onSuccess { result ->
                opened.send(when (result) { is ImportResult.Added -> result.bookId; is ImportResult.Duplicate -> result.existing.id })
            }
        }
    }

    /** Null until DataStore has been read, so the first frame already uses the right theme. */
    val preferences: StateFlow<UserPreferences?> = userPreferences.preferences
        .stateIn(viewModelScope, SharingStarted.Eagerly, null)

    /** The first-run introduction was read or skipped: never again. */
    fun onIntroDone() {
        viewModelScope.launch { userPreferences.update { it.copy(introSeen = true) } }
    }
}

/**
 * Single activity. Extends AppCompatActivity (a ComponentActivity) so per-app language switching
 * via AppCompatDelegate works on API < 33 as well.
 */
@AndroidEntryPoint
class MainActivity : AppCompatActivity() {

    @Inject
    lateinit var featureFlags: FeatureFlags

    @Inject lateinit var appConfigRepository: com.mid.varagh.core.domain.repository.AppConfigRepository

    @Inject
    lateinit var analytics: Analytics

    private val viewModel: MainActivityViewModel by viewModels()
    private val defaultPdf: DefaultPdfViewModel by viewModels()
    private val moments: ReadingMomentsViewModel by viewModels()
    private val gift: GoldGiftViewModel by viewModels()
    private val feedback: com.mid.varagh.ui.FeedbackViewModel by viewModels()
    private val profileSetup: com.mid.varagh.feature.profile.setup.ProfileSetupGateViewModel by viewModels()

    @Inject lateinit var accountBan: com.mid.varagh.core.network.auth.AccountBanMonitor
    @Inject lateinit var accountApi: com.mid.varagh.core.network.VaraghApi
    @Inject lateinit var accountTokens: com.mid.varagh.core.network.auth.TokenStore

    override fun onResume() {
        super.onResume()
        lifecycleScope.launch(kotlinx.coroutines.Dispatchers.IO) {
            if (accountTokens.current() != null) runCatching { accountApi.me() }
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        if (featureFlags.useRemoteBackend) lifecycleScope.launch {
            accountTokens.tokens.map { it != null }.distinctUntilChanged().drop(1).collect {
                AppUpdates.checkNow(applicationContext)
            }
        }
        if (savedInstanceState == null) {
            handleViewIntent(intent)
            handleNotificationIntent(intent)
        handleAudioIntent(intent)
            askForNotificationsOnce()
        }
        val termsPrefs = getSharedPreferences("varagh_terms", MODE_PRIVATE)
        setContent {
            val configured by appConfigRepository.config.collectAsStateWithLifecycle(initialValue = null)
            val config = configured ?: return@setContent
            val version = config.terms?.version ?: "v1"
            var accepted by androidx.compose.runtime.remember {
                androidx.compose.runtime.mutableStateOf(termsPrefs.getString("accepted_version", if (termsPrefs.getBoolean("accepted_v1", false)) "v1" else null))
            }
            val preferences by viewModel.preferences.collectAsStateWithLifecycle()
            val prefs = preferences ?: return@setContent
            val darkTheme = when (prefs.darkThemeConfig) {
                DarkThemeConfig.FOLLOW_SYSTEM -> isSystemInDarkTheme()
                DarkThemeConfig.LIGHT -> false
                DarkThemeConfig.DARK -> true
            }
            // Status/navigation bar icons follow the app theme, not only the system setting.
            DisposableEffect(darkTheme) {
                enableEdgeToEdge(
                    statusBarStyle = SystemBarStyle.auto(Color.TRANSPARENT, Color.TRANSPARENT) { darkTheme },
                    navigationBarStyle = SystemBarStyle.auto(LIGHT_SCRIM, DARK_SCRIM) { darkTheme },
                )
                onDispose {}
            }
            LaunchedEffect(prefs.language) { applyLanguage(prefs.language) }
            VaraghTheme(darkTheme = darkTheme, dynamicColor = prefs.useDynamicColor) {
                val banned by accountBan.message.collectAsStateWithLifecycle()
                if (banned != null) {
                    androidx.compose.material3.AlertDialog(
                        onDismissRequest = {},
                        title = { androidx.compose.material3.Text("حساب شما مسدود شده است") },
                        text = { androidx.compose.material3.Text(banned.orEmpty()) },
                        confirmButton = {
                            androidx.compose.material3.TextButton(onClick = { accountBan.dismissTransientMessage(); finish() }) {
                                androidx.compose.material3.Text("خروج")
                            }
                        },
                    )
                    return@VaraghTheme
                }
                if (accepted != version) {
                    com.mid.varagh.ui.TermsScreen(config.terms) {
                        termsPrefs.edit().putString("accepted_version", version).apply()
                        accepted = version
                    }
                    return@VaraghTheme
                }
                if (!prefs.introSeen) {
                    com.mid.varagh.ui.IntroScreen(featureFlags, onDone = viewModel::onIntroDone)
                    return@VaraghTheme
                }
                AppUpdates.Prompt()
                VaraghApp(
                    featureFlags = featureFlags,
                    openBookRequests = viewModel.openedBooks,
                    openCoreadingRequests = viewModel.openedCoreadingBooks,
                    openStoreBookRequests = viewModel.openedStoreBooks,
                    openVoiceRequests = viewModel.openedVoices,
                    openAudioRequests = viewModel.openedAudio,
                    defaultPdf = defaultPdf,
                    moments = moments,
                    gift = gift,
                    feedback = feedback,
                    profileSetupDue = profileSetup.shouldShow.collectAsStateWithLifecycle().value,
                    profilePhoto = viewModel.profilePhoto.collectAsStateWithLifecycle().value,
                    showDebugYearPreview = BuildConfig.DEBUG,
                    onScreenChanged = { change ->
                        CrashRecorder.lastScreen = change.screen
                        feedback.onScreen(change.screen)
                        analytics.track(
                            AnalyticsEvents.SCREEN_VIEW,
                            screen = change.screen,
                            props = mapOf("from" to change.from, "visit" to change.visit, "prev_seconds" to change.secondsOnFrom),
                        )
                    },
                    onTabSelected = { tab, from, reselect ->
                        analytics.track(AnalyticsEvents.TAB_SELECT, screen = from, props = mapOf("tab" to tab, "from" to from, "reselect" to reselect))
                    },
                )
            }
        }
    }

    override fun onNewIntent(intent: android.content.Intent) {
        super.onNewIntent(intent)
        handleViewIntent(intent)
        handleNotificationIntent(intent)
        handleAudioIntent(intent)
    }

    private fun handleAudioIntent(intent: android.content.Intent?) {
        val audio = com.mid.varagh.feature.audio.AudioPlaybackService.Companion
        if (intent?.action != audio.ACTION_OPEN_AUDIO) return
        val bookId = intent.getStringExtra(audio.EXTRA_BOOK_ID)?.takeIf { it.isNotBlank() } ?: return
        val route = com.mid.varagh.feature.audio.navigation.AudioPlayerRoute(
            bookId = bookId,
            title = intent.getStringExtra(audio.EXTRA_AUDIO_TITLE).orEmpty(),
            author = intent.getStringExtra(audio.EXTRA_AUDIO_AUTHOR),
            coverUrl = intent.getStringExtra(audio.EXTRA_AUDIO_COVER),
            offline = intent.getBooleanExtra(audio.EXTRA_AUDIO_OFFLINE, false),
        )
        intent.action = null
        viewModel.onAudioOpened(route)
    }

    /** A notification from the panel was tapped (see InboxNotifier). */
    private fun handleNotificationIntent(intent: android.content.Intent?) {
        val messageId = intent?.getStringExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_MESSAGE_ID) ?: return
        val bookId = intent.getStringExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_BOOK_ID)
        val coreadingId = intent.getStringExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_COREADING_BOOK_ID)
        intent.removeExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_COREADING_BOOK_ID)
        val voiceId = intent.getStringExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_VOICE_ID)
        intent.removeExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_MESSAGE_ID) // not again after a rotation
        intent.removeExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_BOOK_ID)
        intent.removeExtra(com.mid.varagh.core.data.notifications.InboxNotifier.EXTRA_VOICE_ID)
        viewModel.onNotificationOpened(messageId, bookId.takeIf { featureFlags.isStoreEnabled }, voiceId.takeIf { featureFlags.isVoicesEnabled }, coreadingId.takeIf { featureFlags.isSocialEnabled })
    }

    private val notificationPermission =
        registerForActivityResult(androidx.activity.result.contract.ActivityResultContracts.RequestPermission()) { }

    /**
     * Android 13+ shows notifications only with the reader's permission: asked once, on a later start (never on the
     * very first run, which belongs to the introduction).
     */
    private fun askForNotificationsOnce() {
        if (!featureFlags.isStoreEnabled || android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.TIRAMISU) return
        val permission = android.Manifest.permission.POST_NOTIFICATIONS
        if (checkSelfPermission(permission) == android.content.pm.PackageManager.PERMISSION_GRANTED) return
        val prefs = getSharedPreferences(PERMISSION_PREFS, MODE_PRIVATE)
        val starts = prefs.getInt(KEY_STARTS, 0) + 1
        prefs.edit().putInt(KEY_STARTS, starts).apply()
        if (starts < 2 || prefs.getBoolean(KEY_ASKED, false)) return
        prefs.edit().putBoolean(KEY_ASKED, true).apply()
        notificationPermission.launch(permission)
    }

    /** "Open with Varagh" from the system: import the PDF and show it (except the default-PDF guide). */
    private fun handleViewIntent(intent: android.content.Intent?) {
        val data = intent?.data ?: return
        if (intent.action != android.content.Intent.ACTION_VIEW) return
        // Our own guide PDF coming back means the reader picked Varagh in the system dialog: never import it.
        if (GuidePdf.isGuide(this, data)) defaultPdf.onGuideOpened() else viewModel.openExternalPdf(data.toString())
    }

    /** Persian is the default UI language; the choice is stored by AppCompat and survives restarts. */
    private fun applyLanguage(language: AppLanguage) {
        val desired = LocaleListCompat.forLanguageTags(language.tag)
        if (AppCompatDelegate.getApplicationLocales().toLanguageTags() != desired.toLanguageTags()) {
            AppCompatDelegate.setApplicationLocales(desired)
        }
    }

    private companion object {
        const val PERMISSION_PREFS = "varagh_notifications"
        const val KEY_STARTS = "starts"
        const val KEY_ASKED = "asked"
        val LIGHT_SCRIM = Color.argb(0xe6, 0xFF, 0xFF, 0xFF)
        val DARK_SCRIM = Color.argb(0x80, 0x1b, 0x1b, 0x1b)
    }
}
