package com.mid.varagh.core.model

// Business mode («حالت کسب‌وکار»): what a reader switches on in settings to record and earn. It gives a fuller public
// profile (what they do, links, city), a checklist of how complete it is, a bank account for payouts (only its last four
// digits ever come back), and the web dashboard. Server-owned (remote builds only).

enum class BusinessKind { NARRATOR, PODCASTER, AUTHOR, PUBLISHER, TEACHER, OTHER }

/** The creator's own business profile. [checklist] keys: avatar, brandName, headline, about, categories, contact, payout. */
data class BusinessProfile(
    val enabled: Boolean,
    val kind: BusinessKind,
    val brandName: String,
    val headline: String,
    val about: String,
    val categories: List<String>,
    val city: String,
    val website: String,
    val instagram: String,
    val telegram: String,
    val youtube: String,
    val contactEmail: String,
    val payoutName: String,
    val ibanLast4: String?,
    val verified: Boolean,
    val checklist: Map<String, Boolean>,
    /** 0..100. */
    val completeness: Int,
)

/** What the creator changes; null fields stay as they are. */
data class BusinessDraft(
    val kind: BusinessKind? = null,
    val brandName: String? = null,
    val headline: String? = null,
    val about: String? = null,
    val categories: List<String>? = null,
    val city: String? = null,
    val website: String? = null,
    val instagram: String? = null,
    val telegram: String? = null,
    val youtube: String? = null,
    val contactEmail: String? = null,
)

/** What listeners see of a creator in business mode. */
data class BusinessCard(
    val kind: BusinessKind,
    val kindName: String,
    val headline: String?,
    val about: String?,
    val city: String?,
    val website: String?,
    val instagram: String?,
    val telegram: String?,
    val youtube: String?,
    val contactEmail: String?,
    val verified: Boolean,
)
