plugins {
    alias(libs.plugins.varagh.android.feature)
}

// The audiobook player: a background playback service (Media3, with the notification and lock-screen controls)
// and the player screen. Streams go through the app's OkHttp client, so paid books are fetched with the reader's
// token like every other request.
android {
    namespace = "com.mid.varagh.feature.audio"
}

dependencies {
    implementation(libs.media3.exoplayer)
    implementation(libs.media3.session)
    implementation(libs.tink.android)
    implementation(libs.media3.datasource.okhttp)
    implementation(libs.okhttp.core)
}

// ./gradlew :feature:audio:testDebugUnitTest -Pvaragh.writeScreenshots saves how the player looks to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
