package com.mid.varagh.feature.social

import android.app.Activity
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.platform.LocalContext
import androidx.core.content.ContextCompat
import com.google.android.gms.auth.api.phone.SmsRetriever
import com.google.android.gms.common.api.CommonStatusCodes
import com.google.android.gms.common.api.Status

/**
 * Picks the sign-in code out of the incoming SMS, so the reader does not have to type it.
 *
 * Uses Google's SMS User Consent API: no SMS permission in the manifest, and the SMS text needs no app hash. Android
 * asks the reader once ("Allow Varagh to read this message?") and hands us that single message. Without Google Play
 * services (or if the reader says no) nothing happens and the code is typed by hand as before.
 *
 * @param active listen while true (the code field is on screen)
 * @param round bump it to listen again, e.g. when the code is re-sent
 * @param onCode the code found in the message
 */
@Composable
internal fun SmsCodeAutoRead(active: Boolean, round: Int, onCode: (String) -> Unit) {
    val context = LocalContext.current
    val currentOnCode by rememberUpdatedState(onCode)
    val consent = rememberLauncherForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
        if (result.resultCode == Activity.RESULT_OK) {
            result.data?.getStringExtra(SmsRetriever.EXTRA_SMS_MESSAGE)?.let(SmsCodes::extract)?.let(currentOnCode)
        }
    }
    DisposableEffect(active, round) {
        if (!active) return@DisposableEffect onDispose {}
        val receiver = object : BroadcastReceiver() {
            override fun onReceive(context: Context, intent: Intent) {
                if (intent.action != SmsRetriever.SMS_RETRIEVED_ACTION) return
                val status = intent.extras?.statusOrNull() ?: return
                if (status.statusCode != CommonStatusCodes.SUCCESS) return // timed out after 5 minutes
                val ask = intent.extras?.consentIntentOrNull() ?: return
                runCatching { consent.launch(ask) }
            }
        }
        val listening = runCatching {
            ContextCompat.registerReceiver(
                context,
                receiver,
                IntentFilter(SmsRetriever.SMS_RETRIEVED_ACTION),
                SmsRetriever.SEND_PERMISSION,
                null,
                ContextCompat.RECEIVER_EXPORTED,
            )
            SmsRetriever.getClient(context).startSmsUserConsent(null)
        }.isSuccess
        onDispose { if (listening) runCatching { context.unregisterReceiver(receiver) } }
    }
}

private fun android.os.Bundle.statusOrNull(): Status? =
    if (Build.VERSION.SDK_INT >= 33) getParcelable(SmsRetriever.EXTRA_STATUS, Status::class.java)
    else @Suppress("DEPRECATION") getParcelable(SmsRetriever.EXTRA_STATUS) as? Status

private fun android.os.Bundle.consentIntentOrNull(): Intent? =
    if (Build.VERSION.SDK_INT >= 33) getParcelable(SmsRetriever.EXTRA_CONSENT_INTENT, Intent::class.java)
    else @Suppress("DEPRECATION") getParcelable(SmsRetriever.EXTRA_CONSENT_INTENT) as? Intent

internal object SmsCodes {
    private val Digits = Regex("\\d{4,8}")

    /** The first run of 4 to 8 digits in the message (Persian digits count), or null when there is none. */
    fun extract(message: String): String? = Digits.find(LoginViewModel.normalizeDigits(message))?.value
}
