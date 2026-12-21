package com.mid.varagh.feature.reader.annotations

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.waitForUpOrCancellation
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.absoluteOffset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.BlendMode
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ClipOp
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.clipPath
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.AnnotationTool
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.PageAnnotation
import java.util.UUID
import kotlin.math.roundToInt

private const val HIGHLIGHT_ALPHA = 0.42f
private const val PEN_WIDTH = 0.004f
private const val UNDERLINE_WIDTH = 0.003f
private val NOTE_ICON_SIZE = 28.dp

/** What the reader asked to see or edit: a note's text. */
internal class NoteRequest(val position: NormalizedPoint?, val existing: PageAnnotation?)

/**
 * The annotations of one page, drawn above its rendered bitmap, plus the drawing gestures while the
 * reader is in annotate mode. It lives inside the page box, so its coordinates are already page-local
 * and follow zoom and scroll for free.
 *
 * Gestures: a single finger draws; a second finger cancels the stroke and hands the gesture to the
 * reader's pinch-zoom. When annotate mode is off the layer only draws and makes note icons tappable,
 * so normal reading gestures are untouched.
 */
@Composable
internal fun AnnotationLayer(
    pageIndex: Int,
    session: AnnotationSession,
    onNote: (NoteRequest) -> Unit,
    modifier: Modifier = Modifier,
    onHighlightTap: ((PageAnnotation) -> Unit)? = null,
    onHighlightLongPress: ((PageAnnotation) -> Unit)? = null,
) {
    val annotations = session.visibleOn(pageIndex)
    val publicMarks = session.publicMarks.filter { it.page == pageIndex }
    var size by remember { mutableStateOf(IntSize.Zero) }
    var live by remember { mutableStateOf<List<NormalizedPoint>>(emptyList()) }
    val density = LocalDensity.current

    Box(
        modifier
            .fillMaxSize()
            .onSizeChanged { size = it }
            .then(
                if (session.active) {
                    Modifier.pointerInput(session.tool, session.color, pageIndex) {
                        awaitEachGesture {
                            val down = awaitFirstDown(requireUnconsumed = true, pass = PointerEventPass.Main)
                            if (size.width == 0 || size.height == 0) return@awaitEachGesture
                            fun norm(o: Offset) = NormalizedPoint((o.x / size.width).coerceIn(0f, 1f), (o.y / size.height).coerceIn(0f, 1f))
                            val points = mutableListOf(norm(down.position))
                            down.consume()
                            var cancelled = false
                            while (true) {
                                val event = awaitPointerEvent(PointerEventPass.Main)
                                // Someone consumed it before us (pinch-zoom) or a second finger is down: stop drawing.
                                if (event.changes.any { it.isConsumed } || event.changes.count { it.pressed } > 1) {
                                    cancelled = true
                                    break
                                }
                                val change = event.changes.firstOrNull { it.id == down.id } ?: break
                                if (!change.pressed) {
                                    change.consume()
                                    break
                                }
                                val p = norm(change.position)
                                points += p
                                if (session.tool == AnnotationTool.ERASER) {
                                    session.hitTest(pageIndex, p)?.let(session::erase)
                                } else {
                                    live = points.toList()
                                }
                                change.consume()
                            }
                            live = emptyList()
                            if (!cancelled) finishStroke(session, pageIndex, points, onNote)
                        }
                    }
                } else if (onHighlightTap != null || onHighlightLongPress != null) {
                    Modifier.pointerInput(annotations, publicMarks, onHighlightTap, onHighlightLongPress) {
                        awaitEachGesture {
                            val down = awaitFirstDown()
                            if (size.width == 0 || size.height == 0) return@awaitEachGesture
                            val point = NormalizedPoint(down.position.x / size.width, down.position.y / size.height)
                            val mark = (publicMarks + annotations).lastOrNull {
                                it.kind == AnnotationKind.HIGHLIGHT && it.rects.any { rect -> rect.contains(point, .007f) }
                            } ?: return@awaitEachGesture
                            down.consume()
                            val tap = withTimeoutOrNull(viewConfiguration.longPressTimeoutMillis) {
                                waitForUpOrCancellation() to Unit
                            }
                            if (tap == null) {
                                if (mark !in publicMarks) onHighlightLongPress?.invoke(mark)
                            } else {
                                tap.first?.let { up ->
                                    up.consume()
                                    onHighlightTap?.invoke(mark)
                                }
                            }
                        }
                    }
                } else {
                    Modifier
                },
            ),
    ) {
        Canvas(Modifier.fillMaxSize()) {
            if (publicMarks.isNotEmpty()) {
                val publicArea = highlightArea(publicMarks)
                val personalArea = highlightArea(annotations)
                clipPath(personalArea, clipOp = ClipOp.Difference) {
                    drawPath(publicArea, colorOf(AnnotationColor.BLUE).copy(alpha = HIGHLIGHT_ALPHA),
                        blendMode = BlendMode.Multiply)
                }
            }
            annotations.forEach { drawAnnotation(it) }
            if (live.isNotEmpty()) drawLive(session.tool, session.color, live)
        }
        if (onHighlightTap != null && size.width > 0 && size.height > 0) {
            (session.numberedHighlights + session.publicMarks).forEachIndexed { index, mark ->
                if (mark.page != pageIndex) return@forEachIndexed
                val rect = mark.rects.first()
                val number = index + 1
                val isPublic = mark in publicMarks
                androidx.compose.material3.Text(
                    text = java.text.NumberFormat.getIntegerInstance().format(number),
                    modifier = Modifier
                        .absoluteOffset {
                            val x = if (isPublic) maxOf(rect.right * size.width, rect.left * size.width + 24.dp.toPx()) else rect.left * size.width
                            IntOffset(x.coerceAtMost((size.width - 28.dp.toPx()).coerceAtLeast(0f)).roundToInt(),
                                (rect.top * size.height).roundToInt())
                        }
                        .background(if (isPublic) Color(0xFF075684) else Color(0xFF253343),
                            androidx.compose.foundation.shape.RoundedCornerShape(5.dp))
                        .padding(horizontal = 4.dp)
                        .then(if (session.active) Modifier else Modifier.combinedClickable(
                            onClick = { onHighlightTap(mark) },
                            onLongClick = onHighlightLongPress?.takeUnless { isPublic }?.let { { it(mark) } },
                        )),
                    color = androidx.compose.ui.graphics.Color.White,
                    style = androidx.compose.material3.MaterialTheme.typography.labelSmall,
                )
            }
        }
        // Notes are tappable at any time, so a reader can read them without entering annotate mode.
        annotations.filter { it.kind == AnnotationKind.NOTE }.forEach { note ->
            val point = note.point ?: return@forEach
            val half = with(density) { NOTE_ICON_SIZE.toPx() / 2 }
            Box(
                Modifier
                    .offset { IntOffset((point.x * size.width - half).roundToInt(), (point.y * size.height - half).roundToInt()) }
                    .size(NOTE_ICON_SIZE)
                    .clickable { onNote(NoteRequest(null, note)) },
            )
        }
    }
}

private fun finishStroke(
    session: AnnotationSession,
    page: Int,
    points: List<NormalizedPoint>,
    onNote: (NoteRequest) -> Unit,
) {
    val now = System.currentTimeMillis()
    fun id() = UUID.randomUUID().toString()
    when (session.tool) {
        AnnotationTool.PEN -> if (AnnotationGeometry.isDrag(points)) {
            session.add(
                PageAnnotation(id(), page, AnnotationKind.PEN, session.color,
                    strokes = listOf(AnnotationGeometry.simplify(points)), strokeWidth = PEN_WIDTH, createdAt = now),
            )
        }
        AnnotationTool.HIGHLIGHT, AnnotationTool.UNDERLINE -> {
            val bands = AnnotationGeometry.bandsFromStroke(points)
            if (bands.isNotEmpty()) {
                val kind = if (session.tool == AnnotationTool.HIGHLIGHT) AnnotationKind.HIGHLIGHT else AnnotationKind.UNDERLINE
                session.add(PageAnnotation(id(), page, kind, session.color, rects = bands, createdAt = now))
            }
        }
        AnnotationTool.NOTE -> if (!AnnotationGeometry.isDrag(points)) {
            val at = points.first()
            val existing = session.hitTest(page, at)?.takeIf { it.kind == AnnotationKind.NOTE }
            onNote(NoteRequest(at, existing))
        }
        AnnotationTool.ERASER -> Unit // erased while dragging
    }
}

private fun colorOf(color: AnnotationColor) = Color(color.argb)

private fun DrawScope.highlightArea(marks: List<PageAnnotation>): Path = Path().apply {
    marks.filter { it.kind == AnnotationKind.HIGHLIGHT }.forEach { mark ->
        mark.rects.forEach { rect ->
            addRect(Rect(rect.left * size.width, rect.top * size.height, rect.right * size.width, rect.bottom * size.height))
        }
    }
}

private fun DrawScope.drawAnnotation(a: PageAnnotation) {
    val w = size.width
    val h = size.height
    val color = colorOf(a.color)
    when (a.kind) {
        AnnotationKind.HIGHLIGHT -> a.rects.forEach {
            drawRect(color.copy(alpha = HIGHLIGHT_ALPHA), Offset(it.left * w, it.top * h), Size(it.width * w, it.height * h), blendMode = BlendMode.Multiply)
        }
        AnnotationKind.UNDERLINE -> a.rects.forEach {
            drawLine(color, Offset(it.left * w, it.bottom * h), Offset(it.right * w, it.bottom * h), strokeWidth = UNDERLINE_WIDTH * w, cap = StrokeCap.Round)
        }
        AnnotationKind.PEN -> a.strokes.forEach { stroke -> drawPath(stroke.toPath(w, h), color, style = penStyle(a.strokeWidth * w)) }
        AnnotationKind.NOTE -> a.point?.let {
            val centre = Offset(it.x * w, it.y * h)
            drawCircle(color, radius = 11.dp.toPx(), center = centre)
            drawCircle(Color(0xFF2B2B2B), radius = 11.dp.toPx(), center = centre, style = Stroke(1.5.dp.toPx()))
            // a tiny "text lines" glyph
            drawLine(Color(0xFF2B2B2B), centre + Offset(-5.dp.toPx(), -2.dp.toPx()), centre + Offset(5.dp.toPx(), -2.dp.toPx()), 1.5.dp.toPx())
            drawLine(Color(0xFF2B2B2B), centre + Offset(-5.dp.toPx(), 2.dp.toPx()), centre + Offset(2.dp.toPx(), 2.dp.toPx()), 1.5.dp.toPx())
        }
    }
}

private fun DrawScope.drawLive(tool: AnnotationTool, tint: AnnotationColor, points: List<NormalizedPoint>) {
    val w = size.width
    val h = size.height
    val color = colorOf(tint)
    when (tool) {
        AnnotationTool.PEN -> drawPath(points.toPath(w, h), color, style = penStyle(PEN_WIDTH * w))
        AnnotationTool.HIGHLIGHT -> AnnotationGeometry.bandsFromStroke(points).forEach {
            drawRect(color.copy(alpha = HIGHLIGHT_ALPHA), Offset(it.left * w, it.top * h), Size(it.width * w, it.height * h), blendMode = BlendMode.Multiply)
        }
        AnnotationTool.UNDERLINE -> AnnotationGeometry.bandsFromStroke(points).forEach {
            drawLine(color, Offset(it.left * w, it.bottom * h), Offset(it.right * w, it.bottom * h), strokeWidth = UNDERLINE_WIDTH * w, cap = StrokeCap.Round)
        }
        AnnotationTool.NOTE, AnnotationTool.ERASER -> Unit
    }
}

private fun penStyle(widthPx: Float) = Stroke(width = widthPx.coerceAtLeast(2f), cap = StrokeCap.Round, join = StrokeJoin.Round)

private fun List<NormalizedPoint>.toPath(w: Float, h: Float): Path = Path().apply {
    forEachIndexed { i, p -> if (i == 0) moveTo(p.x * w, p.y * h) else lineTo(p.x * w, p.y * h) }
}
