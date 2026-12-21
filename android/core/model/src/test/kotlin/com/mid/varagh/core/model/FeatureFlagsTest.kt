package com.mid.varagh.core.model

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FeatureFlagsTest {

    @Test
    fun `offline build hides every server-only feature`() {
        val flags = FeatureFlags(useRemoteBackend = false, apiBaseUrl = "https://x/", isDebugBuild = false)
        assertFalse(flags.isSocialEnabled)
        assertFalse(flags.isAuthEnabled)
        assertFalse(flags.isPublicProfileEnabled)
        assertFalse(flags.isFollowEnabled)
        assertFalse(flags.isSyncEnabled)
        assertFalse(flags.isStoreEnabled)
    }

    @Test
    fun `remote build enables the store, and the account features follow the version switch`() {
        val flags = FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false)
        assertTrue(flags.isStoreEnabled)
        val accounts = FeatureFlags.ACCOUNTS_IN_THIS_VERSION
        assertEquals(accounts, flags.isSocialEnabled)
        assertEquals(accounts, flags.isAuthEnabled)
        assertEquals(accounts, flags.isPublicProfileEnabled)
        assertEquals(accounts, flags.isFollowEnabled)
        assertEquals(accounts, flags.isSyncEnabled)
    }

    @Test
    fun `this version has accounts and offers gold in released builds`() {
        assertTrue(FeatureFlags.ACCOUNTS_IN_THIS_VERSION)
        assertTrue(FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false).isPremiumOfferVisible)
        assertFalse(FeatureFlags.Offline.isPremiumOfferVisible) // never without the server
    }

    @Test
    fun `language falls back to persian`() {
        assertEquals(AppLanguage.ENGLISH, AppLanguage.fromTag("en-US"))
        assertEquals(AppLanguage.PERSIAN, AppLanguage.fromTag("fa-IR"))
        assertEquals(AppLanguage.PERSIAN, AppLanguage.fromTag(null))
        assertEquals(AppLanguage.PERSIAN, AppLanguage.fromTag("de"))
    }
}
