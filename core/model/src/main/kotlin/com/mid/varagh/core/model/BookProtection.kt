package com.mid.varagh.core.model

/**
 * Where PDFs downloaded from the store are kept: a directory inside the app's private storage, which
 * other apps and the file manager cannot read.
 */
object StoreDownloads {
    const val DIRECTORY = "purchased"

    /** Path segment of the app's private content URIs for protected books. */
    const val URI_SEGMENT = "varagh-protected"
}

/**
 * True for books downloaded from the store. These stay inside the app: they cannot be exported or
 * copied to a location of the reader's choice, and edits to them are saved in app-private storage.
 * Books the reader imported themselves (Storage Access Framework URIs) are never protected.
 */
val Book.isStoreDownload: Boolean
    get() = (fileUri.startsWith("file:") && fileUri.contains("/${StoreDownloads.DIRECTORY}/")) ||
        (fileUri.startsWith("content:") && fileUri.contains("/${StoreDownloads.URI_SEGMENT}/"))
