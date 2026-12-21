plugins {
    alias(libs.plugins.varagh.android.feature)
}

android {
    namespace = "com.mid.varagh.feature.profile"
}

dependencies {
    implementation(project(":core:sharing"))
}

// ./gradlew :feature:profile:testDebugUnitTest -Pvaragh.writeScreenshots saves how the premium profile looks to docs/screenshots/.
tasks.withType<Test>().configureEach {
    if (project.hasProperty("varagh.writeScreenshots")) {
        systemProperty("varagh.screenshots.dir", rootProject.file("docs/screenshots").absolutePath)
        outputs.upToDateWhen { false }
    }
}
