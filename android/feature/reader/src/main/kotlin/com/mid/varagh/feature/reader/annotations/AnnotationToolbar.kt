package com.mid.varagh.feature.reader.annotations

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Popup
import androidx.compose.ui.window.PopupProperties
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghTextField
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghDimens
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationTool
import com.mid.varagh.feature.reader.R

/** 5 tools + colour + undo + close = 316dp: fits a 360dp-wide phone with the bar's padding. */
private val TOOL_SIZE = 40.dp
private val COLOR_SLOT = 36.dp

private val TOOLS = listOf(
    AnnotationTool.HIGHLIGHT to (VaraghIcons.ToolHighlight to R.string.annotation_tool_highlight),
    AnnotationTool.UNDERLINE to (VaraghIcons.ToolUnderline to R.string.annotation_tool_underline),
    AnnotationTool.PEN to (VaraghIcons.ToolPen to R.string.annotation_tool_pen),
    AnnotationTool.NOTE to (VaraghIcons.ToolNote to R.string.annotation_tool_note),
    AnnotationTool.ERASER to (VaraghIcons.ToolEraser to R.string.annotation_tool_eraser),
)

/** The small button that opens annotate mode. Visible only with the reader's other controls. */
@Composable
internal fun AnnotateEntryButton(onClick: () -> Unit, modifier: Modifier = Modifier) {
    Surface(
        shape = CircleShape,
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.96f),
        shadowElevation = VaraghDimens.BarElevation,
        modifier = modifier,
    ) {
        IconButton(onClick = onClick, modifier = Modifier.testTag("annotate_open")) {
            Icon(VaraghIcons.ToolHighlight, contentDescription = stringResource(R.string.annotation_open))
        }
    }
}

/**
 * Tool row with colour, undo and close; a Save / Discard row appears only while there is something
 * to save, so the bar stays as small as it can be.
 */
@Composable
internal fun AnnotationToolbar(
    session: AnnotationSession,
    onSave: () -> Unit,
    onDiscard: () -> Unit,
    onClose: () -> Unit,
    modifier: Modifier = Modifier,
) {
    var showColors by remember { mutableStateOf(false) }
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.97f),
        shape = MaterialTheme.shapes.large,
        shadowElevation = VaraghDimens.BarElevation,
        modifier = modifier
            .navigationBarsPadding()
            .padding(horizontal = VaraghSpacing.Medium, vertical = VaraghSpacing.Small)
            .testTag("annotation_toolbar"),
    ) {
        Column(Modifier.padding(VaraghSpacing.Small), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            if (session.hasChanges) {
                Row(
                    Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    TextButton(onClick = onDiscard, enabled = !session.saving) { Text(stringResource(R.string.annotation_discard)) }
                    VaraghPrimaryButton(
                        text = stringResource(if (session.saving) R.string.annotation_saving else R.string.annotation_save),
                        onClick = onSave,
                        enabled = !session.saving,
                        modifier = Modifier
                            .weight(1f)
                            .testTag("annotation_save"),
                    )
                }
            }
            Row(
                Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween,
                verticalAlignment = Alignment.CenterVertically,
            ) {
                TOOLS.forEach { (tool, visual) ->
                    ToolButton(visual.first, stringResource(visual.second), selected = session.tool == tool) { session.tool = tool }
                }
                Box {
                    ColorDot(session.color, onClick = { showColors = !showColors })
                    if (showColors) {
                        ColorPopup(onPick = { session.color = it; showColors = false }, onDismiss = { showColors = false })
                    }
                }
                IconButton(onClick = { session.undo() }, enabled = session.hasChanges && !session.saving, modifier = Modifier.size(TOOL_SIZE)) {
                    Icon(VaraghIcons.Undo, contentDescription = stringResource(R.string.annotation_undo))
                }
                IconButton(onClick = onClose, modifier = Modifier.size(TOOL_SIZE).testTag("annotation_close")) {
                    Icon(VaraghIcons.Close, contentDescription = stringResource(R.string.annotation_close))
                }
            }
        }
    }
}

@Composable
private fun ToolButton(icon: ImageVector, label: String, selected: Boolean, onClick: () -> Unit) {
    IconButton(
        onClick = onClick,
        modifier = Modifier.size(TOOL_SIZE),
        colors = IconButtonDefaults.iconButtonColors(
            containerColor = if (selected) MaterialTheme.colorScheme.primary else Color.Transparent,
            contentColor = if (selected) MaterialTheme.colorScheme.onPrimary else MaterialTheme.colorScheme.onSurface,
        ),
    ) {
        Icon(icon, contentDescription = label)
    }
}

@Composable
private fun ColorDot(color: AnnotationColor, onClick: () -> Unit) {
    val label = stringResource(R.string.annotation_color)
    Box(
        Modifier
            .size(COLOR_SLOT)
            .semantics { contentDescription = label }
            .clickable(onClickLabel = label, onClick = onClick),
        contentAlignment = Alignment.Center,
    ) {
        Box(
            Modifier
                .size(24.dp)
                .clip(CircleShape)
                .background(Color(color.argb))
                .border(BorderStroke(1.5.dp, MaterialTheme.colorScheme.outline), CircleShape),
        )
    }
}

@Composable
private fun ColorPopup(onPick: (AnnotationColor) -> Unit, onDismiss: () -> Unit) {
    Popup(onDismissRequest = onDismiss, alignment = Alignment.TopCenter, offset = androidx.compose.ui.unit.IntOffset(0, -170), properties = PopupProperties(focusable = true)) {
        Surface(shape = MaterialTheme.shapes.large, shadowElevation = 6.dp, color = MaterialTheme.colorScheme.surface) {
            Row(Modifier.padding(VaraghSpacing.Small), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                AnnotationColor.entries.forEach { color ->
                    Box(
                        Modifier
                            .size(36.dp)
                            .clip(CircleShape)
                            .background(Color(color.argb))
                            .border(BorderStroke(1.5.dp, MaterialTheme.colorScheme.outline), CircleShape)
                            .clickable { onPick(color) }
                            .testTag("annotation_color_${color.name.lowercase()}"),
                    )
                }
            }
        }
    }
}

/** Create a note (existing == null) or read, edit and delete one. */
@Composable
internal fun NoteEditorDialog(
    initial: String,
    editable: Boolean,
    canDelete: Boolean,
    onSave: (String) -> Unit,
    onDelete: () -> Unit,
    onDismiss: () -> Unit,
) {
    var text by rememberSaveable { mutableStateOf(initial) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.annotation_note_title)) },
        text = {
            if (editable) {
                VaraghTextField(value = text, onValueChange = { text = it.take(MAX_NOTE_LENGTH) }, label = stringResource(R.string.annotation_note_label), singleLine = false, minLines = 3)
            } else {
                Text(initial, style = MaterialTheme.typography.bodyLarge)
            }
        },
        confirmButton = {
            if (editable) {
                TextButton(onClick = { onSave(text.trim()) }, enabled = text.isNotBlank()) { Text(stringResource(R.string.annotation_note_ok)) }
            } else {
                TextButton(onClick = onDismiss) { Text(stringResource(R.string.annotation_note_ok)) }
            }
        },
        dismissButton = {
            Row {
                if (canDelete) TextButton(onClick = onDelete) { Text(stringResource(R.string.annotation_note_delete)) }
                if (editable) TextButton(onClick = onDismiss) { Text(stringResource(R.string.annotation_cancel)) }
            }
        },
    )
}

/** Shown when the reader leaves with unsaved annotation changes. */
@Composable
internal fun UnsavedChangesDialog(onSave: () -> Unit, onDiscard: () -> Unit, onKeepEditing: () -> Unit) {
    AlertDialog(
        onDismissRequest = onKeepEditing,
        title = { Text(stringResource(R.string.annotation_unsaved_title)) },
        text = { Text(stringResource(R.string.annotation_unsaved_message)) },
        confirmButton = { TextButton(onClick = onSave) { Text(stringResource(R.string.annotation_save)) } },
        dismissButton = {
            Row {
                TextButton(onClick = onDiscard) { Text(stringResource(R.string.annotation_discard)) }
                TextButton(onClick = onKeepEditing) { Text(stringResource(R.string.annotation_keep_editing)) }
            }
        },
    )
}

/** Explains the one-time permission needed before a personal book's file can be rewritten. */
@Composable
internal fun WriteAccessDialog(onAllow: () -> Unit, onDismiss: () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.annotation_access_title)) },
        text = { Text(stringResource(R.string.annotation_access_message)) },
        confirmButton = { TextButton(onClick = onAllow) { Text(stringResource(R.string.annotation_access_allow)) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.annotation_cancel)) } },
    )
}

private const val MAX_NOTE_LENGTH = 1000
