package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class PublicHighlightDto(
    val id: String, val name: String, val username: String, val body: String,
    val rects: List<List<Float>> = emptyList(), val goldUntil: Long? = null,
    val replies: List<PublicHighlightDto> = emptyList(),
    val avatarUrl: String? = null,
)
@Serializable
data class HighlightPostDto(
    val page: Int, val edition: String, val body: String,
    val parentId: String? = null, val rects: List<List<Float>> = emptyList(),
)
@Serializable
data class ProfileHighlightDto(val title: String, val page: Int, val body: String, val id: String? = null, val bookId: String? = null, val edition: String? = null, val likes: Int = 0, val liked: Boolean = false)

@Serializable
data class ProfileBookReviewDto(val title: String, val bookId: String, val body: String)

@Serializable
data class HighlightLikeDto(val likes: Int, val liked: Boolean)

@Serializable
data class ReceivedActivityDto(
    val id: String, val kind: String, val actor: String?, val targetId: String?,
    val title: String?, val body: String?, val createdAt: Long?,
    val actorUsername: String? = null, val actorAvatar: String? = null,
)

@Serializable
data class ReceivedActivityPageDto(val items: List<ReceivedActivityDto>, val nextOffset: Int?)
