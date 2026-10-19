package com.mid.varagh.core.domain

import com.mid.varagh.core.model.ListeningProgress

/**
 * Conflict resolution for listening progress, identical to the server's rule: the position that was
 * recorded most recently wins (by when the listening happened, not by when it was uploaded). Ties go
 * to the server so two devices converge.
 */
object ListeningProgressMerge {

    fun newest(local: ListeningProgress?, server: ListeningProgress?): ListeningProgress? = when {
        local == null -> server
        server == null -> local
        local.updatedAt > server.updatedAt -> local
        else -> server
    }

    /** True if [local] has to be uploaded because the server does not yet have something as new. */
    fun needsUpload(local: ListeningProgress?, server: ListeningProgress?): Boolean =
        local != null && (server == null || local.updatedAt > server.updatedAt)
}
