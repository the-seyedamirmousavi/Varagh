package com.mid.varagh.core.network.model

import kotlinx.serialization.Serializable

@Serializable
data class RegionDto(
    val country: String? = null,
    /** IR or INTL */
    val region: String = "IR",
    val currency: String = "IRR",
    val language: String = "fa",
    val source: String = "DEFAULT",
)
