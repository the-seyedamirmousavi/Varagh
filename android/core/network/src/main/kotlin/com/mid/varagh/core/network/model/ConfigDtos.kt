package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** `GET /v1/config`: public, needs no token. */
@Serializable
data class AppConfigDto(
    val loginRequired: Boolean = false,
    val loginMethods: LoginMethodsDto = LoginMethodsDto(),
    val oidcProviders: List<OidcProviderDto> = emptyList(),
    val analyticsEnabled: Boolean = true,
    val demoAccounts: List<DemoAccountDto> = emptyList(),
    val survey: SurveyDto? = null,
    val terms: TermsDto? = null,
)

@Serializable
data class TermsDto(val version: String, val fa: String = "", val en: String = "")

@Serializable
data class SurveyDto(
    val enabled: Boolean = false,
    val firstAfterDays: Int = 14,
    val everyDays: Int = 45,
    val question: String = "",
)

@Serializable
data class FeedbackRequestDto(
    val rating: Int? = null,
    val category: String? = null,
    val message: String? = null,
    val trigger: String = "settings",
    val appVersion: String? = null,
    val screen: String? = null,
)

@Serializable
data class DemoAccountDto(val key: String, val name: String = "", val description: String = "")

@Serializable
data class DemoLoginRequest(val account: String)

@Serializable
data class LoginMethodsDto(
    val password: Boolean = true,
    val phone: Boolean = false,
    val oidc: Boolean = false,
)

@Serializable
data class OidcProviderDto(
    val id: String,
    val name: String = "",
    val issuer: String,
    val clientId: String = "",
    val scopes: List<String> = emptyList(),
)

@Serializable
data class PhoneRequestDto(val phone: String)

@Serializable
data class PhoneVerifyRequestDto(val phone: String, val code: String)

@Serializable
data class OidcSignInRequestDto(val provider: String, val idToken: String, val nonce: String? = null)

/** One reported event; [eventId] makes retries harmless, [openIndex] is the app's own launch counter. */
@Serializable
data class AnalyticsEventDto(
    val eventId: String,
    val name: String,
    val screen: String? = null,
    val openIndex: Int? = null,
    val clientTime: Long,
    val props: JsonObject? = null,
)

@Serializable
data class AnalyticsBatchDto(
    val installId: String,
    val sessionId: String? = null,
    val appVersion: String? = null,
    /** No default: kotlinx.serialization would leave a default value out of the JSON. */
    val platform: String,
    val osVersion: String? = null,
    val deviceModel: String? = null,
    val locale: String? = null,
    val events: List<AnalyticsEventDto>,
)

@Serializable
data class AnalyticsResultDto(val accepted: Int = 0, val duplicates: Int = 0)
