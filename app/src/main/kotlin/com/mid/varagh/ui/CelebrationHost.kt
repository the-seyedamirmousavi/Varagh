package com.mid.varagh.ui

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import com.mid.varagh.R
import com.mid.varagh.core.designsystem.component.VaraghDateFormatter
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.rememberDateFormatter
import com.mid.varagh.core.model.FinishedBookSummary
import com.mid.varagh.core.sharing.ShareCard
import com.mid.varagh.core.sharing.ShareCardSheet
import com.mid.varagh.core.sharing.ShareFooter
import java.util.Locale

/** The celebration sheet for a finished book or a streak milestone: preview, share buttons, "Later". */
@Composable
internal fun CelebrationHost(celebration: Celebration, viewModel: ReadingMomentsViewModel, shareLink: String, facebookAppId: String) {
    val context = LocalContext.current
    val locale = currentLocale()
    val dates = rememberDateFormatter()
    val footer = ShareFooter(stringResource(com.mid.varagh.core.sharing.R.string.share_footer_tagline), shareLink)
    val (title, subtitle, card) = when (celebration) {
        is Celebration.Finished -> Triple(
            stringResource(R.string.celebrate_finished_title, celebration.summary.title),
            stringResource(R.string.celebrate_finished_subtitle),
            finishedCard(context, celebration.summary, locale, dates),
        )
        is Celebration.Streak -> {
            val days = formatNumber(celebration.days.toLong(), locale)
            Triple(
                stringResource(R.string.celebrate_streak_title, days),
                stringResource(R.string.celebrate_streak_subtitle, days),
                ShareCard.Streak(
                    eyebrow = stringResource(R.string.card_streak_eyebrow),
                    number = days,
                    caption = stringResource(R.string.card_streak_caption),
                ),
            )
        }
    }
    ShareCardSheet(
        title = title,
        subtitle = subtitle,
        celebrate = true,
        facebookAppId = facebookAppId,
        render = { format -> viewModel.render(card, format, footer) },
        onShown = { format -> viewModel.onShown(card.type, format) },
        onShared = { format, target -> viewModel.onShared(card.type, format, target) },
        onDismiss = viewModel::onCelebrationDone,
    )
}

/** "Finished in 12 days, 8 hours of reading" and the Solar Hijri (or Gregorian, in English) finish date. */
internal fun finishedCard(context: Context, summary: FinishedBookSummary, locale: Locale, dates: VaraghDateFormatter): ShareCard.Finished {
    val minutes = summary.readingMillis / 60_000
    val reading = if (minutes >= 60) {
        context.getString(R.string.card_hours, formatNumber(minutes / 60, locale))
    } else {
        context.getString(R.string.card_minutes, formatNumber(minutes.coerceAtLeast(1), locale))
    }
    return ShareCard.Finished(
        eyebrow = context.getString(R.string.card_finished_eyebrow),
        title = summary.title,
        author = summary.author,
        coverPath = summary.coverPath,
        statLine = context.getString(R.string.card_finished_stats, formatNumber(summary.days.toLong(), locale), reading),
        dateLine = context.getString(R.string.card_finished_date, dates.date(summary.finishedAt)),
    )
}
