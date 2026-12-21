package com.mid.varagh.core.data.region

import android.content.Context
import android.telephony.TelephonyManager
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.repository.RegionRepository
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.model.AppLanguage
import com.mid.varagh.core.model.ReaderRegion
import com.mid.varagh.core.network.DeviceCountrySource
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.RegionDto
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import javax.inject.Inject
import javax.inject.Singleton

/** The SIM's country, else the mobile network's; null without either (Wi-Fi only, airplane mode). */
class TelephonyDeviceCountry @Inject constructor(@ApplicationContext private val context: Context) : DeviceCountrySource {
    override fun deviceCountry(): String? {
        val telephony = context.getSystemService(Context.TELEPHONY_SERVICE) as? TelephonyManager ?: return null
        return listOf(telephony.simCountryIso, telephony.networkCountryIso)
            .firstOrNull { !it.isNullOrBlank() && it.length == 2 }?.uppercase()
    }
}

@Singleton
class RemoteRegionRepository @Inject constructor(
    private val api: VaraghApi,
    private val preferences: UserPreferencesRepository,
    private val store: DataStore<Preferences>,
) : RegionRepository {

    private val state = MutableStateFlow<ReaderRegion?>(null)
    override val region: StateFlow<ReaderRegion?> = state.asStateFlow()

    override suspend fun refresh() {
        val region = try {
            apiCall { api.region() }.toModel()
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            return
        }
        state.value = region
        // The first answer sets the language (English abroad); the reader's own choice wins from then on.
        if (store.data.first()[LANGUAGE_APPLIED] != true) {
            preferences.update { it.copy(language = region.language) }
            store.edit { it[LANGUAGE_APPLIED] = true }
        }
    }

    private companion object {
        val LANGUAGE_APPLIED = booleanPreferencesKey("region_language_applied")
    }
}

/** The offline build: always at home. */
class OfflineRegionRepository @Inject constructor() : RegionRepository {
    override val region: StateFlow<ReaderRegion?> =
        MutableStateFlow(ReaderRegion(country = null, isIran = true, currency = "IRR", language = AppLanguage.PERSIAN, source = "OFFLINE"))

    override suspend fun refresh() = Unit
}

internal fun RegionDto.toModel() = ReaderRegion(
    country = country,
    isIran = region == "IR",
    currency = currency,
    language = AppLanguage.fromTag(language),
    source = source,
)
