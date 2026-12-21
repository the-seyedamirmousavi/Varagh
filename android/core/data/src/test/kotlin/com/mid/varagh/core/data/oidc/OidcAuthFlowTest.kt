package com.mid.varagh.core.data.oidc

import android.net.Uri
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.network.di.NetworkModule
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.OkHttpClient
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import java.security.MessageDigest
import java.util.concurrent.CopyOnWriteArrayList

@RunWith(RobolectricTestRunner::class)
class OidcAuthFlowTest {

    private val server = MockWebServer()
    private val tokenRequests = CopyOnWriteArrayList<String>()
    private lateinit var provider: OidcProviderInfo
    private lateinit var flow: OidcAuthFlow

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val base = "http://${server.hostName}:${server.port}"
                return when (request.url.encodedPath) {
                    "/.well-known/openid-configuration" -> MockResponse.Builder().code(200)
                        .body("""{"issuer":"$base","authorization_endpoint":"$base/authorize","token_endpoint":"$base/token"}""").build()
                    "/token" -> {
                        tokenRequests += request.body!!.utf8()
                        MockResponse.Builder().code(200).body("""{"id_token":"the.id.token","access_token":"ignored"}""").build()
                    }
                    else -> MockResponse.Builder().code(404).build()
                }
            }
        }
        server.start()
        provider = OidcProviderInfo(id = "idp", name = "Test", issuer = "http://${server.hostName}:${server.port}", clientId = "app-client")
        flow = OidcAuthFlow(
            OkHttpClient(),
            NetworkModule.provideJson(),
            FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = true, oidcRedirectUri = "com.mid.varagh.oidc:/oauth2redirect"),
        )
    }

    @After
    fun tearDown() = server.close()

    @Test
    fun theAuthorizationUrlCarriesPkceStateAndNonce() = runBlocking {
        val pending = flow.begin(provider)
        val url = Uri.parse(pending.authorizationUrl)
        assertEquals("/authorize", url.path)
        assertEquals("code", url.getQueryParameter("response_type"))
        assertEquals("app-client", url.getQueryParameter("client_id"))
        assertEquals("com.mid.varagh.oidc:/oauth2redirect", url.getQueryParameter("redirect_uri"))
        assertEquals("openid email profile", url.getQueryParameter("scope"))
        assertEquals("S256", url.getQueryParameter("code_challenge_method"))
        assertEquals(pending.state, url.getQueryParameter("state"))
        assertEquals(pending.nonce, url.getQueryParameter("nonce"))
        assertNotEquals(pending.state, pending.nonce)
        assertTrue(url.getQueryParameter("code_challenge")!!.length >= 43)
    }

    @Test
    fun finishingExchangesTheCodeWithTheVerifierThatMatchesTheChallenge() = runBlocking {
        val pending = flow.begin(provider)
        val challenge = Uri.parse(pending.authorizationUrl).getQueryParameter("code_challenge")!!

        val idToken = flow.finish(pending, "com.mid.varagh.oidc:/oauth2redirect?code=abc123&state=${pending.state}")

        assertEquals("the.id.token", idToken)
        val form = Uri.parse("http://x/?" + tokenRequests.single())
        assertEquals("authorization_code", form.getQueryParameter("grant_type"))
        assertEquals("abc123", form.getQueryParameter("code"))
        assertEquals("app-client", form.getQueryParameter("client_id"))
        val verifier = form.getQueryParameter("code_verifier")!!
        val expected = android.util.Base64.encodeToString(
            MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray(Charsets.US_ASCII)),
            android.util.Base64.URL_SAFE or android.util.Base64.NO_PADDING or android.util.Base64.NO_WRAP,
        )
        assertEquals(challenge, expected)
    }

    @Test
    fun aRedirectWithTheWrongStateOrAnErrorIsRejectedAndNothingIsSent() = runBlocking {
        val pending = flow.begin(provider)
        try {
            flow.finish(pending, "com.mid.varagh.oidc:/oauth2redirect?code=abc&state=forged")
            fail("a forged state must be rejected")
        } catch (e: VaraghException.Unauthorized) {
            assertNotNull(e)
        }
        assertTrue(tokenRequests.isEmpty())

        val second = flow.begin(provider)
        try {
            flow.finish(second, "com.mid.varagh.oidc:/oauth2redirect?error=access_denied&state=${second.state}")
            fail("a denied sign-in must be rejected")
        } catch (e: VaraghException.Unauthorized) {
            assertNotNull(e)
        }
    }

    @Test
    fun aStateCanOnlyBeUsedOnce() = runBlocking {
        val pending = flow.begin(provider)
        flow.finish(pending, "com.mid.varagh.oidc:/oauth2redirect?code=abc&state=${pending.state}")
        try {
            flow.finish(pending, "com.mid.varagh.oidc:/oauth2redirect?code=abc&state=${pending.state}")
            fail("replaying a redirect must be rejected")
        } catch (e: VaraghException.Unauthorized) {
            assertEquals(1, tokenRequests.size)
        }
    }

    @Test
    fun aProviderWhoseDiscoveryNamesAnotherIssuerIsRefused() = runBlocking {
        try {
            flow.begin(provider.copy(issuer = provider.issuer + "/other"))
            fail("an issuer mismatch must be refused")
        } catch (e: VaraghException) {
            assertNotNull(e)
        }
    }
}
