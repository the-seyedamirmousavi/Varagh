package com.mid.varagh.core.data.notifications

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.mid.varagh.core.data.R
import com.mid.varagh.core.model.InboxMessage
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/** Shows the panel's messages as ordinary Android notifications; tapping one opens the app (and its book, if any). */
@Singleton
class InboxNotifier @Inject constructor(
    @ApplicationContext private val context: Context,
) {
    /** False when the reader switched notifications off (or, on Android 13+, has not allowed them yet). */
    fun canShow(): Boolean {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return false
        }
        return NotificationManagerCompat.from(context).areNotificationsEnabled()
    }

    fun show(message: InboxMessage) {
        if (!canShow()) return
        ensureChannel()
        val open = (context.packageManager.getLaunchIntentForPackage(context.packageName) ?: return).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra(EXTRA_MESSAGE_ID, message.id)
            message.bookId?.let { putExtra(EXTRA_BOOK_ID, it) }
            message.voiceId?.let { putExtra(EXTRA_VOICE_ID, it) }
            message.coreadingBookId?.let { putExtra(EXTRA_COREADING_BOOK_ID, it) }
        }
        val tap = PendingIntent.getActivity(
            context, message.id.hashCode(), open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
        val notification = NotificationCompat.Builder(context, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_stat_varagh)
            .setContentTitle(message.title)
            .setContentText(message.body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(message.body))
            .setContentIntent(tap)
            .setAutoCancel(true)
            .setWhen(message.sentAt.takeIf { it > 0 } ?: System.currentTimeMillis())
            .setShowWhen(true)
            .build()
        try {
            NotificationManagerCompat.from(context).notify(TAG, message.id.hashCode(), notification)
        } catch (_: SecurityException) {
            // the permission was taken back between the check and now: nothing to show
        }
    }

    private fun ensureChannel() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        if (manager.getNotificationChannel(CHANNEL_ID) != null) return
        manager.createNotificationChannel(
            NotificationChannel(CHANNEL_ID, context.getString(R.string.notification_channel_news), NotificationManager.IMPORTANCE_DEFAULT)
                .apply { description = context.getString(R.string.notification_channel_news_description) },
        )
    }

    companion object {
        /** The message id a tapped notification hands to the app (so the panel can count the tap). */
        const val EXTRA_MESSAGE_ID = "com.mid.varagh.extra.INBOX_MESSAGE_ID"

        /** A store book to open when the notification is tapped. */
        const val EXTRA_BOOK_ID = "com.mid.varagh.extra.INBOX_BOOK_ID"

        /** A recording («صداها») to open when the notification is tapped. */
        const val EXTRA_COREADING_BOOK_ID = "com.mid.varagh.extra.COREADING_BOOK_ID"
        const val EXTRA_VOICE_ID = "com.mid.varagh.extra.INBOX_VOICE_ID"

        private const val CHANNEL_ID = "varagh_news"
        private const val TAG = "varagh_inbox"
    }
}
