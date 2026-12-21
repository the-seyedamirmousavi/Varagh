package com.mid.varagh.feature.social

import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.AppConfig
import com.mid.varagh.core.model.BookMeta
import com.mid.varagh.core.model.FeedItem
import com.mid.varagh.core.model.FeedItemType
import com.mid.varagh.core.model.LoginMethods
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.model.PublicReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import java.io.IOException

@RunWith(AndroidJUnit4::class)
@Config(qualifiers = "fa")
class SocialScreensTest {

    @get:Rule
    val rule = createComposeRule()

    private var retries = 0
    private var signIns = 0
    private var submitted: Triple<String, String, String>? = null

    private fun feed(state: FeedUiState) = rule.setContent {
        VaraghTheme { FeedScreen(state, {}, {}, { signIns++ }, { retries++ }, {}) }
    }

    @Test
    fun profileHidesGoldPurchaseWhileMembershipIsActive() {
        val now = System.currentTimeMillis()
        val goldUntil = mutableStateOf<Long?>(now + 60_000)
        rule.setContent {
            VaraghTheme { OwnProfileActions(goldUntil.value, onEditProfile = {}, onOpenGold = {}) }
        }
        rule.onNodeWithTag("gold_join").assertDoesNotExist()
        rule.onNodeWithText("ویرایش پروفایل").assertExists()
        rule.runOnIdle { goldUntil.value = now - 60_000 }
        rule.onNodeWithTag("gold_join").assertExists()
    }

    @Test
    fun signedOut_feedAsksToSignIn() {
        feed(FeedUiState(loading = false, signedIn = false))
        rule.onNodeWithTag("feed_sign_in").assertExists()
        rule.onNodeWithText("ورود").performClick()
        assertEquals(1, signIns)
    }

    @Test
    fun noServer_showsOfflineStateWithRetry() {
        feed(FeedUiState(loading = false, error = VaraghException.Network(IOException())))
        rule.onNodeWithText("اتصال برقرار نشد").assertExists()
        rule.onNodeWithText("به اینترنت یا سرور دسترسی نیست. اتصال را بررسی کنید و دوباره امتحان کنید.").assertExists()
        rule.onNodeWithText("تلاش دوباره").performClick()
        assertEquals(1, retries)
    }

    @Test
    fun feedItemsRender() {
        val reader = PublicReader("r1", "sara", "سارا", "", null, null, 3, false)
        feed(
            FeedUiState(
                loading = false,
                items = listOf(FeedItem("f1", reader, BookMeta("b1", "بوف کور", "هدایت", 120, null), FeedItemType.FINISHED, null, 0)),
            ),
        )
        rule.onNodeWithTag("feed_list").assertExists()
        rule.onNodeWithText("بوف کور").assertExists()
        rule.onNodeWithText("سارا این کتاب را تمام کرد").assertExists()
    }

    @Test
    fun login_isEnabledOnlyForValidInput_andShowsServerMessages() {
        rule.setContent {
            VaraghTheme {
                LoginScreen(
                    state = LoginUiState(error = VaraghException.Rejected(409, "این ایمیل قبلاً ثبت شده است")),
                    onBack = {},
                    onModeChange = {},
                    onSubmit = { e, p, u -> submitted = Triple(e, p, u) },
                )
            }
        }
        rule.onNodeWithText("این ایمیل قبلاً ثبت شده است").assertExists()
        rule.onNodeWithTag("login_submit").assertIsNotEnabled()
        rule.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag("login_email"))).performScrollTo().performTextInput("reader@example.com")
        rule.onNodeWithTag("login_password").performScrollTo().performTextInput("short")
        rule.onNodeWithTag("login_submit").assertIsNotEnabled()
        rule.onNodeWithTag("login_password").performScrollTo().performTextInput("-but-long-now")
        rule.onNodeWithTag("login_submit").performScrollTo().assertIsEnabled().performClick()
        assertEquals("reader@example.com", submitted?.first)
    }

    private val phoneConfig = AppConfig(
        loginMethods = LoginMethods(password = true, phone = true, oidc = true),
        oidcProviders = listOf(OidcProviderInfo("google", "Google", "https://accounts.google.com", "client-1")),
    )

    @Test
    fun login_phoneStep_sendsTheCode_andOffersEmailAndProviders() {
        var requested: String? = null
        var method: LoginMethod? = null
        var provider: String? = null
        rule.setContent {
            VaraghTheme {
                LoginScreen(
                    state = LoginUiState(config = phoneConfig, method = LoginMethod.PHONE),
                    onBack = {}, onModeChange = {}, onSubmit = { _, _, _ -> },
                    onMethodChange = { method = it }, onRequestCode = { requested = it }, onProviderSignIn = { provider = it.id },
                    onGoogle = { provider = "google-native" },
                )
            }
        }
        rule.onNodeWithTag("login_send_code").assertIsNotEnabled()
        rule.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag("login_phone"))).performScrollTo().performTextInput("09123456789")
        rule.onNodeWithTag("login_send_code").performScrollTo().assertIsEnabled().performClick()
        assertEquals("09123456789", requested)
        rule.onNodeWithTag("login_switch_method").performScrollTo().performClick()
        assertEquals(LoginMethod.EMAIL, method)
        // Google: the native "Continue with Google" button, not a browser provider button
        rule.onNodeWithTag("login_provider_google").assertDoesNotExist()
        rule.onNodeWithTag("login_google").performScrollTo().performClick()
        assertEquals("google-native", provider)
    }

    @Test
    fun login_codeStep_verifiesTheCode_andResendWaitsForTheCountdown() {
        var verified: String? = null
        var resent: String? = null
        var changed = 0
        val state = mutableStateOf(LoginUiState(config = phoneConfig, method = LoginMethod.PHONE, phoneStep = PhoneStep.ENTER_CODE, phone = "09123456789", resendIn = 42))
        rule.setContent {
            VaraghTheme {
                LoginScreen(
                    state = state.value, onBack = {}, onModeChange = {}, onSubmit = { _, _, _ -> },
                    onRequestCode = { resent = it }, onVerifyCode = { verified = it }, onChangeNumber = { changed++ },
                )
            }
        }
        rule.onNodeWithTag("login_code_sent").assertExists()
        rule.onNodeWithTag("login_verify").assertIsNotEnabled()
        rule.onNodeWithTag("login_resend").assertIsNotEnabled()
        rule.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag("login_code"))).performScrollTo().performTextInput("123456")
        rule.onNodeWithTag("login_verify").performScrollTo().assertIsEnabled().performClick()
        assertEquals("123456", verified)
        state.value = state.value.copy(resendIn = 0)
        rule.onNodeWithTag("login_resend").performScrollTo().assertIsEnabled().performClick()
        assertEquals("09123456789", resent)
        rule.onNodeWithTag("login_change_number").performScrollTo().performClick()
        assertEquals(1, changed)
    }

    @Test
    fun login_explainsPhoneErrorsInPersian() {
        rule.setContent {
            VaraghTheme {
                LoginScreen(
                    state = LoginUiState(
                        config = phoneConfig, method = LoginMethod.PHONE, phoneStep = PhoneStep.ENTER_CODE, phone = "0912",
                        error = VaraghException.Rejected(401, "The code is wrong or has expired", "INVALID_CODE"),
                    ),
                    onBack = {}, onModeChange = {}, onSubmit = { _, _, _ -> },
                )
            }
        }
        rule.onNodeWithText("کد اشتباه است یا منقضی شده.").assertExists()
    }

    @Test
    fun loginValidation() {
        assertTrue(LoginViewModel.isValid(false, "a@b.co", "12345678", ""))
        assertFalse(LoginViewModel.isValid(false, "not-an-email", "12345678", ""))
        assertFalse(LoginViewModel.isValid(true, "a@b.co", "12345678", "AB"))
        assertTrue(LoginViewModel.isValidPhone("۰۹۱۲ ۳۴۵ ۶۷۸۹"))
        assertTrue(LoginViewModel.isValidPhone("+98 912 345 6789"))
        assertFalse(LoginViewModel.isValidPhone("12345"))
        assertEquals("09123456789", LoginViewModel.normalizeDigits("۰۹۱۲۳۴۵۶۷۸۹"))
        assertTrue(LoginViewModel.isValid(true, "a@b.co", "12345678", "amir.m_1"))
    }
}
