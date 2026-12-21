package com.mid.varagh.feature.audio

import com.mid.varagh.core.model.AudioChapter
import com.mid.varagh.core.model.AudioTrack
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class AudioChaptersTest {
    private fun track(i: Int, minutes: Long, vararg marks: Pair<String, Long>) =
        AudioTrack("t$i", i + 1, "بخش ${i + 1}", minutes * 60_000, "https://x/$i", marks.map { AudioChapter(it.first, it.second * 60_000) })

    @Test
    fun `tracks without marks are one chapter each`() {
        val c = AudioChapters(listOf(track(0, 10), track(1, 20), track(2, 5)))
        assertEquals(3, c.entries.size)
        assertEquals(1, c.current(1, 7 * 60_000))
        assertEquals(2, c.next(1, 7 * 60_000)!!.trackIndex)
        assertNull(c.next(2, 0))
    }

    @Test
    fun `marks inside a long track become chapters, with the opening part kept`() {
        val c = AudioChapters(listOf(track(0, 60, "Chapter 1" to 0, "Chapter 2" to 20, "Chapter 3" to 45), track(1, 30)))
        assertEquals(listOf("Chapter 1", "Chapter 2", "Chapter 3", "بخش 2"), c.entries.map { it.title })
        assertEquals(25 * 60_000L, c.entries[1].durationMs) // chapter 2 runs from minute 20 to 45
        // from the middle of chapter 2, next is chapter 3 in the same track; after chapter 3 comes the next track
        assertEquals(45 * 60_000L, c.next(0, 30 * 60_000)!!.startMs)
        assertEquals(1, c.next(0, 50 * 60_000)!!.trackIndex)

        val intro = AudioChapters(listOf(track(0, 30, "Part A" to 5)))
        assertEquals(listOf("بخش 1", "Part A"), intro.entries.map { it.title }) // 0..5 min is kept as its own chapter
    }

    @Test
    fun `previous restarts the chapter after a few seconds, else goes back one`() {
        val c = AudioChapters(listOf(track(0, 10), track(1, 10)))
        assertEquals(1, c.previous(1, 60_000)!!.trackIndex) // a minute in: start of this chapter
        assertEquals(0, c.previous(1, 1_000)!!.trackIndex) // just started: the chapter before
        assertEquals(0, c.previous(0, 1_000)!!.trackIndex) // the first chapter: its own start
    }
}
