package com.mid.varagh.core.model

// «صداها»: audiobooks readers record in the app (free, or for gold members), invitations and creators' pages.
// Server-owned (remote builds only); ids are the server's UUIDs, times epoch milliseconds.

data class VoiceCategory(val slug: String, val name: String, val emoji: String, val count: Int = 0)

/** A creator as lists show them. */
data class VoiceCreator(val id: String, val username: String, val displayName: String, val avatarUrl: String?, val goldUntil: Long? = null)

data class VoiceSummary(
    val id: String,
    val title: String,
    val category: String,
    val language: String,
    val coverUrl: String?,
    val access: VoiceAccess,
    val chapterCount: Int,
    val durationMs: Long,
    val listeners: Int,
    /** The average of the reviews' stars; null without any. */
    val rating: Double?,
    val ratingCount: Int,
    val commentCount: Int,
    val publishedAt: Long?,
    val creator: VoiceCreator?,
    /** Only for the creator: DRAFT, PUBLISHED, HIDDEN, REMOVED. */
    val status: String? = null,
    val likeCount: Int = 0,
) {
    val isFree: Boolean get() = access == VoiceAccess.FREE
}

/** Who may listen: everyone, or gold members (and the creator). */
enum class VoiceAccess { FREE, GOLD }

data class VoiceChapter(val id: String, val position: Int, val title: String, val durationMs: Long, val streamUrl: String?)

data class VoiceProgress(val chapterId: String?, val positionMs: Long, val completed: Boolean)

/** Where the text of a recording comes from (the creator says so before publishing). */
enum class VoiceRights { OWN, PUBLIC_DOMAIN, PERMISSION }

data class VoiceDetail(
    val summary: VoiceSummary,
    val description: String?,
    val rights: VoiceRights,
    val rightsNote: String?,
    val chapters: List<VoiceChapter>,
    val canListen: Boolean,
    val mine: Boolean,
    val progress: VoiceProgress?,
    val myStars: Int?,
    val completionRate: Double?,
    val likeCount: Int = 0,
    val likedByMe: Boolean = false,
)

data class SuggestedCreator(val creator: VoiceCreator, val workCount: Int)

data class ExplorePage(
    val spotlight: VoiceSummary?,
    val forYou: List<VoiceSummary>,
    val trending: List<VoiceSummary>,
    val newVoices: List<VoiceSummary>,
    val topRated: List<VoiceSummary>,
    val categories: List<VoiceCategory>,
    val creators: List<SuggestedCreator>,
    /** «صداهای پرانرژی این هفته»: the creators most listened to, liked and talked about in the last 7 days. */
    val weeklyCreators: List<WeeklyCreator> = emptyList(),
)

data class WeeklyCreator(val creator: VoiceCreator, val listeners: Int, val likes: Int, val comments: Int)

/** After a like or an unlike: whether the reader likes it now, and how many do. */
data class VoiceLike(val liked: Boolean, val likeCount: Int)

/** Something that happened to the reader's recordings or comments. [kind]: LIKE, REVIEW, COMMENT, REPLY, MILESTONE. */
data class CreatorActivity(
    val id: Long,
    val kind: String,
    /** A few words of the comment, or the milestone ("listeners:100", "likes:50"). */
    val detail: String?,
    val workId: String?,
    val workTitle: String?,
    val actor: VoiceCreator?,
    val createdAt: Long,
    val unread: Boolean,
)

data class CreatorActivityPage(val unread: Int, val items: List<CreatorActivity>)

data class CreatorWeek(val listeners: Int, val likes: Int, val comments: Int)

/** How the creator's published recordings are doing, and this week against last week. */
data class CreatorStats(
    val works: Int,
    val listeners: Int,
    val likes: Int,
    val comments: Int,
    val listenedMinutes: Int,
    val rating: Double?,
    val thisWeek: CreatorWeek,
    val lastWeek: CreatorWeek,
    val bestThisWeek: VoiceSummary?,
)

data class CreatorProfile(
    val creator: VoiceCreator,
    val bio: String?,
    val followers: Int,
    val following: Int,
    val followedByMe: Boolean?,
    val isMe: Boolean,
    val workCount: Int,
    val listeners: Int,
    val rating: Double?,
    val works: List<VoiceSummary>,
    /** Business mode on: what they do, links, city. */
    val business: BusinessCard? = null,
)

data class VoiceComment(
    val id: String,
    val body: String,
    /** On a reviewer's own review, 1-5; null on replies. */
    val stars: Int?,
    val createdAt: Long,
    val author: VoiceCreator?,
    val byCreator: Boolean,
    val mine: Boolean,
    val hidden: Boolean,
    val replies: List<VoiceComment> = emptyList(),
)

/** What the creator fills in; null fields stay as they are on an update. */
data class VoiceDraft(
    val title: String? = null,
    val description: String? = null,
    val category: String? = null,
    val language: String? = null,
    val access: VoiceAccess? = null,
    val rights: VoiceRights? = null,
    val rightsNote: String? = null,
)

enum class ReportReason { COPYRIGHT, INAPPROPRIATE, SPAM, OTHER }

/** The library book a creator reads aloud for a voice, and the zero-based page they reached; kept on this phone. */
data class VoiceScript(val bookId: Long, val page: Int)

data class VoiceSearchResult(val works: List<VoiceSummary>, val creators: List<VoiceCreator>)


// ---------------------------------------------------------------- invitations

/** «دوستانت را بیاور»: every [every] friends who start reading give [rewardDays] of gold. */
data class ReferralState(
    val code: String,
    val link: String,
    val every: Int,
    val rewardDays: Int,
    /** Friends who counted. */
    val qualified: Int,
    /** Friends who entered the code and have not read enough yet. */
    val pending: Int,
    /** Towards the next reward: 0 until [every]. */
    val progress: Int,
    /** Rewards already given. */
    val rewards: Int,
    val minMinutes: Int,
    val invitedBy: String?,
    /** A new account may still enter a friend's code. */
    val canRedeem: Boolean,
)

