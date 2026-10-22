package com.mid.varagh.core.network

import okhttp3.Interceptor
import okhttp3.Response
import javax.inject.Inject
import javax.inject.Provider

/** The anonymous id of this installation of the app (the one usage reports carry), or null when there is none. */
fun interface InstallIdSource {
    fun currentInstallId(): String?
}

/**
 * Sends `X-Install-Id` with every request. Without accounts, it is how the server knows this installation
 * for discounts such as "the first 100 installs" or "the first 100 people".
 *
 * The source is looked up per request, not injected directly: it is the analytics queue, which itself needs the
 * HTTP client this interceptor belongs to (a direct dependency made a cycle that crashed the app at startup).
 */
class InstallIdInterceptor @Inject constructor(private val source: Provider<InstallIdSource>) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val id = source.get().currentInstallId() ?: return chain.proceed(chain.request())
        return chain.proceed(chain.request().newBuilder().header("X-Install-Id", id).build())
    }
}
