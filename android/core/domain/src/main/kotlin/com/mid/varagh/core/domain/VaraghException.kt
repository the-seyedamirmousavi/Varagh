package com.mid.varagh.core.domain

/** Errors the UI knows how to explain. Repositories translate lower-level failures into these. */
sealed class VaraghException(message: String? = null, cause: Throwable? = null) : Exception(message, cause) {
    /** No connection / server unreachable / timeout. */
    class Network(cause: Throwable? = null) : VaraghException("Network unavailable", cause)

    /** Credentials rejected or session expired. */
    class Unauthorized(cause: Throwable? = null) : VaraghException("Unauthorized", cause)

    /** Server returned an unexpected error. */
    class Server(val code: Int, cause: Throwable? = null) : VaraghException("Server error $code", cause)

    /**
     * Request rejected by the server, e.g. username taken (HTTP 409/422). [errorCode] is the
     * server's stable machine-readable code (e.g. ALREADY_OWNED), null if it sent none.
     */
    class Rejected(val code: Int, val serverMessage: String?, val errorCode: String? = null) :
        VaraghException(serverMessage ?: "Rejected ($code)")

    /** HTTP 403: signed in but not allowed, e.g. NOT_ENTITLED for a book the reader has not bought. */
    class Forbidden(val errorCode: String?, val serverMessage: String? = null) : VaraghException("Forbidden")

    class NotFound(what: String, val errorCode: String? = null) : VaraghException("$what not found")

    /** The book was downloaded from the store and must stay inside the app (no export or copy). */
    class ProtectedContent : VaraghException("This book can only be read inside the app")

    /** The app may read this book's file but not rewrite it; the reader has to grant write access. */
    class WriteAccessRequired : VaraghException("Saving needs write access to the file")

    /** A downloaded file did not match the checksum the server announced; it was discarded. */
    class CorruptDownload : VaraghException("Downloaded file failed verification")

    /** Called a server-only feature while USE_REMOTE_BACKEND is false. */
    class FeatureUnavailable(feature: String) : VaraghException("$feature requires the remote backend")

    /** The picked file is not a readable PDF (corrupt, encrypted or not a PDF). */
    class InvalidFile(cause: Throwable? = null) : VaraghException("Not a readable PDF", cause)

    /** The book's file was moved/deleted or the app lost permission to read it. */
    class FileUnavailable(cause: Throwable? = null) : VaraghException("File unavailable", cause)

    /** A relinked file is a different document than the one in the library. */
    class DifferentFile : VaraghException("This is a different file")

    /** A backup file could not be read (wrong format or newer version). */
    class InvalidBackup(cause: Throwable? = null) : VaraghException("Invalid backup", cause)
}
