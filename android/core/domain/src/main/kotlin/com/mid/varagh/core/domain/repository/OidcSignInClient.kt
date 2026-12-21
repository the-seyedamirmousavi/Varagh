package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.OidcProviderInfo

/** A sign-in that was started in the browser and waits for the provider to send the reader back. */
data class OidcPending(
    val provider: OidcProviderInfo,
    /** Where to send the reader: the provider's authorization page. */
    val authorizationUrl: String,
    val state: String,
    /** Sent to the server with the ID token; the token must contain the same value. */
    val nonce: String,
)

/**
 * The reader's side of OpenID Connect: authorization code flow with PKCE against a provider, using the
 * system browser. It produces an ID token that the server then verifies on its own ([AuthRepository.signInWithIdToken]);
 * nothing here is trusted by the server.
 */
interface OidcSignInClient {
    /** Reads the provider's discovery document and builds the authorization URL. */
    suspend fun begin(provider: OidcProviderInfo): OidcPending

    /**
     * Completes the flow with the URI the provider redirected to. Returns the ID token.
     * @throws com.mid.varagh.core.domain.VaraghException.Unauthorized if the reader cancelled, the state does not match or the exchange failed
     */
    suspend fun finish(pending: OidcPending, redirectUri: String): String
}
