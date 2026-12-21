package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class VoiceCategoryDto(val slug: String, val name: String = "", val emoji: String = "", val count: Int = 0)

@Serializable
data class VoiceCreatorDto(val id: String, val username: String = "", val displayName: String = "", val avatarUrl: String? = null, val workCount: Int = 0, val goldUntil: Long? = null)

@Serializable
data class VoiceChapterDto(val id: String, val position: Int = 0, val title: String = "", val durationMs: Long = 0, val streamUrl: String? = null)

@Serializable
data class VoiceProgressDto(val chapterId: String? = null, val positionMs: Long = 0, val completed: Boolean = false)

/** Summary and detail share one shape on the wire; the detail fills the extra fields. */
@Serializable
data class VoiceDto(
    val id: String,
    val title: String = "",
    val category: String = "other",
    val language: String = "fa",
    val coverUrl: String? = null,
    val access: String = "FREE",
    val chapterCount: Int = 0,
    val durationMs: Long = 0,
    val listeners: Int = 0,
    val rating: Double? = null,
    val ratingCount: Int = 0,
    val commentCount: Int = 0,
    val publishedAt: Long? = null,
    val creator: VoiceCreatorDto? = null,
    val status: String? = null,
    val description: String? = null,
    val rights: String = "OWN",
    val rightsNote: String? = null,
    val chapters: List<VoiceChapterDto> = emptyList(),
    val canListen: Boolean = false,
    val mine: Boolean = false,
    val progress: VoiceProgressDto? = null,
    val myStars: Int? = null,
    val completionRate: Double? = null,
    val likeCount: Int = 0,
    val likedByMe: Boolean = false,
)

@Serializable
data class ExploreDto(
    val spotlight: VoiceDto? = null,
    val forYou: List<VoiceDto> = emptyList(),
    val trending: List<VoiceDto> = emptyList(),
    val newVoices: List<VoiceDto> = emptyList(),
    val topRated: List<VoiceDto> = emptyList(),
    val categories: List<VoiceCategoryDto> = emptyList(),
    val creators: List<VoiceCreatorDto> = emptyList(),
    val weeklyCreators: List<WeeklyCreatorDto> = emptyList(),
)

@Serializable
data class WeeklyCreatorDto(
    val goldUntil: Long? = null,
    val id: String, val username: String = "", val displayName: String = "", val avatarUrl: String? = null,
    val weekListeners: Int = 0, val weekLikes: Int = 0, val weekComments: Int = 0,
)

@Serializable
data class UploadPieceDto(val received: Int = 0, val token: String = "")

@Serializable
data class VoiceLikeDto(val liked: Boolean = false, val likeCount: Int = 0)

@Serializable
data class ActivityWorkDto(val id: String, val title: String = "")

@Serializable
data class CreatorActivityDto(
    val id: Long, val kind: String = "", val detail: String? = null, val work: ActivityWorkDto? = null,
    val actor: VoiceCreatorDto? = null, val createdAt: Long = 0, val unread: Boolean = false,
)

@Serializable
data class CreatorActivityPageDto(val unread: Int = 0, val items: List<CreatorActivityDto> = emptyList())

@Serializable
data class CreatorWeekDto(val listeners: Int = 0, val likes: Int = 0, val comments: Int = 0)

@Serializable
data class CreatorStatsDto(
    val works: Int = 0, val listeners: Int = 0, val likes: Int = 0, val comments: Int = 0, val listenedMinutes: Int = 0,
    val rating: Double? = null, val thisWeek: CreatorWeekDto = CreatorWeekDto(), val lastWeek: CreatorWeekDto = CreatorWeekDto(),
    val bestThisWeek: VoiceDto? = null,
)

@Serializable
data class CreatorProfileDto(
    val goldUntil: Long? = null,
    val id: String,
    val username: String = "",
    val displayName: String = "",
    val avatarUrl: String? = null,
    val bio: String? = null,
    val followers: Int = 0,
    val following: Int = 0,
    val followedByMe: Boolean? = null,
    val isMe: Boolean = false,
    val workCount: Int = 0,
    val listeners: Int = 0,
    val rating: Double? = null,
    val works: List<VoiceDto> = emptyList(),
    val business: BusinessCardDto? = null,
)

@Serializable
data class VoiceCommentDto(
    val id: String,
    val body: String = "",
    val stars: Int? = null,
    val createdAt: Long = 0,
    val author: VoiceCreatorDto? = null,
    val byCreator: Boolean = false,
    val mine: Boolean = false,
    val hidden: Boolean? = null,
    val replies: List<VoiceCommentDto> = emptyList(),
)

@Serializable
data class VoiceSearchDto(val works: List<VoiceDto> = emptyList(), val creators: List<VoiceCreatorDto> = emptyList())

@Serializable
data class VoiceDraftDto(
    val title: String? = null,
    val description: String? = null,
    val category: String? = null,
    val language: String? = null,
    val access: String? = null,
    val rights: String? = null,
    val rightsNote: String? = null,
)

@Serializable
data class PublishRequest(val rightsConfirmed: Boolean)

@Serializable
data class ChapterTitleRequest(val title: String)

@Serializable
data class ChapterOrderRequest(val chapterIds: List<String>)

/** The order of the creator's recordings on their page: every one of them, once. */
@Serializable
data class WorkOrderRequest(val workIds: List<String>)

@Serializable
data class ListenRequest(val chapterId: String?, val positionMs: Long, val listenedMs: Long, val completed: Boolean)

@Serializable
data class CommentRequest(val body: String, val stars: Int? = null, val parentId: String? = null)

@Serializable
data class CreatedDto(val id: String)

@Serializable
data class ReportRequest(val targetType: String, val targetId: String, val reason: String, val details: String? = null)

// ---------------------------------------------------------------- invitations

@Serializable
data class ReferralDto(
    val code: String,
    val link: String = "",
    val every: Int = 10,
    val rewardDays: Int = 90,
    val qualified: Int = 0,
    val pending: Int = 0,
    val progress: Int = 0,
    val rewards: Int = 0,
    val minMinutes: Int = 10,
    val invitedBy: String? = null,
    val canRedeem: Boolean = false,
)

@Serializable
data class RedeemRequest(val code: String)

// ---------------------------------------------------------------- business mode

@Serializable
data class BusinessCardDto(
    val kind: String = "OTHER",
    val kindName: String = "",
    val headline: String? = null,
    val about: String? = null,
    val city: String? = null,
    val website: String? = null,
    val instagram: String? = null,
    val telegram: String? = null,
    val youtube: String? = null,
    val contactEmail: String? = null,
    val verified: Boolean? = null,
)

@Serializable
data class BusinessDto(
    val enabled: Boolean = false,
    val kind: String = "NARRATOR",
    val brandName: String = "",
    val headline: String = "",
    val about: String = "",
    val categories: List<String> = emptyList(),
    val city: String = "",
    val website: String = "",
    val instagram: String = "",
    val telegram: String = "",
    val youtube: String = "",
    val contactEmail: String = "",
    val payoutName: String = "",
    val ibanLast4: String? = null,
    val verified: Boolean = false,
    val checklist: Map<String, Boolean> = emptyMap(),
    val completeness: Int = 0,
)

/** PATCH /me/business: only non-null fields are sent. */
@Serializable
data class BusinessPatchDto(
    val kind: String? = null,
    val brandName: String? = null,
    val headline: String? = null,
    val about: String? = null,
    val categories: List<String>? = null,
    val city: String? = null,
    val website: String? = null,
    val instagram: String? = null,
    val telegram: String? = null,
    val youtube: String? = null,
    val contactEmail: String? = null,
)

@Serializable
data class EnabledRequest(val enabled: Boolean)


@Serializable
data class DashboardLinkDto(val url: String, val expiresInSeconds: Int = 600)
