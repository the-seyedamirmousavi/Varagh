package com.mid.varagh.feature.profile

import android.graphics.Bitmap
import androidx.compose.material3.SnackbarHostState
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.ReadingStats
import com.mid.varagh.core.model.UserProfile
import com.mid.varagh.feature.profile.setup.ProfileSetupScreen
import com.mid.varagh.feature.profile.setup.SetupStep
import com.mid.varagh.feature.profile.setup.SetupUiState
import com.mid.varagh.feature.profile.setup.profileCompleteness
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/** The first-run guide that completes a profile, and the profile's completeness card. Screenshots with -Pvaragh.writeScreenshots. */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class ProfileSetupTest {

    @get:Rule
    val rule = createComposeRule()

    private fun shot(name: String) {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        rule.waitForIdle()
        File(dir, "$name.png").outputStream().use { rule.onRoot().captureToImage().asAndroidBitmap().compress(Bitmap.CompressFormat.PNG, 100, it) }
    }

    @Test
    fun theGuideWalksThroughNameBioAndRole() {
        var state by mutableStateOf(SetupUiState(loaded = true))
        var creator = 0
        var skipped = 0
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                ProfileSetupScreen(
                    state = state, onPickAvatar = {}, onName = { state = state.copy(name = it) }, onUsername = { state = state.copy(username = it) },
                    onBio = { state = state.copy(bio = it) },
                    onNext = { state = state.copy(step = SetupStep.entries[(state.step.ordinal + 1).coerceAtMost(2)]) },
                    onBack = {}, onSkip = { skipped++ }, onCreator = { creator++ },
                )
            } }
        }
        rule.onNodeWithText("به ورق خوش آمدی 👋").assertExists()
        rule.onNodeWithTag("setup_name").performTextInput("سارا")
        shot("profile-setup-hello")
        rule.onNodeWithTag("setup_next").performClick()
        rule.onNodeWithTag("setup_bio").performTextInput("عاشق رمان‌های کلاسیک")
        shot("profile-setup-about")
        rule.onNodeWithTag("setup_next").performClick()
        rule.onNodeWithTag("setup_next").assertDoesNotExist()
        shot("profile-setup-role")
        rule.onNodeWithTag("setup_creator").performClick()
        assertEquals(1, creator)
        assertEquals(listOf("سارا", "عاشق رمان‌های کلاسیک"), listOf(state.name, state.bio))
        rule.onNodeWithTag("setup_skip").performClick()
        assertEquals(1, skipped)
    }

    @Test
    fun anIncompleteProfileShowsWhatIsMissing() {
        val profile = UserProfile(1, "سارا", "", "", null, false, null, null)
        assertEquals(25, profileCompleteness(profile))
        var opened = 0
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                ProfileScreen(
                    state = ProfileUiState(loading = false, profile = profile, stats = ReadingStats(0, 0, 0, 0, 0, emptyList()), auth = AuthState.SignedIn("u1", "sara")), premium = null,
                    flags = FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false), snackbarHostState = SnackbarHostState(),
                    onPickAvatar = {}, onSaveProfile = { _, _, _ -> }, onSignIn = {},
                    onCompleteProfile = { opened++ }, animatePremium = false,
                )
            } }
        }
        rule.onNodeWithText("پروفایلت ۲۵٪ کامل است").assertExists()
        rule.onNodeWithText("عکس · نام کاربری · چند کلمه دربارهٔ تو").assertExists()
        rule.onNodeWithTag("profile_completeness").performClick()
        assertEquals(1, opened)
    }

    @Test
    fun aGuestIsOnlyAskedToSignIn() {
        // Whatever is stored on the phone, a reader without an account has no name, username, photo or bio to show or edit.
        val profile = UserProfile(1, "سارا", "sara", "عاشق رمان", null, false, null, null)
        var signIn = 0
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                ProfileScreen(
                    state = ProfileUiState(loading = false, profile = profile, stats = ReadingStats(0, 0, 0, 0, 0, emptyList()), auth = AuthState.SignedOut), premium = null,
                    flags = FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false), snackbarHostState = SnackbarHostState(),
                    onPickAvatar = {}, onSaveProfile = { _, _, _ -> },
                    onSignIn = { signIn++ }, animatePremium = false,
                )
            } }
        }
        rule.onNodeWithTag("profile_guest").assertExists()
        rule.onNodeWithText("کاربر میهمان").assertExists()
        rule.onNodeWithText("سارا").assertDoesNotExist()
        rule.onNodeWithText("@sara").assertDoesNotExist()
        rule.onNodeWithText("عاشق رمان").assertDoesNotExist()
        listOf("edit_profile", "pick_avatar", "profile_completeness", "public_switch").forEach { rule.onNodeWithTag(it).assertDoesNotExist() }
        rule.onNodeWithTag("profile_guest_signin").performClick()
        assertEquals(1, signIn)
    }
}
