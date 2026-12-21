package com.mid.varagh.feature.library

import app.cash.turbine.test
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.domain.usecase.ImportBookUseCase
import com.mid.varagh.core.domain.usecase.ImportResult
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.LibraryQuery
import com.mid.varagh.core.model.ReadingStatus
import com.mid.varagh.core.model.UserPreferences
import io.mockk.coEvery
import io.mockk.every
import io.mockk.mockk
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class LibraryViewModelTest {

    private val dispatcher = StandardTestDispatcher()
    private val books = mockk<BookRepository>()
    private val prefs = mockk<UserPreferencesRepository>()
    private val import = mockk<ImportBookUseCase>()

    @Before
    fun setUp() {
        Dispatchers.setMain(dispatcher)
        every { books.observeLibrary(any()) } returns flowOf(emptyList())
        every { prefs.preferences } returns MutableStateFlow(UserPreferences())
    }

    @After
    fun tearDown() = Dispatchers.resetMain()

    @Test
    fun emptyLibrary_isReportedAsEmpty() = runTest(dispatcher) {
        val vm = LibraryViewModel(books, prefs, import)
        vm.uiState.test {
            assertTrue(awaitItem().loading)
            val loaded = awaitItem()
            assertTrue(loaded.libraryEmpty)
            assertTrue(loaded.grid)
        }
    }

    @Test
    fun import_reportsAddedDuplicateAndFailure_inOrder() = runTest(dispatcher) {
        val existing = Book(9, "Masnavi", null, "u", "h", 1, null, 0, null, null, ReadingStatus.READING, null, null)
        coEvery { import("a") } returns ImportResult.Added(1, "Divan")
        coEvery { import("b") } returns ImportResult.Duplicate(existing)
        coEvery { import("c") } throws VaraghException.InvalidFile()
        val vm = LibraryViewModel(books, prefs, import)
        vm.events.test {
            vm.onImport(listOf("a", "b", "c"))
            advanceUntilIdle()
            assertEquals(LibraryMessage.Added("Divan"), awaitItem())
            assertEquals(LibraryMessage.Duplicate("Masnavi"), awaitItem())
            assertTrue((awaitItem() as LibraryMessage.Failed).error is VaraghException.InvalidFile)
        }
    }

    @Test
    fun continueReading_isTheLastOpenedUnfinishedBook() = runTest(dispatcher) {
        fun book(id: Long, opened: Long?, status: ReadingStatus) =
            BookWithProgress(Book(id, "b$id", null, "u$id", "h$id", 10, null, 0, opened, null, status, null, null), null)
        every { books.observeLibrary(any()) } returns flowOf(
            listOf(book(1, 100, ReadingStatus.READING), book(2, 300, ReadingStatus.FINISHED), book(3, 200, ReadingStatus.READING), book(4, null, ReadingStatus.WANT_TO_READ)),
        )
        val vm = LibraryViewModel(books, prefs, import)
        vm.uiState.test {
            awaitItem()
            // the finished book was opened last, but there is nothing to continue in it
            assertEquals(3L, awaitItem().continueReading?.book?.id)
        }
    }

    @Test
    fun statusFilter_keepsAdjacentPagesAvailable() = runTest(dispatcher) {
        val reading = Book(1, "A", null, "u", "h", 1, null, 0, null, null, ReadingStatus.READING, null, null)
        val all = listOf(BookWithProgress(reading, null), BookWithProgress(reading.copy(id = 2, status = ReadingStatus.FINISHED), null))
        every { books.observeLibrary(any()) } returns flowOf(all)
        val vm = LibraryViewModel(books, prefs, import)
        vm.uiState.test {
            awaitItem()
            assertEquals(all, awaitItem().books)
            vm.onStatusFilter(ReadingStatus.FINISHED)
            val selected = awaitItem()
            assertEquals(listOf(all.last()), selected.books)
            assertEquals(all, selected.pageBooks)
        }
    }
}
