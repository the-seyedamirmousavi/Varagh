package com.mid.varagh.core.data.store

import android.content.Context
import android.net.Uri
import com.mid.varagh.core.model.StoreDownloads
import java.io.File

/**
 * Where protected (store-downloaded) books live and how they are addressed. Files sit in
 * `filesDir/purchased` and are only ever handed out as `content://<package>.protected/varagh-protected/<name>`
 * URIs of the app's own non-exported provider, so no other app can open them.
 */
object ProtectedStore {
    const val EXTENSION = "vpdf"
    private val NAME = Regex("^[A-Za-z0-9._-]{1,120}\\.$EXTENSION$")

    fun directory(context: Context): File = File(context.filesDir, StoreDownloads.DIRECTORY).apply { mkdirs() }

    fun authority(context: Context): String = context.packageName + ".protected"

    fun uriFor(context: Context, file: File): Uri =
        Uri.Builder().scheme("content").authority(authority(context))
            .appendPath(StoreDownloads.URI_SEGMENT).appendPath(file.name).build()

    /** The protected file a provider URI points to, or null for anything that is not exactly one such name. */
    fun resolve(context: Context, uri: Uri): File? {
        if (uri.authority != authority(context)) return null
        val segments = uri.pathSegments
        if (segments.size != 2 || segments[0] != StoreDownloads.URI_SEGMENT) return null
        val name = fileNameOrNull(segments[1]) ?: return null
        val dir = directory(context).canonicalFile
        val file = File(dir, name).canonicalFile
        return file.takeIf { it.parentFile == dir && it.isFile }
    }

    /** Pure name validation (no separators, no traversal), unit-testable without Android. */
    fun fileNameOrNull(name: String): String? = name.takeIf { NAME.matches(it) && !it.contains("..") }
}
