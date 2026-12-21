package com.mid.varagh.core.network

import java.io.IOException
import java.util.concurrent.TimeUnit
import okhttp3.CacheControl
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.Interceptor
import okhttp3.Request

internal object ReadResponseCache {
    private val catalogDetail = Regex("books/[A-Za-z0-9-]+(?:/(?:reviews|readers))?")
    private val voiceDetail = Regex("voices/[A-Za-z0-9-]+(?:/comments)?")
    private val voiceCategory = Regex("explore/categories/[A-Za-z0-9-]+")
    private val lists = setOf(
        "books", "books/search", "books/banners", "books/featured", "books/authors",
        "categories", "explore", "voices/categories", "voices/search", "leaderboard",
    )
    private val offline = CacheControl.Builder().onlyIfCached().maxStale(24, TimeUnit.HOURS).build()

    fun fallback(baseUrl: String, disconnected: () -> Boolean = { false }): Interceptor {
        val api = baseUrl.toHttpUrlOrNull()
        return Interceptor { chain ->
            val request = chain.request()
            if (!eligible(request, api)) return@Interceptor chain.proceed(request)
            if (disconnected()) {
                val saved = chain.proceed(request.newBuilder().cacheControl(offline).build())
                if (saved.code != 504) return@Interceptor saved
                saved.close()
                throw IOException("No connection and no cached response")
            }
            try {
                val online = chain.proceed(request)
                if (online.code !in 502..504) return@Interceptor online
                val errorBody = online.use { it.peekBody(16_384) }
                val saved = chain.proceed(request.newBuilder().cacheControl(offline).build())
                if (saved.code != 504) return@Interceptor saved
                saved.close()
                online.newBuilder().body(errorBody).build()
            } catch (failure: IOException) {
                if (chain.call().isCanceled()) throw failure
                val saved = chain.proceed(request.newBuilder().cacheControl(offline).build())
                if (saved.code != 504) return@Interceptor saved
                saved.close()
                throw failure
            }
        }
    }

    fun policy(baseUrl: String): Interceptor {
        val api = baseUrl.toHttpUrlOrNull()
        return Interceptor { chain ->
            val response = chain.proceed(chain.request())
            if (!sameApi(response.request.url, api)) return@Interceptor response
            if (!eligible(response.request, api) || response.code != 200 ||
                response.body?.contentType()?.subtype != "json" || response.header("Set-Cookie") != null
            ) return@Interceptor response.newBuilder().header("Cache-Control", "no-store").build()

            response.newBuilder()
                .header("Cache-Control", "private, max-age=0")
                .addHeader("Vary", "Authorization, X-Install-Id, X-Device-Country, Accept-Language")
                .build()
        }
    }

    private fun eligible(request: Request, api: HttpUrl?): Boolean {
        val url = request.url
        if (api == null || request.method != "GET" || !sameApi(url, api)) return false
        val route = url.encodedPath.removePrefix(api.encodedPath).trim('/')
        if (route == "me/received-activity") return !request.header("Authorization").isNullOrBlank()
        return route in lists || catalogDetail.matches(route) || voiceDetail.matches(route) || voiceCategory.matches(route)
    }

    private fun sameApi(url: HttpUrl, api: HttpUrl?): Boolean =
        api != null && url.host == api.host && url.port == api.port &&
            url.scheme == api.scheme && url.encodedPath.startsWith(api.encodedPath)
}
