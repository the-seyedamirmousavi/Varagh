package com.mid.varagh

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import com.mid.varagh.core.domain.Analytics
import java.io.File
import java.util.UUID
import org.json.JSONObject

/** The fatal handler persists diagnostics and delegates termination to Android. */
internal object CrashRecorder {
    @Volatile var lastScreen: String? = null

    fun install(context: Context) {
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { thread, error ->
            runCatching { save(context, error, thread) }
            previous?.uncaughtException(thread, error)
        }
    }

    private fun save(context: Context, error: Throwable, thread: Thread) {
        val root = generateSequence(error) { it.cause?.takeUnless { cause -> cause === it } }.take(12).last()
        val frames = root.stackTrace.filter { it.className.startsWith("com.mid.varagh") }
            .take(6).ifEmpty { root.stackTrace.take(2) }.map {
                "${it.className.substringAfterLast('.')}.${it.methodName}:${it.lineNumber}"
            }
        val report = JSONObject()
            .put("crashed_at", System.currentTimeMillis())
            .put("exception", root.javaClass.simpleName.take(48))
            .put("at", frames.firstOrNull().orEmpty().take(120))
            .put("frames", frames.joinToString(" ← ").take(180))
            .put("screen", lastScreen.orEmpty())
            .put("app_version", BuildConfig.VERSION_NAME)
            .put("main_thread", thread === android.os.Looper.getMainLooper().thread)
        CrashDatabase(context).use { it.put(UUID.randomUUID().toString(), report) }
    }

    suspend fun transfer(context: Context, analytics: Analytics) {
        CrashDatabase(context).use { database ->
            val previous = File(context.filesDir, "analytics/last_crash.json")
            if (previous.isFile) {
                val raw = previous.readText()
                val report = runCatching { JSONObject(raw) }.getOrNull()
                if (report != null) database.put(UUID.nameUUIDFromBytes(raw.toByteArray()).toString(), report)
                previous.delete()
            }
            val reports = database.read()
            for ((id, report) in reports) {
                val time = report.optLong("crashed_at").takeIf { it > 0 } ?: System.currentTimeMillis()
                val props = mapOf(
                    "crashed_at" to time,
                    "exception" to report.optString("exception"),
                    "at" to report.optString("at"),
                    "frames" to report.optString("frames"),
                    "main_thread" to report.optBoolean("main_thread"),
                    "app_version" to report.optString("app_version").ifBlank { BuildConfig.VERSION_NAME },
                )
                if (analytics.persistCrash(id, time, report.optString("screen").ifBlank { null }, props)) {
                    database.writableDatabase.delete("crashes", "id = ?", arrayOf(id))
                }
            }
        }
    }

    private class CrashDatabase(context: Context) : SQLiteOpenHelper(context, "crash_reports.db", null, 1) {
        override fun onCreate(db: SQLiteDatabase) {
            db.execSQL("CREATE TABLE crashes (id TEXT PRIMARY KEY NOT NULL, report TEXT NOT NULL)")
        }

        override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) = Unit

        fun put(id: String, report: JSONObject) {
            writableDatabase.replaceOrThrow("crashes", null, ContentValues().apply {
                put("id", id)
                put("report", report.toString())
            })
        }

        fun read(): List<Pair<String, JSONObject>> = readableDatabase.rawQuery(
            "SELECT id, report FROM crashes ORDER BY rowid LIMIT 100", null,
        ).use { cursor ->
            buildList {
                while (cursor.moveToNext()) add(cursor.getString(0) to JSONObject(cursor.getString(1)))
            }
        }
    }
}
