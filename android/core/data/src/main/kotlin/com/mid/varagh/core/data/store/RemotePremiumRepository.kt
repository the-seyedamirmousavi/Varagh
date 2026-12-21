package com.mid.varagh.core.data.store

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.longPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.model.Money
import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumPlan
import com.mid.varagh.core.model.PremiumSource
import com.mid.varagh.core.model.PremiumStatus
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.model.PremiumOfferDto
import com.mid.varagh.core.network.model.PremiumPurchaseRequest
import com.mid.varagh.core.network.model.PremiumStatusDto
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import javax.inject.Inject
import javax.inject.Singleton

/**
 * The gold membership from the server (GET /premium, for this installation). The status is also saved on the phone so the
 * profile shows the membership without a connection; the server stays the judge of what is free.
 */
@Singleton
class RemotePremiumRepository @Inject constructor(
    private val api: VaraghApi,
    private val store: DataStore<Preferences>,
) : PremiumRepository {

    private val state = MutableStateFlow<PremiumOffer?>(null)
    override val offer: StateFlow<PremiumOffer?> = state.asStateFlow()

    private var loadedSaved = false

    override suspend fun refresh() {
        loadSaved()
        try {
            val offer = apiCall { api.premium() }.toModel()
            state.value = offer
            save(offer.status)
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            // offline or the server is busy: keep what we know
        }
    }

    override suspend fun giftCelebrated(since: Long): Boolean = store.data.first()[GIFT_KEY] == since

    override suspend fun markGiftCelebrated(since: Long) {
        store.edit { it[GIFT_KEY] = since }
    }

    override suspend fun purchase(planId: String, method: PaymentMethod): String =
        apiCall { api.purchasePremium(PremiumPurchaseRequest(planId, method.name)) }.paymentUrl

    private suspend fun loadSaved() {
        if (loadedSaved) return
        loadedSaved = true
        val saved = store.data.first()[KEY]?.let(::decode) ?: return
        if (state.value == null) state.value = PremiumOffer(saved)
    }

    private suspend fun save(status: PremiumStatus) {
        store.edit { it[KEY] = encode(status) }
    }

    private companion object {
        val KEY = stringPreferencesKey("premium_status")
        val GIFT_KEY = longPreferencesKey("premium_gift_celebrated")

        fun encode(s: PremiumStatus) = listOf(s.active, s.lifetime, s.since ?: "", s.endsAt ?: "", s.source?.name ?: "").joinToString("|")

        fun decode(value: String): PremiumStatus? {
            val p = value.split('|')
            if (p.size != 5) return null
            return PremiumStatus(
                active = p[0].toBoolean(), lifetime = p[1].toBoolean(), since = p[2].toLongOrNull(), endsAt = p[3].toLongOrNull(),
                source = PremiumSource.entries.firstOrNull { it.name == p[4] },
            ).let { s -> if (s.active && (s.endsAt ?: Long.MAX_VALUE) < System.currentTimeMillis()) PremiumStatus.None else s }
        }
    }
}

internal fun PremiumStatusDto.toModel() = PremiumStatus(
    active = active,
    lifetime = lifetime,
    since = since,
    endsAt = endsAt,
    source = source?.let { s -> PremiumSource.entries.firstOrNull { it.name == s } ?: PremiumSource.UNKNOWN },
)

internal fun PremiumOfferDto.toModel() = PremiumOffer(
    status = status.toModel(),
    plans = plans.map { p -> PremiumPlan(p.id, p.name, p.days, Money(p.price.amount, p.price.currency), p.priceUsd?.let { Money(it.amount, it.currency) }, p.recommended, p.regularPrice?.let { Money(it.amount, it.currency) }) },
    methods = if (purchaseEnabled) methods.mapNotNull { m -> PaymentMethod.entries.firstOrNull { it.name == m } }.toSet() else emptySet(),
)

/** The offline build: no server, so never a member. */
class OfflinePremiumRepository @Inject constructor() : PremiumRepository {
    override val offer: StateFlow<PremiumOffer?> = MutableStateFlow(PremiumOffer(PremiumStatus.None))

    override suspend fun refresh() = Unit

    override suspend fun giftCelebrated(since: Long) = true

    override suspend fun markGiftCelebrated(since: Long) = Unit

    override suspend fun purchase(planId: String, method: PaymentMethod): String = throw com.mid.varagh.core.domain.VaraghException.FeatureUnavailable("Premium")
}
