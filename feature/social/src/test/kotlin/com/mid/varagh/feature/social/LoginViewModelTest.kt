package com.mid.varagh.feature.social

import app.cash.turbine.test
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.OidcPending
import com.mid.varagh.core.domain.repository.OidcSignInClient
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AppConfig
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.LoginMethods
import com.mid.varagh.core.model.OidcProviderInfo
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class LoginViewModelTest {

    private val dispatcher = StandardTestDispatcher()

    private class FakeAuth : AuthRepository {
        override val authState: Flow<AuthState> = flowOf(AuthState.SignedOut)
        val requested = mutableListOf<String>()
        val verified = mutableListOf<Pair<String, String>>()
        val idTokens = mutableListOf<Triple<String, String, String?>>()
        var requestError: Throwable? = null
        var verifyError: Throwable? = null

        override suspend fun login(email: String, password: String) = Unit
        override suspend fun register(username: String, email: String, password: String) = Unit
        override suspend fun logout() = Unit
        override suspend fun requestPhoneCode(phone: String) {
            requestError?.let { throw it }
            requested += phone
        }

        override suspend fun verifyPhoneCode(phone: String, code: String) {
            verifyError?.let { throw it }
            verified += phone to code
        }

        override suspend fun signInWithIdToken(provider: String, idToken: String, nonce: String?) {
            idTokens += Triple(provider, idToken, nonce)
        }
    }

    private class FakeConfig(initial: AppConfig) : AppConfigRepository {
        val state = MutableStateFlow(initial)
        override val config: Flow<AppConfig> = state
        var refreshes = 0
        override suspend fun refresh() {
            refreshes++
        }
    }

    private class FakeOidc : OidcSignInClient {
        var finished: Pair<OidcPending, String>? = null
        override suspend fun begin(provider: OidcProviderInfo) =
            OidcPending(provider, "https://idp.example/authorize?x=1", state = "st", nonce = "no")

        override suspend fun finish(pending: OidcPending, redirectUri: String): String {
            finished = pending to redirectUri
            return "id-token"
        }
    }

    private class RecordingAnalytics : Analytics {
        val events = mutableListOf<Pair<String, Map<String, Any?>>>()
        override val enabled = flowOf(true)
        override fun track(name: String, screen: String?, props: Map<String, Any?>) {
            events += name to props
        }

        override fun onAppLaunch() = Unit
        override suspend fun flush() = Unit
        override suspend fun setEnabled(enabled: Boolean) = Unit
    }

    private val auth = FakeAuth()
    private val oidc = FakeOidc()
    private val analytics = RecordingAnalytics()
    private val google = OidcProviderInfo("google", "Google", "https://accounts.google.com", "client-1")

    @Before
    fun setUp() = Dispatchers.setMain(dispatcher)

    @After
    fun tearDown() = Dispatchers.resetMain()

    private fun viewModel(config: AppConfig) = LoginViewModel(auth, FakeConfig(config), oidc, analytics)

    private val phoneAndEmail = AppConfig(loginMethods = LoginMethods(password = true, phone = true, oidc = false))

    @Test
    fun phoneComesFirstWhenTheServerOffersIt_andEmailOtherwise() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        assertEquals(LoginMethod.PHONE, vm.state.value.method)

        val emailOnly = viewModel(AppConfig())
        advanceUntilIdle()
        assertEquals(LoginMethod.EMAIL, emailOnly.state.value.method)
    }

    @Test
    fun theReadersOwnChoiceSticks() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        vm.selectMethod(LoginMethod.EMAIL)
        assertEquals(LoginMethod.EMAIL, vm.state.value.method)
    }

    @Test
    fun requestingACodeMovesToTheCodeStepAndStartsTheResendCountdown() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        vm.requestCode("۰۹۱۲ ۳۴۵ ۶۷۸۹") // Persian digits and spaces, as typed
        advanceTimeBy(10)
        assertEquals(PhoneStep.ENTER_CODE, vm.state.value.phoneStep)
        assertEquals(listOf("09123456789"), auth.requested.map { it.replace(" ", "") })
        assertEquals(LoginViewModel.RESEND_SECONDS, vm.state.value.resendIn)
        advanceTimeBy(5_000)
        assertTrue(vm.state.value.resendIn < LoginViewModel.RESEND_SECONDS)
        vm.changeNumber()
        assertEquals(PhoneStep.ENTER_PHONE, vm.state.value.phoneStep)
        assertEquals(0, vm.state.value.resendIn)
    }

    @Test
    fun anInvalidNumberIsNotSent() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        vm.requestCode("12345")
        advanceUntilIdle()
        assertTrue(auth.requested.isEmpty())
        assertEquals(PhoneStep.ENTER_PHONE, vm.state.value.phoneStep)
    }

    @Test
    fun aCorrectCodeSignsInAndIsReported() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        vm.requestCode("09123456789")
        advanceTimeBy(10)
        vm.verifyCode("۱۲۳۴۵۶")
        advanceTimeBy(10)
        assertEquals(listOf("09123456789" to "123456"), auth.verified)
        assertTrue(vm.state.value.done)
        val event = analytics.events.last { it.first == AnalyticsEvents.LOGIN_SUCCEEDED }
        assertEquals("phone", event.second["method"])
    }

    @Test
    fun aWrongCodeShowsTheServersAnswerAndStaysOnTheCodeStep() = runTest(dispatcher) {
        auth.verifyError = VaraghException.Rejected(401, "wrong", "INVALID_CODE")
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        vm.requestCode("09123456789")
        advanceTimeBy(10)
        vm.verifyCode("000000")
        advanceTimeBy(10)
        assertFalse(vm.state.value.done)
        assertEquals(PhoneStep.ENTER_CODE, vm.state.value.phoneStep)
        assertEquals("INVALID_CODE", (vm.state.value.error as VaraghException.Rejected).errorCode)
        assertTrue(analytics.events.any { it.first == AnalyticsEvents.LOGIN_FAILED })
    }

    @Test
    fun openIdConnect_opensTheBrowser_thenSignsInWithTheTokenWhenTheRedirectArrives() = runTest(dispatcher) {
        val config = AppConfig(loginMethods = LoginMethods(password = true, phone = false, oidc = true), oidcProviders = listOf(google))
        val vm = viewModel(config)
        advanceUntilIdle()
        vm.eventFlow.test {
            vm.signInWithProvider(google)
            advanceUntilIdle()
            assertEquals(LoginEvent.OpenBrowser("https://idp.example/authorize?x=1"), awaitItem())
            OidcRedirects.deliver("com.mid.varagh.oidc:/oauth2redirect?code=c&state=st")
            advanceUntilIdle()
            assertEquals(listOf(Triple("google", "id-token", "no")), auth.idTokens)
            assertTrue(vm.state.value.done)
            assertNull(vm.state.value.providerInProgress)
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun aRedirectNobodyWaitsForIsIgnored() = runTest(dispatcher) {
        val vm = viewModel(phoneAndEmail)
        advanceUntilIdle()
        OidcRedirects.deliver("com.mid.varagh.oidc:/oauth2redirect?code=c&state=unknown")
        advanceUntilIdle()
        assertTrue(auth.idTokens.isEmpty())
        assertFalse(vm.state.value.done)
    }

    @Test
    fun configIsRefreshedFromTheServerWhenTheScreenOpens() = runTest(dispatcher) {
        val config = FakeConfig(AppConfig())
        LoginViewModel(auth, config, oidc, analytics)
        advanceUntilIdle()
        assertEquals(1, config.refreshes)
    }
}
