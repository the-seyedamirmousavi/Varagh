package com.mid.varagh.core.sharing

import android.content.Context
import android.net.Uri
import androidx.core.content.FileProvider
import java.io.File

/**
 * «راهنمای ورق», the small sample PDF opened when the reader makes Varagh the default PDF app. It ships in
 * assets, is copied to cacheDir/guide/ and is handed out as a content:// uri of this app's FileProvider
 * (never file://). When it comes back to MainActivity it is recognised by [isGuide] and never added to the library.
 */
object GuidePdf {
    private const val ASSET = "varagh-guide.pdf"
    private const val DIR = "guide"

    fun authority(context: Context): String = "${context.packageName}.share"

    /** Copies the guide out of assets (once per install of this version) and returns its content:// uri. */
    fun uri(context: Context): Uri {
        val file = File(File(context.cacheDir, DIR).apply { mkdirs() }, ASSET)
        if (!file.exists() || file.length() == 0L) {
            context.assets.open(ASSET).use { input -> file.outputStream().use { input.copyTo(it) } }
        }
        return FileProvider.getUriForFile(context, authority(context), file)
    }

    /** True for the uri [uri] produced: our own authority and the guide's file name. */
    fun isGuide(context: Context, uri: Uri?): Boolean =
        uri != null && uri.scheme == "content" && uri.authority == authority(context) &&
            uri.path.orEmpty().endsWith("/$DIR/$ASSET")
}
