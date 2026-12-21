package com.mid.varagh.feature.audio

import com.mid.varagh.core.model.AudioTrack

/**
 * One chapter the listener can jump to: a part of the book (a track) or a chapter marked inside a track.
 * [startMs] is the position within that track.
 */
data class ChapterEntry(val trackIndex: Int, val startMs: Long, val title: String, val durationMs: Long)

/**
 * The book as one list of chapters, so "next" and "previous" behave the same whether the book is many short
 * tracks or one long track with chapter marks.
 */
class AudioChapters(tracks: List<AudioTrack>) {

    val entries: List<ChapterEntry> = tracks.flatMapIndexed { index, track ->
        val marks = track.chapters.filter { it.startMs in 0 until track.durationMs.coerceAtLeast(1) }.sortedBy { it.startMs }
        if (marks.isEmpty() || marks.first().startMs > 0) {
            // the part before the first mark (or the whole track) is a chapter of its own
            listOf(ChapterEntry(index, 0, track.title, (marks.firstOrNull()?.startMs ?: track.durationMs))) +
                marks.mapIndexed { i, c -> ChapterEntry(index, c.startMs, c.title, (marks.getOrNull(i + 1)?.startMs ?: track.durationMs) - c.startMs) }
        } else {
            marks.mapIndexed { i, c -> ChapterEntry(index, c.startMs, c.title, (marks.getOrNull(i + 1)?.startMs ?: track.durationMs) - c.startMs) }
        }
    }

    /** The chapter playing at [positionMs] of track [trackIndex] (-1 when there are none). */
    fun current(trackIndex: Int, positionMs: Long): Int =
        entries.indexOfLast { it.trackIndex < trackIndex || (it.trackIndex == trackIndex && it.startMs <= positionMs) }

    /** Where "next chapter" goes, or null at the last chapter. */
    fun next(trackIndex: Int, positionMs: Long): ChapterEntry? = entries.getOrNull(current(trackIndex, positionMs) + 1)

    /**
     * Where "previous chapter" goes: the start of the current chapter when it has played for a few seconds (like
     * every music player), otherwise the chapter before it.
     */
    fun previous(trackIndex: Int, positionMs: Long): ChapterEntry? {
        val index = current(trackIndex, positionMs)
        val chapter = entries.getOrNull(index) ?: return entries.firstOrNull()
        return if (positionMs - chapter.startMs > RESTART_THRESHOLD_MS || index == 0) chapter else entries[index - 1]
    }

    companion object {
        const val RESTART_THRESHOLD_MS = 3_000L
    }
}
