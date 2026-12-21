package com.mid.varagh.core.model

data class PublicHighlight(
    val id: String, val name: String, val username: String, val body: String,
    val rects: List<List<Float>>, val goldUntil: Long?, val replies: List<PublicHighlight>,
    val avatarUrl: String? = null,
)

data class ProfileHighlight(val title: String, val page: Int, val body: String, val id: String? = null, val bookId: String? = null, val edition: String? = null, val likes: Int = 0, val liked: Boolean = false)

data class ProfileBookReview(val title: String, val bookId: String, val body: String)

data class ReceivedActivity(
    val id: String, val kind: String, val actor: String?, val targetId: String?,
    val title: String?, val body: String?, val createdAt: Long?,
    val actorUsername: String? = null, val actorAvatar: String? = null,
)

data class ReceivedActivityPage(val items: List<ReceivedActivity>, val nextOffset: Int?)
