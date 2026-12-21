package com.mid.varagh.core.network

import okhttp3.Interceptor
import okhttp3.Response
import javax.inject.Inject
import javax.inject.Provider

/** The country of the phone's SIM or mobile network ("IR", "DE"...), or null when it has none (Wi-Fi tablets). */
fun interface DeviceCountrySource {
    fun deviceCountry(): String?
}

/**
 * Sends `X-Device-Country`: after the account's own country, the server's best clue to where the reader is, which
 * decides language and currency (toman in Iran, US dollars elsewhere). It is a hint for what to show, not a proof.
 */
class DeviceCountryInterceptor @Inject constructor(private val source: Provider<DeviceCountrySource>) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val country = source.get().deviceCountry()?.takeIf { it.length == 2 } ?: return chain.proceed(chain.request())
        return chain.proceed(chain.request().newBuilder().header("X-Device-Country", country.uppercase()).build())
    }
}
