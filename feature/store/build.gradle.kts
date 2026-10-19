plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.store"
}

dependencies {
    // Remote covers.
    implementation(libs.coil.network.okhttp)
}
