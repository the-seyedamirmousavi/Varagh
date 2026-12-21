package com.mid.varagh.core.sharing

import android.content.ActivityNotFoundException
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.MediaStore

/** Where a share image goes. [key] is what analytics records as the target. */
enum class ShareTarget(val key: String) { Instagram("instagram"), Share("share"), Gallery("gallery") }

/** Sends a rendered share image (a content:// uri from [ShareCardRenderer]) to Instagram, any app, or the gallery. */
object ShareTargets {
    private const val INSTAGRAM = "com.instagram.android"

    fun isInstagramInstalled(context: Context): Boolean =
        runCatching { context.packageManager.getPackageInfo(INSTAGRAM, 0) }.isSuccess

    /** Saving to the gallery needs no permission from Android 10 on; older phones do not get the option. */
    val canSaveToGallery: Boolean get() = Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q

    /**
     * Instagram's official "add to story" intent. Returns false when Instagram is missing or refuses, so the caller
     * falls back to [share]. Instagram may ask for a Facebook app id ([facebookAppId], optional).
     */
    fun toInstagramStory(context: Context, image: Uri, facebookAppId: String): Boolean {
        if (!isInstagramInstalled(context)) return false
        val intent = Intent("com.instagram.share.ADD_TO_STORY")
            .setDataAndType(image, "image/png")
            .setPackage(INSTAGRAM)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)
        if (facebookAppId.isNotBlank()) intent.putExtra("source_application", facebookAppId)
        context.grantUriPermission(INSTAGRAM, image, Intent.FLAG_GRANT_READ_URI_PERMISSION)
        return try {
            context.startActivity(intent)
            true
        } catch (e: ActivityNotFoundException) {
            false
        } catch (e: SecurityException) {
            false
        }
    }

    /** The usual Android share sheet. */
    fun share(context: Context, image: Uri, chooserTitle: String) {
        val send = Intent(Intent.ACTION_SEND)
            .setType("image/png")
            .putExtra(Intent.EXTRA_STREAM, image)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        context.startActivity(Intent.createChooser(send, chooserTitle).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }

    /** Copies the image into Pictures/Varagh through MediaStore (no storage permission). Returns false on failure. */
    fun saveToGallery(context: Context, image: Uri, displayName: String): Boolean {
        if (!canSaveToGallery) return false
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Images.Media.DISPLAY_NAME, displayName)
            put(MediaStore.Images.Media.MIME_TYPE, "image/png")
            put(MediaStore.Images.Media.RELATIVE_PATH, "Pictures/Varagh")
            put(MediaStore.Images.Media.IS_PENDING, 1)
        }
        val target = runCatching { resolver.insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, values) }.getOrNull() ?: return false
        return runCatching {
            resolver.openInputStream(image).use { input ->
                resolver.openOutputStream(target).use { output -> requireNotNull(input).copyTo(requireNotNull(output)) }
            }
            resolver.update(target, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null)
            true
        }.getOrElse {
            resolver.delete(target, null, null)
            false
        }
    }
}
