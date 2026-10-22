plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.profile"
}

dependencies {
    implementation(project(":core:sharing"))
}
