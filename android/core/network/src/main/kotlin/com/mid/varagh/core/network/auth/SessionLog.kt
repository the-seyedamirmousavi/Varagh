package com.mid.varagh.core.network.auth

import android.content.Context
import android.content.pm.ApplicationInfo
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.File
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.concurrent.Executors
import javax.inject.Inject
import javax.inject.Singleton

fun interface SessionEvents {
    fun record(event: String)
}

/** Private, local diagnostic history. Callers must pass fixed event names and numeric HTTP statuses only. */
@Singleton
class SessionLog @Inject constructor(@ApplicationContext context: Context) : SessionEvents {
    private val enabled = context.applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0
    private val active = File(context.noBackupFilesDir, "session.log")
    private val previous = File(context.noBackupFilesDir, "session.previous.log")
    private val worker = Executors.newSingleThreadExecutor()
    private val timestamp = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'", Locale.ROOT).apply {
        timeZone = TimeZone.getTimeZone("UTC")
    }

    override fun record(event: String) {
        if (!enabled) return
        val now = Date()
        worker.execute {
            runCatching {
                if (active.length() >= MAX_FILE_BYTES && !active.renameTo(previous)) {
                    return@runCatching
                }
                active.appendText("${timestamp.format(now)} $event\n")
            }
        }
    }

    private companion object {
        const val MAX_FILE_BYTES = 32L * 1024
    }
}
