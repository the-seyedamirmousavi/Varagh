package com.mid.varagh.feature.voices

import android.graphics.Bitmap
import androidx.compose.material3.SnackbarHostState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.foundation.layout.padding
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.LayoutDirection
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.BusinessCard
import com.mid.varagh.core.model.BusinessKind
import com.mid.varagh.core.model.BusinessProfile
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.model.ExplorePage
import com.mid.varagh.core.model.ReferralState
import com.mid.varagh.core.model.SuggestedCreator
import com.mid.varagh.core.model.VoiceAccess
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.model.VoiceChapter
import com.mid.varagh.core.model.VoiceComment
import com.mid.varagh.core.model.VoiceCreator
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.model.VoiceRights
import com.mid.varagh.core.model.VoiceSummary
import com.mid.varagh.feature.voices.business.BusinessForm
import com.mid.varagh.feature.voices.business.BusinessGate
import com.mid.varagh.feature.voices.business.BusinessScreen
import com.mid.varagh.feature.voices.business.BusinessUiState
import com.mid.varagh.feature.voices.page.MyPage
import com.mid.varagh.feature.voices.page.MyPageUiState
import com.mid.varagh.feature.voices.referral.ReferralScreen
import com.mid.varagh.feature.voices.studio.AccessChoice
import com.mid.varagh.feature.voices.studio.RecorderPhase
import com.mid.varagh.feature.voices.studio.RecorderScreen
import com.mid.varagh.feature.voices.studio.RecorderUiState
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

/**
 * The «صداها» screens with sample data: explore, a recording, the recorder, invitations and the creator's page. With
 * `-Pvaragh.writeScreenshots` they are also saved to docs/screenshots/.
 */
@RunWith(AndroidJUnit4::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "fa-w411dp-h891dp-xxhdpi")
class VoicesScreensTest {

    @get:Rule
    val rule = createComposeRule()

    private val sara = VoiceCreator("u1", "sara", "سارا رستمی", null)
    private val omid = VoiceCreator("u2", "omid", "امید", null)
    private val day = 86_400_000L

    private val gold = VoiceAccess.GOLD
    private val free = VoiceAccess.FREE

    private fun work(id: String, title: String, access: VoiceAccess = free, creator: VoiceCreator = sara, rating: Double? = 4.6, listeners: Int = 1240) = VoiceSummary(
        id = id, title = title, category = "story", language = "fa", coverUrl = null, access = access, chapterCount = 6, durationMs = 4_380_000,
        listeners = listeners, rating = rating, ratingCount = 38, commentCount = 12, publishedAt = 1_790_000_000_000, creator = creator,
    )

    private val page = ExplorePage(
        spotlight = work("s", "شازده کوچولو", gold),
        forYou = listOf(work("a", "رباعیات خیام"), work("b", "بوف کور", gold, omid), work("c", "قصه‌های شب", free, omid)),
        trending = listOf(work("d", "سمفونی مردگان", gold), work("e", "کلیدر", gold, omid), work("f", "شب‌های روشن")),
        newVoices = listOf(work("g", "گلستان سعدی", free, omid, null, 3)),
        topRated = listOf(work("h", "مثنوی", gold)),
        categories = listOf(VoiceCategory("story", "داستان", "📖", 12), VoiceCategory("poetry", "شعر", "🌙", 8), VoiceCategory("kids", "کودک", "🧸", 5)),
        creators = listOf(SuggestedCreator(sara, 4), SuggestedCreator(omid, 2)),
    )

    private fun show(content: @Composable () -> Unit) = rule.setContent {
        CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { VaraghTheme { content() } }
    }

    private fun shot(name: String) {
        val dir = System.getProperty("varagh.screenshots.dir")?.let(::File) ?: return
        dir.mkdirs()
        rule.waitForIdle()
        val image = rule.onRoot().captureToImage().asAndroidBitmap()
        File(dir, "$name.png").outputStream().use { image.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }

    @Test
    fun exploreShowsTheSpotlightShelvesAndCreators() {
        val opened = mutableListOf<String>()
        var followed: String? = null
        show {
            ExploreScreen(
                state = ExploreUiState(loading = false, page = page), snackbar = SnackbarHostState(),
                onQuery = {}, onRetry = {}, onOpen = { opened += it }, onCreator = {}, onCategory = {}, onFollow = { followed = it },
                onInvite = {},
            )
        }
        rule.onNodeWithText("شازده کوچولو").assertExists()
        rule.onNodeWithTag("explore_invite").assertExists()
        shot("voices-explore")
        rule.onNodeWithTag("spotlight").performClick()
        rule.onNodeWithTag("explore_list").performScrollToNode(hasTestTag("follow_u2"))
        rule.onNodeWithTag("follow_u2").performSemanticsAction(androidx.compose.ui.semantics.SemanticsActions.OnClick)
        assertEquals(listOf("s"), opened)
        assertEquals("u2", followed)
    }

    private fun detail(canListen: Boolean, access: VoiceAccess = gold) = VoiceDetail(
        summary = work("b", "بوف کور", access, omid), description = "روایتی صوتی از رمان صادق هدایت، با صدای گرم امید.",
        rights = VoiceRights.PUBLIC_DOMAIN, rightsNote = null,
        chapters = (1..4).map { VoiceChapter("c$it", it, "بخش $it", 900_000, if (canListen) "x" else null) },
        canListen = canListen, mine = false, progress = null, myStars = null, completionRate = 0.62,
    )

    private fun showDetail(d: VoiceDetail, onGetGold: () -> Unit = {}, onListen: () -> Unit = {}) = show {
        VoiceDetailScreen(
            state = VoiceDetailUiState(loading = false, detail = d, comments = listOf(
                VoiceComment("k1", "صدای فوق‌العاده‌ای داری 👏", 5, 1_790_000_000_000, sara, false, false, false,
                    replies = listOf(VoiceComment("k2", "ممنونم!", null, 1_790_000_100_000, omid, true, false, false))),
            )),
            snackbar = SnackbarHostState(), onBack = {}, onRetry = {}, onCreator = {}, onListen = { onListen() }, onGetGold = onGetGold,
            onEdit = {}, onReview = { _, _ -> }, onReply = { _, _ -> }, onDeleteComment = {}, onReport = { _, _, _, _ -> },
        )
    }

    @Test
    fun aGoldRecordingShowsHowToBecomeGold() {
        var goGold = 0
        showDetail(detail(canListen = false), onGetGold = { goGold++ })
        rule.onNodeWithTag("voice_gold_only").assertExists()
        rule.onNodeWithTag("voice_listen").assertDoesNotExist()
        shot("voices-detail")
        rule.onNodeWithTag("voice_get_gold").performClick()
        assertEquals(1, goGold)
    }

    @Test
    fun aGoldMemberListens() {
        var listened = 0
        showDetail(detail(canListen = true), onListen = { listened++ })
        rule.onNodeWithTag("voice_gold_only").assertDoesNotExist()
        rule.onNodeWithTag("voice_listen").performClick()
        assertEquals(1, listened)
    }

    @Test
    fun theRecorderShowsTheClockAndTheWave() {
        show {
            RecorderScreen(
                state = RecorderUiState(phase = RecorderPhase.RECORDING, elapsedMs = 187_000, levels = List(48) { (0.2f + 0.7f * kotlin.math.abs(kotlin.math.sin(it * 0.5f))) }, title = "فصل ۱"),
                snackbar = SnackbarHostState(), onBack = {}, onRecord = {}, onFinish = {}, onPreview = {}, onAgain = {}, onSave = {}, onTitle = {},
            )
        }
        rule.onNodeWithText("۰۳:۰۷").assertExists() // Persian digits, left to right
        rule.onNodeWithTag("recorder_finish").assertExists()
        shot("voices-recorder")
    }

    @Test
    fun beforeRecordingTheCreatorCanReadFromABookOrPickAFile() {
        val book = com.mid.varagh.core.model.Book(
            id = 7, title = "شازده کوچولو", author = "اگزوپری", fileUri = "content://x/7", fileHash = "h", pageCount = 96, coverPath = null,
            addedAt = 0, lastOpenedAt = null, finishedAt = null, status = com.mid.varagh.core.model.ReadingStatus.READING, rating = null, remoteId = null,
        )
        val picked = mutableListOf<Long>()
        var files = 0
        var pdfs = 0
        show {
            RecorderScreen(
                state = RecorderUiState(title = "فصل ۱", loadingBook = false), snackbar = SnackbarHostState(),
                onBack = {}, onRecord = {}, onFinish = {}, onPreview = {}, onAgain = {}, onSave = {}, onTitle = {},
                library = listOf(com.mid.varagh.core.model.BookWithProgress(book, null)),
                onPickBook = { picked += it }, onPickAudio = { files++ }, onPickPdf = { pdfs++ },
            )
        }
        rule.onNodeWithTag("recorder_pick_audio").performClick()
        assertEquals(1, files)
        rule.onNodeWithTag("recorder_read_book").performClick()
        rule.onNodeWithText("از روی کدام کتاب می‌خوانی؟").assertExists()
        rule.onNodeWithText("اگزوپری · ۹۶ صفحه").assertExists()
        rule.onNodeWithTag("recorder_book_7").performClick()
        assertEquals(listOf(7L), picked)
        rule.onNodeWithTag("recorder_read_book").performClick()
        rule.onNodeWithTag("recorder_pick_pdf").performClick()
        assertEquals(1, pdfs)
    }

    @Test
    fun invitationsShowTheRingTheCodeAndShare() {
        val shared = mutableListOf<String>()
        var redeemed = 0
        val referral = ReferralState(
            code = "K7Q2MX", link = "https://varagh.m-id.ir/i/K7Q2MX", every = 10, rewardDays = 90, qualified = 13, pending = 2, progress = 3,
            rewards = 1, minMinutes = 10, invitedBy = null, canRedeem = true,
        )
        show {
            ReferralScreen(
                state = ReferralUiState(loading = false, referral = referral, code = "ABCD12"), snackbar = SnackbarHostState(),
                onBack = {}, onRetry = {}, onCode = {}, onRedeem = { redeemed++ }, onCopy = {}, onShare = { shared += it },
            )
        }
        rule.onNodeWithTag("referral_code").assertExists()
        rule.onNodeWithText("۱۰ دوست = ۹۰ روز طلایی", substring = true).assertExists()
        rule.onNodeWithText("۳ از ۱۰").assertExists()
        shot("voices-referral")
        rule.onNodeWithTag("referral_share").performClick()
        assertEquals(1, shared.size)
        assert(shared[0].contains("K7Q2MX") && shared[0].contains("https://varagh.m-id.ir/i/K7Q2MX"))
        rule.onNodeWithTag("referral").performScrollToNode(hasTestTag("referral_redeem"))
        rule.onNodeWithTag("referral_redeem").performClick()
        assertEquals(1, redeemed)
    }

    @Test
    fun theGoldChoiceSaysNothingAboutMoney() {
        var picked: VoiceAccess? = null
        show { androidx.compose.foundation.layout.Box(androidx.compose.ui.Modifier.padding(16.dp)) { AccessChoice(VoiceAccess.GOLD) { picked = it } } }
        assertEquals(0, rule.onAllNodesWithText("درآمد", substring = true).fetchSemanticsNodes().size)
        rule.onNodeWithTag("access_free").performClick()
        assertEquals(VoiceAccess.FREE, picked)
    }

    @Test
    fun theCreatorsPageInTheProfile_newAudioAndTheirOwnOrder() {
        val works = listOf(
            work("a", "شازده کوچولو", gold).copy(status = "PUBLISHED"),
            work("b", "بوف کور").copy(status = "PUBLISHED"),
            work("c", "قصه‌های شب").copy(status = "DRAFT"),
        )
        val profile = CreatorProfile(
            creator = sara, bio = "گوینده", followers = 320, following = 12, followedByMe = null, isMe = true, workCount = 2, listeners = 1840, rating = 4.7,
            works = works.take(2),
            business = BusinessCard(BusinessKind.NARRATOR, "گوینده", "گویندهٔ کتاب‌های کلاسیک فارسی", null, "شیراز", null, null, null, null, null, false),
        )
        var state by androidx.compose.runtime.mutableStateOf(MyPageUiState(loading = false, businessOn = true, page = profile, works = works))
        var newOnes = 0
        var opened: String? = null
        val moves = mutableListOf<Pair<Int, Int>>()
        show {
            androidx.compose.foundation.layout.Column(androidx.compose.ui.Modifier.padding(16.dp)) {
                MyPage(
                    state = state, onNew = { newOnes++ }, onOpenWork = { opened = it.id }, onSeeAsListener = {},
                    onStartOrdering = { state = state.copy(ordering = state.works) }, onMove = { i, by -> moves += i to by }, onSaveOrder = {}, onCancelOrdering = {},
                )
            }
        }
        rule.onNodeWithText("۱٬۸۴۰").assertExists()
        rule.onNodeWithText("گویندهٔ کتاب‌های کلاسیک فارسی").assertExists()
        assertEquals(0, rule.onAllNodesWithText("درآمد", substring = true).fetchSemanticsNodes().size)
        shot("voices-my-page")
        rule.onNodeWithTag("page_new").performClick()
        assertEquals(1, newOnes)
        rule.onNodeWithTag("page_work_2").performClick()
        assertEquals("c", opened)
        rule.onNodeWithTag("page_order").performClick()
        rule.onNodeWithTag("page_order_save").assertExists()
        rule.onAllNodesWithContentDescription("پایین‌تر", substring = true).onFirst().performClick()
        assertEquals(listOf(0 to 1), moves)
    }

    private fun business(enabled: Boolean) = BusinessProfile(
        enabled = enabled, kind = BusinessKind.NARRATOR, brandName = "صدای سارا", headline = "گویندهٔ کتاب‌های کلاسیک فارسی", about = "", categories = listOf("story"),
        city = "شیراز", website = "", instagram = "sara.voice", telegram = "", youtube = "", contactEmail = "", payoutName = "", ibanLast4 = null, verified = false,
        checklist = mapOf("avatar" to false, "categories" to true, "contact" to true, "payout" to false),
        completeness = 50,
    )

    @Test
    fun businessModeIsSwitchedOnAndTheProfileFilledIn() {
        var dashboard = 0
        var editDetails by androidx.compose.runtime.mutableStateOf(false)
        var state by androidx.compose.runtime.mutableStateOf(BusinessUiState(loading = false, profile = business(false)))
        show {
            BusinessScreen(
                state = state, snackbar = SnackbarHostState(), onBack = {}, onRetry = {},
                onEdit = { t -> state = state.copy(form = t(state.form).copy(dirty = true)) }, onSave = {}, onDashboard = { dashboard++ }, editDetails = editDetails,
            )
        }
        rule.onNodeWithText("ضبط و انتشار کتاب صوتی و پادکست، فصل‌به‌فصل", substring = true).assertExists()
        rule.onNodeWithText("مثل اینستاگرام", substring = true).assertExists()
        shot("business-off")
        rule.onNodeWithTag("business_switch").assertDoesNotExist()

        state = BusinessUiState(loading = false, profile = business(true), form = BusinessForm.of(business(true)))
        rule.onNodeWithTag("business_completeness").assertDoesNotExist()
        editDetails = true
        rule.onNodeWithTag("business_switch").assertDoesNotExist()
        rule.onNodeWithTag("business_completeness").assertExists()
        rule.onNodeWithText("۵۰٪").assertExists()
        shot("business-on")
        rule.onNodeWithTag("business_dashboard").performScrollTo().performClick()
        assertEquals(1, dashboard)
        rule.onNodeWithText("برای پیگیری امور مالی وارد وب‌سایت ورق شو.").assertExists()
        rule.onNodeWithTag("kind_PODCASTER").performScrollTo().performClick()
        assertEquals(BusinessKind.PODCASTER, state.form.kind)
    }

    @Test
    fun theStudioAsksForBusinessModeFirst() {
        var opened = 0
        show { BusinessGate(onBusiness = { opened++ }) }
        rule.onNodeWithTag("business_gate_open").performClick()
        assertEquals(1, opened)
    }

    @Test
    fun aCreatorPageShowsTheBusinessCard() {
        val profile = CreatorProfile(
            creator = sara.copy(displayName = "صدای سارا"), bio = null, followers = 320, following = 12, followedByMe = false, isMe = false, workCount = 3,
            listeners = 1840, rating = 4.7, works = listOf(work("a", "شازده کوچولو", gold)),
            business = BusinessCard(BusinessKind.NARRATOR, "گوینده", "گویندهٔ کتاب‌های کلاسیک فارسی", "ده سال است کتاب می‌خوانم.", "شیراز", null, "sara.voice", null, null, null, true),
        )
        show { CreatorScreen(CreatorUiState(loading = false, profile = profile), SnackbarHostState(), onBack = {}, onOpen = {}, onFollow = {}, onRetry = {}) }
        rule.onNodeWithTag("creator_business").assertExists()
        rule.onNodeWithText("گوینده").assertExists()
        rule.onNodeWithText("شیراز").assertExists()
        shot("voices-creator-business")
    }
}
