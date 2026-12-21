package com.mid.varagh.core.domain.usecase

import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.ReadingStatus
import io.mockk.coEvery
import io.mockk.coVerify
import io.mockk.mockk
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertTrue
import org.junit.Test

class ExportBookCopyUseCaseTest {

    private val files = mockk<BookFileRepository>(relaxUnitFun = true)
    private val books = mockk<BookRepository>()
    private val export = ExportBookCopyUseCase(files, books)

    private fun book(uri: String) = Book(1, "t", null, uri, "h", 10, null, 0, null, null, ReadingStatus.READING, null, null)

    @Test
    fun `a personal book is copied to the chosen location`() = runTest {
        coEvery { books.getBook(1) } returns book("content://com.android.providers/document/1")
        export(1, "content://docs/new.pdf")
        coVerify { files.exportCopy("content://com.android.providers/document/1", "content://docs/new.pdf") }
    }

    @Test
    fun `a store download can never be exported`() = runTest {
        coEvery { books.getBook(1) } returns book("file:///data/user/0/com.mid.varagh/files/purchased/abc-123.pdf")
        val error = runCatching { export(1, "content://docs/new.pdf") }.exceptionOrNull()
        assertTrue(error is VaraghException.ProtectedContent)
        coVerify(exactly = 0) { files.exportCopy(any(), any()) }
    }

    @Test
    fun `an unknown book is reported as not found`() = runTest {
        coEvery { books.getBook(9) } returns null
        assertTrue(runCatching { export(9, "content://x") }.exceptionOrNull() is VaraghException.NotFound)
    }
}
