package com.mid.varagh.core.model

/**
 * Where the server takes the reader to be: [isIran] readers see Persian and toman, everyone else English and US
 * dollars. Decided on the server from the account's country, then the phone's, then the address ([source]).
 */
data class ReaderRegion(
    val country: String?,
    val isIran: Boolean,
    val currency: String,
    val language: AppLanguage,
    val source: String,
)
