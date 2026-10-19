package com.mid.varagh.core.data.annotation

import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File

class SidecarAnnotationRepositoryTest {

    @get:Rule
    val tmp = TemporaryFolder()

    private val dir get() = File(tmp.root, "annotations")

    private fun highlight(id: String, page: Int = 0) =
        PageAnnotation(id, page, AnnotationKind.HIGHLIGHT, AnnotationColor.GREEN, rects = listOf(NormalizedRect(0.1f, 0.2f, 0.5f, 0.25f)), createdAt = 5)

    private fun pen(id: String) = PageAnnotation(
        id, 2, AnnotationKind.PEN, AnnotationColor.BLUE,
        strokes = listOf(listOf(NormalizedPoint(0.1f, 0.1f), NormalizedPoint(0.2f, 0.3f))), strokeWidth = 0.004f, createdAt = 6,
    )

    private fun note(id: String) =
        PageAnnotation(id, 1, AnnotationKind.NOTE, AnnotationColor.PINK, point = NormalizedPoint(0.4f, 0.4f), text = "یادداشت", createdAt = 7)

    @Test
    fun `every kind survives a save and a reload`() = runTest {
        val repo = SidecarAnnotationRepository(dir)
        val saved = listOf(highlight("a"), pen("b"), note("c"))
        repo.apply(1, add = saved, removeIds = emptySet())
        assertEquals(saved, SidecarAnnotationRepository(dir).observe(1).first())
    }

    @Test
    fun `books are independent and removal and replacement work`() = runTest {
        val repo = SidecarAnnotationRepository(dir)
        repo.apply(1, listOf(highlight("a"), highlight("b")), emptySet())
        repo.apply(2, listOf(highlight("x")), emptySet())
        repo.apply(1, add = listOf(highlight("c")), removeIds = setOf("a"))
        assertEquals(listOf("b", "c"), repo.observe(1).first().map { it.id })
        assertEquals(listOf("x"), repo.observe(2).first().map { it.id })
        repo.apply(1, add = listOf(highlight("c", page = 9)), removeIds = emptySet()) // the same id replaces
        assertEquals(9, repo.observe(1).first().single { it.id == "c" }.page)
    }

    @Test
    fun `removing the last annotation deletes the file and clear forgets everything`() = runTest {
        val repo = SidecarAnnotationRepository(dir)
        repo.apply(1, listOf(highlight("a")), emptySet())
        assertTrue(File(dir, "1.json").isFile)
        repo.apply(1, emptyList(), setOf("a"))
        assertFalse(File(dir, "1.json").exists())
        repo.apply(3, listOf(highlight("z")), emptySet())
        repo.clear(3)
        assertEquals(emptyList<PageAnnotation>(), repo.observe(3).first())
    }

    @Test
    fun `a damaged file is set aside instead of crashing`() = runTest {
        dir.mkdirs()
        File(dir, "1.json").writeText("{ this is not json")
        val repo = SidecarAnnotationRepository(dir)
        assertEquals(emptyList<PageAnnotation>(), repo.observe(1).first())
        assertTrue(File(dir, "1.json.damaged").isFile)
        repo.apply(1, listOf(highlight("a")), emptySet())
        assertEquals(1, repo.observe(1).first().size)
    }

    @Test
    fun `an invalid stored item is skipped and the rest are kept`() = runTest {
        dir.mkdirs()
        File(dir, "1.json").writeText(
            """{"version":1,"items":[
              {"id":"bad","page":0,"kind":"HIGHLIGHT","color":"YELLOW","createdAt":1},
              {"id":"good","page":0,"kind":"HIGHLIGHT","color":"YELLOW","rects":[{"l":0.1,"t":0.1,"r":0.2,"b":0.2}],"createdAt":1}]}""",
        )
        assertEquals(listOf("good"), SidecarAnnotationRepository(dir).observe(1).first().map { it.id })
    }
}
