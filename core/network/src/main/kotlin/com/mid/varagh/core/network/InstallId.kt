package com.mid.varagh.core.network

import okhttp3.Interceptor
import okhttp3.Response
import javax.inject.Inject

/** The anonymous id of this installation of the app (the one usage reports carry), or null when there is none. */
fun interface InstallIdSource {
    fun currentInstallId(): String?
}

/**
 * Sends `X-Install-Id` with every request. Without accounts, it is how the server knows this installation
 * for discounts such as "the first 100 installs" or "the first 100 people".
 */
class InstallIdInterceptor @Inject constructor(private val source: InstallIdSource) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val id = source.currentInstallId() ?: return chain.proceed(chain.request())
        return chain.proceed(chain.request().newBuilder().header("X-Install-Id", id).build())
    }
}
