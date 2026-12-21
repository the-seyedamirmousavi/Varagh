plugins {
    alias(libs.plugins.varagh.android.library)
    alias(libs.plugins.varagh.android.compose)
    alias(libs.plugins.varagh.hilt)
}

// The platform PDF renderer with its page cache, and a plain page view. Shared by the reader and by the voice
// recorder (reading a book aloud while recording).
android {
    namespace = "com.mid.varagh.core.pdf"
}

dependencies {
    implementation(project(":core:domain"))
    implementation(libs.androidx.core.ktx)
    implementation(libs.kotlinx.coroutines.android)
}
