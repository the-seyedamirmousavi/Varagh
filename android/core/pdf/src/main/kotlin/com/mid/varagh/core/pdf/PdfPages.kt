package com.mid.varagh.core.pdf

import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.produceState
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp

/**
 * The pages of [document] one under the other, each as wide as the screen: for reading along (the voice recorder).
 * [state] tells which page is in view; scroll it to open the book at a page. Pages are white paper whatever the theme.
 */
@Composable
fun PdfPages(
    document: PdfDocument,
    state: LazyListState,
    modifier: Modifier = Modifier,
    contentPadding: PaddingValues = PaddingValues(0.dp),
) {
    val sizes by produceState<List<IntSize>>(emptyList(), document) { value = runCatching { document.allPageSizes() }.getOrDefault(emptyList()) }
    BoxWithConstraints(modifier) {
        val widthPx = with(LocalDensity.current) { maxWidth.roundToPx() }
        // the next pages are ready before the reader gets there
        LaunchedEffect(document, state.firstVisibleItemIndex, widthPx) {
            document.render(state.firstVisibleItemIndex, widthPx) // the page on screen before its neighbours
            document.prefetch(state.firstVisibleItemIndex, widthPx, radius = 2)
        }
        LazyColumn(state = state, contentPadding = contentPadding, verticalArrangement = Arrangement.spacedBy(8.dp), modifier = Modifier.fillMaxSize()) {
            items(document.pageCount, key = { it }) { index ->
                val aspect = sizes.getOrNull(index)?.takeIf { it.height > 0 }?.let { it.width.toFloat() / it.height } ?: A4
                PdfPageImage(document, index, widthPx, aspect, Modifier.fillMaxWidth())
            }
        }
    }
}

/** One page, white until its bitmap is ready. */
@Composable
fun PdfPageImage(document: PdfDocument, index: Int, widthPx: Int, aspectRatio: Float, modifier: Modifier = Modifier) {
    val bitmap: ImageBitmap? by produceState(document.cached(index, widthPx)?.asImageBitmap(), document, index, widthPx) {
        document.render(index, widthPx)?.let { value = it.asImageBitmap() }
    }
    Box(modifier.aspectRatio(aspectRatio).background(Color.White)) {
        bitmap?.let { Image(it, contentDescription = null, contentScale = ContentScale.FillBounds, modifier = Modifier.fillMaxSize()) }
    }
}

/** Width over height of an A4 page, until the real size is known. */
private const val A4 = 210f / 297f
