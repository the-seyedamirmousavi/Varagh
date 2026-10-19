package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.AppConfig
import kotlinx.coroutines.flow.Flow

/**
 * What the server says about sign-in before anybody is signed in (`GET /v1/config`): is an account
 * required, which sign-in methods are on. The last answer is remembered, so a start without
 * connection behaves like the previous one; the offline build always reports the defaults.
 */
interface AppConfigRepository {
    val config: Flow<AppConfig>

    /** Asks the server; failures keep the remembered configuration. */
    suspend fun refresh()
}
