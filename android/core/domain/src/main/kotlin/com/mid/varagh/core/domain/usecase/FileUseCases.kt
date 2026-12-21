package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.NoAnalytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AnnotationRepository
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.PdfAnnotationWriter
import com.mid.varagh.core.model.AnalyticsEvents
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.NewBook
import com.mid.varagh.core.model.PageAnnotation
import com.mid.varagh.core.model.isStoreDownload
import kotlinx.coroutines.flow.Flow
import javax.inject.Inject

sealed interface ImportResult {
    data class Added(val bookId: Long, val title: String) : ImportResult
    data class Duplicate(val existing: Book) : ImportResult
}

/**
 * Imports a PDF picked with the Storage Access Framework: persists access, detects duplicates by
 * SHA-256, renders a cover from page 1 and adds the book. Throws [VaraghException.InvalidFile] or
 * [VaraghException.FileUnavailable].
 */
class ImportBookUseCase @Inject constructor(
    private val files: BookFileRepository,
    private val books: BookRepository,
    private val addBook: AddBookUseCase,
) {
    suspend operator fun invoke(fileUri: String): ImportResult {
        val info = files.inspect(fileUri)
        books.findByHash(info.fileHash)?.let { existing ->
            if (existing.fileUri != fileUri) {
                // Re-picking a book whose file went missing repairs it; otherwise keep the existing
                // copy and drop the permission we no longer need.
                if (files.isReadable(existing.fileUri)) files.releaseAccess(fileUri) else books.updateFileUri(existing.id, fileUri)
            }
            return ImportResult.Duplicate(existing)
        }
        val cover = files.renderCover(fileUri, info.fileHash)
        val title = titleFromFileName(info.displayName)
        val result = addBook(
            NewBook(
                title = title,
                author = null,
                fileUri = fileUri,
                fileHash = info.fileHash,
                pageCount = info.pageCount,
                coverPath = cover,
            ),
        )
        return when (result) {
            is AddBookResult.Added -> ImportResult.Added(result.bookId, title)
            is AddBookResult.Duplicate -> ImportResult.Duplicate(result.existing)
        }
    }

    companion object {
        /** "my_book-name.pdf" -> "my book name". */
        fun titleFromFileName(name: String?): String =
            name.orEmpty()
                .substringBeforeLast('.', name.orEmpty())
                .replace('_', ' ')
                .replace(Regex("\\s+"), " ")
                .trim()
                .ifBlank { AddBookUseCase.UNTITLED }
    }
}

/**
 * Points a book at a new copy of its file (after the original was moved or permission was lost).
 * The new file must be the same document (same SHA-256).
 */
class RelinkBookFileUseCase @Inject constructor(
    private val files: BookFileRepository,
    private val books: BookRepository,
) {
    suspend operator fun invoke(bookId: Long, newFileUri: String) {
        val book = books.getBook(bookId) ?: throw VaraghException.NotFound("Book")
        val info = files.inspect(newFileUri)
        if (info.fileHash != book.fileHash) {
            files.releaseAccess(newFileUri)
            throw VaraghException.DifferentFile()
        }
        books.updateFileUri(bookId, newFileUri)
        if (book.coverPath == null) {
            books.updateFileInfo(bookId, info.pageCount, files.renderCover(newFileUri, info.fileHash))
        }
    }
}

/**
 * Saves a copy of a personal book to a location the reader chose (e.g. Documents). Books downloaded
 * from the store cannot be exported: they stay in the app's private storage.
 */
class ExportBookCopyUseCase @Inject constructor(
    private val files: BookFileRepository,
    private val books: BookRepository,
    private val analytics: Analytics = NoAnalytics,
) {
    suspend operator fun invoke(bookId: Long, destinationUri: String) {
        val book = books.getBook(bookId) ?: throw VaraghException.NotFound("Book")
        if (book.isStoreDownload) throw VaraghException.ProtectedContent()
        files.exportCopy(book.fileUri, destinationUri)
        analytics.track(AnalyticsEvents.BOOK_COPY_EXPORTED, "book_detail")
    }
}


/** Outcome of [SaveAnnotationsUseCase]. */
enum class AnnotationSaveResult {
    /** Written into the book's own PDF, which was replaced (personal books). */
    SAVED_TO_FILE,

    /** Stored inside the app only (books downloaded from the store). */
    SAVED_IN_APP,
}

/**
 * Saves the reader's pending annotation changes.
 *  - A personal book: the annotations are written into its PDF, replacing the file (the reader
 *    chose this; the writer restores the original if anything fails).
 *  - A store download: never touches the file. The annotations are kept in the app's private
 *    storage, so they stay as hidden as the book itself and can never be exported.
 */
class SaveAnnotationsUseCase @Inject constructor(
    private val books: BookRepository,
    private val annotations: AnnotationRepository,
    private val writer: PdfAnnotationWriter,
    private val analytics: Analytics = NoAnalytics,
) {
    suspend operator fun invoke(bookId: Long, pending: List<PageAnnotation>, removedSavedIds: Set<String>): AnnotationSaveResult {
        val book = books.getBook(bookId) ?: throw VaraghException.NotFound("Book")
        if (book.isStoreDownload) {
            annotations.apply(bookId, add = pending, removeIds = removedSavedIds)
            analytics.track(AnalyticsEvents.ANNOTATION_SAVED, "reader", mapOf("count" to pending.size, "target" to "app"))
            return AnnotationSaveResult.SAVED_IN_APP
        }
        if (pending.isEmpty() && removedSavedIds.isEmpty()) return AnnotationSaveResult.SAVED_TO_FILE
        if (pending.isNotEmpty()) {
            val result = writer.embed(book.fileUri, pending)
            books.updateFileContent(bookId, result.sha256, result.pageCount)
            analytics.track(AnalyticsEvents.ANNOTATION_SAVED, "reader", mapOf("count" to pending.size, "target" to "file"))
        }
        // Highlights, underlines and pen strokes are now part of the page itself. A note's text cannot be drawn
        // on a page, so the app also remembers notes and shows them on top (Android's renderer ignores annotation objects).
        val notes = pending.filter { it.kind == AnnotationKind.NOTE }
        if (notes.isNotEmpty() || removedSavedIds.isNotEmpty()) annotations.apply(bookId, add = notes, removeIds = removedSavedIds)
        return AnnotationSaveResult.SAVED_TO_FILE
    }
}

/** The annotations already saved inside the app for a book (store downloads). */
class ObserveAnnotationsUseCase @Inject constructor(
    private val annotations: AnnotationRepository,
) {
    operator fun invoke(bookId: Long): Flow<List<PageAnnotation>> = annotations.observe(bookId)
}

/**
 * Lets the reader grant write access to the very file of a book (so annotations can be saved into
 * it) by picking it again. The picked file must be the same document (same SHA-256), otherwise
 * [VaraghException.DifferentFile] is thrown and nothing changes. Store downloads cannot be unlocked.
 */
class GrantWriteAccessUseCase @Inject constructor(
    private val files: BookFileRepository,
    private val books: BookRepository,
) {
    suspend operator fun invoke(bookId: Long, pickedFileUri: String) {
        val book = books.getBook(bookId) ?: throw VaraghException.NotFound("Book")
        if (book.isStoreDownload) throw VaraghException.ProtectedContent()
        val info = files.inspect(pickedFileUri)
        if (info.fileHash != book.fileHash) throw VaraghException.DifferentFile()
        files.persistWriteAccess(pickedFileUri)
        books.updateFileUri(bookId, pickedFileUri)
    }
}
