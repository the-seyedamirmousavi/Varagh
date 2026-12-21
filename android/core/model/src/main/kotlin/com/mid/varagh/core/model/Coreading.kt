package com.mid.varagh.core.model

data class CoreadingMember(
    val id: String, val username: String, val name: String, val avatarUrl: String?,
    val goldUntil: Long?, val me: Boolean, val progress: Float, val pace: String,
)

data class CoreadingGroup(
    val id: String, val name: String, val owner: Boolean, val day: Int, val days: Int,
    val target: Float, val members: List<CoreadingMember>,
)

data class CoreadingInvitation(
    val id: String, val name: String, val bookId: String, val bookTitle: String,
    val ownerUsername: String, val ownerName: String,
)
data class CoreadingInvite(val id: String, val name: String, val ownerUsername: String?, val ownerName: String?)
data class Coreading(val title: String, val groups: List<CoreadingGroup>, val invites: List<CoreadingInvite>)

data class CoreadingMessage(
    val id: Long, val name: String?, val me: Boolean, val body: String, val spoiler: Boolean,
    val quoted: String?, val goldUntil: Long?, val sentAt: Long,
)
data class CoreadingMessages(val items: List<CoreadingMessage>, val before: Long?)
