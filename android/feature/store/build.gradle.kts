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

// ./gradlew :feature:store:testDebugUnitTest -Pvaragh.writeScreenshots saves how the book page looks to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
