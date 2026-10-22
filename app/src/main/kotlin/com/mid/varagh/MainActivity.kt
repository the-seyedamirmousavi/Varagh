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
import com.mid.varagh.ui.ReadingMomentsViewModel
import com.mid.varagh.ui.VaraghApp
import dagger.hilt.android.AndroidEntryPoint
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.stateIn
import javax.inject.Inject

@HiltViewModel
class MainActivityViewModel @Inject constructor(
    preferences: UserPreferencesRepository,
    private val importBook: ImportBookUseCase,
) : ViewModel() {
    private val opened = Channel<Long>(Channel.BUFFERED)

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
    val preferences: StateFlow<UserPreferences?> = preferences.preferences
        .stateIn(viewModelScope, SharingStarted.Eagerly, null)
}

/**
 * Single activity. Extends AppCompatActivity (a ComponentActivity) so per-app language switching
 * via AppCompatDelegate works on API < 33 as well.
 */
@AndroidEntryPoint
class MainActivity : AppCompatActivity() {

    @Inject
    lateinit var featureFlags: FeatureFlags

    @Inject
    lateinit var analytics: Analytics

    private val viewModel: MainActivityViewModel by viewModels()
    private val defaultPdf: DefaultPdfViewModel by viewModels()
    private val moments: ReadingMomentsViewModel by viewModels()

    override fun onCreate(savedInstanceState: Bundle?) {
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        if (savedInstanceState == null) handleViewIntent(intent)
        setContent {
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
                VaraghApp(
                    featureFlags = featureFlags,
                    openBookRequests = viewModel.openedBooks,
                    defaultPdf = defaultPdf,
                    moments = moments,
                    showDebugYearPreview = BuildConfig.DEBUG,
                    onScreenChanged = { change ->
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
        val LIGHT_SCRIM = Color.argb(0xe6, 0xFF, 0xFF, 0xFF)
        val DARK_SCRIM = Color.argb(0x80, 0x1b, 0x1b, 0x1b)
    }
}
