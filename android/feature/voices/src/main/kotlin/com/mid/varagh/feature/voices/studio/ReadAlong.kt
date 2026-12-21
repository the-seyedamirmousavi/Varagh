package com.mid.varagh.feature.voices.studio

import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.imePadding
import com.mid.varagh.core.designsystem.component.CoverImage
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.WindowInsets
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
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.key
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.pdf.PdfDocument
import com.mid.varagh.core.pdf.PdfPages
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.SoundWave
import com.mid.varagh.feature.voices.VoiceColors
import com.mid.varagh.feature.voices.clock
import kotlinx.coroutines.flow.distinctUntilChanged
import java.io.File
import com.mid.varagh.core.designsystem.R as DesignR

/**
 * Recording while reading: the book fills the screen (scroll on as you read), and a slim bar at the foot records,
 * pauses and finishes. The page in view is remembered, so the next chapter opens where this one ended.
 */
@Composable
internal fun ReadAlongRecorder(
    state: RecorderUiState,
    book: Book,
    document: PdfDocument,
    snackbar: SnackbarHostState,
    onBack: () -> Unit,
    onRecord: () -> Unit,
    onFinish: () -> Unit,
    onPreview: () -> Unit,
    onAgain: () -> Unit,
    onSave: () -> Unit,
    onTitle: (String) -> Unit,
    onPage: (Int) -> Unit,
    onChangeBook: () -> Unit,
    onPickAudio: () -> Unit,
) {
    val busy = state.phase == RecorderPhase.RECORDING || state.phase == RecorderPhase.PAUSED || state.phase == RecorderPhase.UPLOADING
    // a new list for each book, opened at its page
    val pages = key(book.id) { rememberLazyListState(initialFirstVisibleItemIndex = state.startPage) }
    LaunchedEffect(pages) { snapshotFlow { pages.firstVisibleItemIndex }.distinctUntilChanged().collect(onPage) }
    // the bars draw their own insets: the book runs edge to edge between them
    Scaffold(snackbarHost = { SnackbarHost(snackbar) }, containerColor = VoiceColors.Night, contentWindowInsets = WindowInsets(0)) { padding ->
        Column(Modifier.fillMaxSize().padding(padding).consumeWindowInsets(padding).imePadding().background(VoiceColors.Night)) {
            // the book, and what can be done with it
            Row(Modifier.fillMaxWidth().statusBarsPadding().padding(horizontal = 4.dp, vertical = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                IconButton(onClick = onBack, enabled = state.phase != RecorderPhase.UPLOADING) {
                    Icon(VaraghIcons.Close, contentDescription = stringResource(DesignR.string.common_back), tint = Color.White)
                }
                Column(Modifier.weight(1f)) {
                    Text(book.title, color = Color.White, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    Text(
                        stringResource(R.string.recorder_page, formatNumber(state.page + 1L, currentLocale()), formatNumber(document.pageCount.toLong(), currentLocale())),
                        color = Color.White.copy(alpha = 0.6f), style = MaterialTheme.typography.labelSmall, modifier = Modifier.testTag("recorder_page"),
                    )
                }
                TextButton(onClick = onChangeBook, enabled = !busy, modifier = Modifier.testTag("recorder_change_book")) {
                    Text(stringResource(R.string.recorder_change_book), color = if (busy) Color.White.copy(alpha = 0.3f) else Color.White)
                }
            }
            PdfPages(
                document, pages,
                Modifier.weight(1f).fillMaxWidth().testTag("recorder_book"),
                contentPadding = PaddingValues(horizontal = 6.dp, vertical = 6.dp),
            )
            // the slim recording bar
            Column(
                Modifier.fillMaxWidth().clip(RoundedCornerShape(topStart = 26.dp, topEnd = 26.dp)).background(VoiceColors.Charcoal)
                    .navigationBarsPadding()
                    .then(if (state.phase == RecorderPhase.REVIEW) Modifier.verticalScroll(rememberScrollState()) else Modifier)
                    .padding(horizontal = VaraghSpacing.Large, vertical = VaraghSpacing.Medium),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                when (state.phase) {
                    RecorderPhase.READY, RecorderPhase.RECORDING, RecorderPhase.PAUSED -> {
                        val recording = state.phase == RecorderPhase.RECORDING
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
                            Text(
                                clock(state.elapsedMs), color = if (recording) VoiceColors.Coral else Color.White, fontSize = 22.sp, fontWeight = FontWeight.Medium,
                                style = MaterialTheme.typography.titleLarge.copy(textDirection = TextDirection.Ltr), modifier = Modifier.testTag("recorder_clock"),
                            )
                            val levels = state.levels.let { l -> if (l.size < RecorderViewModel.LEVELS) List(RecorderViewModel.LEVELS - l.size) { 0.04f } + l else l }
                            SoundWave(Modifier.weight(1f).height(36.dp), if (recording) VoiceColors.Coral else Color.White.copy(alpha = 0.4f), levels = levels)
                        }
                        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceEvenly) {
                            Box(Modifier.size(52.dp), contentAlignment = Alignment.Center) {
                                if (state.phase == RecorderPhase.READY) {
                                    // a recording already on the phone
                                    IconButton(onClick = onPickAudio, modifier = Modifier.size(52.dp).clip(CircleShape).background(Color.White.copy(alpha = 0.12f)).testTag("recorder_pick_audio")) {
                                        Icon(VaraghIcons.Import, contentDescription = stringResource(R.string.recorder_pick_audio), tint = Color.White)
                                    }
                                }
                            }
                            RecordButton(recording, onRecord, size = 68.dp)
                            Box(Modifier.size(52.dp), contentAlignment = Alignment.Center) {
                                if (state.phase != RecorderPhase.READY) {
                                    IconButton(onClick = onFinish, modifier = Modifier.size(52.dp).clip(CircleShape).background(Color.White.copy(alpha = 0.14f)).testTag("recorder_finish")) {
                                        Icon(VaraghIcons.Stop, contentDescription = stringResource(R.string.recorder_finish), tint = Color.White, modifier = Modifier.size(26.dp))
                                    }
                                }
                            }
                        }
                    }
                    RecorderPhase.REVIEW -> {
                        Text(
                            clock(if (state.playedMs > 0) state.playedMs else state.elapsedMs), color = Color.White, fontSize = 22.sp,
                            style = MaterialTheme.typography.titleLarge.copy(textDirection = TextDirection.Ltr), modifier = Modifier.testTag("recorder_clock"),
                        )
                        RecorderReview(state, onPreview, onTitle, onAgain, onSave)
                    }
                    RecorderPhase.UPLOADING -> UploadProgress(state.progress)
                }
            }
        }
    }
}

/** Which book to read from: the library, a PDF from the phone, or none. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun BookPickerSheet(
    books: List<BookWithProgress>,
    hasBook: Boolean,
    onPick: (Long) -> Unit,
    onPickPdf: () -> Unit,
    onNoBook: () -> Unit,
    onDismiss: () -> Unit,
) {
    ModalBottomSheet(onDismissRequest = onDismiss) {
        Column(Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            Text(stringResource(R.string.recorder_book_sheet_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
            Text(stringResource(R.string.recorder_book_sheet_body), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            OutlinedButton(onClick = onPickPdf, modifier = Modifier.fillMaxWidth().height(50.dp).testTag("recorder_pick_pdf")) {
                Icon(VaraghIcons.Import, contentDescription = null, modifier = Modifier.size(18.dp)); Spacer(Modifier.width(8.dp))
                Text(stringResource(R.string.recorder_pick_pdf))
            }
            if (books.isEmpty()) {
                Text(stringResource(R.string.recorder_books_empty), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(vertical = VaraghSpacing.Large))
            }
            LazyColumn(Modifier.fillMaxWidth().height(if (books.isEmpty()) 0.dp else 420.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                items(books, key = { it.book.id }) { item ->
                    val b = item.book
                    Row(
                        Modifier.fillMaxWidth().clip(RoundedCornerShape(14.dp)).clickable { onPick(b.id) }.padding(8.dp).testTag("recorder_book_${b.id}"),
                        verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                    ) {
                        Box(Modifier.size(width = 44.dp, height = 62.dp).clip(RoundedCornerShape(6.dp)).background(MaterialTheme.colorScheme.surfaceVariant)) {
                            b.coverPath?.let { CoverImage(model = File(it), contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize()) }
                        }
                        Column(Modifier.weight(1f)) {
                            Text(b.title, style = MaterialTheme.typography.titleSmall, maxLines = 2, overflow = TextOverflow.Ellipsis)
                            Text(
                                listOfNotNull(b.author, stringResource(R.string.recorder_pages, formatNumber(b.pageCount.toLong(), currentLocale()))).joinToString(" · "),
                                style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1,
                            )
                        }
                    }
                }
            }
            if (hasBook) {
                TextButton(onClick = onNoBook, modifier = Modifier.fillMaxWidth()) { Text(stringResource(R.string.recorder_no_book)) }
            }
            Spacer(Modifier.height(VaraghSpacing.Large))
        }
    }
}
