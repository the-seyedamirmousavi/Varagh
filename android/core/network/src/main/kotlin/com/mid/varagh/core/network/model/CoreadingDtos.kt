package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class CoreadingMemberDto(
    val id: String, val username: String, val name: String, val avatarUrl: String? = null,
    val goldUntil: Long? = null, val me: Boolean, val progress: Float, val pace: String,
)
@Serializable
data class CoreadingGroupDto(
    val id: String, val name: String, val owner: Boolean, val day: Int, val days: Int,
    val target: Float, val members: List<CoreadingMemberDto>,
)
@Serializable
data class CoreadingInvitationDto(
    val id: String, val name: String, val bookId: String, val bookTitle: String,
    val ownerUsername: String, val ownerName: String,
)
@Serializable
data class CoreadingInviteDto(val id: String, val name: String, val ownerUsername: String? = null, val ownerName: String? = null)
@Serializable
data class CoreadingDto(val title: String, val groups: List<CoreadingGroupDto>, val invites: List<CoreadingInviteDto>)
@Serializable
data class CoreadingActionDto(
    val action: String, val groupId: String? = null, val name: String? = null,
    val days: Int? = null, val username: String? = null,
)

@Serializable
data class CoreadingMessageDto(
    val id: Long, val name: String? = null, val me: Boolean, val body: String, val spoiler: Boolean,
    val quoted: String? = null, val goldUntil: Long? = null, val sentAt: Long,
)
@Serializable
data class CoreadingMessagesDto(val items: List<CoreadingMessageDto>, val before: Long? = null)
@Serializable
data class SendCoreadingMessageDto(val body: String, val clientId: String, val replyTo: Long?, val spoiler: Boolean)
