package com.mid.varagh.core.model

/**
 * Runtime view of the build-time backend switch (`USE_REMOTE_BACKEND` in core/data/build.gradle.kts).
 *
 * Provided once by Hilt from `:core:data` and injected wherever UI needs to decide whether a
 * server-only feature is visible. Nothing server-only may be shown when [useRemoteBackend] is false.
 */
data class FeatureFlags(
    val useRemoteBackend: Boolean,
    val apiBaseUrl: String,
    val isDebugBuild: Boolean,
    /** Where OpenID Connect providers send the reader back (custom scheme of this app); blank = not configured. */
    val oidcRedirectUri: String = "",
    /** Download link printed on share cards (gradle property varagh.shareLink). */
    val shareLink: String = "",
    /** Facebook app id for Instagram's "add to story" (gradle property varagh.facebookAppId; may be empty). */
    val facebookAppId: String = "",
) {
    /** «صداها»: recording, explore, creators' pages and invitations. They need accounts and the server. */
    val isVoicesEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** Social feed, discover readers, "readers of this book". Needs accounts. */
    val isSocialEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** Login / register / logout. The local build has a single always-signed-in user. */
    val isAuthEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** Public/private profile toggle and viewing other readers' public profiles. */
    val isPublicProfileEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** Follow / unfollow other readers. */
    val isFollowEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** Background synchronisation of metadata, progress and sessions (never PDF files). Needs an account. */
    val isSyncEnabled: Boolean get() = useRemoteBackend && ACCOUNTS_IN_THIS_VERSION

    /** The book store: catalog, purchases, purchased-book downloads and audiobooks. Needs the server. */
    val isStoreEnabled: Boolean get() = useRemoteBackend

    /**
     * Ways to become a premium member in the profile (activation code, buying a plan). Hidden in released builds
     * until [PREMIUM_OFFER_IN_THIS_VERSION]; debug builds show them for testing. A member always sees their membership.
     */
    val isPremiumOfferVisible: Boolean get() = useRemoteBackend && (PREMIUM_OFFER_IN_THIS_VERSION || isDebugBuild)

    companion object {
        /**
         * This version has no accounts: nothing about signing in is shown, free books download without one and
         * paid books say "coming soon". The login screens, the profile's account card, the public-profile switch
         * and the social features are built and kept; flip this to bring them all back together.
         */
        const val ACCOUNTS_IN_THIS_VERSION = true

        /**
         * The premium offer (code and purchase) in released builds. On since Zarinpal is ready; which ways of paying the
         * app offers is still the server's choice (the panel's «ورود و پرداخت»), so nothing is sold without a gateway.
         */
        const val PREMIUM_OFFER_IN_THIS_VERSION = true

        /** Offline defaults, handy for previews and tests. */
        val Offline = FeatureFlags(useRemoteBackend = false, apiBaseUrl = "", isDebugBuild = false)
    }
}
