package com.mid.varagh

import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.core.content.FileProvider
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.MutableStateFlow
import org.json.JSONObject
import java.io.File
import java.io.InputStream
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest

internal data class Release(val code: Int, val version: String, val bytes: Long, val sha: String) {
    fun eligible(current: Int, deferred: Int, until: Long, now: Long) =
        code > current && (deferred != code || now >= until) &&
            bytes in 1L..67_108_864L && sha.matches(Regex("[a-f0-9]{64}")) &&
            version.length <= 40 && version.matches(Regex("""[0-9]+(?:\.[0-9]+){1,3}"""))

    fun verifyDownload(input: InputStream, file: File, progress: (Int) -> Unit) {
        val digest = MessageDigest.getInstance("SHA-256")
        var count = 0L
        file.outputStream().use { out ->
            val buffer = ByteArray(65536)
            while (true) {
                val n = input.read(buffer)
                if (n < 0) break
                count += n
                check(count <= bytes)
                digest.update(buffer, 0, n)
                out.write(buffer, 0, n)
                progress((count * 100 / bytes).toInt())
            }
        }
        check(count == bytes && digest.digest().joinToString("") { "%02x".format(it) } == sha)
    }
}

internal object AppUpdates {
    private const val root = "https://varagh.m-id.ir/download/varagh."
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private var checking = false
    private var downloading: Job? = null
    private val offer = MutableStateFlow<Release?>(null)
    private val percent = MutableStateFlow<Int?>(null)
    private val error = MutableStateFlow(false)
    private val ready = MutableStateFlow<File?>(null)
    private fun prefs(app: Context) = app.getSharedPreferences("app_updates", Context.MODE_PRIVATE)

    private fun <T> read(extension: String, block: (InputStream) -> T): T {
        val connection = URL(root + extension).openConnection() as HttpURLConnection
        try {
            connection.instanceFollowRedirects = false
            connection.useCaches = false
            connection.connectTimeout = 8000
            connection.readTimeout = if (extension == "json") 8000 else 30000
            check(connection.responseCode == 200)
            return connection.inputStream.use(block)
        } finally {
            connection.disconnect()
        }
    }

    fun checkNow(context: Context) {
        val app = context.applicationContext
        if (app.packageName != "com.mid.varagh" || BuildConfig.DEBUG) return
        scope.launch {
            if (checking || downloading != null || ready.value != null) return@launch
            checking = true
            try {
                val latest = withContext(Dispatchers.IO) {
                    read("json") { input ->
                        val body = input.bufferedReader().use { it.readText() }
                        JSONObject(body).optJSONObject("release")?.let {
                            Release(it.getInt("code"), it.getString("version"), it.getLong("bytes"), it.getString("sha256"))
                        }
                    }
                }
                val p = prefs(app)
                if (downloading == null && ready.value == null) {
                    val next = latest?.takeIf {
                        it.eligible(BuildConfig.VERSION_CODE, p.getInt("code", -1), p.getLong("until", 0), System.currentTimeMillis())
                    }
                    if (next != offer.value) error.value = false
                    offer.value = next
                }
            } catch (_: Exception) {
                // A failed check must never interfere with reading or sign-in.
            } finally { checking = false }
        }
    }

    private fun download(app: Context, release: Release) {
        if (downloading != null) return
        downloading = scope.launch {
            error.value = false
            percent.value = 0
            try {
                ready.value = withContext(Dispatchers.IO) {
                    val dir = File(app.cacheDir, "updates").apply { mkdirs() }
                    val tmp = File(dir, "pending.part")
                    try {
                        read("apk") { input ->
                            release.verifyDownload(input, tmp) { ensureActive(); percent.value = it }
                        }
                        val apk = File(dir, "Varagh.apk")
                        check(tmp.renameTo(apk))
                        val info = app.packageManager.getPackageArchiveInfo(apk.path, 0)
                        check(info != null && info.packageName == app.packageName &&
                            androidx.core.content.pm.PackageInfoCompat.getLongVersionCode(info) == release.code.toLong())
                        apk
                    } finally { tmp.delete() }
                }
            } catch (_: CancellationException) {
                // Cancelled by the reader.
            } catch (_: Exception) {
                error.value = true
            } finally {
                percent.value = null
                downloading = null
            }
        }
    }

    @Composable
    fun Prompt() {
        val context = LocalContext.current
        val release = offer.collectAsStateWithLifecycle().value ?: return
        val progress = percent.collectAsStateWithLifecycle().value
        val apk = ready.collectAsStateWithLifecycle().value
        val failed = error.collectAsStateWithLifecycle().value
        fun later() {
            if (progress != null) return
            prefs(context).edit().putInt("code", release.code)
                .putLong("until", System.currentTimeMillis() + 86_400_000L).apply()
            offer.value = null
            ready.value = null
        }
        AlertDialog(
            onDismissRequest = { later() },
            title = { Text(stringResource(R.string.update_title, release.version)) },
            text = {
                Text(when {
                    failed -> stringResource(R.string.update_failed)
                    progress != null -> stringResource(R.string.update_progress, progress)
                    apk != null -> stringResource(R.string.update_ready)
                    else -> stringResource(R.string.update_message, android.text.format.Formatter.formatShortFileSize(context, release.bytes))
                })
            },
            dismissButton = {
                TextButton(onClick = { if (progress != null) downloading?.cancel() else later() }) {
                    Text(stringResource(if (progress != null) android.R.string.cancel else R.string.update_later))
                }
            },
            confirmButton = {
                if (progress == null) Button(onClick = {
                    if (apk == null) download(context.applicationContext, release)
                    else try {
                        if (Build.VERSION.SDK_INT >= 26 && !context.packageManager.canRequestPackageInstalls()) {
                            context.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:" + context.packageName)))
                        } else {
                            check(apk.exists())
                            val uri = FileProvider.getUriForFile(context, context.packageName + ".share", apk)
                            context.startActivity(Intent(Intent.ACTION_VIEW).setDataAndType(uri, "application/vnd.android.package-archive")
                                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION))
                        }
                    } catch (_: Exception) { ready.value = null; error.value = true }
                }) { Text(stringResource(if (apk == null) R.string.update_download else R.string.update_install)) }
            },
        )
    }
}
