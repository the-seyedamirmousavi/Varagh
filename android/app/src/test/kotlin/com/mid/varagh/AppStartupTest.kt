package com.mid.varagh

import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertNotNull
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config

/**
 * Starts the real application with its real dependency graph, as the phone does. Unit tests build classes by
 * hand, so a dependency cycle (analytics -> HTTP client -> install-id header -> analytics) only showed up as a
 * crash on the device; this test fails the same way.
 */
@RunWith(AndroidJUnit4::class)
@Config(application = VaraghApplication::class, sdk = [34])
class AppStartupTest {

    @Test
    fun theApplicationStartsAndItsSingletonsResolve() {
        val app = ApplicationProvider.getApplicationContext<VaraghApplication>() // onCreate has run
        // Analytics -> API -> HTTP client -> install-id header -> Analytics: the path that crashed
        assertNotNull(app.analytics.get())
        assertNotNull(app.nudges.get())
    }
}
