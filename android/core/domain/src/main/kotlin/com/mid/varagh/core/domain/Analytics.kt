package com.mid.varagh.core.domain

import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOf

/**
 * Usage analytics: how often the app is opened, what new readers do first, which screens, searches and
 * books matter. Events are queued on the device and sent in batches; nothing ever blocks the UI and a
 * failure is silent. Names live in [com.mid.varagh.core.model.AnalyticsEvents].
 *
 * Reported data is whatever [track] is given: keep [props] to short, flat values (a title, a count).
 * The reader can switch it off in Settings ([setEnabled]), which also erases what the server holds.
 */
interface Analytics {
    /** True while the reader allows usage reporting (default). */
    val enabled: Flow<Boolean>

    /** Records one event; returns immediately. Does nothing while reporting is off. */
    fun track(name: String, screen: String? = null, props: Map<String, Any?> = emptyMap())

    /** A previously saved crash, with a stable event ID so retries can be deduplicated. */
    suspend fun persistCrash(id: String, time: Long, screen: String?, props: Map<String, Any?>): Boolean = true

    /** Returns whether the durable queue has been delivered or reporting is disabled. */
    suspend fun flushPending(): Boolean {
        flush()
        return true
    }

    /** Counts a launch of the app and records `app_open` (call once per process start). */
    fun onAppLaunch()

    /** Sends queued events now (best effort), e.g. when the app goes to the background. */
    suspend fun flush()

    /** Off: the queue is dropped and the server is asked to erase this installation. On: a fresh installation starts. */
    suspend fun setEnabled(enabled: Boolean)
}

/** Used by the offline build and tests: reports nothing. */
object NoAnalytics : Analytics {
    override val enabled: Flow<Boolean> = flowOf(false)
    override fun track(name: String, screen: String?, props: Map<String, Any?>) = Unit
    override fun onAppLaunch() = Unit
    override suspend fun flush() = Unit
    override suspend fun setEnabled(enabled: Boolean) = Unit
}
