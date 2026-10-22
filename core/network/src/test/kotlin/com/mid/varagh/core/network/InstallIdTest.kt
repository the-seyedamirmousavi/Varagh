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
    fun aDiscountedBookKeepsBothPrices() {
        val d = NetworkModule.provideJson().decodeFromString(
            StoreBookDetailDto.serializer(),
            """{"id":"b","title":"t","price":{"amount":0,"currency":"IRR"},"originalPrice":{"amount":90000,"currency":"IRR"},
               "discount":{"id":"x","name":"تخفیف شب یلدا","occasion":"شب یلدا","percent":100,"endsAt":1766436000000},"pdfSizeBytes":10,"pdfSha256":"ab"}""",
        )
        assertEquals(0L, d.price.amount)
        assertEquals(90000L, d.originalPrice?.amount)
        assertEquals(100, d.discount?.percent)
        assertEquals("شب یلدا", d.discount?.occasion)
    }
}
