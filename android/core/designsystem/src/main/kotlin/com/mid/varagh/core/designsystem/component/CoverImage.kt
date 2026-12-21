package com.mid.varagh.core.designsystem.component

import android.net.Uri
import androidx.compose.animation.core.*
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.layout.ContentScale
import coil3.compose.AsyncImage
import coil3.request.ImageRequest
import coil3.size.Precision

@Composable
fun CoverImage(
    model: Any?,
    contentDescription: String?,
    modifier: Modifier = Modifier,
    contentScale: ContentScale = ContentScale.Crop,
    onError: () -> Unit = {},
    maxDecodeSize: IntSize? = null,
    showLoadingPlaceholder: Boolean = true,
) {
    var loading by remember(model) { mutableStateOf(true) }
    val preview = remember(model) { bookPreviewModel(model) }
    val context = LocalContext.current
    val imageModel = remember(context, preview, maxDecodeSize) {
        if (maxDecodeSize == null) preview else ImageRequest.Builder(context)
            .data(preview)
            .size(maxDecodeSize.width, maxDecodeSize.height)
            .precision(Precision.INEXACT)
            .build()
    }
    Box(modifier) {
        AsyncImage(imageModel, contentDescription, Modifier.fillMaxSize(), contentScale = contentScale,
            onLoading = { loading = true }, onSuccess = { loading = false }, onError = { loading = false; onError() })
        if (showLoadingPlaceholder && loading) CoverLoading(Modifier.matchParentSize())
    }
}

private val bookImagePath = Regex("/v1/books/[^/]+/(cover|posters/[^/]+)$")

/** Request the compressed server rendition while Coil handles sizing and caching on the device. */
fun bookPreviewModel(model: Any?): Any? {
    if (model !is String) return model
    val uri = Uri.parse(model)
    if (uri.scheme != "https" && uri.scheme != "http") return model
    if (!bookImagePath.containsMatchIn(uri.path.orEmpty()) || uri.getQueryParameter("preview") != null) return model
    return uri.buildUpon().appendQueryParameter("preview", "1").build().toString()
}

@Composable
fun CoverLoading(modifier: Modifier = Modifier, overArtwork: Boolean = false) {
    val transition = rememberInfiniteTransition(label = "cover loading")
    val phase = transition.animateFloat(0f, 1f,
        infiniteRepeatable(tween(1300, easing = LinearEasing)), label = "highlight")
    val base = MaterialTheme.colorScheme.surfaceVariant
    val shade = if (overArtwork) Color.Transparent else MaterialTheme.colorScheme.primary.copy(alpha = .28f)
    val light = if (overArtwork) Color.White.copy(alpha = .46f) else MaterialTheme.colorScheme.surface
    Canvas(modifier) {
        val x = size.width * (phase.value * 2.4f - .9f)
        if (!overArtwork) drawRect(base)
        drawRect(Brush.linearGradient(listOf(shade, light, shade),
            Offset(x, 0f), Offset(x + size.width * .65f, size.height * .2f)))
    }
}
