package com.mid.varagh.core.data.repository.remote

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.data.repository.local.LocalBookRepository
import com.mid.varagh.core.data.repository.local.LocalBookmarkRepository
import com.mid.varagh.core.data.repository.local.LocalReadingSessionRepository
import com.mid.varagh.core.data.repository.local.LocalUserProfileRepository
import com.mid.varagh.core.data.sync.SyncScheduler
import com.mid.varagh.core.database.TransactionRunner
import com.mid.varagh.core.database.dao.BookDao
import com.mid.varagh.core.database.dao.BookmarkDao
import com.mid.varagh.core.database.dao.ReadingProgressDao
import com.mid.varagh.core.database.dao.ReadingSessionDao
import com.mid.varagh.core.database.dao.UserProfileDao
import com.mid.varagh.core.database.model.SyncState
import com.mid.varagh.core.database.model.UserProfileEntity
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.BookMeta
import com.mid.varagh.core.model.FeedItem
import com.mid.varagh.core.model.FeedItemType
import com.mid.varagh.core.model.FeedPage
import com.mid.varagh.core.model.PublicReader
import com.mid.varagh.core.model.UserProfile
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.auth.AuthTokens
import com.mid.varagh.core.network.auth.SessionEvents
import com.mid.varagh.core.network.auth.TokenStore
import com.mid.varagh.core.network.model.AuthResponseDto
import com.mid.varagh.core.network.model.BookMetaDto
import com.mid.varagh.core.network.model.FeedItemDto
import com.mid.varagh.core.network.model.LoginRequest
import com.mid.varagh.core.network.model.OidcSignInRequestDto
import com.mid.varagh.core.network.model.PhoneRequestDto
import com.mid.varagh.core.network.model.PhoneVerifyRequestDto
import com.mid.varagh.core.network.model.PublicReaderDto
import com.mid.varagh.core.network.model.RegisterRequest
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import javax.inject.Inject

// Remote repositories: Room stays the source of truth for the UI. Writes go to Room first marked
// PENDING (deletions as tombstones) and a background SyncWorker pushes/pulls them through
// Retrofit, so everything keeps working offline even with USE_REMOTE_BACKEND = true.

class RemoteBookRepository @Inject constructor(
    bookDao: BookDao,
    progressDao: ReadingProgressDao,
    transaction: TransactionRunner,
    time: TimeProvider,
    private val sync: SyncScheduler,
) : LocalBookRepository(bookDao, progressDao, transaction, time) {

    override val writeState: SyncState get() = SyncState.PENDING

    override suspend fun afterWrite() = sync.requestSync()

    override suspend fun onProgressSaved(bookId: Long) {
        bookDao.markPending(bookId, time.nowMillis())
        sync.requestSync()
    }

    /** Tombstone until the server confirms the deletion (then the SyncWorker removes the row). */
    override suspend fun deleteBook(bookId: Long) {
        bookDao.markDeleted(bookId, time.nowMillis())
        sync.requestSync()
    }
}

class RemoteReadingSessionRepository @Inject constructor(
    sessionDao: ReadingSessionDao,
    private val sync: SyncScheduler,
) : LocalReadingSessionRepository(sessionDao) {
    override val writeState: SyncState get() = SyncState.PENDING
    override suspend fun afterWrite() = sync.requestSync()
}

/** The API contract has no bookmark endpoints: bookmarks are personal notes and stay on the device. */
class RemoteBookmarkRepository @Inject constructor(
    bookmarkDao: BookmarkDao,
    time: TimeProvider,
) : LocalBookmarkRepository(bookmarkDao, time)

class RemoteUserProfileRepository @Inject constructor(
    profileDao: UserProfileDao,
    transaction: TransactionRunner,
    time: TimeProvider,
    private val sync: SyncScheduler,
) : LocalUserProfileRepository(profileDao, transaction, time) {
    override val writeState: SyncState get() = SyncState.PENDING
    override suspend fun afterWrite() = sync.requestSync()
}

/** JWT login/register; tokens live in [TokenStore] (encrypted DataStore). */
class RemoteAuthRepository @Inject constructor(
    private val api: VaraghApi,
    private val tokens: TokenStore,
    private val sessionEvents: SessionEvents,
    private val profileDao: UserProfileDao,
    private val bookDao: BookDao,
    private val transaction: TransactionRunner,
    private val time: TimeProvider,
    private val sync: SyncScheduler,
    // account-scoped things that must forget the account on sign-out (providers: they depend on auth themselves)
    private val purchased: javax.inject.Provider<com.mid.varagh.core.domain.repository.PurchasedContentRepository>,
    private val premium: javax.inject.Provider<com.mid.varagh.core.domain.repository.PremiumRepository>,
    private val business: javax.inject.Provider<com.mid.varagh.core.domain.repository.BusinessRepository>,
) : AuthRepository {

    override val authState: Flow<AuthState> =
        combine(tokens.tokens, profileDao.observe(UserProfile.LOCAL_USER_ID)) { saved, profile ->
            if (saved == null) {
                AuthState.SignedOut
            } else {
                AuthState.SignedIn(userId = profile?.remoteId.orEmpty(), username = profile?.username.orEmpty())
            }
        }.distinctUntilChanged()

    override suspend fun login(email: String, password: String) =
        signIn("password") { api.login(LoginRequest(email.trim(), password)) }

    override suspend fun register(username: String, email: String, password: String) =
        signIn("registration") { api.register(RegisterRequest(username.trim(), email.trim(), password)) }

    /**
     * Signs out and leaves nothing of the account on the phone for the next person: the profile goes back to an empty
     * one (its photo is deleted), books bought by the account are removed (free downloads and the reader's own PDFs
     * stay, untied from the account), and the membership and business status are asked again without it.
     */
    override suspend fun logout() {
        sessionEvents.record("logout_requested")
        tokens.clear()
        sessionEvents.record("session_cleared reason=logout")
        sync.cancelAll()
        runCatching { purchased.get().reconcile(emptyList()) }
        val old = profileDao.get(UserProfile.LOCAL_USER_ID)
        transaction {
            bookDao.unlinkFromAccount()
            profileDao.upsert(
                UserProfileEntity(
                    id = UserProfile.LOCAL_USER_ID, displayName = "", username = "", bio = "", avatarPath = null, isPublic = false,
                    currentlyReadingBookId = old?.currentlyReadingBookId, remoteId = null, updatedAt = time.nowMillis(), syncState = SyncState.SYNCED,
                ),
            )
        }
        old?.avatarPath?.let { runCatching { java.io.File(it).delete() } }
        business.get().clear()
        runCatching { premium.get().refresh() }
    }

    override suspend fun requestPhoneCode(phone: String) = apiCall { api.requestPhoneCode(PhoneRequestDto(phone.trim())) }

    override suspend fun verifyPhoneCode(phone: String, code: String) =
        signIn("phone") { api.verifyPhoneCode(PhoneVerifyRequestDto(phone.trim(), code.trim())) }

    override suspend fun signInDemo(account: String) =
        signIn("demo") { api.demoSignIn(com.mid.varagh.core.network.model.DemoLoginRequest(account)) }

    override suspend fun signInWithIdToken(provider: String, idToken: String, nonce: String?) =
        signIn("oidc") { api.oidcSignIn(OidcSignInRequestDto(provider, idToken, nonce)) }

    private suspend fun signIn(method: String, request: suspend () -> AuthResponseDto) {
        sessionEvents.record("sign_in_started method=$method")
        val response = try {
            apiCall(request)
        } catch (error: Exception) {
            if (error !is kotlinx.coroutines.CancellationException) {
                sessionEvents.record("sign_in_failed method=$method")
            }
            throw error
        }
        try {
            tokens.save(AuthTokens(response.accessToken, response.refreshToken))
        } catch (error: Exception) {
            if (error !is kotlinx.coroutines.CancellationException) sessionEvents.record("sign_in_storage_failed")
            throw error
        }
        sessionEvents.record("sign_in_tokens_saved method=$method")
        val user = response.user
        transaction {
            // What was typed on this phone before signing in becomes the account's only if it is that account (or the
            // first one here); another account never inherits someone else's name, bio or photo.
            val current = profileDao.get(UserProfile.LOCAL_USER_ID)?.takeIf { it.remoteId == null || it.remoteId == user.id }
            profileDao.upsert(
                UserProfileEntity(
                    id = UserProfile.LOCAL_USER_ID,
                    displayName = user.displayName.ifBlank { current?.displayName.orEmpty() },
                    username = user.username,
                    bio = if (current?.remoteId == null && user.bio.isBlank()) current?.bio.orEmpty() else user.bio,
                    avatarPath = current?.avatarPath,
                    isPublic = user.isPublic,
                    currentlyReadingBookId = current?.currentlyReadingBookId,
                    remoteId = user.id,
                    updatedAt = time.nowMillis(),
                    syncState = SyncState.SYNCED,
                ),
            )
        }
        sync.requestSync()
        sync.schedulePeriodicSync()
        runCatching { premium.get().refresh() } // gold is the account's (and this phone's gifts become its)
    }
}

class RemoteSocialRepository @Inject constructor(
    private val api: VaraghApi,
    private val auth: AuthRepository,
    private val profileCache: ProfileResponseCache,
) : SocialRepository {
    override suspend fun getFeed(cursor: String?): FeedPage = apiCall {
        api.feed(cursor).let { page -> FeedPage(page.items.map { it.asModel() }, page.nextCursor) }
    }

    override suspend fun getReader(username: String): PublicReader {
        val handle = username.trim().removePrefix("@")
        val viewer = (auth.authState.first() as? AuthState.SignedIn)?.userId
        val cacheKey = when {
            viewer == null -> "guest:${handle.lowercase(java.util.Locale.ROOT)}"
            viewer.isBlank() -> null
            else -> "$viewer:${handle.lowercase(java.util.Locale.ROOT)}"
        }
        val cached = cacheKey?.let(profileCache::get)
        if (cached != null && cached.age < 60_000) return cached.profile.asModel()
        return apiCall {
            try {
                val profile = api.user(handle)
                if (cacheKey != null) profileCache.put(cacheKey, profile)
                profile.asModel()
            } catch (error: java.io.IOException) {
                cached?.profile?.asModel() ?: throw error
            } catch (error: retrofit2.HttpException) {
                if (error.code() in 500..599 && cached != null) return@apiCall cached.profile.asModel()
                if (error.code() in listOf(401, 403, 404) && cacheKey != null) profileCache.remove(cacheKey)
                throw error
            }
        }
    }

    override suspend fun follow(readerId: String) = apiCall {
        api.follow(readerId)
        profileCache.invalidate()
    }

    override suspend fun unfollow(readerId: String) = apiCall {
        api.unfollow(readerId)
        profileCache.invalidate()
    }

    override suspend fun readersOfBook(remoteBookId: String): List<PublicReader> =
        apiCall { api.readersOfBook(remoteBookId).map { it.asModel() } }

    override suspend fun receivedActivity(offset: Int) = apiCall {
        val page = api.receivedActivity(offset)
        com.mid.varagh.core.model.ReceivedActivityPage(
            page.items.map { com.mid.varagh.core.model.ReceivedActivity(it.id, it.kind, it.actor, it.targetId, it.title, it.body, it.createdAt, it.actorUsername, it.actorAvatar) },
            page.nextOffset,
        )
    }

    override suspend fun likeHighlight(id: String, liked: Boolean): Int = apiCall {
        val result = api.likeHighlight(id, mapOf("liked" to liked))
        profileCache.invalidate()
        result.likes
    }

    override suspend fun publicHighlights(bookId: String, page: Int, edition: String) =
        apiCall { api.highlights(bookId, page, edition).map { it.highlightModel() } }

    override suspend fun postPublicHighlight(bookId: String, page: Int, edition: String, body: String, parentId: String?, rects: List<List<Float>>) =
        apiCall { api.postHighlight(bookId, com.mid.varagh.core.network.model.HighlightPostDto(page, edition, body, parentId, rects))
            .map { it.highlightModel() } }

    private fun com.mid.varagh.core.network.model.PublicHighlightDto.highlightModel(): com.mid.varagh.core.model.PublicHighlight =
        com.mid.varagh.core.model.PublicHighlight(id, name, username, body, rects, goldUntil, replies.map { it.highlightModel() }, avatarUrl)

    override suspend fun coreadingInvitations() = apiCall {
        api.coreadingInvitations().map {
            com.mid.varagh.core.model.CoreadingInvitation(it.id, it.name, it.bookId, it.bookTitle, it.ownerUsername, it.ownerName)
        }
    }

    override suspend fun myCoreadingBooks() = apiCall { api.myCoreadingBooks() }

    override suspend fun coreadingMessages(group: String, before: Long?) = apiCall { api.coreadingMessages(group, before).messagesModel() }

    override suspend fun sendCoreadingMessage(group: String, body: String, clientId: String, replyTo: Long?, spoiler: Boolean) = apiCall {
        api.sendCoreadingMessage(group, com.mid.varagh.core.network.model.SendCoreadingMessageDto(body, clientId, replyTo, spoiler)).messagesModel()
    }

    private fun com.mid.varagh.core.network.model.CoreadingMessagesDto.messagesModel() =
        com.mid.varagh.core.model.CoreadingMessages(items.map {
            com.mid.varagh.core.model.CoreadingMessage(it.id, it.name, it.me, it.body, it.spoiler, it.quoted, it.goldUntil, it.sentAt)
        }, before)

    override suspend fun coreading(bookId: String) = apiCall { api.coreading(bookId).asModel() }

    override suspend fun changeCoreading(bookId: String, action: String, groupId: String?, name: String?, days: Int?, username: String?) =
        apiCall { api.changeCoreading(bookId, com.mid.varagh.core.network.model.CoreadingActionDto(action, groupId, name, days, username)).asModel() }

    private fun com.mid.varagh.core.network.model.CoreadingDto.asModel() = com.mid.varagh.core.model.Coreading(
        title,
        groups.map { group ->
            com.mid.varagh.core.model.CoreadingGroup(group.id, group.name, group.owner, group.day, group.days, group.target,
                group.members.map { com.mid.varagh.core.model.CoreadingMember(it.id, it.username, it.name, it.avatarUrl, it.goldUntil, it.me, it.progress, it.pace) })
        },
        invites.map { com.mid.varagh.core.model.CoreadingInvite(it.id, it.name, it.ownerUsername, it.ownerName) },
    )

    override suspend fun searchCatalog(query: String): List<BookMeta> =
        apiCall { api.searchBooks(query).mapNotNull { it.asModel() } }
}

internal fun BookMetaDto.asModel(): BookMeta? =
    id?.let { BookMeta(remoteId = it, title = title, author = author, pageCount = pageCount, coverUrl = coverUrl, readingProgress = readingProgress, readingMinutes = readingMinutes) }

internal fun PublicReaderDto.asModel(): com.mid.varagh.core.model.PublicReader = PublicReader(
    id = id,
    username = username,
    displayName = displayName,
    bio = bio,
    avatarUrl = avatarUrl,
    currentlyReading = currentlyReading?.asModel(),
    booksFinished = booksFinished,
    isFollowedByMe = isFollowedByMe,
    goldUntil = goldUntil,
    joinedAt = joinedAt,
    followers = followers,
    publicFollowers = publicFollowers.map { it.asModel() },
    isAi = isAi,
    business = business?.let { card ->
        com.mid.varagh.core.model.BusinessCard(
            kind = com.mid.varagh.core.model.BusinessKind.entries.firstOrNull { it.name == card.kind }
                ?: com.mid.varagh.core.model.BusinessKind.OTHER,
            kindName = card.kindName, headline = card.headline, about = card.about, city = card.city,
            website = card.website, instagram = card.instagram, telegram = card.telegram, youtube = card.youtube,
            contactEmail = card.contactEmail, verified = card.verified == true,
        )
    },
    readingMinutes = readingMinutes,
    bookReadingStatus = bookReadingStatus,
    bookCurrentPage = bookCurrentPage,
    bookReadingRecent = bookReadingRecent,
    isViewer = isViewer,
    readingBooks = readingBooks.mapNotNull { it.asModel() },
    publishedBooks = publishedBooks.mapNotNull { it.asModel() },
    publishedVoices = publishedVoices.mapNotNull { it.asModel() },
    bookReviews = bookReviews.map { com.mid.varagh.core.model.ProfileBookReview(it.title, it.bookId, it.body) },
    highlights = highlights.map { com.mid.varagh.core.model.ProfileHighlight(it.title, it.page, it.body, it.id, it.bookId, it.edition, it.likes, it.liked) },
    finishedBooks = finishedBooks.mapNotNull { f ->
        f.id?.let { id ->
            com.mid.varagh.core.model.FinishedBook(
                book = BookMeta(remoteId = id, title = f.title, author = f.author, pageCount = f.pageCount, coverUrl = f.coverUrl),
                rating = f.rating, finishedAt = f.finishedAt, inStore = f.inStore, readingMinutes = f.readingMinutes, review = f.review,
            )
        }
    },
)

internal fun FeedItemDto.asModel() = FeedItem(
    id = id,
    reader = reader.asModel(),
    book = book.asModel() ?: BookMeta(remoteId = "", title = book.title, author = book.author, pageCount = book.pageCount, coverUrl = book.coverUrl),
    type = runCatching { FeedItemType.valueOf(type) }.getOrDefault(FeedItemType.READING),
    progressPercent = progressPercent,
    createdAt = createdAt,
)
