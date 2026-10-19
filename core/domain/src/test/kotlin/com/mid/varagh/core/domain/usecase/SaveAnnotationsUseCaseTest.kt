package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AnnotationRepository
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.EmbeddedPdf
import com.mid.varagh.core.domain.repository.PdfAnnotationWriter
import com.mid.varagh.core.domain.repository.PdfFileInfo
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import com.mid.varagh.core.model.ReadingStatus
import io.mockk.coEvery
import io.mockk.coVerify
import io.mockk.mockk
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class SaveAnnotationsUseCaseTest {

    private val books = mockk<BookRepository>(relaxUnitFun = true)
    private val annotations = mockk<AnnotationRepository>(relaxUnitFun = true)
    private val writer = mockk<PdfAnnotationWriter>()
    private val save = SaveAnnotationsUseCase(books, annotations, writer)

    private fun book(uri: String) = Book(7, "t", null, uri, "oldhash", 10, null, 0, null, null, ReadingStatus.READING, null, null)

    private val highlight = PageAnnotation(
        "a", 0, AnnotationKind.HIGHLIGHT, AnnotationColor.YELLOW, rects = listOf(NormalizedRect(0.1f, 0.1f, 0.5f, 0.13f)), createdAt = 1,
    )

    @Test
    fun `a personal book is rewritten in place and its hash is updated`() = runTest {
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        coEvery { writer.embed("content://docs/document/1", listOf(highlight)) } returns EmbeddedPdf("newhash", 10)

        val result = save(7, listOf(highlight), emptySet())

        assertEquals(AnnotationSaveResult.SAVED_TO_FILE, result)
        coVerify { books.updateFileContent(7, "newhash", 10) }
        coVerify(exactly = 0) { annotations.apply(any(), any(), any()) }
    }

    @Test
    fun `notes of a personal book are remembered by the app as well, highlights are not`() = runTest {
        val note = PageAnnotation("n", 0, AnnotationKind.NOTE, AnnotationColor.PINK, point = com.mid.varagh.core.model.NormalizedPoint(0.5f, 0.5f), text = "hi", createdAt = 1)
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        coEvery { writer.embed(any(), any()) } returns EmbeddedPdf("newhash", 10)

        save(7, listOf(highlight, note), setOf("old-note"))

        coVerify { annotations.apply(7, listOf(note), setOf("old-note")) }
    }

    @Test
    fun `a store download is never rewritten, its annotations stay inside the app`() = runTest {
        coEvery { books.getBook(7) } returns book("content://com.mid.varagh.protected/varagh-protected/x.vpdf")

        val result = save(7, listOf(highlight), setOf("old"))

        assertEquals(AnnotationSaveResult.SAVED_IN_APP, result)
        coVerify { annotations.apply(7, listOf(highlight), setOf("old")) }
        coVerify(exactly = 0) { writer.embed(any(), any()) }
        coVerify(exactly = 0) { books.updateFileContent(any(), any(), any()) }
    }

    @Test
    fun `a failed embed leaves the book record untouched and reports why`() = runTest {
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        coEvery { writer.embed(any(), any()) } throws VaraghException.WriteAccessRequired()

        val error = runCatching { save(7, listOf(highlight), emptySet()) }.exceptionOrNull()

        assertTrue(error is VaraghException.WriteAccessRequired)
        coVerify(exactly = 0) { books.updateFileContent(any(), any(), any()) }
    }

    @Test
    fun `saving nothing for a personal book does not touch the file`() = runTest {
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        assertEquals(AnnotationSaveResult.SAVED_TO_FILE, save(7, emptyList(), emptySet()))
        coVerify(exactly = 0) { writer.embed(any(), any()) }
    }

    // ---- write access

    private val files = mockk<BookFileRepository>(relaxUnitFun = true)
    private val grant = GrantWriteAccessUseCase(files, books)

    @Test
    fun `write access is granted only for the very same document`() = runTest {
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        coEvery { files.inspect("content://docs/document/9") } returns PdfFileInfo("x.pdf", "oldhash", 10, 100)

        grant(7, "content://docs/document/9")

        coVerify { files.persistWriteAccess("content://docs/document/9") }
        coVerify { books.updateFileUri(7, "content://docs/document/9") }
    }

    @Test
    fun `a different file or a store download cannot be unlocked`() = runTest {
        coEvery { books.getBook(7) } returns book("content://docs/document/1")
        coEvery { files.inspect(any()) } returns PdfFileInfo("other.pdf", "SOMETHING-ELSE", 10, 100)
        assertTrue(runCatching { grant(7, "content://docs/document/9") }.exceptionOrNull() is VaraghException.DifferentFile)
        coVerify(exactly = 0) { files.persistWriteAccess(any()) }
        coVerify(exactly = 0) { books.updateFileUri(any(), any()) }

        coEvery { books.getBook(8) } returns book("content://x.protected/varagh-protected/a.vpdf").copy(id = 8)
        assertTrue(runCatching { grant(8, "content://docs/document/9") }.exceptionOrNull() is VaraghException.ProtectedContent)
    }
}
