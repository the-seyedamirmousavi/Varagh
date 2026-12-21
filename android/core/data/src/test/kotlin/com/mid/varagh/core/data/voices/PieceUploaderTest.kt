package com.mid.varagh.core.data.voices

import com.mid.varagh.core.network.VoicesApi
import com.mid.varagh.core.network.di.NetworkModule
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory
import java.io.File

/** A recording goes up in pieces: a failed piece is sent again, an interrupted upload goes on, an old server gets the whole file. */
class PieceUploaderTest {
    @get:Rule
    val tmp = TemporaryFolder()

    private val server = MockWebServer()
    private lateinit var api: VoicesApi
    private lateinit var file: File

    @Before
    fun setUp() {
        server.start()
        api = Retrofit.Builder().baseUrl(server.url("/v1/")).client(OkHttpClient())
            .addConverterFactory(NetworkModule.provideJson().asConverterFactory("application/json".toMediaType()))
            .build().create(VoicesApi::class.java)
        file = tmp.newFile("chapter.m4a").apply { writeBytes(ByteArray(5000) { (it % 251).toByte() }) }
    }

    @After
    fun tearDown() = server.close()

    private fun respond(code: Int, body: String) =
        server.enqueue(MockResponse.Builder().code(code).body(body).addHeader("Content-Type", "application/json").build())

    private fun uploader() = PieceUploader(api, pieceBytes = 2000, retryDelayMs = 1)

    @Test
    fun eachPieceIsSentAndAFailedOneAgain() = runBlocking {
        respond(200, """{"received":1,"token":"t1"}""")
        respond(503, """{"code":"X","message":"busy"}""")
        respond(200, """{"received":2,"token":"t1"}""")
        respond(200, """{"received":3,"token":"t1"}""")
        val progress = mutableListOf<Float>()

        assertEquals("t1", uploader().upload(file) { progress += it })

        val requests = List(4) { server.takeRequest() }
        assertEquals(listOf("0", "1", "1", "2"), requests.map { it.url.queryParameter("index") })
        assertEquals(setOf("3"), requests.map { it.url.queryParameter("total") }.toSet())
        assertEquals(listOf(2000L, 2000L, 2000L, 1000L), requests.map { it.body!!.size.toLong() })
        assertEquals(1, requests.map { it.url.queryParameter("upload") }.toSet().size)
        assertEquals(1f, progress.last())
    }

    @Test
    fun anInterruptedUploadGoesOnWhereTheServerStopped() = runBlocking {
        respond(409, """{"code":"CHUNK_OUT_OF_ORDER","message":"Expected piece 2","received":2,"token":"t9"}""")
        respond(200, """{"received":3,"token":"t9"}""")

        assertEquals("t9", uploader().upload(file) {})

        server.takeRequest()
        assertEquals("2", server.takeRequest().url.queryParameter("index"))
    }

    @Test
    fun anOlderServerWithoutPiecesGetsTheWholeFile() = runBlocking {
        respond(404, """{"code":"NOT_FOUND","message":"Not found"}""")
        assertNull(uploader().upload(file) {})
    }

    @Test
    fun theSameRecordingKeepsItsUploadId() {
        assertEquals(PieceUploader.uploadId(file), PieceUploader.uploadId(File(file.path)))
    }
}
