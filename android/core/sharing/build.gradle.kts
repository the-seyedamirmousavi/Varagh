plugins {
    alias(libs.plugins.varagh.android.library)
    alias(libs.plugins.varagh.android.compose)
    alias(libs.plugins.varagh.hilt)
}

// Share images ("I'm reading", "I finished", streaks, the year in review), drawn offline on a Canvas, and the
// sheet that previews and sends them. Shared by the profile, the app shell and the history feature.
android {
    namespace = "com.mid.varagh.core.sharing"
}

dependencies {
    api(project(":core:model"))
    // gold members' cards are drawn in gold (PremiumRepository)
    implementation(project(":core:domain"))
    implementation(project(":core:designsystem"))
    implementation(libs.androidx.core.ktx)
    implementation(libs.kotlinx.coroutines.android)
    // QR code for the share cards (encoder only; plain Java, no Android dependencies)
    implementation(libs.zxing.core)
}

// ./gradlew :core:sharing:testDebugUnitTest -Pvaragh.writeScreenshots writes the sample cards to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
