package com.mid.varagh.feature.library

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.produceState
import com.mid.varagh.core.domain.repository.LibraryPreparation
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.IntSize
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.designsystem.component.BookCover
import com.mid.varagh.core.designsystem.component.PodcastCover
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.isStoreDownload
import com.mid.varagh.core.model.FeatureFlags
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.channels.awaitClose
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.callbackFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withPermit

internal val LocalLibraryArtwork = compositionLocalOf<LibraryArtworkViewModel?> { null }

@HiltViewModel
class LibraryArtworkViewModel @Inject constructor(
    @ApplicationContext context: Context,
    private val store: StoreRepository,
    private val voices: VoiceRepository,
    private val flags: FeatureFlags,
) : ViewModel() {
    private val manager = context.getSystemService(ConnectivityManager::class.java)
    private val covers = mutableStateMapOf<String, String>()
    private val requested = mutableMapOf<String, Int>()
    private val requests = Semaphore(4)
    val generation = MutableStateFlow(0)

    init {
        if (flags.isStoreEnabled) viewModelScope.launch {
            onlineChanges().collect { online ->
                if (online) generation.value++
            }
        }
    }

    fun image(id: String): String? = covers[id]

    suspend fun preparationCover(book: LibraryPreparation): ByteArray? {
        val url = book.coverUrl ?: return null
        return try {
            requests.withPermit { store.preparationCover(book.bookId, android.net.Uri.parse(url).getQueryParameter("v")) }
        } catch (cancelled: CancellationException) {
            throw cancelled
        } catch (_: Exception) {
            null
        }
    }

    fun refresh(id: String, revision: Int) {
        if (!flags.isStoreEnabled || requested[id] == revision) return
        requested[id] = revision
        viewModelScope.launch {
            requests.withPermit {
                if (requested[id] != revision) return@withPermit
                attempt {
                    val url = if (id.startsWith("voice:")) voices.detail(id.removePrefix("voice:")).summary.coverUrl
                    else store.book(id).coverUrl
                    if (requested[id] == revision) {
                        if (url == null) covers.remove(id) else covers[id] = url
                    }
                }
            }
        }
    }

    private suspend fun attempt(block: suspend () -> Unit) {
        try {
            block()
        } catch (cancelled: CancellationException) {
            throw cancelled
        } catch (_: Exception) {
            // Keep the last known cover while the connection is unavailable.
        }
    }

    private fun onlineChanges() = callbackFlow {
        var validated = false
        val callback = object : ConnectivityManager.NetworkCallback() {
            override fun onCapabilitiesChanged(network: Network, capabilities: NetworkCapabilities) {
                val online = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
                if (online != validated) {
                    validated = online
                    trySend(online)
                }
            }

            override fun onLost(network: Network) {
                validated = false
                trySend(false)
            }
        }
        val registered = runCatching { manager?.registerDefaultNetworkCallback(callback); manager != null }.getOrDefault(false)
        if (!registered) trySend(true)
        awaitClose { if (registered) runCatching { manager?.unregisterNetworkCallback(callback) } }
    }
}

@Composable
private fun libraryArtwork(id: String?): String? {
    val model = LocalLibraryArtwork.current ?: return null
    if (id == null) return null
    val generation by model.generation.collectAsStateWithLifecycle()
    LaunchedEffect(model, id, generation) { model.refresh(id, generation) }
    return model.image(id)
}

@Composable
internal fun LibraryBookArtwork(book: Book, modifier: Modifier, preparing: Boolean = false) {
    BookCover(
        book.coverPath, book.title, modifier,
        remoteArtwork = libraryArtwork(book.remoteId.takeIf { book.isStoreDownload }),
        preparing = preparing,
        maxDecodeSize = LIBRARY_COVER_DECODE_SIZE,
    )
}

@Composable
internal fun LibraryPreparationArtwork(book: LibraryPreparation, modifier: Modifier, preparing: Boolean) {
    val model = LocalLibraryArtwork.current
    val generation = model?.generation?.collectAsStateWithLifecycle()?.value
    val image by produceState<ByteArray?>(null, book.bookId, book.coverUrl, generation) {
        value = model?.preparationCover(book)
    }
    BookCover(null, book.title, modifier, remoteArtwork = image, preparing = preparing, maxDecodeSize = LIBRARY_COVER_DECODE_SIZE)
}

@Composable
internal fun LibraryPodcastArtwork(podcast: LibraryPodcast, modifier: Modifier) {
    PodcastCover(podcast.title, libraryArtwork(podcast.id) ?: podcast.cover, modifier)
}

private val LIBRARY_COVER_DECODE_SIZE = IntSize(256, 400)
