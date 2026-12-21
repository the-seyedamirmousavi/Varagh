package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class PremiumStatusDto(
    val active: Boolean = false,
    val lifetime: Boolean = false,
    val source: String? = null,
    val since: Long? = null,
    val endsAt: Long? = null,
)

@Serializable
data class PremiumPlanDto(val id: String, val name: String, val days: Int? = null, val price: MoneyDto, val priceUsd: MoneyDto? = null, val recommended: Boolean = false, val regularPrice: MoneyDto? = null)

@Serializable
data class PremiumOfferDto(
    val status: PremiumStatusDto = PremiumStatusDto(),
    val plans: List<PremiumPlanDto> = emptyList(),
    val purchaseEnabled: Boolean = false,
    /** CARD and/or CRYPTO. */
    val methods: List<String> = emptyList(),
)

@Serializable
data class PremiumPurchaseRequest(val planId: String, val method: String)

@Serializable
data class PremiumPurchaseDto(val orderId: String, val paymentUrl: String, val provider: String = "", val method: String = "")
