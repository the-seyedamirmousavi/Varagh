package com.mid.varagh.core.domain

import com.mid.varagh.core.model.AnalyticsEvents
import kotlinx.coroutines.CancellationException

/**
 * Reports a failure the reader saw (`app_error`), so the panel can tell why readers leave: what went wrong, where,
 * and in which session. Only the kind of failure is sent, never a message with personal data.
 *
 * [where] names the place: store_list, store_book, store_download, reader_open...
 */
fun Analytics.trackError(where: String, error: Throwable, screen: String? = null) {
    if (error is CancellationException) return
    track(AnalyticsEvents.APP_ERROR, screen = screen, props = errorProps(error) + ("where" to where))
}

/** kind: network, unauthorized, server, rejected, forbidden, not_found, corrupt_download, invalid_file, file_unavailable, other. */
fun errorProps(error: Throwable): Map<String, Any?> = when (error) {
    is VaraghException.Network -> mapOf("kind" to "network")
    is VaraghException.Unauthorized -> mapOf("kind" to "unauthorized", "code" to 401)
    is VaraghException.Server -> mapOf("kind" to "server", "code" to error.code)
    is VaraghException.Rejected -> mapOf("kind" to "rejected", "code" to error.code, "error_code" to error.errorCode)
    is VaraghException.Forbidden -> mapOf("kind" to "forbidden", "code" to 403, "error_code" to error.errorCode)
    is VaraghException.NotFound -> mapOf("kind" to "not_found", "code" to 404, "error_code" to error.errorCode)
    is VaraghException.CorruptDownload -> mapOf("kind" to "corrupt_download")
    is VaraghException.InvalidFile -> mapOf("kind" to "invalid_file")
    is VaraghException.FileUnavailable -> mapOf("kind" to "file_unavailable")
    is VaraghException -> mapOf("kind" to (error::class.simpleName ?: "varagh").lowercase())
    else -> mapOf("kind" to "other", "error_code" to (error::class.simpleName ?: "Throwable").take(48))
}.filterValues { it != null }
