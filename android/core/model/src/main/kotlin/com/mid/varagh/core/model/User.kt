package com.mid.varagh.core.model

/**
 * The reader's own profile. In the offline build there is exactly one, local, always-signed-in user.
 *
 * @property isPublic only meaningful with the remote backend (the toggle is hidden otherwise).
 * @property currentlyReadingBookId explicit pick; when null the most recently opened READING book is used.
 */
data class UserProfile(
    val id: Long,
    val displayName: String,
    val username: String,
    val bio: String,
    val avatarPath: String?,
    val isPublic: Boolean,
    val currentlyReadingBookId: Long?,
    val remoteId: String?,
) {
    companion object {
        const val LOCAL_USER_ID = 1L

        val DefaultLocal = UserProfile(
            id = LOCAL_USER_ID,
            displayName = "",
            username = "",
            bio = "",
            avatarPath = null,
            isPublic = false,
            currentlyReadingBookId = null,
            remoteId = null,
        )
    }
}

/** Authentication state. The local build is always [SignedIn] as the local user. */
sealed interface AuthState {
    data object SignedOut : AuthState
    data class SignedIn(val userId: String, val username: String) : AuthState
}

// ---- Remote-only models (the social features need a server; used from phase 8) ----

/** Another reader as seen publicly. */
data class PublicReader(
    val id: String,
    val username: String,
    val displayName: String,
    val bio: String,
    val avatarUrl: String?,
    val currentlyReading: BookMeta?,
    val booksFinished: Int,
    val isFollowedByMe: Boolean,
    /** The books they finished, newest first (only on their own page). */
    val finishedBooks: List<FinishedBook> = emptyList(),
    val goldUntil: Long? = null,
    val joinedAt: Long? = null,
    val followers: Int? = null,
    val publicFollowers: List<PublicReader> = emptyList(),
    val business: BusinessCard? = null,
    val isAi: Boolean = false,
    val readingMinutes: Int? = null,
    val bookReadingStatus: String? = null,
    val bookCurrentPage: Int? = null,
    val bookReadingRecent: Boolean = false,
    val isViewer: Boolean = false,
    val readingBooks: List<BookMeta> = emptyList(),
    val publishedBooks: List<BookMeta> = emptyList(),
    val publishedVoices: List<BookMeta> = emptyList(),
    val bookReviews: List<ProfileBookReview> = emptyList(),
    val highlights: List<ProfileHighlight> = emptyList(),
)

/** A book a reader finished; [inStore] true when it can be opened in the store. */
data class FinishedBook(val book: BookMeta, val rating: Int?, val finishedAt: Long?, val inStore: Boolean, val readingMinutes: Int? = null, val review: String? = null)

/** Shared-catalog book metadata (never the PDF). */
data class BookMeta(
    val remoteId: String,
    val title: String,
    val author: String?,
    val pageCount: Int?,
    val coverUrl: String?,
    val readingProgress: Float? = null,
    val readingMinutes: Int? = null,
)

/** "Reader X started / is reading / finished book Y". */
data class FeedItem(
    val id: String,
    val reader: PublicReader,
    val book: BookMeta,
    val type: FeedItemType,
    val progressPercent: Float?,
    val createdAt: Long,
)

enum class FeedItemType {
    STARTED,
    READING,
    FINISHED,
}

/** A page of the social feed. [nextCursor] is null on the last page. */
data class FeedPage(
    val items: List<FeedItem>,
    val nextCursor: String?,
)

/** A follow relationship between two readers. */
data class Follow(
    val followerId: String,
    val followeeId: String,
    val createdAt: Long,
)
