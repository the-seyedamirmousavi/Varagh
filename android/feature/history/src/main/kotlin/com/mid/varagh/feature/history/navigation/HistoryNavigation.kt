package com.mid.varagh.feature.history.navigation

import androidx.navigation.NavController
import androidx.navigation.NavGraphBuilder
import androidx.navigation.NavOptions
import androidx.navigation.compose.composable
import com.mid.varagh.feature.history.BookDetailScreenRoute
import com.mid.varagh.feature.history.HistoryScreenRoute
import com.mid.varagh.feature.history.yearreview.YearArchiveScreenRoute
import com.mid.varagh.feature.history.yearreview.YearReviewScreenRoute
import kotlinx.serialization.Serializable

@Serializable
data object HistoryRoute

@Serializable
data object ReadingHistoryRoute

@Serializable
data class BookDetailRoute(val bookId: Long)

/** «سالِ ورقیِ من» for a Solar Hijri [year]; [source] (library | history | debug) is for analytics. */
@Serializable
data class YearReviewRoute(val year: Int, val source: String)

@Serializable
data object YearArchiveRoute

fun NavController.navigateToYearReview(year: Int, source: String) = navigate(YearReviewRoute(year, source))

fun NavController.navigateToYearArchive() = navigate(YearArchiveRoute)

fun NavController.navigateToHistory(navOptions: NavOptions? = null) = navigate(HistoryRoute, navOptions)

fun NavController.navigateToBookDetail(bookId: Long, navOptions: NavOptions? = null) =
    navigate(BookDetailRoute(bookId), navOptions)

/**
 * @param onRead opens the reader; `startPage` is zero-based or -1 to resume.
 * @param readersOfBook optional slot under the book details (server-only "readers of this book").
 */
fun NavGraphBuilder.historyScreens(
    onOpenBookDetail: (Long) -> Unit,
    onRead: (bookId: Long, startPage: Int) -> Unit,
    onBack: () -> Unit,
    readersOfBook: (@androidx.compose.runtime.Composable (remoteBookId: String) -> Unit)? = null,
    onOpenYearArchive: () -> Unit = {},
    onOpenYearReview: (year: Int, source: String) -> Unit = { _, _ -> },
    /** Debug builds: the archive also offers the current year, outside its window. */
    showDebugYearPreview: Boolean = false,
    /** «پرمطالعه‌ترین‌ها» (server builds); null hides its card. */
    onOpenLeaderboard: (() -> Unit)? = null,
    interactions: (@androidx.compose.runtime.Composable () -> Unit)? = null,
) {
    composable<HistoryRoute> {
        if (interactions != null) interactions()
        else HistoryScreenRoute(onOpenBook = onOpenBookDetail, onOpenYearArchive = onOpenYearArchive, onOpenLeaderboard = onOpenLeaderboard)
    }
    composable<ReadingHistoryRoute> {
        HistoryScreenRoute(onOpenBook = onOpenBookDetail, onOpenYearArchive = onOpenYearArchive, onOpenLeaderboard = onOpenLeaderboard)
    }
    composable<YearArchiveRoute> {
        YearArchiveScreenRoute(onBack = onBack, onOpenYear = onOpenYearReview, showDebugPreview = showDebugYearPreview)
    }
    composable<YearReviewRoute> {
        YearReviewScreenRoute(onClose = onBack)
    }
    composable<BookDetailRoute> {
        BookDetailScreenRoute(onBack = onBack, onRead = onRead, readersOfBook = readersOfBook)
    }
}
