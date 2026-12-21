package com.mid.varagh.feature.reader.annotations

import androidx.compose.runtime.Stable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationTool
import com.mid.varagh.core.model.PageAnnotation

/**
 * Everything the reader knows about annotating the open book. Held by the ReaderViewModel so it
 * survives recomposition and configuration changes.
 *
 *  - [saved] are annotations already stored inside the app (store downloads); embedded annotations of
 *    personal books are part of the PDF itself and drawn by the PDF renderer, not by us.
 *  - [pending] are this session's unsaved additions; [erasedSavedIds] are saved ones the reader erased.
 *  - Nothing is written until the reader presses Save, so every change can still be discarded.
 */
@Stable
class AnnotationSession {
    /** Whether the annotation toolbar is open (the reader is in "annotate" mode). */
    var active by mutableStateOf(false)
    var tool by mutableStateOf(AnnotationTool.HIGHLIGHT)
    var color by mutableStateOf(AnnotationColor.YELLOW)

    var publicMarks by mutableStateOf<List<PageAnnotation>>(emptyList())

    var saved by mutableStateOf<List<PageAnnotation>>(emptyList())
    val pending = mutableStateListOf<PageAnnotation>()
    val erasedSavedIds = mutableStateListOf<String>()

    /** True while a save is running, so the button cannot be pressed twice. */
    var saving by mutableStateOf(false)

    /** The first save of a personal book needs the reader to grant write access to its file. */
    var needsWriteAccess by mutableStateOf(false)

    /** Counts successful saves; the UI reacts to a change (toast, leaving the reader after "save and exit"). */
    var saveCount by mutableStateOf(0)
    var lastSavedToFile by mutableStateOf(false)

    /** Something went wrong; shown once, then cleared by the UI. */
    var error by mutableStateOf<Throwable?>(null)

    val hasChanges: Boolean get() = pending.isNotEmpty() || erasedSavedIds.isNotEmpty()

    fun visibleOn(page: Int): List<PageAnnotation> =
        saved.filter { it.page == page && it.id !in erasedSavedIds } + pending.filter { it.page == page }

    val numberedHighlights: List<PageAnnotation> by derivedStateOf {
        (saved.filter { it.id !in erasedSavedIds } + pending)
            .filter { it.kind == com.mid.varagh.core.model.AnnotationKind.HIGHLIGHT }
            .sortedWith(compareBy(PageAnnotation::createdAt, PageAnnotation::id))
    }

    fun add(annotation: PageAnnotation) {
        pending += annotation
    }

    /** Removes the annotation: an unsaved one disappears, a saved one is marked to be deleted on save. */
    fun erase(annotation: PageAnnotation) {
        if (!pending.removeAll { it.id == annotation.id } && saved.any { it.id == annotation.id }) {
            erasedSavedIds += annotation.id
        }
    }

    /** Takes back the most recent change: an addition first, otherwise an erase of a saved annotation. */
    fun undo(): Boolean = when {
        pending.isNotEmpty() -> pending.removeAt(pending.lastIndex).let { true }
        erasedSavedIds.isNotEmpty() -> erasedSavedIds.removeAt(erasedSavedIds.lastIndex).let { true }
        else -> false
    }

    /** After a successful save of a store download: the changes now live in the app's private storage. */
    fun commitInApp() {
        saved = saved.filter { it.id !in erasedSavedIds } + pending
        pending.clear()
        erasedSavedIds.clear()
    }

    fun discard() {
        pending.clear()
        erasedSavedIds.clear()
    }

    /** After a successful save of a personal book: the changes are now part of the file. */
    fun markSavedToFile() {
        pending.clear()
        erasedSavedIds.clear()
    }

    /** The topmost annotation of [page] at [point], for the eraser. */
    fun hitTest(page: Int, point: com.mid.varagh.core.model.NormalizedPoint): PageAnnotation? =
        visibleOn(page).lastOrNull { it.isHitBy(point) }
}
