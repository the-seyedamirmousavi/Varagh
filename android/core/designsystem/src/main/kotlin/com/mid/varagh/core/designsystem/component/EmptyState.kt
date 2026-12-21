package com.mid.varagh.core.designsystem.component

import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.motion.rememberReducedMotion
import com.mid.varagh.core.designsystem.theme.VaraghSpacing

/**
 * Friendly empty state inside a card with an optional call to action, e.g. "Add your first book".
 */
@Composable
fun VaraghEmptyState(
    icon: ImageVector,
    title: String,
    modifier: Modifier = Modifier,
    message: String? = null,
    actionLabel: String? = null,
    actionIcon: ImageVector? = null,
    onAction: (() -> Unit)? = null,
) {
    Box(
        modifier = modifier
            .fillMaxSize()
            .padding(VaraghSpacing.ScreenGutter),
        contentAlignment = Alignment.Center,
    ) {
        VaraghCard(
            horizontalAlignment = Alignment.CenterHorizontally,
            contentPadding = PaddingValues(horizontal = VaraghSpacing.XXLarge, vertical = VaraghSpacing.XXXLarge),
        ) {
            val reducedMotion = rememberReducedMotion()
            val float by rememberInfiniteTransition(label = "emptyFloat").animateFloat(
                initialValue = 0f,
                targetValue = if (reducedMotion) 0f else 1f,
                animationSpec = infiniteRepeatable(tween(1600, easing = FastOutSlowInEasing), RepeatMode.Reverse),
                label = "float",
            )
            Surface(
                shape = CircleShape,
                color = MaterialTheme.colorScheme.surfaceVariant,
                modifier = Modifier
                    .size(96.dp)
                    .graphicsLayer { translationY = -6.dp.toPx() * float },
            ) {
                Box(contentAlignment = Alignment.Center) {
                    Icon(
                        imageVector = icon,
                        contentDescription = null,
                        modifier = Modifier.size(44.dp),
                        tint = MaterialTheme.colorScheme.onSurface,
                    )
                }
            }
            Spacer(Modifier.height(20.dp))
            Text(
                text = title,
                style = MaterialTheme.typography.titleLarge,
                textAlign = TextAlign.Center,
            )
            if (message != null) {
                Spacer(Modifier.height(8.dp))
                Text(
                    text = message,
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
            }
            if (actionLabel != null && onAction != null) {
                Spacer(Modifier.height(24.dp))
                VaraghPrimaryButton(
                    text = actionLabel,
                    onClick = onAction,
                    leadingIcon = actionIcon,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        }
    }
}

@Composable
fun VaraghLoading(modifier: Modifier = Modifier) {
    Column(
        modifier = modifier.fillMaxSize(),
        verticalArrangement = Arrangement.Center,
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        CircularProgressIndicator(color = MaterialTheme.colorScheme.primary)
    }
}

@Composable
fun CatalogSkeleton(
    modifier: Modifier = Modifier,
    grid: Boolean = false,
    audio: Boolean = false,
    detail: Boolean = false,
    banner: Boolean = false,
) {
    BoxWithConstraints(modifier.fillMaxSize().clipToBounds().padding(horizontal = VaraghSpacing.ScreenGutter)) {
        val rows = (maxHeight.value / 60).toInt().coerceIn(1, 64) + 1
        val columns = ((maxWidth.value + 12) / 120).toInt().coerceAtLeast(1)
        Column(Modifier.wrapContentHeight(Alignment.Top, unbounded = true), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
            if (detail) {
                Column(Modifier.fillMaxWidth(), horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(12.dp)) {
                    Bone(Modifier.width(if (audio) 196.dp else 176.dp).aspectRatio(if (audio) 1f else COVER_ASPECT_RATIO))
                    Bone(Modifier.fillMaxWidth(.66f).height(28.dp))
                    Bone(Modifier.fillMaxWidth(.35f).height(16.dp))
                    Bone(Modifier.fillMaxWidth().height(52.dp))
                }
            }
            if (banner) Bone(Modifier.fillMaxWidth().height(172.dp))
            if (audio && banner) {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    repeat(4) { Bone(Modifier.weight(1f).height(34.dp)) }
                }
                Bone(Modifier.fillMaxWidth(.4f).height(22.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                    repeat(columns) {
                        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            Bone(Modifier.fillMaxWidth().aspectRatio(1f))
                            Bone(Modifier.fillMaxWidth(.78f).height(15.dp))
                        }
                    }
                }
            }
            repeat(rows) {
                if (detail && (!audio || it == 0)) {
                    Bone(Modifier.fillMaxWidth(.33f).height(24.dp))
                    Bone(Modifier.fillMaxWidth().height(16.dp))
                    Bone(Modifier.fillMaxWidth(.86f).height(16.dp))
                } else if (detail) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
                        CoverLoading(Modifier.size(36.dp).clip(CircleShape))
                        Bone(Modifier.weight(1f).height(16.dp))
                        Bone(Modifier.width(36.dp).height(12.dp))
                    }
                } else if (grid) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        repeat(columns) {
                            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                Bone(Modifier.fillMaxWidth().aspectRatio(if (audio) 1f else COVER_ASPECT_RATIO))
                                Bone(Modifier.fillMaxWidth(.8f).height(16.dp))
                                Bone(Modifier.fillMaxWidth(.5f).height(12.dp))
                            }
                        }
                    }
                } else {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        Bone(Modifier.width(if (audio) 60.dp else 72.dp).aspectRatio(if (audio) 1f else COVER_ASPECT_RATIO))
                        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            Bone(Modifier.fillMaxWidth(.78f).height(18.dp))
                            Bone(Modifier.fillMaxWidth(.48f).height(13.dp))
                            Bone(Modifier.width(52.dp).height(19.dp))
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun Bone(modifier: Modifier) {
    CoverLoading(modifier.clip(MaterialTheme.shapes.small))
}
