plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.history"
}

dependencies {
    implementation(project(":core:sharing"))
}
