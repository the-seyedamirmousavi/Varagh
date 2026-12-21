plugins {
    alias(libs.plugins.varagh.android.feature)
}

// «صداها»: explore readers' recordings, the recording studio, invitations and the weekly league.
android {
    namespace = "com.mid.varagh.feature.voices"
}

dependencies {
    implementation(project(":core:sharing"))
    // The book shown while recording a chapter from it.
    implementation(project(":core:pdf"))
    // Remote covers and avatars.
    implementation(libs.coil.network.okhttp)
}

// ./gradlew :feature:voices:testDebugUnitTest -Pvaragh.writeScreenshots saves the voices screens to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
