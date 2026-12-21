package com.mid.varagh.feature.store

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.AuthState
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest

@Composable
internal fun ObserveStorePreparations(viewModel: ViewModel, observe: suspend () -> Unit) {
    val lifecycle = LocalLifecycleOwner.current.lifecycle
    LaunchedEffect(lifecycle, viewModel) {
        lifecycle.repeatOnLifecycle(Lifecycle.State.RESUMED) { observe() }
    }
}

internal suspend fun watchStorePreparations(
    store: StoreRepository,
    bookId: String? = null,
    auth: AuthRepository? = null,
    accept: (List<LibraryPreparation>) -> Unit,
) {
    suspend fun poll(signedIn: Boolean) {
        while (true) {
            try {
                val personal = if (signedIn) {
                    store.preparations().filter { bookId == null || it.bookId == bookId }
                        .groupBy { it.bookId to it.language }.values
                        .map { it.maxBy(LibraryPreparation::targetEdition) }
                } else emptyList()
                val public = try {
                    store.publicPreparations(bookId)
                } catch (_: VaraghException.NotFound) {
                    // Older servers only expose each reader's own requests.
                    emptyList()
                }
                accept((personal + public).associateBy { it.bookId to it.language }.values.toList())
            } catch (_: VaraghException) {
                // Keep the last known statuses through transient connection failures.
            }
            delay(15_000)
        }
    }
    if (auth == null) poll(false)
    else auth.authState.collectLatest { identity -> poll(identity is AuthState.SignedIn) }
}

@StringRes
internal fun preparationStatusLabel(status: String): Int = when (status) {
    "REQUESTED" -> R.string.store_preparation_queued
    "DOWNLOAD_GUTENBERG" -> R.string.store_preparation_source
    "ENRICH_METADATA", "WRITE_STORE_DESCRIPTION", "SET_CATEGORIES" -> R.string.store_preparation_metadata
    "TRANSLATE" -> R.string.store_preparation_translating
    "BUILD_COVER", "BUILD_COVER_ART", "APPLY_COVER_TEMPLATE", "PREPARE_PDF_COVER" -> R.string.store_preparation_cover
    "BUILD_POSTER" -> R.string.store_preparation_poster
    "QUALITY_CONTROL" -> R.string.store_preparation_quality
    "BUILD_COLOPHON", "BUILD_FINAL_BOOK" -> R.string.store_preparation_book
    "PUBLISH" -> R.string.store_preparation_publishing
    "READY" -> R.string.store_translation_ready
    else -> R.string.store_preparation_working
}
