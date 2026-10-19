package com.mid.varagh.feature.reader.annotations

import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class AnnotationSessionTest {

    private fun highlight(id: String, page: Int = 0, top: Float = 0.2f) = PageAnnotation(
        id, page, AnnotationKind.HIGHLIGHT, AnnotationColor.YELLOW,
        rects = listOf(NormalizedRect(0.1f, top, 0.6f, top + 0.03f)), createdAt = 1,
    )

    @Test
    fun `additions are pending until saved and can be undone one by one`() {
        val session = AnnotationSession()
        assertFalse(session.hasChanges)
        session.add(highlight("a"))
        session.add(highlight("b"))
        assertTrue(session.hasChanges)
        assertEquals(listOf("a", "b"), session.visibleOn(0).map { it.id })
        assertTrue(session.undo())
        assertEquals(listOf("a"), session.visibleOn(0).map { it.id })
        assertTrue(session.undo())
        assertFalse(session.undo())
        assertFalse(session.hasChanges)
    }

    @Test
    fun `erasing a pending annotation drops it, erasing a saved one is remembered and reversible`() {
        val session = AnnotationSession()
        session.saved = listOf(highlight("old", page = 1))
        session.add(highlight("new", page = 1, top = 0.5f))

        session.erase(highlight("new", page = 1))
        assertEquals(listOf("old"), session.visibleOn(1).map { it.id })
        assertFalse("erasing something unsaved is not a change to save", session.hasChanges)

        session.erase(highlight("old", page = 1))
        assertEquals(emptyList<String>(), session.visibleOn(1).map { it.id })
        assertEquals(setOf("old"), session.erasedSavedIds.toSet())
        assertTrue(session.hasChanges)

        assertTrue(session.undo())
        assertEquals(listOf("old"), session.visibleOn(1).map { it.id })
    }

    @Test
    fun `only the annotations of the asked page are visible and the eraser finds the topmost`() {
        val session = AnnotationSession()
        session.add(highlight("p0", page = 0))
        session.add(highlight("p1", page = 1))
        session.add(highlight("p1-top", page = 1))
        assertEquals(listOf("p0"), session.visibleOn(0).map { it.id })
        assertEquals("p1-top", session.hitTest(1, NormalizedPoint(0.3f, 0.21f))?.id)
        assertNull(session.hitTest(1, NormalizedPoint(0.3f, 0.9f)))
        assertNull(session.hitTest(2, NormalizedPoint(0.3f, 0.21f)))
    }

    @Test
    fun `discard and a successful file save both clear the changes`() {
        val session = AnnotationSession()
        session.saved = listOf(highlight("old"))
        session.add(highlight("a"))
        session.erase(highlight("old"))
        session.discard()
        assertFalse(session.hasChanges)
        assertEquals(listOf("old"), session.visibleOn(0).map { it.id })

        session.add(highlight("b"))
        session.markSavedToFile()
        assertFalse(session.hasChanges)
    }
}
