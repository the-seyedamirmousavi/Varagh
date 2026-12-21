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
 * When the app asks the reader what they think (the panel's «نظرها و نظرسنجی»): first [firstAfterDays] days after the
 * app was first opened, then every [everyDays] days, with [question] at the top of the dialog.
 */
data class SurveyConfig(
    val enabled: Boolean = false,
    val firstAfterDays: Int = 14,
    val everyDays: Int = 45,
    val question: String = "",
)

/** A sample account of a development server: the login screen signs in with it in one tap. */
data class DemoAccount(val key: String, val name: String, val description: String)

/**
 * What the server tells the app before anybody is signed in. The defaults describe a server that has not
 * been reached yet: no sign-in is forced, e-mail sign-in is available (it always was).
 */
data class AppTerms(val version: String, val fa: String, val en: String)

data class AppConfig(
    /** false: free books can be browsed and downloaded without an account (version 1). */
    val loginRequired: Boolean = false,
    val loginMethods: LoginMethods = LoginMethods(),
    val oidcProviders: List<OidcProviderInfo> = emptyList(),
    val analyticsEnabled: Boolean = true,
    /** Development servers only (never in production). */
    val demoAccounts: List<DemoAccount> = emptyList(),
    /** Off until the server says otherwise (an older server has no survey). */
    val survey: SurveyConfig = SurveyConfig(),
    val terms: AppTerms? = null,
) {
    /** True when there is at least one way to sign in that the sign-in screen can show. */
    val canSignIn: Boolean
        get() = loginMethods.password || loginMethods.phone || (loginMethods.oidc && oidcProviders.isNotEmpty())
}
