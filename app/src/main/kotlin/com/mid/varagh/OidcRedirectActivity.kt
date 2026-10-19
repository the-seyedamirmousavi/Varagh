package com.mid.varagh

import android.app.Activity
import android.content.Intent
import android.os.Bundle
import com.mid.varagh.feature.social.OidcRedirects

/**
 * Receives the redirect of an OpenID Connect sign-in (custom scheme, see `src/remote/AndroidManifest.xml`),
 * hands it to the sign-in screen and brings the app back in front. It shows nothing itself.
 * Only declared in remote-backend builds.
 */
class OidcRedirectActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        intent?.dataString?.let(OidcRedirects::deliver)
        startActivity(
            Intent(this, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_REORDER_TO_FRONT or Intent.FLAG_ACTIVITY_SINGLE_TOP),
        )
        finish()
    }
}
