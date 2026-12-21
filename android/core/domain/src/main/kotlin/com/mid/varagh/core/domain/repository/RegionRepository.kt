package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.ReaderRegion
import kotlinx.coroutines.flow.StateFlow

/**
 * Where the server takes the reader to be. The first time it is known, the app takes that region's language
 * (English outside Iran) unless the reader already picked one; after that the reader's choice in Settings stands.
 */
interface RegionRepository {
    val region: StateFlow<ReaderRegion?>

    /** Asks the server again (at start and after signing in); failures keep what was known. */
    suspend fun refresh()
}
