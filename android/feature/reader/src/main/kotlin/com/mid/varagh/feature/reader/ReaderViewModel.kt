package com.mid.varagh.feature.reader

import androidx.compose.ui.unit.IntSize
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.trackError
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.BookmarkRepository
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.domain.usecase.AnnotationSaveResult
import com.mid.varagh.core.domain.usecase.GrantWriteAccessUseCase
import com.mid.varagh.core.domain.usecase.ObserveAnnotationsUseCase
import com.mid.varagh.core.domain.usecase.OpenBookUseCase
import com.mid.varagh.core.domain.usecase.RecordReadingSessionUseCase
import com.mid.varagh.core.domain.usecase.RelinkBookFileUseCase
import com.mid.varagh.core.domain.usecase.SaveAnnotationsUseCase
import com.mid.varagh.core.domain.usecase.SaveReadingProgressUseCase
import com.mid.varagh.core.domain.usecase.ToggleBookmarkUseCase
import com.mid.varagh.core.model.Bookmark
import com.mid.varagh.core.model.UserPreferences
import com.mid.varagh.core.model.isStoreDownload
import com.mid.varagh.feature.reader.annotations.AnnotationSession
import com.mid.varagh.feature.reader.navigation.ReaderRoute
import com.mid.varagh.core.pdf.PdfDocument
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

sealed interface ReaderLoadState {
    data object Loading : ReaderLoadState
    data class Failed(val error: Throwable) : ReaderLoadState
    data object Ready : ReaderLoadState
}

data class ReaderUiState(
    val load: ReaderLoadState = ReaderLoadState.Loading,
    val title: String = "",
    val pageCount: Int = 0,
    /** Page to show when the document first appears (the saved position). */
    val initialPage: Int = 0,
    val currentPage: Int = 0,
    /** Page sizes in PDF points; empty until measured. */
    val pageSizes: List<IntSize> = emptyList(),
    val bookmarks: List<Bookmark> = emptyList(),
    /** A book downloaded from the store: screenshots and screen recording are blocked while it is open. */
    val isProtected: Boolean = false,
    val remoteId: String? = null,
    val editionHash: String = "",
    val finished: Boolean = false,
    val finishing: Boolean = false,
    val finishError: Throwable? = null,
) {
    val currentBookmark: Bookmark? get() = bookmarks.firstOrNull { it.page == currentPage }
}

@HiltViewModel
class ReaderViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val opener: PdfDocument.Opener,
    private val openBook: OpenBookUseCase,
    private val books: BookRepository,
    private val bookmarks: BookmarkRepository,
    private val saveProgress: SaveReadingProgressUseCase,
    private val setStatus: com.mid.varagh.core.domain.usecase.SetBookStatusUseCase,
    private val recordSession: RecordReadingSessionUseCase,
    private val toggleBookmark: ToggleBookmarkUseCase,
    private val relinkFile: RelinkBookFileUseCase,
    private val files: BookFileRepository,
    private val preferencesRepository: UserPreferencesRepository,
    private val time: TimeProvider,
    private val saveAnnotations: SaveAnnotationsUseCase,
    private val observeAnnotations: ObserveAnnotationsUseCase,
    private val grantWriteAccess: GrantWriteAccessUseCase,
    private val analytics: com.mid.varagh.core.domain.Analytics,
    private val social: com.mid.varagh.core.domain.repository.SocialRepository,
    private val purchasedContent: com.mid.varagh.core.domain.repository.PurchasedContentRepository,
) : ViewModel() {

    private val route = savedStateHandle.toRoute<ReaderRoute>()
    val bookId: Long = route.bookId

    private val _uiState = MutableStateFlow(ReaderUiState())
    val uiState: StateFlow<ReaderUiState> = _uiState.asStateFlow()

    val preferences: StateFlow<UserPreferences> = preferencesRepository.preferences
        .stateIn(viewModelScope, SharingStarted.Eagerly, UserPreferences())

    private val _document = MutableStateFlow<PdfDocument?>(null)
    val document: StateFlow<PdfDocument?> = _document.asStateFlow()

    /** Annotation state of the open book; survives recomposition and configuration changes. */
    val annotations = AnnotationSession()
    private var savedAnnotationsJob: Job? = null

    private var saveJob: Job? = null
    private var sessionStart: Long? = null
    private val pagesThisSession = mutableSetOf<Int>()

    init {
        load()
        viewModelScope.launch {
            bookmarks.observeBookmarks(bookId).collect { list -> _uiState.update { it.copy(bookmarks = list) } }
        }
    }

    /** [keepPage] reopens the document at that page (after annotations were embedded into the file). */
    private fun load(keepPage: Int? = null) {
        viewModelScope.launch {
            _uiState.update { it.copy(load = ReaderLoadState.Loading) }
            val result = runCatching {
                val book = openBook(bookId) ?: throw VaraghException.NotFound("Book")
                val savedPage = keepPage ?: route.startPage.takeIf { it >= 0 }
                    ?: books.observeBook(bookId).first()?.progress?.currentPage ?: 0
                val doc = opener.open(book.fileUri)
                Triple(book, savedPage.coerceIn(0, (doc.pageCount - 1).coerceAtLeast(0)), doc)
            }
            result.onSuccess { (book, page, doc) ->
                _document.value?.close()
                _document.value = doc
                if (book.pageCount != doc.pageCount) books.updateFileInfo(bookId, doc.pageCount, book.coverPath)
                if (book.coverPath == null) {
                    // e.g. restored from a backup on a new phone: render the cover now that the file is readable.
                    launch { files.renderCover(book.fileUri, book.fileHash)?.let { books.updateFileInfo(bookId, doc.pageCount, it) } }
                }
                _uiState.update {
                    it.copy(
                        load = ReaderLoadState.Ready,
                        title = book.title,
                        pageCount = doc.pageCount,
                        initialPage = page,
                        currentPage = page,
                        isProtected = book.isStoreDownload,
                        remoteId = if (book.isStoreDownload) purchasedContent.catalogIdForDownload(book.id) ?: book.remoteId else book.remoteId,
                        editionHash = book.fileHash,
                        finished = book.status == com.mid.varagh.core.model.ReadingStatus.FINISHED,
                    )
                }
                pagesThisSession += page
                if (savedAnnotationsJob == null) {
                    // Store downloads keep all their annotations inside the app, personal books only their notes
                    // (everything else is drawn into the file); either way we draw what is saved here.
                    savedAnnotationsJob = launch { observeAnnotations(bookId).collect { annotations.saved = it } }
                }
                launch {
                    val sizes = runCatching { doc.allPageSizes() }.getOrDefault(emptyList())
                    _uiState.update { it.copy(pageSizes = sizes) }
                }
            }.onFailure { error ->
                analytics.trackError("reader_open", error, "reader")
                _uiState.update { it.copy(load = ReaderLoadState.Failed(error)) }
            }
        }
    }

    fun retry() = load()

    /** Saves the pending annotation changes: into the file (personal books) or the app (store downloads). */
    fun onSaveAnnotations() {
        if (annotations.saving || !annotations.hasChanges) return
        viewModelScope.launch {
            annotations.saving = true
            try {
                val result = saveAnnotations(bookId, annotations.pending.toList(), annotations.erasedSavedIds.toSet())
                if (result == AnnotationSaveResult.SAVED_TO_FILE) annotations.markSavedToFile() else annotations.commitInApp()
                annotations.lastSavedToFile = result == AnnotationSaveResult.SAVED_TO_FILE
                annotations.saveCount++
                // The file changed under the renderer: reopen it at the same page to show the embedded annotations.
                if (result == AnnotationSaveResult.SAVED_TO_FILE) load(keepPage = _uiState.value.currentPage)
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.WriteAccessRequired) {
                annotations.needsWriteAccess = true
            } catch (e: Exception) {
                annotations.error = e
            } finally {
                annotations.saving = false
            }
        }
    }

    /** The reader picked the book file again with write access: unlock saving and retry the save. */
    fun onWriteAccessPicked(fileUri: String) {
        annotations.needsWriteAccess = false
        viewModelScope.launch {
            try {
                grantWriteAccess(bookId, fileUri)
                onSaveAnnotations()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                annotations.error = e
            }
        }
    }

    /** The user picked the moved file again; check it's the same book and reopen. */
    fun relink(fileUri: String) {
        viewModelScope.launch {
            runCatching { relinkFile(bookId, fileUri) }
                .onSuccess { load() }
                .onFailure { error -> _uiState.update { it.copy(load = ReaderLoadState.Failed(error)) } }
        }
    }

    suspend fun loadPublicHighlights(book: String, page: Int, edition: String) =
        social.publicHighlights(book, page, edition).mapNotNull { note ->
            val rects = note.rects.mapNotNull { box ->
                if (box.size != 4 || box.any { it !in 0f..1f } || box[0] >= box[2] || box[1] >= box[3]) null
                else com.mid.varagh.core.model.NormalizedRect(box[0], box[1], box[2], box[3])
            }
            if (rects.isEmpty()) null else com.mid.varagh.core.model.PageAnnotation(
                id = "public:${note.id}", page = page, kind = com.mid.varagh.core.model.AnnotationKind.HIGHLIGHT,
                color = com.mid.varagh.core.model.AnnotationColor.BLUE, rects = rects, createdAt = 0L,
            )
        }

    fun finishBook() {
        val state = _uiState.value
        if (state.finishing || state.finished || state.load != ReaderLoadState.Ready ||
            state.pageCount == 0 || state.currentPage != state.pageCount - 1) return
        _uiState.update { it.copy(finishing = true, finishError = null) }
        viewModelScope.launch {
            try {
                saveJob?.cancel()
                saveProgress(bookId, state.currentPage)
                setStatus(bookId, com.mid.varagh.core.model.ReadingStatus.FINISHED)
                _uiState.update { it.copy(finished = true) }
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (error: Exception) {
                _uiState.update { it.copy(finishError = error) }
            } finally {
                _uiState.update { it.copy(finishing = false) }
            }
        }
    }

    fun onPageChanged(page: Int) {
        val state = _uiState.value
        if (page == state.currentPage || page !in 0 until state.pageCount) return
        _uiState.update { it.copy(currentPage = page) }
        pagesThisSession += page
        saveJob?.cancel()
        saveJob = viewModelScope.launch {
            delay(SAVE_DEBOUNCE_MS)
            saveProgress(bookId, page)
        }
    }

    fun onResume() {
        sessionStart = time.nowMillis()
        pagesThisSession.clear()
        pagesThisSession += _uiState.value.currentPage
    }

    /** Saves the exact position and closes the current reading session. */
    fun onPause() {
        val page = _uiState.value.currentPage
        val start = sessionStart
        val pages = pagesThisSession.size
        sessionStart = null
        saveJob?.cancel()
        if (_uiState.value.load != ReaderLoadState.Ready) return
        viewModelScope.launch {
            saveProgress(bookId, page)
            if (start != null) recordSession(bookId, start, time.nowMillis(), pages)
        }
    }

    fun onToggleBookmark() {
        val page = _uiState.value.currentPage
        viewModelScope.launch { toggleBookmark(bookId, page) }
    }

    fun onAddBookmarkNote(note: String) {
        val state = _uiState.value
        viewModelScope.launch {
            val existing = state.currentBookmark
            if (existing != null) {
                bookmarks.updateNote(existing.id, note.trim().ifBlank { null })
            } else {
                bookmarks.addBookmark(bookId, state.currentPage, note.trim().ifBlank { null })
            }
        }
    }

    fun onEditBookmark(bookmark: Bookmark, note: String) {
        viewModelScope.launch { bookmarks.updateNote(bookmark.id, note.trim().ifBlank { null }) }
    }

    fun onDeleteBookmark(bookmark: Bookmark) {
        viewModelScope.launch { bookmarks.deleteBookmark(bookmark.id) }
    }

    fun updatePreferences(transform: (UserPreferences) -> UserPreferences) {
        viewModelScope.launch { preferencesRepository.update(transform) }
    }

    fun onTrimMemory(level: Int) {
        _document.value?.trimMemory(level)
    }

    override fun onCleared() {
        _document.value?.close()
        _document.value = null
    }

    private companion object {
        const val SAVE_DEBOUNCE_MS = 600L
    }
}
