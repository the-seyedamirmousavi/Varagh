package com.mid.varagh.feature.store

import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.StoreBook
import com.mid.varagh.core.model.StorePage
import io.mockk.coEvery
import io.mockk.coVerify
import io.mockk.every
import io.mockk.mockk
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test

/** A store that could not load (no network, an expired session) loads again by itself when it is shown again. */
@OptIn(ExperimentalCoroutinesApi::class)
class StoreViewModelRetryTest {
    private val store = mockk<StoreRepository>(relaxed = true)
    private val analytics = mockk<Analytics>(relaxed = true)
    private val book = mockk<StoreBook>(relaxed = true)

    @Before
    fun setUp() = Dispatchers.setMain(UnconfinedTestDispatcher())

    @After
    fun tearDown() = Dispatchers.resetMain()

    @Test
    fun anEmptyStoreAfterAnErrorReloadsWhenShownAgain() = runTest {
        var calls = 0
        coEvery { store.browse(any(), any(), any(), any(), any(), true) } answers {
            if (calls++ == 0) throw VaraghException.Network() else StorePage(listOf(book), page = 0, totalPages = 1)
        }
        val vm = StoreViewModel(store, analytics, mockk())
        assertNotNull(vm.state.value.error)
        assertEquals(0, vm.state.value.items.size)

        vm.onResume()

        assertNull(vm.state.value.error)
        assertEquals(listOf(book), vm.state.value.items)
    }

    @Test
    fun aLoadedStoreIsNotReloadedOnEveryReturn() = runTest {
        coEvery { store.browse(any(), any(), any(), any(), any(), true) } returns StorePage(listOf(book), page = 0, totalPages = 1)
        val vm = StoreViewModel(store, analytics, mockk())
        vm.onResume()
        vm.onResume()
        coVerify(exactly = 1) { store.browse(any(), any(), any(), any(), any(), true) }
    }

    @Test
    fun storeUsesPersonalPreparationsWhenThePublicQueueRouteIsMissing() = runTest {
        val auth = mockk<AuthRepository>()
        every { auth.authState } returns MutableStateFlow<AuthState>(AuthState.SignedIn("reader", "reader"))
        val request = LibraryPreparation("book-id", "Book", "fa", "BUILD_COVER")
        coEvery { store.preparations() } returns listOf(request)
        coEvery { store.publicPreparations(null) } throws VaraghException.NotFound("Public queue")
        val vm = StoreViewModel(store, analytics, auth)

        val watcher = launch(UnconfinedTestDispatcher(testScheduler)) { vm.watchPreparations() }
        try {
            assertEquals(request, vm.state.value.preparations["book-id"])
        } finally {
            watcher.cancel()
        }
    }
}
