package com.mid.varagh.feature.voices.studio

import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.imePadding
import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.content.ContextCompat
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.GoldColors
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.VoiceAccess
import com.mid.varagh.core.pdf.PdfDocument
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.SoundWave
import com.mid.varagh.feature.voices.TextDialog
import com.mid.varagh.feature.voices.VoiceColors
import com.mid.varagh.feature.voices.VoiceCover
import com.mid.varagh.feature.voices.VoiceRow
import com.mid.varagh.feature.voices.VoicesEvents
import com.mid.varagh.feature.voices.clock
import com.mid.varagh.feature.voices.durationText
import com.mid.varagh.core.designsystem.R as DesignR

// ---------------------------------------------------------------- my recordings

@Composable
internal fun StudioScreenRoute(
    onBack: () -> Unit,
    onNew: () -> Unit,
    onEdit: (String) -> Unit,
    onBusiness: () -> Unit,
    onSignIn: () -> Unit,
    viewModel: StudioViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    LifecycleResumeEffect(viewModel) {
        viewModel.refresh()
        onPauseOrDispose {}
    }
    Scaffold(
        topBar = { VaraghTopAppBar(title = stringResource(R.string.studio_title), onBack = onBack, backContentDescription = stringResource(DesignR.string.common_back)) },
        snackbarHost = { SnackbarHost(snackbar) },
        floatingActionButton = {
            if (state.businessEnabled != false) ExtendedFloatingActionButton(onClick = onNew, containerColor = MaterialTheme.colorScheme.primary, contentColor = MaterialTheme.colorScheme.onPrimary,
                icon = { Icon(VaraghIcons.Mic, contentDescription = null) }, text = { Text(stringResource(R.string.studio_new)) }, modifier = Modifier.testTag("studio_new"))
        },
    ) { padding ->
        when {
            state.loading -> VaraghLoading(Modifier.padding(padding))
            state.businessEnabled == false -> Column(Modifier.fillMaxSize().padding(padding), verticalArrangement = Arrangement.Center) {
                com.mid.varagh.feature.voices.business.BusinessGate(onBusiness)
            }
            state.works.isEmpty() -> Column(
                Modifier.fillMaxSize().padding(padding).padding(VaraghSpacing.ScreenGutter),
                horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center,
            ) {
                Box(Modifier.size(96.dp).clip(CircleShape).background(MaterialTheme.colorScheme.primary), contentAlignment = Alignment.Center) {
                    Icon(VaraghIcons.Mic, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimary, modifier = Modifier.size(48.dp))
                }
                Spacer(Modifier.height(VaraghSpacing.Large))
                Text(stringResource(R.string.studio_empty_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                Text(stringResource(R.string.studio_empty_body), style = MaterialTheme.typography.bodyMedium, textAlign = TextAlign.Center, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            else -> LazyColumn(Modifier.padding(padding), contentPadding = PaddingValues(bottom = 96.dp)) {
                items(state.works, key = { it.id }) { w ->
                    VoiceRow(w, onEdit, trailing = { StatusBadge(w.status) })
                }
            }
        }
    }
}

/** Draft, published, hidden or removed: where one of the creator's recordings stands. */
@Composable
internal fun StatusBadge(status: String?) {
    val (text, color) = when (status) {
        "PUBLISHED" -> R.string.studio_status_published to VoiceColors.Mint
        "HIDDEN" -> R.string.studio_status_hidden to VoiceColors.Amber
        "REMOVED" -> R.string.studio_status_removed to MaterialTheme.colorScheme.error
        else -> R.string.studio_status_draft to MaterialTheme.colorScheme.onSurfaceVariant
    }
    Text(stringResource(text), style = MaterialTheme.typography.labelSmall, color = color, fontWeight = FontWeight.Bold,
        modifier = Modifier.clip(RoundedCornerShape(50)).border(1.dp, color, RoundedCornerShape(50)).padding(horizontal = 8.dp, vertical = 2.dp))
}

// ---------------------------------------------------------------- one recording

@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun EditorScreenRoute(
    onBack: () -> Unit,
    onRecord: (workId: String, chapterNumber: Int) -> Unit,
    onListen: (String, String, String?, String?) -> Unit,
    onSignIn: () -> Unit,
    viewModel: EditorViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    LifecycleResumeEffect(viewModel) {
        viewModel.refresh() // back from the recorder: the new chapter
        onPauseOrDispose {}
    }
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri -> uri?.let(viewModel::setCover) }
    var rename by remember { mutableStateOf<Pair<String, String>?>(null) }
    var askDelete by remember { mutableStateOf(false) }
    val d = state.detail
    Scaffold(
        topBar = { VaraghTopAppBar(title = stringResource(if (d == null) R.string.studio_new else R.string.studio_edit), onBack = onBack, backContentDescription = stringResource(DesignR.string.common_back)) },
        snackbarHost = { SnackbarHost(snackbar) },
        bottomBar = {
            Row(Modifier.fillMaxWidth().background(MaterialTheme.colorScheme.surface).navigationBarsPadding().padding(VaraghSpacing.Medium), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                OutlinedButton(onClick = { viewModel.save() }, enabled = state.title.isNotBlank() && !state.saving, modifier = Modifier.weight(1f).height(52.dp).testTag("editor_save")) {
                    Text(stringResource(R.string.studio_save))
                }
                if (d?.summary?.status == "PUBLISHED") {
                    OutlinedButton(onClick = viewModel::unpublish, modifier = Modifier.weight(1f).height(52.dp)) { Text(stringResource(R.string.studio_unpublish)) }
                } else {
                    Button(onClick = viewModel::publish, enabled = state.canPublish && !state.saving, colors = ButtonDefaults.buttonColors(),
                        modifier = Modifier.weight(1f).height(52.dp).testTag("editor_publish")) { Text(stringResource(R.string.studio_publish), fontWeight = FontWeight.Bold) }
                }
            }
        },
    ) { padding ->
        if (state.loading) {
            VaraghLoading(Modifier.padding(padding))
            return@Scaffold
        }
        Column(
            Modifier.fillMaxSize().padding(padding).verticalScroll(rememberScrollState()).padding(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large),
        ) {
            // the cover
            Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large), verticalAlignment = Alignment.CenterVertically) {
                VoiceCover(d?.summary?.coverUrl, state.title.ifBlank { "…" }, d?.summary?.id ?: "new", Modifier.width(120.dp), corner = 22.dp)
                Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                    OutlinedButton(onClick = { picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) }, enabled = d != null) {
                        Icon(VaraghIcons.Image, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text(stringResource(R.string.studio_cover_pick))
                    }
                    OutlinedButton(onClick = { viewModel.setCover(null) }, enabled = d != null && state.title.isNotBlank()) {
                        Icon(VaraghIcons.Sparkle, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text(stringResource(R.string.studio_cover_auto))
                    }
                }
            }
            // details
            OutlinedTextField(state.title, { v -> viewModel.edit { it.copy(title = v.take(120)) } }, label = { Text(stringResource(R.string.studio_field_title)) },
                singleLine = true, modifier = Modifier.fillMaxWidth().testTag("editor_title"))
            OutlinedTextField(state.description, { v -> viewModel.edit { it.copy(description = v.take(4000)) } }, label = { Text(stringResource(R.string.studio_field_description)) },
                minLines = 3, modifier = Modifier.fillMaxWidth())
            Label(R.string.studio_field_category)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                state.categories.forEach { c ->
                    FilterChip(selected = state.category == c.slug, onClick = { viewModel.edit { it.copy(category = c.slug) } }, label = { Text("${c.emoji} ${c.name}") })
                }
            }
            Label(R.string.studio_field_language)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                listOf("fa" to "فارسی", "en" to "English", "ar" to "العربية", "ru" to "Русский").forEach { (code, name) ->
                    FilterChip(selected = state.language == code, onClick = { viewModel.edit { it.copy(language = code) } }, label = { Text(name) })
                }
            }
            Label(R.string.studio_field_access)
            AccessChoice(state.access) { a -> viewModel.edit { it.copy(access = a) } }

            // chapters
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(stringResource(R.string.studio_chapters), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
                d?.let { Text(durationText(it.summary.durationMs), style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.onSurfaceVariant) }
            }
            d?.chapters?.forEachIndexed { i, c ->
                Row(
                    Modifier.fillMaxWidth().clip(RoundedCornerShape(16.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f)).padding(start = 12.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(formatNumber((i + 1).toLong(), currentLocale()), fontWeight = FontWeight.Black, color = MaterialTheme.colorScheme.primary)
                    Column(Modifier.weight(1f).clickable { rename = c.id to c.title }.padding(12.dp)) {
                        Text(c.title, style = MaterialTheme.typography.titleSmall)
                        Text(durationText(c.durationMs), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    IconButton(onClick = { viewModel.moveChapter(i, -1) }, enabled = i > 0) { Icon(VaraghIcons.MoveUp, contentDescription = stringResource(R.string.studio_move_up)) }
                    IconButton(onClick = { viewModel.moveChapter(i, 1) }, enabled = i < d.chapters.lastIndex) { Icon(VaraghIcons.MoveDown, contentDescription = stringResource(R.string.studio_move_down)) }
                    IconButton(onClick = { viewModel.deleteChapter(c.id) }) { Icon(VaraghIcons.Delete, contentDescription = stringResource(R.string.studio_delete_chapter)) }
                }
            }
            Button(
                onClick = {
                    val next = (d?.chapters?.size ?: 0) + 1
                    val id = viewModel.id
                    if (id != null) onRecord(id, next) else viewModel.save { onRecord(it, next) }
                },
                enabled = state.title.isNotBlank(),
                modifier = Modifier.fillMaxWidth().height(56.dp).testTag("editor_record"),
            ) {
                Icon(VaraghIcons.Mic, contentDescription = null); Spacer(Modifier.width(8.dp))
                Text(stringResource(R.string.studio_record_chapter, formatNumber(((d?.chapters?.size ?: 0) + 1).toLong(), currentLocale())), fontWeight = FontWeight.Bold)
            }
            state.scriptBook?.let { title ->
                Text(
                    stringResource(R.string.studio_script_line, title, formatNumber(state.scriptPage + 1L, currentLocale())),
                    style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.fillMaxWidth().testTag("editor_script"),
                    textAlign = TextAlign.Center,
                )
            }
            if (d != null && d.chapters.isNotEmpty()) {
                TextButton(onClick = { onListen("voice:" + d.summary.id, d.summary.title, null, d.summary.coverUrl) }) {
                    Icon(VaraghIcons.Headphones, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text(stringResource(R.string.studio_listen_all))
                }
            }

            if (d != null) TextButton(onClick = { askDelete = true }) { Text(stringResource(R.string.studio_delete), color = MaterialTheme.colorScheme.error) }
            Spacer(Modifier.height(VaraghSpacing.Large))
        }
    }
    rename?.let { (id, title) ->
        TextDialog(stringResource(R.string.studio_rename_chapter), initial = title, onDismiss = { rename = null }) { viewModel.renameChapter(id, it); rename = null }
    }
    if (askDelete) AlertDialog(
        onDismissRequest = { askDelete = false },
        title = { Text(stringResource(R.string.studio_delete)) },
        text = { Text(stringResource(R.string.studio_delete_body)) },
        confirmButton = { TextButton(onClick = { askDelete = false; viewModel.delete(onBack) }) { Text(stringResource(R.string.studio_delete), color = MaterialTheme.colorScheme.error) } },
        dismissButton = { TextButton(onClick = { askDelete = false }) { Text(stringResource(R.string.voice_cancel)) } },
    )
}

@Composable
private fun Label(text: Int) = Text(stringResource(text), style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)

// ---------------------------------------------------------------- the recorder

@Composable
internal fun RecorderScreenRoute(onBack: () -> Unit, onSignIn: () -> Unit, viewModel: RecorderViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    VoicesEvents(viewModel.eventFlow, snackbar, onSignIn)
    LaunchedEffect(viewModel) { viewModel.savedFlow.collect { onBack() } }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted -> if (granted) viewModel.record() }
    val document by viewModel.pdfDocument.collectAsStateWithLifecycle()
    val library by viewModel.library.collectAsStateWithLifecycle()
    val pickPdf = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        uri?.let {
            runCatching { context.contentResolver.takePersistableUriPermission(it, Intent.FLAG_GRANT_READ_URI_PERMISSION) }
            viewModel.pickPdf(it.toString())
        }
    }
    val pickAudio = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri -> uri?.let { viewModel.importAudio(it.toString()) } }
    // the screen stays on while recording, and while a book is open to read from
    val view = LocalView.current
    DisposableEffect(state.phase, state.book) {
        view.keepScreenOn = state.phase == RecorderPhase.RECORDING || state.phase == RecorderPhase.PAUSED || state.book != null
        onDispose { view.keepScreenOn = false }
    }
    RecorderScreen(
        state = state, snackbar = snackbar, onBack = onBack,
        document = document, library = library, onPickBook = viewModel::pickBook, onNoBook = viewModel::dropBook, onPage = viewModel::onPage,
        onPickPdf = { pickPdf.launch(arrayOf("application/pdf")) },
        onPickAudio = { pickAudio.launch(arrayOf("audio/*")) },
        onRecord = {
            if (ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) viewModel.record()
            else permission.launch(Manifest.permission.RECORD_AUDIO)
        },
        onFinish = viewModel::finish, onPreview = viewModel::togglePreview, onAgain = viewModel::again, onSave = viewModel::save, onTitle = viewModel::onTitle,
    )
}

@Composable
internal fun RecorderScreen(
    state: RecorderUiState,
    snackbar: SnackbarHostState,
    onBack: () -> Unit,
    onRecord: () -> Unit,
    onFinish: () -> Unit,
    onPreview: () -> Unit,
    onAgain: () -> Unit,
    onSave: () -> Unit,
    onTitle: (String) -> Unit,
    document: PdfDocument? = null,
    library: List<BookWithProgress> = emptyList(),
    onPickBook: (Long) -> Unit = {},
    onNoBook: () -> Unit = {},
    onPage: (Int) -> Unit = {},
    onPickPdf: () -> Unit = {},
    onPickAudio: () -> Unit = {},
) {
    var choosingBook by rememberSaveable { mutableStateOf(false) }
    if (choosingBook) {
        BookPickerSheet(
            books = library, hasBook = state.book != null,
            onPick = { choosingBook = false; onPickBook(it) },
            onPickPdf = { choosingBook = false; onPickPdf() },
            onNoBook = { choosingBook = false; onNoBook() },
            onDismiss = { choosingBook = false },
        )
    }
    val book = state.book
    if (book != null && document != null) {
        ReadAlongRecorder(
            state, book, document, snackbar, onBack, onRecord, onFinish, onPreview, onAgain, onSave, onTitle, onPage,
            onChangeBook = { choosingBook = true }, onPickAudio = onPickAudio,
        )
        return
    }
    val recording = state.phase == RecorderPhase.RECORDING
    val reviewing = state.phase == RecorderPhase.REVIEW
    val reviewScroll = rememberScrollState()
    Scaffold(snackbarHost = { SnackbarHost(snackbar) }, containerColor = VoiceColors.Night) { padding ->
        Column(
            Modifier.fillMaxSize().background(Brush.verticalGradient(listOf(VoiceColors.Night, VoiceColors.Charcoal, VoiceColors.Night)))
                .padding(padding).consumeWindowInsets(padding).imePadding().statusBarsPadding()
                .then(if (reviewing) Modifier.verticalScroll(reviewScroll) else Modifier)
                .padding(VaraghSpacing.ScreenGutter),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Row(Modifier.fillMaxWidth()) {
                IconButton(onClick = onBack, enabled = state.phase != RecorderPhase.UPLOADING) {
                    Icon(VaraghIcons.Close, contentDescription = stringResource(DesignR.string.common_back), tint = Color.White)
                }
            }
            Text(
                stringResource(
                    when (state.phase) {
                        RecorderPhase.READY -> R.string.recorder_ready
                        RecorderPhase.RECORDING -> R.string.recorder_recording
                        RecorderPhase.PAUSED -> R.string.recorder_paused
                        RecorderPhase.REVIEW -> R.string.recorder_review
                        RecorderPhase.UPLOADING -> R.string.recorder_uploading
                    },
                ),
                color = if (recording) VoiceColors.Coral else Color.White.copy(alpha = 0.75f), style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.testTag("recorder_phase"),
            )
            Spacer(Modifier.height(VaraghSpacing.Medium))
            Text(
                clock(if (state.phase == RecorderPhase.REVIEW && state.playedMs > 0) state.playedMs else state.elapsedMs),
                color = Color.White, fontSize = 64.sp, fontWeight = FontWeight.Light,
                style = MaterialTheme.typography.displayLarge.copy(textDirection = TextDirection.Ltr), modifier = Modifier.testTag("recorder_clock"),
            )
            Spacer(Modifier.height(VaraghSpacing.Large))
            val levels = state.levels.let { l -> if (l.size < RecorderViewModel.LEVELS) List(RecorderViewModel.LEVELS - l.size) { 0.04f } + l else l }
            SoundWave(Modifier.fillMaxWidth().height(120.dp), if (recording) VoiceColors.Coral else Color.White.copy(alpha = 0.5f), levels = levels)
            if (reviewing) Spacer(Modifier.height(VaraghSpacing.Medium)) else Spacer(Modifier.weight(1f))
            when (state.phase) {
                RecorderPhase.READY, RecorderPhase.RECORDING, RecorderPhase.PAUSED -> {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(40.dp)) {
                        Spacer(Modifier.size(64.dp))
                        RecordButton(recording, onRecord)
                        Box(Modifier.size(64.dp), contentAlignment = Alignment.Center) {
                            if (state.phase != RecorderPhase.READY) {
                                IconButton(onClick = onFinish, modifier = Modifier.size(64.dp).clip(CircleShape).background(Color.White.copy(alpha = 0.14f)).testTag("recorder_finish")) {
                                    Icon(VaraghIcons.Stop, contentDescription = stringResource(R.string.recorder_finish), tint = Color.White, modifier = Modifier.size(30.dp))
                                }
                            }
                        }
                    }
                    Spacer(Modifier.height(VaraghSpacing.Medium))
                    Text(stringResource(R.string.recorder_tip), color = Color.White.copy(alpha = 0.6f), style = MaterialTheme.typography.bodySmall, textAlign = TextAlign.Center)
                    // Before recording: read from a book, or a file from the phone. The space stays while recording, so the
                    // record and stop buttons do not move under the finger.
                    val choices = state.phase == RecorderPhase.READY && !state.loadingBook
                    Spacer(Modifier.height(VaraghSpacing.Large))
                    Column(
                        Modifier.fillMaxWidth().alpha(if (choices) 1f else 0f),
                        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
                    ) {
                        WhiteOutlined(VaraghIcons.Library, stringResource(R.string.recorder_read_from_book), "recorder_read_book", enabled = choices) { choosingBook = true }
                        WhiteOutlined(VaraghIcons.Import, stringResource(R.string.recorder_pick_audio), "recorder_pick_audio", enabled = choices, onClick = onPickAudio)
                    }
                }
                RecorderPhase.REVIEW -> RecorderReview(state, onPreview, onTitle, onAgain, onSave)
                RecorderPhase.UPLOADING -> UploadProgress(state.progress)
            }
            Spacer(Modifier.height(VaraghSpacing.Large))
        }
    }
}

/** Listen, name the chapter, then save it or record again. */
@Composable
internal fun RecorderReview(state: RecorderUiState, onPreview: () -> Unit, onTitle: (String) -> Unit, onAgain: () -> Unit, onSave: () -> Unit) {
    Column(Modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium), horizontalAlignment = Alignment.CenterHorizontally) {
        IconButton(onClick = onPreview, modifier = Modifier.size(72.dp).clip(CircleShape).background(Color.White).testTag("recorder_preview")) {
            Icon(if (state.playing) VaraghIcons.Pause else VaraghIcons.Play, contentDescription = stringResource(R.string.recorder_preview), tint = VoiceColors.Night, modifier = Modifier.size(38.dp))
        }
        OutlinedTextField(
            state.title, onTitle, singleLine = true, label = { Text(stringResource(R.string.recorder_title)) },
            colors = androidx.compose.material3.OutlinedTextFieldDefaults.colors(
                focusedTextColor = Color.White, unfocusedTextColor = Color.White, focusedLabelColor = Color.White, unfocusedLabelColor = Color.White.copy(alpha = 0.7f),
                focusedBorderColor = Color.White, unfocusedBorderColor = Color.White.copy(alpha = 0.4f), cursorColor = Color.White,
            ),
            modifier = Modifier.fillMaxWidth().testTag("recorder_title"),
        )
        Row(horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            OutlinedButton(onClick = onAgain, modifier = Modifier.weight(1f).height(54.dp)) {
                Icon(VaraghIcons.Retake, contentDescription = null, tint = Color.White); Spacer(Modifier.width(6.dp))
                Text(stringResource(if (state.imported) R.string.recorder_other_file else R.string.recorder_again), color = Color.White)
            }
            Button(onClick = onSave, enabled = state.title.isNotBlank(), colors = ButtonDefaults.buttonColors(containerColor = Color.White, contentColor = VoiceColors.Charcoal),
                modifier = Modifier.weight(1f).height(54.dp).testTag("recorder_save")) { Text(stringResource(R.string.recorder_save), fontWeight = FontWeight.Bold) }
        }
    }
}

@Composable
internal fun UploadProgress(progress: Float) {
    Column(Modifier.fillMaxWidth(), horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(8.dp)) {
        LinearProgressIndicator(progress = { progress }, color = VoiceColors.Coral, trackColor = Color.White.copy(alpha = 0.2f), modifier = Modifier.fillMaxWidth().height(8.dp).clip(RoundedCornerShape(4.dp)))
        Text(formatNumber((progress * 100).toLong(), currentLocale()) + "٪", color = Color.White)
    }
}

@Composable
private fun WhiteOutlined(icon: androidx.compose.ui.graphics.vector.ImageVector, text: String, tag: String, enabled: Boolean = true, onClick: () -> Unit) {
    OutlinedButton(
        onClick = onClick, enabled = enabled, modifier = Modifier.fillMaxWidth().height(50.dp).testTag(tag),
        border = androidx.compose.foundation.BorderStroke(1.dp, Color.White.copy(alpha = 0.35f)),
    ) {
        Icon(icon, contentDescription = null, tint = Color.White, modifier = Modifier.size(20.dp)); Spacer(Modifier.width(8.dp))
        Text(text, color = Color.White)
    }
}

/** The big red button: a pulsing ring while recording; a dot to start, two bars to pause. */
@Composable
internal fun RecordButton(recording: Boolean, onClick: () -> Unit, size: androidx.compose.ui.unit.Dp = 84.dp) {
    val pulse = if (recording) {
        rememberInfiniteTransition(label = "pulse").animateFloat(1f, 1.18f, infiniteRepeatable(tween(700), RepeatMode.Reverse), label = "pulse").value
    } else {
        1f
    }
    Box(contentAlignment = Alignment.Center) {
        Box(Modifier.size(size * 1.24f).scale(pulse).clip(CircleShape).background(VoiceColors.Coral.copy(alpha = 0.25f)))
        Box(
            Modifier.size(size).clip(CircleShape).background(VoiceColors.Coral).clickable(onClick = onClick).testTag("recorder_record"),
            contentAlignment = Alignment.Center,
        ) {
            if (recording) Icon(VaraghIcons.Pause, contentDescription = stringResource(R.string.recorder_pause), tint = Color.White, modifier = Modifier.size(size / 2))
            else Box(Modifier.size(size * 0.36f).clip(CircleShape).background(Color.White))
        }
    }
}

/** Free for everyone, or for gold members only (and then the creator earns from their minutes). */
@Composable
internal fun AccessChoice(access: VoiceAccess, onPick: (VoiceAccess) -> Unit) {
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
        AccessOption(
            selected = access == VoiceAccess.FREE, onClick = { onPick(VoiceAccess.FREE) }, tag = "access_free", modifier = Modifier.weight(1f),
            title = stringResource(R.string.studio_access_free), body = stringResource(R.string.studio_access_free_body), emoji = "🌱", gold = false,
        )
        AccessOption(
            selected = access == VoiceAccess.GOLD, onClick = { onPick(VoiceAccess.GOLD) }, tag = "access_gold", modifier = Modifier.weight(1f),
            title = stringResource(R.string.studio_access_gold), body = stringResource(R.string.studio_access_gold_body), emoji = "👑", gold = true,
        )
    }
}

@Composable
private fun AccessOption(selected: Boolean, onClick: () -> Unit, tag: String, modifier: Modifier, title: String, body: String, emoji: String, gold: Boolean) {
    val shape = RoundedCornerShape(20.dp)
    val edge = if (selected) (if (gold) GoldColors.Gold else VoiceColors.Mint) else MaterialTheme.colorScheme.outlineVariant
    Column(
        modifier.clip(shape)
            .border(if (selected) 2.dp else 1.dp, edge, shape)
            .clickable(onClick = onClick).padding(VaraghSpacing.Medium).testTag(tag),
        verticalArrangement = Arrangement.spacedBy(4.dp),
    ) {
        Text(emoji, style = MaterialTheme.typography.titleLarge)
        Text(title, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
        Text(body, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}
