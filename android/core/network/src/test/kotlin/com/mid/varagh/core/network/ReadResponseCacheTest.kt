package com.mid.varagh.core.network

import java.io.IOException
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Cache
import okhttp3.OkHttpClient
import okhttp3.Request
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

class ReadResponseCacheTest {
    @get:Rule
    val temp = TemporaryFolder()

    @Test
    fun offlineActivityIsScopedToTheSameCredentials() =
        offlineResponseIsScopedToCredentials("me/received-activity?offset=0")

    @Test
    fun offlineCatalogIsScopedToTheSameCredentials() =
        offlineResponseIsScopedToCredentials("books")

    private fun offlineResponseIsScopedToCredentials(path: String) {
        val server = MockWebServer()
        server.start()
        val baseUrl = server.url("/v1/")
        val client = OkHttpClient.Builder()
            .cache(Cache(temp.newFolder(), 1024 * 1024))
            .addInterceptor(ReadResponseCache.fallback(baseUrl.toString()))
            .addNetworkInterceptor(ReadResponseCache.policy(baseUrl.toString()))
            .build()
        val url = requireNotNull(baseUrl.resolve(path))
        val first = Request.Builder().url(url).header("Authorization", "Bearer first").build()
        try {
            server.enqueue(MockResponse.Builder().body("[]").addHeader("Content-Type", "application/json").build())
            client.newCall(first).execute().use { assertEquals("[]", it.body.string()) }
            server.enqueue(MockResponse.Builder().code(503).body("Unavailable").build())
            client.newCall(first).execute().use { assertEquals("[]", it.body.string()) }
            server.close()
            client.newCall(first).execute().use { assertEquals("[]", it.body.string()) }
            val guest = first.newBuilder().removeHeader("Authorization").build()
            assertThrows(IOException::class.java) { client.newCall(guest).execute().close() }
            val second = first.newBuilder().header("Authorization", "Bearer second").build()
            assertThrows(IOException::class.java) { client.newCall(second).execute().close() }
        } finally {
            client.cache?.close()
            server.close()
        }
    }
}
