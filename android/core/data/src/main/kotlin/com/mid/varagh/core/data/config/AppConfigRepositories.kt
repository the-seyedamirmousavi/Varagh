package com.mid.varagh.core.data.config

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.model.AppConfig
import com.mid.varagh.core.model.LoginMethods
import com.mid.varagh.core.model.OidcProviderInfo
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.AppConfigDto
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.map
import kotlinx.serialization.json.Json
import javax.inject.Inject

/** The server's public configuration, remembered in DataStore so an offline start behaves like the last online one. */
class RemoteAppConfigRepository @Inject constructor(
    private val api: VaraghApi,
    private val store: DataStore<Preferences>,
    private val json: Json,
) : AppConfigRepository {

    override val config: Flow<AppConfig> = store.data
        .map { prefs -> prefs[KEY]?.let { runCatching { json.decodeFromString(AppConfigDto.serializer(), it).toModel() }.getOrNull() } ?: AppConfig() }
        .distinctUntilChanged()

    override suspend fun refresh() {
        val dto = runCatching { api.appConfig() }.getOrNull() ?: return
        store.edit { it[KEY] = json.encodeToString(AppConfigDto.serializer(), dto) }
    }

    private companion object {
        val KEY = stringPreferencesKey("app_config_json")
    }
}

/** Offline build: nothing to ask, nothing to enforce. */
class OfflineAppConfigRepository @Inject constructor() : AppConfigRepository {
    override val config: Flow<AppConfig> = flowOf(AppConfig(analyticsEnabled = false))
    override suspend fun refresh() = Unit
}

internal fun AppConfigDto.toModel() = AppConfig(
    terms = terms?.let { com.mid.varagh.core.model.AppTerms(it.version, it.fa, it.en) },
    survey = survey?.let { com.mid.varagh.core.model.SurveyConfig(it.enabled, it.firstAfterDays.coerceAtLeast(1), it.everyDays.coerceAtLeast(1), it.question) }
        ?: com.mid.varagh.core.model.SurveyConfig(),
    loginRequired = loginRequired,
    loginMethods = LoginMethods(loginMethods.password, loginMethods.phone, loginMethods.oidc),
    oidcProviders = oidcProviders.filter { it.clientId.isNotBlank() }.map {
        OidcProviderInfo(
            id = it.id,
            name = it.name.ifBlank { it.id },
            issuer = it.issuer,
            clientId = it.clientId,
            scopes = it.scopes.ifEmpty { listOf("openid", "email", "profile") },
        )
    },
    analyticsEnabled = analyticsEnabled,
    demoAccounts = demoAccounts.map { com.mid.varagh.core.model.DemoAccount(it.key, it.name.ifBlank { it.key }, it.description) },
)
