package com.mid.varagh.feature.reader

import android.content.ComponentCallbacks2
import android.content.res.Configuration
import android.view.WindowManager
import android.widget.Toast
import androidx.activity.compose.BackHandler
import androidx.activity.compose.LocalActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Slider
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.reading.ReadingPalette
import com.mid.varagh.core.designsystem.reading.warmFilter
import com.mid.varagh.core.designsystem.theme.VaraghDimens
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.Bookmark
import com.mid.varagh.core.model.PageAnnotation
import com.mid.varagh.core.model.ReadingMode
import com.mid.varagh.core.model.UserPreferences
import com.mid.varagh.feature.reader.annotations.AnnotateEntryButton
import com.mid.varagh.feature.reader.annotations.AnnotationSession
import com.mid.varagh.feature.reader.annotations.AnnotationToolbar
import com.mid.varagh.feature.reader.annotations.NoteEditorDialog
import com.mid.varagh.feature.reader.annotations.NoteRequest
import com.mid.varagh.feature.reader.annotations.OpenDocumentForWrite
import com.mid.varagh.feature.reader.annotations.UnsavedChangesDialog
import com.mid.varagh.feature.reader.annotations.WriteAccessDialog
import com.mid.varagh.core.pdf.PdfDocument
import java.util.UUID
import com.mid.varagh.core.designsystem.R as DesignR

@Composable
internal fun ReaderScreenRoute(
    onBack: () -> Unit,
    viewModel: ReaderViewModel = hiltViewModel(),
    highlights: (@Composable (String, Int, String, PageAnnotation?, Int, () -> Unit) -> Unit)? = null,
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val preferences by viewModel.preferences.collectAsStateWithLifecycle()
    val document by viewModel.document.collectAsStateWithLifecycle()

    LifecycleResumeEffect(viewModel) {
        viewModel.onResume()
        onPauseOrDispose { viewModel.onPause() }
    }
    val context = LocalContext.current
    DisposableEffect(viewModel) {
        val callbacks = object : ComponentCallbacks2 {
            override fun onTrimMemory(level: Int) = viewModel.onTrimMemory(level)
            override fun onConfigurationChanged(newConfig: Configuration) = Unit

            @Deprecated("Deprecated in Java")
            override fun onLowMemory() = viewModel.onTrimMemory(ComponentCallbacks2.TRIM_MEMORY_COMPLETE)
        }
        context.registerComponentCallbacks(callbacks)
        onDispose { context.unregisterComponentCallbacks(callbacks) }
    }
    SecureWindow(state.isProtected)
    val writeAccessPicker = rememberLauncherForActivityResult(OpenDocumentForWrite()) { uri ->
        if (uri != null) viewModel.onWriteAccessPicked(uri.toString()) else viewModel.annotations.needsWriteAccess = false
    }
    val relinkPicker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        uri?.let { viewModel.relink(it.toString()) }
    }

    var finishPromptDismissed by rememberSaveable(viewModel.bookId) { mutableStateOf(false) }
    if (!finishPromptDismissed && !state.finished && document != null &&
        state.load == ReaderLoadState.Ready && state.pageCount > 0 && state.currentPage == state.pageCount - 1
    ) {
        androidx.compose.material3.AlertDialog(
            onDismissRequest = { if (!state.finishing) finishPromptDismissed = true },
            title = { Text(stringResource(R.string.reader_finish_title)) },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text(stringResource(R.string.reader_finish_message))
                    state.finishError?.let {
                        Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error)
                    }
                }
            },
            confirmButton = {
                androidx.compose.material3.TextButton(onClick = viewModel::finishBook, enabled = !state.finishing) {
                    Text(stringResource(R.string.reader_finish_confirm))
                }
            },
            dismissButton = {
                androidx.compose.material3.TextButton(onClick = { finishPromptDismissed = true }, enabled = !state.finishing) {
                    Text(stringResource(R.string.reader_finish_later))
                }
            },
        )
    }

    var discussionId by rememberSaveable(viewModel.bookId) { mutableStateOf<String?>(null) }
    var showPublicHighlights by rememberSaveable(viewModel.bookId) { mutableStateOf(false) }
    val numberedHighlights = viewModel.annotations.numberedHighlights + viewModel.annotations.publicMarks
    val discussionIndex = numberedHighlights.indexOfFirst { it.id == discussionId }
    val canDiscuss = highlights != null && state.isProtected && state.remoteId != null
    LaunchedEffect(showPublicHighlights, state.remoteId, state.currentPage, state.editionHash, canDiscuss) {
        viewModel.annotations.publicMarks = emptyList()
        val id = state.remoteId
        if (!showPublicHighlights || !canDiscuss || id == null) return@LaunchedEffect
        try {
            viewModel.annotations.publicMarks = viewModel.loadPublicHighlights(id, state.currentPage, state.editionHash)
            if (viewModel.annotations.publicMarks.isEmpty()) {
                Toast.makeText(context, R.string.reader_no_public_highlights, Toast.LENGTH_SHORT).show()
            }
        } catch (error: kotlinx.coroutines.CancellationException) {
            throw error
        } catch (error: Exception) {
            showPublicHighlights = false
            Toast.makeText(context, errorMessageRes(error), Toast.LENGTH_SHORT).show()
        }
    }
    Box(Modifier.fillMaxSize()) {
        ReaderScreen(
            state = state,
            preferences = preferences,
            document = document,
            onBack = onBack,
            onRetry = viewModel::retry,
            onLocateFile = { relinkPicker.launch(arrayOf("application/pdf")) },
            onPageChanged = viewModel::onPageChanged,
            onToggleBookmark = viewModel::onToggleBookmark,
            onSaveNote = viewModel::onAddBookmarkNote,
            onEditBookmark = viewModel::onEditBookmark,
            onDeleteBookmark = viewModel::onDeleteBookmark,
            onPreferencesChange = viewModel::updatePreferences,
            annotations = viewModel.annotations,
            onSaveAnnotations = viewModel::onSaveAnnotations,
            onShowPublicHighlights = if (canDiscuss) { { showPublicHighlights = !showPublicHighlights } } else null,
            showPublicHighlights = showPublicHighlights,
            onHighlightTap = if (canDiscuss) { mark -> discussionId = mark.id } else null,
            onPickFileForWriteAccess = { writeAccessPicker.launch(null) },
        )
        if (highlights != null && canDiscuss && state.load == ReaderLoadState.Ready) {
            val mark = numberedHighlights.getOrNull(discussionIndex)
            val page = mark?.page
            val id = state.remoteId
            if (page != null && id != null) {
                highlights(id, page, state.editionHash, mark, discussionIndex + 1) {
                    discussionId = null
                }
            }
        }
    }
}

@Composable
internal fun ReaderScreen(
    state: ReaderUiState,
    preferences: UserPreferences,
    document: PdfDocument?,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onLocateFile: () -> Unit,
    onPageChanged: (Int) -> Unit,
    onToggleBookmark: () -> Unit,
    onSaveNote: (String) -> Unit,
    onEditBookmark: (Bookmark, String) -> Unit,
    onDeleteBookmark: (Bookmark) -> Unit,
    onPreferencesChange: ((UserPreferences) -> UserPreferences) -> Unit,
    annotations: AnnotationSession? = null,
    onSaveAnnotations: () -> Unit = {},
    onHighlightTap: ((PageAnnotation) -> Unit)? = null,
    onShowPublicHighlights: (() -> Unit)? = null,
    showPublicHighlights: Boolean = false,
    onPickFileForWriteAccess: () -> Unit = {},
) {
    when (val load = state.load) {
        ReaderLoadState.Loading -> Scaffold(topBar = { ReaderPlainTopBar(state.title, onBack) }) { padding ->
            VaraghLoading(Modifier.padding(padding))
        }
        is ReaderLoadState.Failed -> Scaffold(topBar = { ReaderPlainTopBar(state.title, onBack) }) { padding ->
            val fileProblem = load.error is VaraghException.FileUnavailable || load.error is VaraghException.DifferentFile
            VaraghEmptyState(
                icon = VaraghIcons.Error,
                title = stringResource(R.string.reader_cannot_open),
                message = stringResource(errorMessageRes(load.error)),
                actionLabel = stringResource(if (fileProblem) R.string.reader_locate_file else DesignR.string.common_retry),
                actionIcon = if (fileProblem) VaraghIcons.Import else null,
                onAction = if (fileProblem) onLocateFile else onRetry,
                modifier = Modifier
                    .padding(padding)
                    .testTag("reader_error"),
            )
        }
        ReaderLoadState.Ready -> if (document != null) {
            ReadyReader(
                state = state,
                preferences = preferences,
                document = document,
                onBack = onBack,
                onPageChanged = onPageChanged,
                onToggleBookmark = onToggleBookmark,
                onSaveNote = onSaveNote,
                onEditBookmark = onEditBookmark,
                onDeleteBookmark = onDeleteBookmark,
                onPreferencesChange = onPreferencesChange,
                annotations = annotations,
                onSaveAnnotations = onSaveAnnotations,
                onPickFileForWriteAccess = onPickFileForWriteAccess,
                onShowPublicHighlights = onShowPublicHighlights,
                showPublicHighlights = showPublicHighlights,
                onHighlightTap = onHighlightTap,
            )
        }
    }
}

@Composable
private fun ReaderPlainTopBar(title: String, onBack: () -> Unit) {
    VaraghTopAppBar(
        title = title,
        centered = false,
        onBack = onBack,
        backContentDescription = stringResource(DesignR.string.common_back),
    )
}

@Composable
private fun ReadyReader(
    state: ReaderUiState,
    preferences: UserPreferences,
    document: PdfDocument,
    onBack: () -> Unit,
    onPageChanged: (Int) -> Unit,
    onToggleBookmark: () -> Unit,
    onSaveNote: (String) -> Unit,
    onEditBookmark: (Bookmark, String) -> Unit,
    onDeleteBookmark: (Bookmark) -> Unit,
    onPreferencesChange: ((UserPreferences) -> UserPreferences) -> Unit,
    annotations: AnnotationSession?,
    onSaveAnnotations: () -> Unit,
    onPickFileForWriteAccess: () -> Unit,
    onHighlightTap: ((PageAnnotation) -> Unit)?,
    onShowPublicHighlights: (() -> Unit)?,
    showPublicHighlights: Boolean,
) {
    var highlightToDelete by remember { mutableStateOf<PageAnnotation?>(null) }
    var controlsVisible by rememberSaveable { mutableStateOf(true) }
    var showSettings by rememberSaveable { mutableStateOf(false) }
    var showBookmarks by rememberSaveable { mutableStateOf(false) }
    var showGoTo by rememberSaveable { mutableStateOf(false) }
    var noteFor by remember { mutableStateOf<NoteTarget?>(null) }
    var jump by remember { mutableStateOf<JumpRequest?>(null) }
    var noteRequest by remember { mutableStateOf<NoteRequest?>(null) }
    var showUnsaved by remember { mutableStateOf(false) }
    var leaveAfterSave by remember { mutableStateOf(false) }
    var closeToolsOnly by remember { mutableStateOf(false) }
    val context = LocalContext.current
    val guardedBack = {
        if (annotations?.hasChanges == true) {
            closeToolsOnly = false
            showUnsaved = true
        } else onBack()
    }
    BackHandler(enabled = annotations?.hasChanges == true, onBack = guardedBack)
    if (annotations != null) {
        LaunchedEffect(annotations.saveCount) {
            if (annotations.saveCount > 0) {
                Toast.makeText(
                    context,
                    if (annotations.lastSavedToFile) R.string.annotation_saved_file else R.string.annotation_saved_app,
                    Toast.LENGTH_SHORT,
                ).show()
                if (leaveAfterSave) onBack()
                else if (closeToolsOnly) {
                    annotations.active = false
                    closeToolsOnly = false
                }
            }
        }
        LaunchedEffect(annotations.error) {
            annotations.error?.let {
                leaveAfterSave = false
                Toast.makeText(context, errorMessageRes(it), Toast.LENGTH_LONG).show()
                annotations.error = null
            }
        }
    }
    val palette = ReadingPalette.forTheme(preferences.readingTheme, preferences.customReadingColors)
    // Switching layout mid-book continues from the current page, not from where the book was opened.
    val startPage = remember(preferences.readingMode) { state.currentPage }

    KeepScreenOn(preferences.keepScreenOn)
    WindowBrightness(preferences.readerBrightness)
    ImmersiveMode(immersive = !controlsVisible)

    Box(
        Modifier
            .fillMaxSize()
            .warmFilter(preferences.warmFilter),
    ) {
        when (preferences.readingMode) {
            ReadingMode.VERTICAL_SCROLL -> VerticalReader(
                document = document,
                state = state,
                startPage = startPage,
                palette = palette,
                jumpRequest = jump,
                onJumpHandled = { jump = null },
                onPageChanged = onPageChanged,
                onTap = { controlsVisible = !controlsVisible },
                annotations = annotations,
                onNote = { noteRequest = it },
                onHighlightLongPress = if (state.isProtected) { { highlightToDelete = it } } else null,
                onHighlightTap = onHighlightTap,
            )
            ReadingMode.HORIZONTAL_PAGED -> PagedReader(
                document = document,
                state = state,
                startPage = startPage,
                palette = palette,
                rightToLeft = preferences.rightToLeftPaging,
                jumpRequest = jump,
                onJumpHandled = { jump = null },
                onPageChanged = onPageChanged,
                onTap = { controlsVisible = !controlsVisible },
                annotations = annotations,
                onNote = { noteRequest = it },
                onHighlightLongPress = if (state.isProtected) { { highlightToDelete = it } } else null,
                onHighlightTap = onHighlightTap,
            )
        }

        AnimatedVisibility(
            visible = controlsVisible,
            enter = fadeIn() + slideInVertically { -it },
            exit = fadeOut() + slideOutVertically { -it },
            modifier = Modifier.align(Alignment.TopCenter),
        ) {
            ReaderTopControls(
                title = state.title,
                bookmarked = state.currentBookmark != null,
                onBack = guardedBack,
                onToggleBookmark = onToggleBookmark,
                onEditNote = { noteFor = NoteTarget.Current(state.currentBookmark?.note.orEmpty()) },
                onShowBookmarks = { showBookmarks = true },
                onShowSettings = { showSettings = true },
            )
        }
        AnimatedVisibility(
            visible = controlsVisible,
            enter = fadeIn() + slideInVertically { it },
            exit = fadeOut() + slideOutVertically { it },
            modifier = Modifier.align(Alignment.BottomCenter),
        ) {
            ReaderBottomControls(
                currentPage = state.currentPage,
                pageCount = state.pageCount,
                onSeek = { page ->
                    onPageChanged(page)
                    jump = JumpRequest(page)
                },
                onGoToPage = { showGoTo = true },
            )
        }
        if (onShowPublicHighlights != null) {
            AnimatedVisibility(
                visible = controlsVisible && annotations?.active != true,
                enter = fadeIn(),
                exit = fadeOut(),
                modifier = Modifier.align(Alignment.BottomStart).navigationBarsPadding()
                    .padding(start = VaraghSpacing.Large, bottom = ANNOTATE_BUTTON_BOTTOM),
            ) {
                androidx.compose.material3.FilledTonalButton(onClick = onShowPublicHighlights) {
                    Text(stringResource(if (showPublicHighlights) R.string.reader_hide_public_highlights else R.string.reader_public_highlights))
                }
            }
        }
        if (annotations != null) {
            if (annotations.active) {
                AnnotationToolbar(
                    session = annotations,
                    onSave = onSaveAnnotations,
                    onDiscard = { annotations.discard() },
                    onClose = {
                        if (annotations.hasChanges) {
                            closeToolsOnly = true
                            showUnsaved = true
                        } else annotations.active = false
                    },
                    modifier = Modifier.align(Alignment.BottomCenter),
                )
            } else {
                AnimatedVisibility(
                    visible = controlsVisible,
                    enter = fadeIn(),
                    exit = fadeOut(),
                    modifier = Modifier
                        .align(Alignment.BottomEnd)
                        .navigationBarsPadding()
                        .padding(end = VaraghSpacing.Large, bottom = ANNOTATE_BUTTON_BOTTOM),
                ) {
                    AnnotateEntryButton(onClick = { annotations.active = true })
                }
            }
        }
    }

    if (annotations != null) {
        noteRequest?.let { request ->
            val existing = request.existing
            NoteEditorDialog(
                initial = existing?.text.orEmpty(),
                editable = annotations.active,
                canDelete = annotations.active && existing != null,
                onSave = { text ->
                    if (existing != null) annotations.erase(existing)
                    val at = request.position ?: existing?.point
                    if (at != null && text.isNotBlank()) {
                        annotations.add(
                            PageAnnotation(
                                id = UUID.randomUUID().toString(),
                                page = existing?.page ?: state.currentPage,
                                kind = AnnotationKind.NOTE,
                                color = existing?.color ?: annotations.color,
                                point = at,
                                text = text,
                                createdAt = System.currentTimeMillis(),
                            ),
                        )
                    }
                    noteRequest = null
                },
                onDelete = {
                    existing?.let(annotations::erase)
                    noteRequest = null
                },
                onDismiss = { noteRequest = null },
            )
        }
        if (showUnsaved) {
            UnsavedChangesDialog(
                onSave = {
                    showUnsaved = false
                    leaveAfterSave = !closeToolsOnly
                    onSaveAnnotations()
                },
                onDiscard = {
                    showUnsaved = false
                    annotations.discard()
                    annotations.active = false
                    if (!closeToolsOnly) onBack()
                },
                onKeepEditing = { showUnsaved = false; closeToolsOnly = false },
            )
        }
        if (annotations.needsWriteAccess) {
            WriteAccessDialog(onAllow = onPickFileForWriteAccess, onDismiss = { annotations.needsWriteAccess = false; leaveAfterSave = false })
        }
    }

    highlightToDelete?.let { mark ->
        HighlightActionsSheet(
            onDismiss = { highlightToDelete = null },
            onDelete = {
                highlightToDelete = null
                annotations?.erase(mark)
                onSaveAnnotations()
            },
        )
    }

    if (showSettings) {
        ReaderSettingsSheet(preferences = preferences, onChange = onPreferencesChange, onDismiss = { showSettings = false })
    }
    if (showBookmarks) {
        BookmarksSheet(
            bookmarks = state.bookmarks,
            onOpen = {
                showBookmarks = false
                jump = JumpRequest(it.page)
            },
            onEdit = { noteFor = NoteTarget.Existing(it) },
            onDelete = onDeleteBookmark,
            onDismiss = { showBookmarks = false },
        )
    }
    if (showGoTo) {
        GoToPageDialog(
            pageCount = state.pageCount,
            onGo = {
                showGoTo = false
                jump = JumpRequest(it)
            },
            onDismiss = { showGoTo = false },
        )
    }
    noteFor?.let { target ->
        NoteDialog(
            initial = when (target) {
                is NoteTarget.Current -> target.note
                is NoteTarget.Existing -> target.bookmark.note.orEmpty()
            },
            onSave = { note ->
                when (target) {
                    is NoteTarget.Current -> onSaveNote(note)
                    is NoteTarget.Existing -> onEditBookmark(target.bookmark, note)
                }
                noteFor = null
            },
            onDismiss = { noteFor = null },
        )
    }
}

private sealed interface NoteTarget {
    data class Current(val note: String) : NoteTarget
    data class Existing(val bookmark: Bookmark) : NoteTarget
}

@Composable
private fun ReaderTopControls(
    title: String,
    bookmarked: Boolean,
    onBack: () -> Unit,
    onToggleBookmark: () -> Unit,
    onEditNote: () -> Unit,
    onShowBookmarks: () -> Unit,
    onShowSettings: () -> Unit,
) {
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = CONTROLS_ALPHA),
        shadowElevation = VaraghDimens.BarElevation,
        modifier = Modifier.fillMaxWidth(),
    ) {
        Row(
            Modifier
                .statusBarsPadding()
                .padding(horizontal = VaraghSpacing.XSmall),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            IconButton(onClick = onBack) {
                Icon(VaraghIcons.Back, contentDescription = stringResource(DesignR.string.common_back))
            }
            Text(
                title,
                style = MaterialTheme.typography.titleMedium,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.weight(1f),
            )
            val bookmarkLabel = stringResource(if (bookmarked) R.string.reader_remove_bookmark else R.string.reader_add_bookmark)
            IconButton(onClick = onToggleBookmark, modifier = Modifier.testTag("bookmark_toggle")) {
                Icon(
                    if (bookmarked) VaraghIcons.Bookmark else VaraghIcons.BookmarkBorder,
                    contentDescription = bookmarkLabel,
                    tint = if (bookmarked) MaterialTheme.colorScheme.tertiary else MaterialTheme.colorScheme.onSurface,
                )
            }
            IconButton(onClick = onEditNote) {
                Icon(VaraghIcons.Edit, contentDescription = stringResource(R.string.reader_bookmark_note))
            }
            IconButton(onClick = onShowBookmarks) {
                Icon(VaraghIcons.Bookmarks, contentDescription = stringResource(R.string.reader_bookmarks))
            }
            IconButton(onClick = onShowSettings, modifier = Modifier.testTag("reader_settings_button")) {
                Icon(VaraghIcons.Tune, contentDescription = stringResource(R.string.reader_settings))
            }
        }
    }
}

@Composable
private fun ReaderBottomControls(
    currentPage: Int,
    pageCount: Int,
    onSeek: (Int) -> Unit,
    onGoToPage: () -> Unit,
) {
    val locale = currentLocale()
    var dragging by remember { mutableStateOf(false) }
    var sliderValue by remember { mutableFloatStateOf(currentPage.toFloat()) }
    if (!dragging) sliderValue = currentPage.toFloat()
    val shownPage = sliderValue.toInt() + 1
    val pageLabel = stringResource(
        R.string.reader_page_of,
        formatNumber(shownPage.toLong(), locale),
        formatNumber(pageCount.toLong(), locale),
    )
    val sliderLabel = stringResource(R.string.reader_page_slider)
    Surface(
        color = MaterialTheme.colorScheme.surface.copy(alpha = CONTROLS_ALPHA),
        shadowElevation = VaraghDimens.BarElevation,
        modifier = Modifier.fillMaxWidth(),
    ) {
        Column(
            Modifier
                .navigationBarsPadding()
                .padding(horizontal = VaraghSpacing.ScreenGutter, vertical = VaraghSpacing.Small),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
        ) {
            Text(
                text = pageLabel,
                style = MaterialTheme.typography.labelLarge,
                modifier = Modifier
                    .clickable(onClickLabel = stringResource(R.string.reader_go_to_page), onClick = onGoToPage)
                    .padding(vertical = VaraghSpacing.XSmall)
                    .testTag("page_label"),
            )
            if (pageCount > 1) {
                Slider(
                    value = sliderValue,
                    onValueChange = {
                        dragging = true
                        sliderValue = it
                    },
                    onValueChangeFinished = {
                        dragging = false
                        onSeek(sliderValue.toInt())
                    },
                    valueRange = 0f..(pageCount - 1).toFloat(),
                    modifier = Modifier
                        .fillMaxWidth()
                        .semantics {
                            contentDescription = sliderLabel
                            stateDescription = pageLabel
                        },
                )
            }
        }
    }
}

/**
 * FLAG_SECURE for books downloaded from the store: the system blocks screenshots and screen
 * recording and hides the page in the recent-apps preview. The flag is removed when the reader
 * closes, so personal books and the rest of the app are not affected.
 */
@Composable
private fun SecureWindow(secure: Boolean) {
    val window = LocalActivity.current?.window ?: return
    DisposableEffect(window, secure) {
        if (secure) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        onDispose { if (secure) window.clearFlags(WindowManager.LayoutParams.FLAG_SECURE) }
    }
}

@Composable
private fun KeepScreenOn(enabled: Boolean) {
    val view = LocalView.current
    DisposableEffect(view, enabled) {
        view.keepScreenOn = enabled
        onDispose { view.keepScreenOn = false }
    }
}

/** In-app brightness, independent of the system setting; null = follow the system. */
@Composable
private fun WindowBrightness(brightness: Float?) {
    val window = LocalActivity.current?.window ?: return
    DisposableEffect(window, brightness) {
        window.attributes = window.attributes.apply {
            screenBrightness = brightness ?: WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE
        }
        onDispose {
            window.attributes = window.attributes.apply {
                screenBrightness = WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE
            }
        }
    }
}

@Composable
private fun ImmersiveMode(immersive: Boolean) {
    val window = LocalActivity.current?.window ?: return
    val view = LocalView.current
    DisposableEffect(window, immersive) {
        val controller = WindowCompat.getInsetsController(window, view)
        controller.systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
        if (immersive) controller.hide(WindowInsetsCompat.Type.systemBars()) else controller.show(WindowInsetsCompat.Type.systemBars())
        onDispose { controller.show(WindowInsetsCompat.Type.systemBars()) }
    }
}

private const val CONTROLS_ALPHA = 0.96f

/** Keeps the annotate button above the page slider. */
private val ANNOTATE_BUTTON_BOTTOM = 110.dp
