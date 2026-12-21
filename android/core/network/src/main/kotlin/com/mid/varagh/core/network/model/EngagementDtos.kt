package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class LeaderboardDto(
    val period: String = "week",
    val items: List<LeaderboardEntryDto> = emptyList(),
    val me: LeaderboardMeDto? = null,
)

@Serializable
data class LeaderboardEntryDto(
    val rank: Int,
    val userId: String,
    val username: String,
    val displayName: String? = null,
    val avatarUrl: String? = null,
    val minutes: Int = 0,
    val isMe: Boolean = false,
    val goldUntil: Long? = null,
)

@Serializable
data class LeaderboardMeDto(
    val rank: Int? = null,
    val minutes: Int = 0,
    val signedIn: Boolean = false,
)

@Serializable
data class InboxDto(val messages: List<InboxMessageDto> = emptyList())

@Serializable
data class InboxMessageDto(
    val id: String,
    val title: String,
    val body: String,
    val bookId: String? = null,
    val voiceId: String? = null,
    val coreadingBookId: String? = null,
    val sentAt: Long = 0,
)
