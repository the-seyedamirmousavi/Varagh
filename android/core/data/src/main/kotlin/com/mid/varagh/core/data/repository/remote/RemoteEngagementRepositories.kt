package com.mid.varagh.core.data.repository.remote

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.InboxRepository
import com.mid.varagh.core.domain.repository.LeaderboardRepository
import com.mid.varagh.core.model.InboxMessage
import com.mid.varagh.core.model.Leaderboard
import com.mid.varagh.core.model.LeaderboardEntry
import com.mid.varagh.core.model.LeaderboardMe
import com.mid.varagh.core.model.LeaderboardPeriod
import com.mid.varagh.core.network.VaraghApi
import javax.inject.Inject

class RemoteLeaderboardRepository @Inject constructor(
    private val api: VaraghApi,
) : LeaderboardRepository {
    override suspend fun top(period: LeaderboardPeriod): Leaderboard = apiCall {
        val dto = api.leaderboard(period.wire)
        Leaderboard(
            period = LeaderboardPeriod.entries.firstOrNull { it.wire == dto.period } ?: period,
            entries = dto.items.map {
                LeaderboardEntry(
                    rank = it.rank, userId = it.userId, username = it.username, displayName = it.displayName?.takeIf(String::isNotBlank),
                    avatarUrl = it.avatarUrl, minutes = it.minutes, isMe = it.isMe, goldUntil = it.goldUntil,
                )
            },
            me = dto.me?.let { LeaderboardMe(rank = it.rank, minutes = it.minutes, signedIn = it.signedIn) },
        )
    }
}

class RemoteInboxRepository @Inject constructor(
    private val api: VaraghApi,
) : InboxRepository {
    override suspend fun fetch(deliver: Boolean): List<InboxMessage> = apiCall {
        api.inbox(if (deliver) null else 0).messages.map { InboxMessage(id = it.id, title = it.title, body = it.body, bookId = it.bookId, sentAt = it.sentAt, voiceId = it.voiceId, coreadingBookId = it.coreadingBookId) }
    }

    override suspend fun markOpened(id: String) = apiCall { api.inboxOpened(id) }
}

class RemoteFeedbackRepository @Inject constructor(
    private val api: VaraghApi,
) : com.mid.varagh.core.domain.repository.FeedbackRepository {
    override suspend fun send(rating: Int?, category: String?, message: String?, trigger: String, appVersion: String?, screen: String?) = apiCall {
        api.sendFeedback(
            com.mid.varagh.core.network.model.FeedbackRequestDto(
                rating = rating, category = category, message = message?.trim()?.ifBlank { null }, trigger = trigger,
                appVersion = appVersion, screen = screen,
            ),
        )
    }
}

class OfflineFeedbackRepository @Inject constructor() : com.mid.varagh.core.domain.repository.FeedbackRepository {
    override suspend fun send(rating: Int?, category: String?, message: String?, trigger: String, appVersion: String?, screen: String?) =
        throw VaraghException.FeatureUnavailable("Feedback")
}

/** The offline build has no server: no leaderboard and no notifications. */
class OfflineLeaderboardRepository @Inject constructor() : LeaderboardRepository {
    override suspend fun top(period: LeaderboardPeriod): Leaderboard = throw VaraghException.FeatureUnavailable("Leaderboard")
}

class OfflineInboxRepository @Inject constructor() : InboxRepository {
    override suspend fun fetch(deliver: Boolean): List<InboxMessage> = emptyList()
    override suspend fun markOpened(id: String) = Unit
}
