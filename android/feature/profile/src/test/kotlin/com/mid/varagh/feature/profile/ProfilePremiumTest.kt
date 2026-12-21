package com.mid.varagh.feature.profile

import android.graphics.Bitmap
import androidx.compose.material3.SnackbarHostState
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.Money
import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumPlan
import com.mid.varagh.core.model.PremiumSource
import com.mid.varagh.core.model.PremiumStatus
import com.mid.varagh.core.model.ReadingStats
import com.mid.varagh.core.model.UserProfile
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/**
 * A gold member's profile card itself turns gold (ring, pill, membership at its foot); others get a gold button only
 * where the offer is open, and the sheet pays by card or in crypto. With `-Pvaragh.writeScreenshots` it also saves
 * how both look to docs/screenshots/.
 */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class ProfilePremiumTest {

    @get:Rule
    val rule = createComposeRule()

    private val now = 1_790_000_000_000L
    private val day = 86_400_000L
    private val release = FeatureFlags(useRemoteBackend = true, apiBaseUrl = "https://x/", isDebugBuild = false)
    private val debug = release.copy(isDebugBuild = true)

    private val state = ProfileUiState(
        auth = AuthState.SignedIn("u1", "sara"),
        loading = false,
        profile = UserProfile(1, "سارا", "", "کتاب، چای و باران", null, false, null, null),
        stats = ReadingStats(12, 4, 3_480, 5_200, 9, emptyList()),
    )

    private val member = PremiumOffer(PremiumStatus(active = true, since = now - 40 * day, endsAt = now + 22 * day + 3_600_000, source = PremiumSource.PURCHASE))
    private val monthly = PremiumPlan("m", "یک‌ماهه", 30, Money(2_500_000, "IRR"), Money(299, "USD"))
    private val yearly = PremiumPlan("y", "یک‌ساله", 365, Money(20_000_000, "IRR"))

    private fun show(premium: PremiumOffer?, flags: FeatureFlags = release, onOpenGold: () -> Unit = {}) {
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                ProfileScreen(
                    state = state, premium = premium, flags = flags, snackbarHostState = SnackbarHostState(),
                    onPickAvatar = {}, onSaveProfile = { _, _, _ -> }, onSignIn = {}, onOpenGold = onOpenGold, now = now, animatePremium = false,
                )
            } }
        }
    }

    private fun showSheet(offer: PremiumOffer, onBuy: (PremiumPlan, PaymentMethod) -> Unit = { _, _ -> }) {
        rule.setContent {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme {
                GoldPurchaseSheet(offer, busy = false, onBuy = onBuy, onDismiss = {})
            } }
        }
    }

    @Test
    fun aMembersProfileCardTurnsGold() {
        show(member)
        rule.onNodeWithTag("gold_profile_card").assertExists()
        rule.onNodeWithTag("gold_avatar_ring").assertExists()
        rule.onNodeWithTag("gold_pill").assertExists()
        rule.onNodeWithTag("gold_membership").assertExists()
        rule.onNodeWithText("۲۳ روز مانده").assertExists()
        rule.onNodeWithTag("gold_join").assertDoesNotExist()
    }

    @Test
    fun aLifetimeMemberHasNoEnd() {
        show(PremiumOffer(PremiumStatus(active = true, lifetime = true, since = now - day, source = PremiumSource.ADMIN)))
        rule.onNodeWithText("همیشگی").assertExists()
    }

    @Test
    fun releasedBuildsOfferGoldToo() {
        var opened = 0
        show(PremiumOffer(PremiumStatus.None)) { opened++ }
        rule.onNodeWithTag("gold_profile_card").assertDoesNotExist()
        rule.onNodeWithTag("gold_join").performClick()
        assertEquals(1, opened)
    }

    @Test
    fun aDebugBuildOpensTheGoldSheet() {
        var opened = 0
        show(PremiumOffer(PremiumStatus.None), debug) { opened++ }
        rule.onNodeWithTag("gold_join").performClick()
        assertEquals(1, opened)
    }

    @Test
    fun aMemberWhoRenewsInTimeSeesThePriceTheyWillPay() {
        val kept = monthly.copy(price = Money(990_000, "IRR"), regularPrice = Money(1_490_000, "IRR"), priceUsd = null)
        val bought = mutableListOf<String>()
        showSheet(PremiumOffer(PremiumStatus.None, listOf(kept, yearly.copy(recommended = true)), setOf(PaymentMethod.CARD))) { p, _ -> bought += p.id }
        // the yearly plan is the default; the monthly one shows the kept price and today's, crossed out
        rule.onNodeWithText("پرداخت با کارت بانکی · ۲٬۰۰۰٬۰۰۰ تومان").assertExists()
        rule.onNodeWithTag("gold_plan_m").performClick()
        rule.onNodeWithTag("gold_kept_m", useUnmergedTree = true).assertExists()
        rule.onNodeWithText("۱۴۹٬۰۰۰ تومان", useUnmergedTree = true).assertExists()
        rule.onNodeWithText("پرداخت با کارت بانکی · ۹۹٬۰۰۰ تومان").performClick()
        rule.onNodeWithTag("gold_kept_y", useUnmergedTree = true).assertDoesNotExist()
        assertEquals(listOf("m"), bought)
    }

    @Test
    fun theSheetPaysByCardOrInCrypto() {
        val bought = mutableListOf<Pair<String, PaymentMethod>>()
        showSheet(PremiumOffer(PremiumStatus.None, listOf(monthly, yearly), setOf(PaymentMethod.CARD, PaymentMethod.CRYPTO))) { p, m -> bought += p.id to m }
        rule.onNodeWithText("پرداخت با ارز دیجیتال · ۲٫۹۹ دلار").performClick()
        rule.onNodeWithTag("gold_pay_card").performClick()
        // the yearly plan has no dollar price: card only
        rule.onNodeWithTag("gold_plan_y").performClick()
        rule.onNodeWithText("پرداخت با کارت بانکی · ۲٬۰۰۰٬۰۰۰ تومان").performClick()
        rule.onNodeWithTag("gold_pay_crypto").assertDoesNotExist()
        assertEquals(listOf("m" to PaymentMethod.CRYPTO, "m" to PaymentMethod.CARD, "y" to PaymentMethod.CARD), bought)
    }

    @Test
    fun theSheetSaysSoonWhileNothingIsOnSale() {
        showSheet(PremiumOffer(PremiumStatus.None, listOf(monthly), emptySet()))
        rule.onNodeWithTag("gold_soon").assertExists()
        rule.onNodeWithTag("gold_pay_card").assertDoesNotExist()
    }

    @Test
    fun writeScreenshots() {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        show(member)
        rule.waitForIdle()
        rule.mainClock.advanceTimeBy(2_000)
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "profile-gold.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }
}
