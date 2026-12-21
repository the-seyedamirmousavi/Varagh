package com.mid.varagh.core.domain.repository

import com.mid.varagh.core.model.PaymentMethod
import com.mid.varagh.core.model.PremiumOffer
import kotlinx.coroutines.flow.StateFlow

/**
 * The gold membership of this installation. [offer] starts from what was last saved on the phone (so the profile
 * shows the membership offline) and follows [refresh]; null until anything is known.
 */
interface PremiumRepository {
    val offer: StateFlow<PremiumOffer?>

    /** Asks the server again; failures keep the last known offer. */
    suspend fun refresh()

    /** Whether the welcome-gift window for the membership that started at [since] was already shown on this phone. */
    suspend fun giftCelebrated(since: Long): Boolean

    suspend fun markGiftCelebrated(since: Long)

    /** Starts buying [planId], paid by [method]; returns the gateway page to open in the browser. */
    suspend fun purchase(planId: String, method: PaymentMethod): String
}
