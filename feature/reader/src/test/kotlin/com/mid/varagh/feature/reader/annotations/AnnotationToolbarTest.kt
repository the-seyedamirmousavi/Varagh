package com.mid.varagh.feature.reader.annotations

import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.mid.varagh.core.designsystem.theme.VaraghTheme
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.AnnotationTool
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config

@RunWith(AndroidJUnit4::class)
/** A 360dp-wide phone: every control must be reachable, not clipped. */
@Config(qualifiers = "fa-w360dp-h640dp")
class AnnotationToolbarTest {

    @get:Rule
    val rule = createComposeRule()

    private val session = AnnotationSession()
    private var saved = 0
    private var discarded = 0
    private var closed = 0

    private fun show() = rule.setContent {
        VaraghTheme {
            AnnotationToolbar(session = session, onSave = { saved++ }, onDiscard = { discarded++; session.discard() }, onClose = { closed++ })
        }
    }

    private fun change() = PageAnnotation(
        "a", 0, AnnotationKind.HIGHLIGHT, AnnotationColor.YELLOW, rects = listOf(NormalizedRect(0.1f, 0.1f, 0.4f, 0.13f)), createdAt = 1,
    )

    @Test
    fun theSaveButtonAppearsOnlyAfterAChange() {
        show()
        rule.onNodeWithTag("annotation_save").assertDoesNotExist()
        rule.runOnIdle { session.add(change()) }
        rule.onNodeWithTag("annotation_save").assertExists()
        rule.onNodeWithTag("annotation_save").performClick()
        assertEquals(1, saved)
        rule.runOnIdle { session.undo() }
        rule.onNodeWithTag("annotation_save").assertDoesNotExist()
    }

    @Test
    fun toolsAndColoursAreSelectable() {
        show()
        assertEquals(AnnotationTool.HIGHLIGHT, session.tool)
        rule.onNodeWithContentDescription("قلم").performClick()
        assertEquals(AnnotationTool.PEN, session.tool)
        rule.onNodeWithContentDescription("پاک‌کن").performClick()
        assertEquals(AnnotationTool.ERASER, session.tool)
        rule.onNodeWithContentDescription("رنگ").performClick()
        rule.onNodeWithTag("annotation_color_pink").performClick()
        assertEquals(AnnotationColor.PINK, session.color)
    }

    @Test
    fun closeAndDiscardReportToTheScreen() {
        show()
        rule.onNodeWithTag("annotation_close").performClick()
        assertEquals(1, closed)
        rule.runOnIdle { session.add(change()) }
        rule.onNodeWithContentDescription("واگرد").performClick()
        assertFalse(session.hasChanges)
        rule.runOnIdle { session.add(change()) }
        assertTrue(session.hasChanges)
        rule.onNodeWithText("لغو تغییرات").performClick()
        assertEquals(1, discarded)
        assertFalse(session.hasChanges)
    }
}
