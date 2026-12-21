package com.mid.varagh.core.sharing

import androidx.compose.runtime.Composable
import androidx.compose.ui.res.stringResource

/** The card footer in the UI language: "I read with Varagh", "scan to get Varagh" and the QR code of [link]. */
@Composable
fun rememberShareFooter(link: String): ShareFooter = ShareFooter(
    tagline = stringResource(R.string.share_footer_tagline),
    link = link,
    scanHint = stringResource(R.string.share_scan_hint),
    memberBadge = stringResource(R.string.share_gold_member),
)
