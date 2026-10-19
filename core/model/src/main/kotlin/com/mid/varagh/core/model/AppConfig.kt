package com.mid.varagh.core.model

/** Which ways of signing in the server currently offers (`GET /v1/config`). */
data class LoginMethods(
    val password: Boolean = true,
    val phone: Boolean = false,
    val oidc: Boolean = false,
)

/** An OpenID Connect provider the server accepts ID tokens from (Google, Microsoft, Keycloak, ...). */
data class OidcProviderInfo(
    val id: String,
    val name: String,
    val issuer: String,
    /** The public client id of this app at the provider. */
    val clientId: String,
    val scopes: List<String> = listOf("openid", "email", "profile"),
)

/**
 * What the server tells the app before anybody is signed in. The defaults describe a server that has not
 * been reached yet: no sign-in is forced, e-mail sign-in is available (it always was).
 */
data class AppConfig(
    /** false: free books can be browsed and downloaded without an account (version 1). */
    val loginRequired: Boolean = false,
    val loginMethods: LoginMethods = LoginMethods(),
    val oidcProviders: List<OidcProviderInfo> = emptyList(),
    val analyticsEnabled: Boolean = true,
) {
    /** True when there is at least one way to sign in that the sign-in screen can show. */
    val canSignIn: Boolean
        get() = loginMethods.password || loginMethods.phone || (loginMethods.oidc && oidcProviders.isNotEmpty())
}
