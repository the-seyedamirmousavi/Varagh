plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.settings"
}

dependencies {
    implementation(project(":core:sharing"))
}
