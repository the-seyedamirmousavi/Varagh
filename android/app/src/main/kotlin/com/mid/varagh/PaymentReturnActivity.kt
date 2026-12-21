package com.mid.varagh

import android.app.Activity
import android.content.Intent
import android.os.Bundle

/**
 * Where the gateway's result page sends the reader ("varagh://payment/result"): brings the app back in front, where
 * the screen that started the payment asks the server what happened (the link itself proves nothing). It shows
 * nothing itself. Only declared in remote-backend builds.
 */
class PaymentReturnActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        startActivity(
            Intent(this, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_REORDER_TO_FRONT or Intent.FLAG_ACTIVITY_SINGLE_TOP),
        )
        finish()
    }
}
