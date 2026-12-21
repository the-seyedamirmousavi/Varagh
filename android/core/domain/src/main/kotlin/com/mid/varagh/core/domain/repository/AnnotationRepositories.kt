package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.PageAnnotation
import kotlinx.coroutines.flow.Flow

/**
 * Annotations kept inside the app (never in the book file): this is how books downloaded from the
 * store are annotated, because those files may not be rewritten or exported.
 */
interface AnnotationRepository {
    fun observe(bookId: Long): Flow<List<PageAnnotation>>

    /** Applies the whole change atomically: [removeIds] are dropped first, then [add] is appended. */
    suspend fun apply(bookId: Long, add: List<PageAnnotation>, removeIds: Set<String>)

    /** Forgets every annotation of the book (e.g. when it leaves the library). */
    suspend fun clear(bookId: Long)
}

/** What embedding annotations into a PDF produced. */
data class EmbeddedPdf(val sha256: String, val pageCount: Int)

/**
 * Writes annotations into a personal book's PDF file, replacing it in place. Implementations must
 * never leave a damaged file behind: the original is restored if anything goes wrong.
 */
interface PdfAnnotationWriter {

    /**
     * Embeds [annotations] as standard PDF annotations into the document behind [fileUri].
     * Throws `VaraghException.WriteAccessRequired` if the app may only read the file,
     * `VaraghException.InvalidFile` if the PDF cannot be edited, or `FileUnavailable`.
     */
    suspend fun embed(fileUri: String, annotations: List<PageAnnotation>): EmbeddedPdf
}
