package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.NoAnalytics
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.BookmarkRepository
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.domain.nudge.ReadingEvents
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.ReadingEvent
import com.mid.varagh.core.model.NewBook
import com.mid.varagh.core.model.ReadingStatus
import com.mid.varagh.core.model.isStoreDownload
import javax.inject.Inject

sealed interface AddBookResult {
    data class Added(val bookId: Long) : AddBookResult

    /** A book with the same file hash is already in the library. */
    data class Duplicate(val existing: Book) : AddBookResult
}

/** Adds a book unless the same file (by SHA-256) is already in the library. */
class AddBookUseCase @Inject constructor(
    private val books: BookRepository,
    private val analytics: Analytics = NoAnalytics,
) {
    suspend operator fun invoke(book: NewBook): AddBookResult {
        require(book.fileHash.isNotBlank()) { "fileHash is required" }
        books.findByHash(book.fileHash)?.let { return AddBookResult.Duplicate(it) }
        val title = book.title.trim().ifBlank { UNTITLED }
        val author = book.author?.trim()?.ifBlank { null }
        val id = books.addBook(book.copy(title = title, author = author))
        analytics.track(
            AnalyticsEvents.BOOK_ADDED, "library",
            mapOf("title" to title, "author" to author, "pages" to book.pageCount, "source" to "device"),
        )
        return AddBookResult.Added(id)
    }

    companion object {
        const val UNTITLED = "Untitled"
    }
}

/**
 * Called when the reader opens a book: stamps `lastOpenedAt` and moves a WANT_TO_READ book to
 * READING. Returns the book, or null if it no longer exists.
 */
class OpenBookUseCase @Inject constructor(
    private val books: BookRepository,
    private val analytics: Analytics = NoAnalytics,
) {
    suspend operator fun invoke(bookId: Long): Book? {
        val book = books.getBook(bookId) ?: return null
        books.markOpened(bookId)
        if (book.status == ReadingStatus.WANT_TO_READ) books.setStatus(bookId, ReadingStatus.READING)
        analytics.track(
            AnalyticsEvents.BOOK_OPENED, "reader",
            mapOf("title" to book.title, "pages" to book.pageCount, "source" to if (book.isStoreDownload) "store" else "device"),
        )
        return books.getBook(bookId)
    }
}

/** Saves the current page. Page numbers outside the book are clamped. */
class SaveReadingProgressUseCase @Inject constructor(
    private val books: BookRepository,
) {
    suspend operator fun invoke(bookId: Long, page: Int) {
        val book = books.getBook(bookId) ?: return
        val clamped = page.coerceIn(0, (book.pageCount - 1).coerceAtLeast(0))
        books.saveProgress(bookId, clamped)
    }
}

class SetBookStatusUseCase @Inject constructor(
    private val books: BookRepository,
    private val events: ReadingEvents = ReadingEvents.None,
) {
    suspend operator fun invoke(bookId: Long, status: ReadingStatus) {
        val before = books.getBook(bookId)?.status
        books.setStatus(bookId, status)
        // Finishing a book is a moment: the app offers the "I finished it" card.
        if (status == ReadingStatus.FINISHED && before != ReadingStatus.FINISHED) events.emit(ReadingEvent.BookFinished(bookId))
    }
}

class SetBookRatingUseCase @Inject constructor(
    private val books: BookRepository,
) {
    /** [rating] 0..5 or null to clear. */
    suspend operator fun invoke(bookId: Long, rating: Int?) {
        require(rating == null || rating in 0..Book.MAX_RATING) { "rating must be 0..${Book.MAX_RATING}" }
        books.setRating(bookId, rating)
    }
}

class UpdateBookDetailsUseCase @Inject constructor(
    private val books: BookRepository,
) {
    suspend operator fun invoke(bookId: Long, title: String, author: String?) {
        val cleanTitle = title.trim()
        require(cleanTitle.isNotEmpty()) { "title must not be blank" }
        books.updateMetadata(bookId, cleanTitle, author?.trim()?.ifBlank { null })
    }
}

/**
 * Removes a book from the library with its cover thumbnail and file permission.
 * The PDF file itself is never deleted.
 */
class DeleteBookUseCase @Inject constructor(
    private val books: BookRepository,
    private val files: BookFileRepository,
) {
    suspend operator fun invoke(bookId: Long) {
        val book = books.getBook(bookId) ?: return
        books.deleteBook(bookId)
        files.deleteCover(book.coverPath)
        runCatching { files.releaseAccess(book.fileUri) }
    }
}

/** Adds a bookmark on [page], or removes the existing one. Returns true if the page is now bookmarked. */
class ToggleBookmarkUseCase @Inject constructor(
    private val bookmarks: BookmarkRepository,
) {
    suspend operator fun invoke(bookId: Long, page: Int, note: String? = null): Boolean {
        val existing = bookmarks.findOnPage(bookId, page)
        return if (existing != null) {
            bookmarks.deleteBookmark(existing.id)
            false
        } else {
            bookmarks.addBookmark(bookId, page, note?.trim()?.ifBlank { null })
            true
        }
    }
}
