plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.social"
}

dependencies {
    // Remote avatars (server-only screens).
    implementation(libs.coil.network.okhttp)
    // Sign in with Google (Credential Manager)
    implementation(libs.androidx.credentials)
    implementation(libs.androidx.credentials.play.services)
    implementation(libs.google.id)
    // Reads the sign-in code from the incoming SMS (SMS User Consent: no SMS permission)
    implementation(libs.play.services.auth.api.phone)
}
