package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.BusinessDraft
import com.mid.varagh.core.model.BusinessProfile
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.model.ExplorePage
import com.mid.varagh.core.model.ReferralState
import com.mid.varagh.core.model.ReportReason
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.model.VoiceComment
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.model.VoiceDraft
import com.mid.varagh.core.model.VoiceScript
import com.mid.varagh.core.model.VoiceSearchResult
import com.mid.varagh.core.model.VoiceSummary
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.StateFlow
import java.io.File

/** «صداها»: browsing, the creator's studio, and the community around a recording. Remote builds only. */
interface VoiceRepository {
    suspend fun categories(): List<VoiceCategory>
    suspend fun explore(): ExplorePage
    suspend fun category(slug: String): List<VoiceSummary>
    suspend fun search(query: String): VoiceSearchResult
    suspend fun creator(username: String): CreatorProfile
    suspend fun detail(id: String): VoiceDetail
    suspend fun comments(id: String): List<VoiceComment>

    // the studio
    suspend fun mine(): List<VoiceSummary>

    /** Puts the creator's recordings in this order on their page (every one of them, once); returns them in it. */
    suspend fun reorderMine(ids: List<String>): List<VoiceSummary>
    suspend fun create(draft: VoiceDraft): VoiceDetail
    suspend fun update(id: String, draft: VoiceDraft): VoiceDetail
    suspend fun uploadCover(id: String, image: File): VoiceDetail

    /** Uploads a recorded chapter; [onProgress] gets 0..1 as the bytes go. */
    suspend fun addChapter(id: String, recording: File, title: String, durationMs: Long, onProgress: (Float) -> Unit = {}): VoiceDetail
    suspend fun renameChapter(id: String, chapterId: String, title: String): VoiceDetail
    suspend fun reorderChapters(id: String, chapterIds: List<String>): VoiceDetail
    suspend fun deleteChapter(id: String, chapterId: String): VoiceDetail
    suspend fun publish(id: String): VoiceDetail
    suspend fun unpublish(id: String): VoiceDetail
    suspend fun delete(id: String)

    // the listener
    suspend fun comment(id: String, body: String, stars: Int? = null, parentId: String? = null)
    suspend fun deleteComment(id: String, commentId: String)
    suspend fun report(targetType: String, targetId: String, reason: ReportReason, details: String?)
    suspend fun follow(userId: String)
    suspend fun unfollow(userId: String)

    /** Likes ([liked] true) or takes the like back. */
    suspend fun setLiked(id: String, liked: Boolean): com.mid.varagh.core.model.VoiceLike

    /** What happened to the reader's recordings and comments: likes, reviews, comments, replies, milestones. */
    suspend fun activity(): com.mid.varagh.core.model.CreatorActivityPage
    suspend fun markActivityRead(id: Long? = null)

    /** How the reader's recordings are doing (this week against last week). */
    suspend fun creatorStats(): com.mid.varagh.core.model.CreatorStats
}

/** Invitations of the signed-in reader. */
interface ReferralRepository {
    suspend fun state(): ReferralState
    /** Enters a friend's code (a new account, once). */
    suspend fun redeem(code: String): ReferralState
}

/** Business mode of the signed-in reader. [profile] follows every change the app makes or sees. */
interface BusinessRepository {
    val profile: StateFlow<BusinessProfile?>
    suspend fun refresh(): BusinessProfile
    suspend fun setEnabled(enabled: Boolean): BusinessProfile
    suspend fun update(draft: BusinessDraft): BusinessProfile
    /** A link that opens the website signed in (once, for ten minutes): money matters are only there. */
    suspend fun dashboardLink(): String

    /** Forgets the signed-out account's business profile. */
    fun clear() {}
}

/** Which book each voice is read from, and where the creator stopped: the next chapter opens there. On this phone only. */
interface VoiceScriptRepository {
    fun observe(workId: String): Flow<VoiceScript?>

    /** null forgets the book (recording without one). */
    suspend fun set(workId: String, script: VoiceScript?)
}

/** Whether the reader went through (or skipped) the first-run guide that completes their profile. */
interface ProfileSetupRepository {
    val done: Flow<Boolean>
    suspend fun markDone()
}
