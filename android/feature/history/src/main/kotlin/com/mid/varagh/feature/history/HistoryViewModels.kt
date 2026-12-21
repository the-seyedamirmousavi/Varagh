package com.mid.varagh.feature.history

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import android.net.Uri
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.UserProfileRepository
import com.mid.varagh.core.domain.repository.BookmarkRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.domain.usecase.DeleteBookUseCase
import com.mid.varagh.core.domain.usecase.ExportBookCopyUseCase
import com.mid.varagh.core.domain.usecase.ObserveReadingStatsUseCase
import com.mid.varagh.core.domain.usecase.SetBookRatingUseCase
import com.mid.varagh.core.domain.usecase.SetBookStatusUseCase
import com.mid.varagh.core.domain.usecase.UpdateBookDetailsUseCase
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.Bookmark
import com.mid.varagh.core.model.ReadingSession
import com.mid.varagh.core.model.ReadingStats
import com.mid.varagh.core.model.ReadingStatus
import com.mid.varagh.core.sharing.ShareCard
import com.mid.varagh.core.sharing.ShareCardRenderer
import com.mid.varagh.core.sharing.ShareFooter
import com.mid.varagh.core.sharing.ShareFormat
import com.mid.varagh.feature.history.navigation.BookDetailRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

data class HistoryUiState(
    val loading: Boolean = true,
    val stats: ReadingStats = ReadingStats.Empty,
    val reading: List<BookWithProgress> = emptyList(),
    val finished: List<BookWithProgress> = emptyList(),
    val wantToRead: List<BookWithProgress> = emptyList(),
    val abandoned: List<BookWithProgress> = emptyList(),
) {
    val isEmpty: Boolean get() = reading.isEmpty() && finished.isEmpty() && wantToRead.isEmpty() && abandoned.isEmpty()
}

@HiltViewModel
class HistoryViewModel @Inject constructor(
    books: BookRepository,
    observeStats: ObserveReadingStatsUseCase,
) : ViewModel() {

    val uiState: StateFlow<HistoryUiState> = combine(
        observeStats(),
        books.observeBooksByStatus(ReadingStatus.READING),
        books.observeBooksByStatus(ReadingStatus.FINISHED),
        books.observeBooksByStatus(ReadingStatus.WANT_TO_READ),
        books.observeBooksByStatus(ReadingStatus.ABANDONED),
    ) { stats, reading, finished, want, abandoned ->
        HistoryUiState(
            loading = false,
            stats = stats,
            reading = reading,
            // Most recently finished first.
            finished = finished.sortedByDescending { it.book.finishedAt ?: 0L },
            wantToRead = want,
            abandoned = abandoned,
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), HistoryUiState())
}

data class BookDetailUiState(
    val loading: Boolean = true,
    val book: BookWithProgress? = null,
    val sessions: List<ReadingSession> = emptyList(),
    val totalMillis: Long = 0,
    val bookmarks: List<Bookmark> = emptyList(),
) {
    val pagesRead: Int get() = sessions.sumOf { it.pagesRead }
}

sealed interface BookDetailEvent {
    data object Deleted : BookDetailEvent
    data object Exported : BookDetailEvent
    data class Failed(val error: Throwable) : BookDetailEvent
}

@HiltViewModel
class BookDetailViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    books: BookRepository,
    sessions: ReadingSessionRepository,
    bookmarks: BookmarkRepository,
    private val setStatus: SetBookStatusUseCase,
    private val setRating: SetBookRatingUseCase,
    private val updateDetails: UpdateBookDetailsUseCase,
    private val deleteBook: DeleteBookUseCase,
    private val exportCopy: ExportBookCopyUseCase,
    private val shareCards: ShareCardRenderer,
    private val profiles: UserProfileRepository,
    private val auth: AuthRepository,
    private val analytics: Analytics,
    val featureFlags: FeatureFlags,
) : ViewModel() {

    val bookId: Long = savedStateHandle.toRoute<BookDetailRoute>().bookId

    private val events = Channel<BookDetailEvent>(Channel.BUFFERED)
    val eventFlow: Flow<BookDetailEvent> = events.receiveAsFlow()

    val uiState: StateFlow<BookDetailUiState> = combine(
        books.observeBook(bookId),
        sessions.observeSessions(bookId),
        sessions.observeTotalReadingMillis(bookId),
        bookmarks.observeBookmarks(bookId),
    ) { book, sessionList, total, marks ->
        BookDetailUiState(loading = false, book = book, sessions = sessionList, totalMillis = total, bookmarks = marks)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), BookDetailUiState())

    fun onStatus(status: ReadingStatus) = launchSafely { setStatus(bookId, status) }

    fun onRating(rating: Int?) = launchSafely { setRating(bookId, rating) }

    fun onSaveDetails(title: String, author: String?) = launchSafely { updateDetails(bookId, title, author) }

    fun onExportCopy(destinationUri: String) = launchSafely {
        exportCopy(bookId, destinationUri)
        events.send(BookDetailEvent.Exported)
    }

    private val sharing = MutableStateFlow<ShareCard?>(null)

    /** The card being shared (post or Instagram story), null when the sheet is closed. */
    val shareCard: StateFlow<ShareCard?> = sharing.asStateFlow()

    /** Opens the share sheet: "I'm reading" with the progress, or "I finished" for a finished book. */
    fun onShare(card: (readerName: String?) -> ShareCard) {
        viewModelScope.launch {
            // a guest has no name of their own on the card
            val name = if (auth.authState.first() is AuthState.SignedIn) profiles.observeProfile().first().displayName.ifBlank { null } else null
            sharing.value = card(name)
        }
    }

    fun onShareDismissed() {
        sharing.value = null
    }

    suspend fun renderShare(format: ShareFormat, footer: ShareFooter): Uri = shareCards.render(requireNotNull(sharing.value), format, footer)

    fun onShareShown(format: String) =
        analytics.track(AnalyticsEvents.SHARE_CARD_SHOWN, SCREEN, mapOf("type" to (sharing.value?.type ?: ""), "format" to format))

    fun onShared(format: String, target: String) =
        analytics.track(AnalyticsEvents.SHARE_CARD_SHARED, SCREEN, mapOf("type" to (sharing.value?.type ?: ""), "format" to format, "target" to target))

    fun onDelete() = launchSafely {
        deleteBook(bookId)
        events.send(BookDetailEvent.Deleted)
    }

    private fun launchSafely(block: suspend () -> Unit) {
        viewModelScope.launch {
            runCatching { block() }.onFailure { events.send(BookDetailEvent.Failed(it)) }
        }
    }

    private companion object {
        const val SCREEN = "book_detail"
    }
}
