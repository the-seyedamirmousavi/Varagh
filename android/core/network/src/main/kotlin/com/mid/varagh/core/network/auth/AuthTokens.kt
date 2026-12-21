package com.mid.varagh.core.network.auth

import com.mid.varagh.core.network.model.RefreshRequest
import com.mid.varagh.core.network.model.ErrorDto
import com.mid.varagh.core.network.model.TokenPairDto
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import okhttp3.Authenticator
import okhttp3.Interceptor
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import okhttp3.Route
import javax.inject.Inject
import javax.inject.Named

data class AuthTokens(val accessToken: String, val refreshToken: String)

/** Secure token storage (implemented with encrypted DataStore in :core:data). */
interface TokenStore {
    val tokens: Flow<AuthTokens?>

    /** Current tokens; may block briefly on first access (called from OkHttp threads). */
    fun current(): AuthTokens?
    suspend fun save(tokens: AuthTokens)
    suspend fun clear()
}

/** Adds `Authorization: Bearer …` to every request except the public auth endpoints. */
class AuthInterceptor @Inject constructor(
    private val tokenStore: TokenStore,
) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        if (request.url.encodedPath.contains("/auth/")) return chain.proceed(request)
        val token = tokenStore.current()?.accessToken ?: return chain.proceed(request)
        return chain.proceed(request.newBuilder().header("Authorization", "Bearer $token").build())
    }
}

/**
 * On HTTP 401, refreshes the access token once (POST /auth/refresh with a separate client, so
 * this authenticator never recurses) and retries. Only when the server turns the refresh token
 * down are the tokens cleared (which signs the user out); a refresh that merely failed (no
 * network, a server hiccup, rate limiting) keeps the session for the next try. Either way the
 * read-only request can then be sent once more without a token: the store and other public pages still load,
 * and anything that needs an account answers 401 as before.
 */
class TokenRefreshAuthenticator @Inject constructor(
    private val tokenStore: TokenStore,
    @param:Named(BASE_URL) private val baseUrl: String,
    @param:Named(REFRESH_CLIENT) private val refreshClient: OkHttpClient,
    private val json: Json,
    private val sessionEvents: SessionEvents = SessionEvents { },
) : Authenticator {

    override fun authenticate(route: Route?, response: Response): Request? {
        if (response.request.url.encodedPath.contains("/auth/")) return null
        if (responseCount(response) >= 2) return null
        synchronized(this) {
            val current = tokenStore.current() ?: return null
            val sentToken = response.request.header("Authorization")?.removePrefix("Bearer ")
            // Another request already refreshed while we waited: just retry with the new token.
            if (sentToken != null && sentToken != current.accessToken) {
                return response.request.withToken(current.accessToken)
            }
            sessionEvents.record("refresh_started trigger_status=401")
            when (val result = refresh(current.refreshToken)) {
                is RefreshResult.Renewed -> {
                    persistRefresh("refresh_tokens_saved") { tokenStore.save(result.tokens) }
                    return response.request.withToken(result.tokens.accessToken)
                }
                RefreshResult.Rejected -> {
                    persistRefresh("session_cleared reason=refresh_rejected") { tokenStore.clear() }
                    return response.request.anonymous()
                }
                RefreshResult.Failed -> return response.request.anonymous()
            }
        }
    }

    private fun persistRefresh(event: String, update: suspend () -> Unit) {
        try {
            runBlocking { update() }
            sessionEvents.record(event)
        } catch (error: Exception) {
            sessionEvents.record("refresh_storage_failed")
            throw error
        }
    }

    private sealed interface RefreshResult {
        data class Renewed(val tokens: AuthTokens) : RefreshResult

        /** The server said the session is over (expired, revoked, the account disabled). */
        data object Rejected : RefreshResult

        /** No answer, or one that says nothing about the session (5xx, 429, a broken body): try again later. */
        data object Failed : RefreshResult
    }

    private fun refresh(refreshToken: String): RefreshResult = runCatching {
        val body = json.encodeToString(RefreshRequest.serializer(), RefreshRequest(refreshToken))
            .toRequestBody(JSON_MEDIA_TYPE)
        val request = Request.Builder().url(baseUrl.trimEnd('/') + "/auth/refresh").post(body).build()
        refreshClient.newCall(request).execute().use { response ->
            val code = if (response.isSuccessful) null else runCatching {
                json.decodeFromString(ErrorDto.serializer(), response.peekBody(8192).string()).code
            }.getOrNull()
            val reason = when (code) {
                "INVALID_REFRESH_TOKEN", "ACCOUNT_BANNED", "TOO_MANY_REQUESTS" -> code
                else -> "unspecified"
            }
            sessionEvents.record("refresh_response status=${response.code} reason=$reason")
            when {
                response.isSuccessful -> {
                    val pair = json.decodeFromString(TokenPairDto.serializer(), response.body.string())
                    RefreshResult.Renewed(AuthTokens(pair.accessToken, pair.refreshToken))
                }
                response.code == 403 && AccountBanMonitor.reason(response) != null -> RefreshResult.Failed
                response.code == 401 && code == "INVALID_REFRESH_TOKEN" -> RefreshResult.Rejected
                else -> RefreshResult.Failed
            }
        }
    }.getOrElse {
        val reason = when (it) {
            is java.net.SocketTimeoutException -> "timeout"
            is java.net.UnknownHostException -> "dns"
            is javax.net.ssl.SSLException -> "tls"
            is kotlinx.serialization.SerializationException -> "invalid_response"
            is java.io.IOException -> "io"
            else -> "unexpected"
        }
        sessionEvents.record("refresh_failed reason=$reason")
        RefreshResult.Failed
    }

    private fun Request.withToken(token: String) = newBuilder().header("Authorization", "Bearer $token").build()

    /** The same request without a token; null when it had none (then a second try would change nothing). */
    private fun Request.anonymous(): Request? =
        if (method !in setOf("GET", "HEAD") || header("Authorization") == null) null
        else newBuilder().removeHeader("Authorization").build()

    private fun responseCount(response: Response): Int {
        var count = 1
        var prior = response.priorResponse
        while (prior != null) {
            count++
            prior = prior.priorResponse
        }
        return count
    }

    companion object {
        const val BASE_URL = "varagh.baseUrl"
        const val REFRESH_CLIENT = "varagh.refreshClient"
        private val JSON_MEDIA_TYPE = "application/json".toMediaType()
    }
}
