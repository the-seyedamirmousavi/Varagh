package com.mid.varagh

import android.app.Activity
import android.app.Application
import android.os.Bundle
import androidx.hilt.work.HiltWorkerFactory
import androidx.work.Configuration
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.nudge.NudgeRepository
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.FeatureFlags
import dagger.hilt.android.HiltAndroidApp
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * WorkManager is initialised on demand with Hilt's worker factory (the default initializer is
 * removed in the manifest), so the SyncWorker gets its dependencies injected. Nothing is scheduled
 * unless the remote backend is on.
 */
@HiltAndroidApp
class VaraghApplication : Application(), Configuration.Provider {

    @Inject
    lateinit var workerFactory: HiltWorkerFactory

    @Inject
    lateinit var flags: FeatureFlags

    /** Lazy: in the offline build the store (and its network stack) must never be constructed. */
    @Inject
    lateinit var purchasedContent: dagger.Lazy<PurchasedContentRepository>

    @Inject
    lateinit var analytics: dagger.Lazy<Analytics>

    @Inject
    lateinit var appConfig: dagger.Lazy<AppConfigRepository>

    @Inject
    lateinit var nudges: dagger.Lazy<NudgeRepository>

    override val workManagerConfiguration: Configuration
        get() = Configuration.Builder().setWorkerFactory(workerFactory).build()

    override fun onCreate() {
        super.onCreate()
        // Suggestions (default PDF app) wait for the second start: never on first run.
        CoroutineScope(SupervisorJob() + Dispatchers.IO).launch { runCatching { nudges.get().markAppStarted() } }
        if (flags.isStoreEnabled) {
            CrashRecorder.install(this) // a crash is kept and reported at the next start (why readers leave)
            startUsageReporting()
        }
    }

    /**
     * Counts this launch, refreshes the server's public configuration (is an account required, which
     * sign-in methods exist) and sends queued usage events whenever the app goes to the background.
     * Only runs in the remote build; the offline build never talks to a server.
     */
    private fun startUsageReporting() {
        val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
        analytics.get().onAppLaunch()
        runCatching { CrashReportWorker.schedule(this) }
        // notifications from the panel, and the daily sign of life that tells installs from removals
        runCatching { com.mid.varagh.core.data.notifications.InboxWorker.schedule(this) }
        scope.launch { runCatching { appConfig.get().refresh() } }
        registerActivityLifecycleCallbacks(object : ActivityLifecycleCallbacks {
            private var started = 0
            private var frontSince = 0L
            private var backSince = 0L

            override fun onActivityStarted(activity: Activity) {
                if (started++ > 0) return
                if (flags.useRemoteBackend && !activity.isChangingConfigurations) AppUpdates.checkNow(this@VaraghApplication)
                val now = System.currentTimeMillis()
                if (backSince != 0L) {
                    analytics.get().track(AnalyticsEvents.APP_FOREGROUND, props = mapOf("background_seconds" to (now - backSince) / 1000))
                }
                frontSince = now
                scope.launch {
                    try {
                        purchasedContent.get().protectLegacyDownloads()
                        purchasedContent.get().refreshDownloadedBooks()
                    } catch (cancelled: kotlinx.coroutines.CancellationException) {
                        throw cancelled
                    } catch (_: Exception) {
                        // Leave downloaded books available if their background refresh cannot run.
                    }
                }
            }

            override fun onActivityStopped(activity: Activity) {
                if (--started > 0) return
                if (flags.useRemoteBackend && !activity.isChangingConfigurations) AppUpdates.checkNow(this@VaraghApplication)
                val now = System.currentTimeMillis()
                backSince = now
                analytics.get().track(AnalyticsEvents.APP_BACKGROUND, props = mapOf("foreground_seconds" to (now - frontSince) / 1000))
                scope.launch { runCatching { analytics.get().flush() } }
            }

            override fun onActivityCreated(activity: Activity, savedInstanceState: Bundle?) = Unit
            override fun onActivityResumed(activity: Activity) = Unit
            override fun onActivityPaused(activity: Activity) = Unit
            override fun onActivitySaveInstanceState(activity: Activity, outState: Bundle) = Unit
            override fun onActivityDestroyed(activity: Activity) = Unit
        })
    }
}
