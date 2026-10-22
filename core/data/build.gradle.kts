plugins {
    alias(libs.plugins.varagh.android.library)
    alias(libs.plugins.varagh.hilt)
    alias(libs.plugins.kotlin.serialization)
}

// ---------------------------------------------------------------------------------------------
// THE BACKEND SWITCH
//
// USE_REMOTE_BACKEND=false (default): every repository is the Room-backed Local… implementation,
// the app is fully offline, and all server-only UI (login, social feed, public profiles, follow)
// is hidden.
// USE_REMOTE_BACKEND=true: the Remote… repositories (Retrofit + Room cache) are bound instead and
// the server-only UI appears. No code changes are needed, only a rebuild and a real server.
//
// Change the default below, or override without editing: ./gradlew assembleDebug -Pvaragh.useRemoteBackend=true
// ---------------------------------------------------------------------------------------------
val useRemoteBackend: String = providers.gradleProperty("varagh.useRemoteBackend").getOrElse("false")
val apiBaseUrl: String = providers.gradleProperty("varagh.apiBaseUrl").getOrElse("https://api.example.com/v1/")
// Custom URI scheme the OpenID Connect providers redirect to (must match the redirect URI registered at the provider).
val oidcRedirectScheme: String = providers.gradleProperty("varagh.oidcRedirectScheme").getOrElse("com.mid.varagh.oidc")
// The download link printed on share cards ("I read with Varagh"); set before publishing (store page, site or channel).
val shareLink: String = providers.gradleProperty("varagh.shareLink").getOrElse("https://cafebazaar.ir/app/com.mid.varagh")
// Facebook app id Instagram asks for when another app adds to a story (optional; empty = Instagram may refuse, then plain sharing is used).
val facebookAppId: String = providers.gradleProperty("varagh.facebookAppId").getOrElse("")

android {
    namespace = "com.mid.varagh.core.data"

    defaultConfig {
        buildConfigField("boolean", "USE_REMOTE_BACKEND", useRemoteBackend)
        buildConfigField("String", "API_BASE_URL", "\"$apiBaseUrl\"")
        buildConfigField("String", "OIDC_REDIRECT_URI", "\"$oidcRedirectScheme:/oauth2redirect\"")
        buildConfigField("String", "SHARE_LINK", "\"$shareLink\"")
        buildConfigField("String", "FACEBOOK_APP_ID", "\"$facebookAppId\"")
    }

    buildFeatures {
        buildConfig = true
    }
}

dependencies {
    api(project(":core:domain"))
    implementation(project(":core:model"))
    implementation(project(":core:database"))
    implementation(project(":core:network"))

    implementation(libs.androidx.core.ktx)
    implementation(libs.kotlinx.coroutines.android)
    implementation(libs.kotlinx.serialization.json)
    implementation(libs.androidx.datastore.preferences)
    implementation(libs.androidx.work.runtime)
    implementation(libs.androidx.hilt.work)
    ksp(libs.androidx.hilt.compiler)
    implementation(libs.tink.android)
    implementation(libs.pdfbox.android)

    // Repository tests run against a real in-memory Room database.
    testImplementation(libs.room.runtime)
    testImplementation(libs.room.ktx)
    testImplementation(libs.androidx.work.testing)
    testImplementation(libs.okhttp.mockwebserver)
    testImplementation(libs.retrofit.kotlinx.serialization)
}
