package com.mid.varagh.feature.store

import com.mid.varagh.core.designsystem.component.CoverImage
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.collectIsDraggedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.StoreBook
import kotlinx.coroutines.delay

/** How long one poster stays before the banner moves to the next. */
internal const val BANNER_PAGE_MS = 5_000L

/**
 * The wide banner at the top of the store: one poster per book (the server already chose the language of the
 * reader's country), sliding by itself every few seconds and by hand; tapping one opens the book.
 */
@Composable
internal fun StoreBanner(
    books: List<StoreBook>,
    onOpen: (StoreBook) -> Unit,
    modifier: Modifier = Modifier,
    autoAdvance: Boolean = true,
    preparingBooks: Set<String> = emptySet(),
) {
    if (books.isEmpty()) return
    val pager = rememberPagerState { books.size }
    val dragged by pager.interactionSource.collectIsDraggedAsState()
    if (autoAdvance && books.size > 1) {
        // Restarts whenever the page settles or the reader lets go, so a page they swiped to gets its full time.
        LaunchedEffect(pager.settledPage, dragged, books.size) {
            if (dragged) return@LaunchedEffect
            delay(BANNER_PAGE_MS)
            pager.animateScrollToPage((pager.settledPage + 1) % books.size)
        }
    }
    Column(modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        HorizontalPager(
            state = pager,
            pageSpacing = VaraghSpacing.Medium,
            key = { books[it].id },
            modifier = Modifier.fillMaxWidth().testTag("store_banner"),
        ) { page ->
            BannerPage(books[page], preparing = books[page].id in preparingBooks, onClick = { onOpen(books[page]) })
        }
        if (books.size > 1) {
            Row(
                Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(6.dp, Alignment.CenterHorizontally),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                repeat(books.size) { index -> PageDot(selected = index == pager.currentPage) }
            }
        }
    }
}

@Composable
private fun BannerPage(book: StoreBook, preparing: Boolean, onClick: () -> Unit) {
    Box(
        Modifier
            .fillMaxWidth()
            .aspectRatio(2f)
            .clip(RoundedCornerShape(22.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant)
            .clickable(onClickLabel = book.title, onClick = onClick)
            .semantics { contentDescription = book.title }
            .testTag("banner_${book.id}"),
    ) {
        if (book.posterUrl != null) {
            CoverImage(model = book.posterUrl, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
        } else {
            CoverBanner(book)
        }
        if (preparing) {
            com.mid.varagh.core.designsystem.component.CoverLoading(Modifier.matchParentSize(), overArtwork = true)
        }
    }
}

/** A book without a poster of its own: its cover beside the title on the brand colours. */
@Composable
private fun CoverBanner(book: StoreBook) {
    val colors = MaterialTheme.colorScheme
    Row(
        Modifier
            .fillMaxSize()
            .background(Brush.linearGradient(listOf(colors.primaryContainer, colors.tertiaryContainer)))
            .padding(VaraghSpacing.Large),
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        RemoteCover(book.coverUrl, book.title, Modifier.fillMaxHeight())
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
            Text(
                book.title,
                style = MaterialTheme.typography.titleLarge,
                fontWeight = FontWeight.Bold,
                color = colors.onPrimaryContainer,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
            book.author?.let {
                Text(it, style = MaterialTheme.typography.bodyMedium, color = colors.onPrimaryContainer.copy(alpha = 0.8f), maxLines = 1)
            }
        }
    }
}

@Composable
private fun PageDot(selected: Boolean) {
    val width by animateDpAsState(if (selected) 18.dp else 6.dp, label = "dot width")
    val color by animateColorAsState(
        if (selected) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant.copy(alpha = 0.35f),
        label = "dot color",
    )
    Box(Modifier.height(6.dp).width(width).clip(CircleShape).background(color))
}
