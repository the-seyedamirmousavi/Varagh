package com.mid.varagh.core.model

// The gold membership ("اشتراک طلایی"): while it runs every book of the store is free for the reader, and the
// profile turns gold. It belongs to this installation of the app (this version has no accounts). It is bought (bank
// card or crypto), granted by an admin, or given as a welcome gift to the first installs.

/** How the reader became a member. */
enum class PremiumSource { ADMIN, PURCHASE, GIFT, REFERRAL, UNKNOWN }

/** How a plan is paid: an Iranian bank card (rials) or a cryptocurrency (priced in dollars). */
enum class PaymentMethod { CARD, CRYPTO }

/** The reader's membership. [endsAt] is null for a lifetime membership; times are epoch milliseconds. */
data class PremiumStatus(
    val active: Boolean,
    val lifetime: Boolean = false,
    val since: Long? = null,
    val endsAt: Long? = null,
    val source: PremiumSource? = null,
) {
    /** Whole days left, at least 1 while it runs; null for a lifetime membership or when not a member. */
    fun daysLeft(now: Long): Int? {
        val end = endsAt ?: return null
        if (!active) return null
        return ((end - now + DAY_MS - 1) / DAY_MS).toInt().coerceAtLeast(1)
    }

    companion object {
        val None = PremiumStatus(active = false)
        private const val DAY_MS = 86_400_000L
    }
}

/** A membership the reader can buy: [days] long (null: for ever), [price] by card, [priceUsd] (cents) in crypto if set. */
data class PremiumPlan(
    val id: String,
    val name: String,
    val days: Int?,
    val price: Money,
    val priceUsd: Money? = null,
    /** The plan the purchase page opens on (the panel's «مدل درآمد» chooses it). */
    val recommended: Boolean = false,
    /** Today's price, when this member keeps an older, lower one ([price]) by renewing in time; null otherwise. */
    val regularPrice: Money? = null,
)

/** What the profile needs: the membership, the plans, and how they can be paid right now (empty: not on sale). */
data class PremiumOffer(
    val status: PremiumStatus,
    val plans: List<PremiumPlan> = emptyList(),
    val methods: Set<PaymentMethod> = emptySet(),
)
