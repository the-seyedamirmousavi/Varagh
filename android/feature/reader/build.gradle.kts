plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.reader"
}

dependencies {
    implementation(project(":core:pdf"))
}
