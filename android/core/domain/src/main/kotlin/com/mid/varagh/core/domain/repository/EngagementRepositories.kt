package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.InboxMessage
import com.mid.varagh.core.model.Leaderboard
import com.mid.varagh.core.model.LeaderboardPeriod

/** A reader's opinion: [rating] 1..5, [category] SUGGESTION, CRITICISM, BUG, PRAISE or OTHER; [trigger] periodic or settings. */
interface FeedbackRepository {
    suspend fun send(rating: Int?, category: String?, message: String?, trigger: String, appVersion: String?, screen: String?)
}

/** «پرمطالعه‌ترین‌ها»: readers ranked by reading time (server only). */
interface LeaderboardRepository {
    suspend fun top(period: LeaderboardPeriod): Leaderboard
}

/**
 * Notifications from the admin panel. Asking for them is also the app's daily sign of life, which tells the panel
 * which installations are still on a phone.
 */
interface InboxRepository {
    /**
     * The messages this phone has not picked up yet (each is returned once). With [deliver] false (notifications are
     * switched off on the phone) the app only checks in, and the messages wait until they can be shown.
     */
    suspend fun fetch(deliver: Boolean = true): List<InboxMessage>

    /** The reader tapped the notification. */
    suspend fun markOpened(id: String)
}
