package com.mid.varagh.core.network.auth

import android.content.Context
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import okhttp3.Interceptor
import okhttp3.Response
import org.json.JSONObject

@Singleton
class AccountBanMonitor @Inject constructor(@ApplicationContext context: Context) : Interceptor {
    private val prefs = context.getSharedPreferences("account_access", Context.MODE_PRIVATE)
    private val state = MutableStateFlow(prefs.getString("reason", null))
    val message = state.asStateFlow()

    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        val response = chain.proceed(request)
        val reported = reason(response)
        if (reported != null) {
            if (request.header("Authorization") != null || request.url.encodedPath.endsWith("/auth/refresh")) {
                prefs.edit().putString("reason", reported).apply()
            }
            state.value = reported
        } else if (response.isSuccessful && request.url.encodedPath.endsWith("/me") && request.header("Authorization") != null) {
            prefs.edit().remove("reason").apply()
            state.value = null
        }
        return response
    }

    fun dismissTransientMessage() {
        state.value = prefs.getString("reason", null)
    }

    companion object {
        fun reason(response: Response): String? {
            if (response.code != 403) return null
            return runCatching { JSONObject(response.peekBody(8192).string()) }
                .getOrNull()?.takeIf { it.optString("code") == "ACCOUNT_BANNED" }?.getString("message")
        }
    }
}
