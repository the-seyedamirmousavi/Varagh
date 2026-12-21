package com.mid.varagh.core.network

import com.mid.varagh.core.network.di.NetworkModule
import com.mid.varagh.core.network.model.StoreBookDetailDto
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.OkHttpClient
import okhttp3.Request
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test

/** Every request names this installation (discounts for the first installs/people), and discounts are parsed. */
class InstallIdTest {
    private val server = MockWebServer()

    @Before
    fun setUp() = server.start()

    @After
    fun tearDown() = server.close()

    private fun call(source: InstallIdSource) {
        server.enqueue(MockResponse.Builder().code(200).body("{}").build())
        OkHttpClient.Builder().addInterceptor(InstallIdInterceptor { source }).build()
            .newCall(Request.Builder().url(server.url("/v1/books")).build()).execute().close()
    }

    @Test
    fun theHeaderCarriesTheInstallId() {
        call { "3f6c1c1e-0f4a-4d38-9a43-2a4a1b0f7c11" }
        assertEquals("3f6c1c1e-0f4a-4d38-9a43-2a4a1b0f7c11", server.takeRequest().headers["X-Install-Id"])
    }

    @Test
    fun noIdNoHeader() {
        call { null }
        assertNull(server.takeRequest().headers["X-Install-Id"])
    }

    @Test
    fun aBookSaysWhoMayReadIt_andTheOldPriceFieldIsIgnored() {
        val json = NetworkModule.provideJson()
        val gold = json.decodeFromString(
            StoreBookDetailDto.serializer(),
            """{"id":"b","title":"t","access":"GOLD","price":{"amount":0,"currency":"IRR"},"pdfSizeBytes":10,"pdfSha256":"ab"}""",
        )
        assertEquals("GOLD", gold.access)
        assertEquals("ab", gold.pdfSha256)
        // a server from before access levels: every book reads as free
        assertEquals("FREE", json.decodeFromString(StoreBookDetailDto.serializer(), """{"id":"b","title":"t"}""").access)
    }
}
