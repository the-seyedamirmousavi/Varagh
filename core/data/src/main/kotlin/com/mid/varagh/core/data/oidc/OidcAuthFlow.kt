package com.mid.varagh.core.data.oidc

import android.net.Uri
import android.util.Base64
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.OidcPending
import com.mid.varagh.core.domain.repository.OidcSignInClient
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.network.auth.TokenRefreshAuthenticator
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.FormBody
import okhttp3.OkHttpClient
import okhttp3.Request
import java.io.IOException
import java.security.MessageDigest
import java.security.SecureRandom
import java.util.concurrent.ConcurrentHashMap
import javax.inject.Inject
import javax.inject.Named
import javax.inject.Singleton

/**
 * Authorization code flow with PKCE (RFC 7636) for a public client, in the system browser.
 *
 * - Discovery: `{issuer}/.well-known/openid-configuration` gives the authorization and token endpoints;
 *   its `issuer` must equal the configured one.
 * - `state` guards the redirect, `nonce` binds the ID token to this attempt, the PKCE verifier never
 *   leaves the device until the token request.
 * - Uses a plain HTTP client (the one without authenticator): the app's own access token must never be
 *   sent to a third party.
 * - A sign-in that was started survives only while the process lives; if the system killed the app in
 *   the browser, the reader just starts again.
 */
@Singleton
class OidcAuthFlow @Inject constructor(
    @Named(TokenRefreshAuthenticator.REFRESH_CLIENT) private val client: OkHttpClient,
    private val json: Json,
    private val flags: FeatureFlags,
) : OidcSignInClient {

    private class Secrets(val codeVerifier: String, val tokenEndpoint: String)

    private val secrets = ConcurrentHashMap<String, Secrets>()
    private val random = SecureRandom()

    override suspend fun begin(provider: OidcProviderInfo): OidcPending = withContext(Dispatchers.IO) {
        val discovery = fetchJson(Request.Builder().url(provider.issuer.trimEnd('/') + "/.well-known/openid-configuration").build())
        val issuer = discovery.string("issuer")
        val authorization = discovery.string("authorization_endpoint")
        val token = discovery.string("token_endpoint")
        if (issuer?.trimEnd('/') != provider.issuer.trimEnd('/') || authorization == null || token == null) {
            throw VaraghException.Server(code = 0)
        }
        require(flags.oidcRedirectUri.isNotBlank()) { "OIDC redirect URI is not configured" }
        val state = randomString(24)
        val nonce = randomString(24)
        val verifier = randomString(48)
        val url = Uri.parse(authorization).buildUpon()
            .appendQueryParameter("response_type", "code")
            .appendQueryParameter("client_id", provider.clientId)
            .appendQueryParameter("redirect_uri", flags.oidcRedirectUri)
            .appendQueryParameter("scope", provider.scopes.joinToString(" "))
            .appendQueryParameter("state", state)
            .appendQueryParameter("nonce", nonce)
            .appendQueryParameter("code_challenge", challenge(verifier))
            .appendQueryParameter("code_challenge_method", "S256")
            .build().toString()
        secrets[state] = Secrets(verifier, token)
        OidcPending(provider, url, state, nonce)
    }

    override suspend fun finish(pending: OidcPending, redirectUri: String): String = withContext(Dispatchers.IO) {
        val secret = secrets.remove(pending.state) ?: throw VaraghException.Unauthorized()
        val redirect = Uri.parse(redirectUri)
        if (redirect.getQueryParameter("state") != pending.state) throw VaraghException.Unauthorized()
        val code = redirect.getQueryParameter("code")
        if (code.isNullOrBlank() || redirect.getQueryParameter("error") != null) throw VaraghException.Unauthorized()
        val form = FormBody.Builder()
            .add("grant_type", "authorization_code")
            .add("code", code)
            .add("redirect_uri", flags.oidcRedirectUri)
            .add("client_id", pending.provider.clientId)
            .add("code_verifier", secret.codeVerifier)
            .build()
        val response = fetchJson(Request.Builder().url(secret.tokenEndpoint).post(form).build())
        response.string("id_token") ?: throw VaraghException.Unauthorized()
    }

    private fun fetchJson(request: Request): JsonObject = try {
        client.newCall(request).execute().use { response ->
            val body = response.body.string()
            if (!response.isSuccessful) {
                throw if (response.code in 400..499) VaraghException.Unauthorized() else VaraghException.Server(response.code)
            }
            json.parseToJsonElement(body).jsonObject
        }
    } catch (e: IOException) {
        throw VaraghException.Network(e)
    }

    private fun JsonObject.string(key: String): String? = this[key]?.jsonPrimitive?.contentOrNull

    private fun randomString(bytes: Int): String {
        val raw = ByteArray(bytes).also(random::nextBytes)
        return Base64.encodeToString(raw, Base64.URL_SAFE or Base64.NO_PADDING or Base64.NO_WRAP)
    }

    private fun challenge(verifier: String): String {
        val digest = MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray(Charsets.US_ASCII))
        return Base64.encodeToString(digest, Base64.URL_SAFE or Base64.NO_PADDING or Base64.NO_WRAP)
    }
}
