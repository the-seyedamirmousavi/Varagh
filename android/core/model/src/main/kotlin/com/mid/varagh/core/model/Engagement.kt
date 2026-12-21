package com.mid.varagh.core.model

/** «پرمطالعه‌ترین‌ها»: which stretch of time the ranking covers. */
enum class LeaderboardPeriod(val wire: String) {
    WEEK("week"),
    MONTH("month"),
    ALL("all"),
}

/** One reader on the leaderboard (only readers with an account are listed). */
data class LeaderboardEntry(
    val rank: Int,
    val userId: String,
    val username: String,
    val displayName: String?,
    val avatarUrl: String?,
    val minutes: Int,
    val isMe: Boolean,
    val goldUntil: Long? = null,
)

/**
 * Where the reader using the app stands. [rank] is null when they are not listed (no account, or no reading yet);
 * [signedIn] false means signing in would list them.
 */
data class LeaderboardMe(
    val rank: Int?,
    val minutes: Int,
    val signedIn: Boolean,
)

data class Leaderboard(
    val period: LeaderboardPeriod,
    val entries: List<LeaderboardEntry>,
    val me: LeaderboardMe?,
)

/** A notification sent from the admin panel; [bookId] is a store book to open when it is tapped. */
data class InboxMessage(
    val id: String,
    val title: String,
    val body: String,
    val bookId: String?,
    val sentAt: Long,
    /** A recording («صداها») to open when it is tapped. */
    val voiceId: String? = null,
    val coreadingBookId: String? = null,
)
