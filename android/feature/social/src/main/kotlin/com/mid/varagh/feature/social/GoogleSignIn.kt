package com.mid.varagh.feature.social

import android.content.Context
import androidx.credentials.CredentialManager
import androidx.credentials.CustomCredential
import androidx.credentials.GetCredentialRequest
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption
import com.google.android.libraries.identity.googleid.GoogleIdTokenCredential
import com.mid.varagh.core.model.OidcProviderInfo

/** What the Google sign-in sheet needs: our server's client id at Google and a fresh nonce for this attempt. */
data class GoogleSignInRequest(val provider: OidcProviderInfo, val nonce: String)

/**
 * Google's sign-in sheet did not give a token. [noAccount]: no Google account on the phone (or Google cannot be reached);
 * otherwise Google refused, most often because this build's package name and signing key (SHA-1) are not registered
 * as an Android client of the server's Google project.
 */
class GoogleSignInFailed(val noAccount: Boolean, val type: String, cause: Throwable) : Exception("Google sign-in failed: $type", cause)

/** The ID token from a Google sign-in; null when the reader closed the sheet. Errors are thrown. */
internal suspend fun requestGoogleIdToken(context: Context, request: GoogleSignInRequest): String? {
    val option = GetSignInWithGoogleOption.Builder(request.provider.clientId).setNonce(request.nonce).build()
    return try {
        val result = CredentialManager.create(context).getCredential(context, GetCredentialRequest(listOf(option)))
        val credential = result.credential
        if (credential is CustomCredential && credential.type == GoogleIdTokenCredential.TYPE_GOOGLE_ID_TOKEN_CREDENTIAL) {
            GoogleIdTokenCredential.createFrom(credential.data).idToken
        } else {
            null
        }
    } catch (e: GetCredentialCancellationException) {
        // Google reports an unregistered app (package name + SHA-1) as a "cancellation" with "[16] Account reauth failed"
        android.util.Log.w("VaraghGoogle", "Google sign-in closed: ${e.errorMessage}")
        if (e.errorMessage?.contains("[16]") == true) throw GoogleSignInFailed(noAccount = false, type = "UNREGISTERED_APP", cause = e)
        null
    } catch (e: GetCredentialException) {
        android.util.Log.w("VaraghGoogle", "Google sign-in failed: ${e.type}: ${e.errorMessage}", e)
        throw GoogleSignInFailed(noAccount = e is NoCredentialException, type = e.type, cause = e)
    }
}

/** Google's provider among the server's: its issuer is accounts.google.com. */
internal fun OidcProviderInfo.isGoogle(): Boolean = issuer.trimEnd('/').endsWith("accounts.google.com")
