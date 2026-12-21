plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.history"
}

dependencies {
    implementation(project(":core:sharing"))
}

// ./gradlew :feature:history:testDebugUnitTest -Pvaragh.writeScreenshots saves the gold year in review to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
