package com.mid.varagh.feature.voices.studio

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import android.graphics.Typeface
import android.media.MediaMetadataRetriever
import android.media.MediaPlayer
import android.media.MediaRecorder
import android.net.Uri
import android.os.Build
import android.os.SystemClock
import android.provider.OpenableColumns
import android.text.Layout
import android.text.StaticLayout
import android.text.TextPaint
import androidx.compose.ui.graphics.toArgb
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.BusinessRepository
import com.mid.varagh.core.domain.repository.VoiceScriptRepository
import com.mid.varagh.core.domain.usecase.ImportBookUseCase
import com.mid.varagh.core.domain.usecase.ImportResult
import com.mid.varagh.core.model.Book
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.LibraryQuery
import com.mid.varagh.core.model.VoiceScript
import com.mid.varagh.core.pdf.PdfDocument
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.model.VoiceAccess
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.model.VoiceDraft
import com.mid.varagh.core.model.VoiceRights
import com.mid.varagh.core.model.VoiceSummary
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.VoiceColors
import com.mid.varagh.feature.voices.VoicesEvent
import com.mid.varagh.feature.voices.attempt
import com.mid.varagh.feature.voices.navigation.RecorderRoute
import com.mid.varagh.feature.voices.navigation.StudioEditorRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.File
import javax.inject.Inject
import kotlin.math.log10
import kotlin.math.max

// ---------------------------------------------------------------- my recordings

data class StudioUiState(
    val loading: Boolean = true,
    val works: List<VoiceSummary> = emptyList(),
    val error: Throwable? = null,
    /** Business mode (recording needs it); null until known. */
    val businessEnabled: Boolean? = null,
)

@HiltViewModel
class StudioViewModel @Inject constructor(
    private val voices: VoiceRepository,
    private val business: BusinessRepository,
) : ViewModel() {
    private val state = MutableStateFlow(StudioUiState())
    val uiState: StateFlow<StudioUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    fun refresh() {
        viewModelScope.launch {
            val enabled = runCatching { business.refresh().enabled }.getOrNull()
            val works = events.attempt { voices.mine() }
            state.update { it.copy(loading = false, works = works ?: it.works, businessEnabled = enabled ?: it.businessEnabled) }
        }
    }
}

// ---------------------------------------------------------------- one recording: details, chapters, publishing

data class EditorUiState(
    val loading: Boolean = true,
    val detail: VoiceDetail? = null,
    val categories: List<VoiceCategory> = emptyList(),
    val title: String = "",
    val description: String = "",
    val category: String = "story",
    val language: String = "fa",
    val access: VoiceAccess = VoiceAccess.FREE,
    val rights: VoiceRights = VoiceRights.OWN,
    val rightsNote: String = "",
    val saving: Boolean = false,
    val dirty: Boolean = false,
    /** The book the chapters are read from on this phone, and the page the next one starts at. */
    val scriptBook: String? = null,
    val scriptPage: Int = 0,
) {
    val isNew: Boolean get() = detail == null
    val canPublish: Boolean get() = detail != null && detail.chapters.isNotEmpty() && title.isNotBlank()
}

@HiltViewModel
class EditorViewModel @Inject constructor(
    savedState: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val voices: VoiceRepository,
    private val analytics: Analytics,
    private val scripts: VoiceScriptRepository,
    private val books: BookRepository,
) : ViewModel() {
    private var workId: String? = savedState.toRoute<StudioEditorRoute>().workId
    private val state = MutableStateFlow(EditorUiState())
    val uiState: StateFlow<EditorUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()

    /** The recording's id once it exists on the server (after the first save). */
    val id: String? get() = workId

    init {
        viewModelScope.launch {
            val categories = events.attempt { voices.categories() } ?: emptyList()
            state.update { it.copy(categories = categories) }
            refresh()
        }
    }

    fun refresh() {
        val id = workId ?: return state.update { it.copy(loading = false) }
        viewModelScope.launch {
            events.attempt { voices.detail(id) }?.let(::show)
            state.update { it.copy(loading = false) }
        }
        viewModelScope.launch {
            val script = scripts.observe(id).first()
            val title = script?.let { books.getBook(it.bookId)?.title }
            state.update { it.copy(scriptBook = title, scriptPage = script?.page ?: 0) }
        }
    }

    private fun show(d: VoiceDetail) {
        workId = d.summary.id
        state.update {
            it.copy(
                detail = d, title = d.summary.title, description = d.description.orEmpty(), category = d.summary.category,
                language = d.summary.language, access = d.summary.access, rights = d.rights, rightsNote = d.rightsNote.orEmpty(), dirty = false,
            )
        }
    }

    fun edit(transform: (EditorUiState) -> EditorUiState) = state.update { transform(it).copy(dirty = true) }

    /** Creates the recording (first time) or saves its details; [then] runs with its id. */
    fun save(then: (String) -> Unit = {}) {
        val s = state.value
        if (s.title.isBlank() || s.saving) return
        viewModelScope.launch {
            state.update { it.copy(saving = true) }
            val draft = VoiceDraft(s.title.trim(), s.description.trim(), s.category, s.language, s.access, s.rights, s.rightsNote.trim())
            val saved = events.attempt { workId?.let { voices.update(it, draft) } ?: voices.create(draft) }
            state.update { it.copy(saving = false) }
            if (saved != null) {
                if (s.isNew) analytics.track("voice_created", "studio")
                show(saved)
                then(saved.summary.id)
            }
        }
    }

    fun moveChapter(index: Int, by: Int) {
        val d = state.value.detail ?: return
        val ids = d.chapters.map { it.id }.toMutableList()
        val to = index + by
        if (to !in ids.indices) return
        ids.add(to, ids.removeAt(index))
        viewModelScope.launch { events.attempt { voices.reorderChapters(d.summary.id, ids) }?.let(::show) }
    }

    fun renameChapter(chapterId: String, title: String) {
        val id = workId ?: return
        viewModelScope.launch { events.attempt { voices.renameChapter(id, chapterId, title.trim()) }?.let(::show) }
    }

    fun deleteChapter(chapterId: String) {
        val id = workId ?: return
        viewModelScope.launch { events.attempt { voices.deleteChapter(id, chapterId) }?.let(::show) }
    }

    /** A cover from the gallery (scaled to 1200 px), or one drawn from the title in the voices' colours. */
    fun setCover(picked: Uri?) {
        val id = workId ?: return
        viewModelScope.launch {
            state.update { it.copy(saving = true) }
            val file = withContext(Dispatchers.IO) { runCatching { if (picked != null) scaledCopy(picked) else drawnCover(state.value.title, id) }.getOrNull() }
            if (file != null) events.attempt { voices.uploadCover(id, file) }?.let(::show)
            file?.delete()
            state.update { it.copy(saving = false) }
        }
    }

    fun publish() {
        val id = workId ?: return
        save {
            viewModelScope.launch {
                events.attempt { voices.publish(id) }?.let {
                    show(it)
                    analytics.track("voice_published", "studio", mapOf("chapters" to it.chapters.size, "access" to it.summary.access.name.lowercase()))
                    events.send(VoicesEvent.Done(R.string.studio_published))
                }
            }
        }
    }

    fun unpublish() {
        val id = workId ?: return
        viewModelScope.launch { events.attempt { voices.unpublish(id) }?.let(::show) }
    }

    fun delete(then: () -> Unit) {
        val id = workId ?: return then()
        viewModelScope.launch { events.attempt { voices.delete(id) }?.let { then() } }
    }

    private fun scaledCopy(uri: Uri): File {
        val bitmap = context.contentResolver.openInputStream(uri)!!.use { BitmapFactory.decodeStream(it) }
        val scale = minOf(1f, 1200f / max(bitmap.width, bitmap.height))
        val scaled = Bitmap.createScaledBitmap(bitmap, (bitmap.width * scale).toInt(), (bitmap.height * scale).toInt(), true)
        return File(context.cacheDir, "voice-cover.jpg").also { f -> f.outputStream().use { scaled.compress(Bitmap.CompressFormat.JPEG, 88, it) } }
    }

    /** 1200×1200: the recording's own gradient, a sound wave and the title. */
    private fun drawnCover(title: String, seed: String): File {
        val size = 1200
        val bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val colors = VoiceColors.cover(seed).map { it.toArgb() }.toIntArray()
        canvas.drawPaint(Paint().apply { shader = LinearGradient(0f, 0f, size.toFloat(), size.toFloat(), colors, null, Shader.TileMode.CLAMP) })
        val wave = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = 0x88FFFFFF.toInt(); strokeWidth = 26f; strokeCap = Paint.Cap.ROUND }
        for (i in 0 until 22) {
            val h = 120f + 260f * kotlin.math.abs(kotlin.math.sin((i + 1) * 0.7 + seed.hashCode() % 7)).toFloat()
            val x = 210f + i * 37f
            canvas.drawLine(x, 470f - h / 2, x, 470f + h / 2, wave)
        }
        val text = TextPaint(Paint.ANTI_ALIAS_FLAG).apply { color = android.graphics.Color.WHITE; textSize = 96f; typeface = Typeface.DEFAULT_BOLD }
        val layout = StaticLayout.Builder.obtain(title, 0, title.length, text, size - 160).setAlignment(Layout.Alignment.ALIGN_CENTER).setMaxLines(3).build()
        canvas.save()
        canvas.translate(80f, 760f)
        layout.draw(canvas)
        canvas.restore()
        return File(context.cacheDir, "voice-cover.png").also { f -> f.outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) } }
    }
}

// ---------------------------------------------------------------- the recorder

/** MediaRecorder in AAC (M4A), mono, 96 kbit/s: clear speech, about 0.7 MB a minute. Pause and resume on the same file. */
class VoiceRecorder(private val context: Context) {
    private var recorder: MediaRecorder? = null

    fun start(output: File) {
        val r = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) MediaRecorder(context) else @Suppress("DEPRECATION") MediaRecorder()
        r.setAudioSource(MediaRecorder.AudioSource.MIC)
        r.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4)
        r.setAudioEncoder(MediaRecorder.AudioEncoder.AAC)
        r.setAudioChannels(1)
        r.setAudioSamplingRate(44_100)
        r.setAudioEncodingBitRate(96_000)
        r.setOutputFile(output.absolutePath)
        r.prepare()
        r.start()
        recorder = r
    }

    fun pause() = recorder?.pause()

    fun resume() = recorder?.resume()

    /** 0..1, loudness of what was heard since the last call (logarithmic, like our ears). */
    fun level(): Float {
        val amplitude = runCatching { recorder?.maxAmplitude ?: 0 }.getOrDefault(0)
        if (amplitude <= 0) return 0f
        return ((20 * log10(amplitude / 32767.0) + 50) / 50).toFloat().coerceIn(0f, 1f)
    }

    fun stop() {
        recorder?.let { r -> runCatching { r.stop() }; r.release() }
        recorder = null
    }
}

enum class RecorderPhase { READY, RECORDING, PAUSED, REVIEW, UPLOADING }

data class RecorderUiState(
    val phase: RecorderPhase = RecorderPhase.READY,
    val elapsedMs: Long = 0,
    /** The last few seconds of loudness, oldest first, for the live waveform. */
    val levels: List<Float> = emptyList(),
    val title: String = "",
    val playing: Boolean = false,
    val playedMs: Long = 0,
    val progress: Float = 0f,
    /** The book being read aloud (null: recording without one), and where it opens. */
    val book: Book? = null,
    val startPage: Int = 0,
    /** The page in view, for "page 12 of 200". */
    val page: Int = 0,
    /** The chapter came from a file on the phone, not the microphone. */
    val imported: Boolean = false,
    /** Reading the voice's book from the phone (true until known, so the plain recorder does not flash first). */
    val loadingBook: Boolean = true,
)

@HiltViewModel
class RecorderViewModel @Inject constructor(
    savedState: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val voices: VoiceRepository,
    private val analytics: Analytics,
    private val books: BookRepository,
    private val scripts: VoiceScriptRepository,
    private val importBook: ImportBookUseCase,
    private val pdf: PdfDocument.Opener,
) : ViewModel() {
    private val route = savedState.toRoute<RecorderRoute>()
    private val state = MutableStateFlow(RecorderUiState(title = context.getString(R.string.recorder_default_title, route.chapterNumber)))
    val uiState: StateFlow<RecorderUiState> = state.asStateFlow()
    private val events = Channel<VoicesEvent>(Channel.BUFFERED)
    val eventFlow: Flow<VoicesEvent> = events.receiveAsFlow()
    private val saved = Channel<Unit>(Channel.CONFLATED)

    /** Sends once the chapter is uploaded (back to the editor). */
    val savedFlow: Flow<Unit> = saved.receiveAsFlow()

    private val recorder = VoiceRecorder(context)
    private var file = newFile("m4a")
    private val pageChanges = MutableStateFlow(-1)
    private val document = MutableStateFlow<PdfDocument?>(null)

    /** The open PDF of [RecorderUiState.book]. */
    val pdfDocument: StateFlow<PdfDocument?> = document.asStateFlow()

    /** The library, newest first, for choosing a book to read from. */
    val library: StateFlow<List<BookWithProgress>> = books.observeLibrary(LibraryQuery())
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), emptyList())

    init {
        // the voice's book, opened where the last chapter ended
        viewModelScope.launch {
            val script = scripts.observe(route.workId).first()
            val book = script?.let { books.getBook(it.bookId) }
            if (book != null) open(book, script.page) else state.update { it.copy(loadingBook = false) }
        }
        // the page in view is remembered (a moment after scrolling stops), so the next chapter starts there
        @OptIn(FlowPreview::class)
        viewModelScope.launch {
            pageChanges.debounce(600).collect { page ->
                val book = state.value.book ?: return@collect
                if (page >= 0) scripts.set(route.workId, VoiceScript(book.id, page))
            }
        }
    }

    private fun newFile(extension: String) =
        File(context.filesDir, "recordings/${route.workId}-${System.currentTimeMillis()}.$extension").apply { parentFile?.mkdirs() }

    private suspend fun open(book: Book, page: Int) {
        val opened = runCatching { pdf.open(book.fileUri) }.getOrElse { e ->
            state.update { it.copy(loadingBook = false) }
            events.send(VoicesEvent.Failed(e))
            return
        }
        document.value?.close()
        document.value = opened
        val start = page.coerceIn(0, (opened.pageCount - 1).coerceAtLeast(0))
        state.update { it.copy(book = book, startPage = start, page = start, loadingBook = false) }
    }

    /** Reads from this library book; it opens where this voice last stopped in it, else at the start. */
    fun pickBook(bookId: Long) {
        if (state.value.phase == RecorderPhase.RECORDING || state.value.phase == RecorderPhase.PAUSED) return
        viewModelScope.launch {
            val book = books.getBook(bookId) ?: return@launch
            val known = scripts.observe(route.workId).first()?.takeIf { it.bookId == bookId }?.page ?: 0
            open(book, known)
            scripts.set(route.workId, VoiceScript(bookId, state.value.startPage))
            analytics.track("voice_book_linked", "recorder")
        }
    }

    /** A PDF from the phone: added to the library (or found there) and read from. */
    fun pickPdf(uri: String) {
        viewModelScope.launch {
            val result = events.attempt { importBook(uri) } ?: return@launch
            pickBook(
                when (result) {
                    is ImportResult.Added -> result.bookId
                    is ImportResult.Duplicate -> result.existing.id
                },
            )
        }
    }

    /** Records without a book again. */
    fun dropBook() {
        if (state.value.phase == RecorderPhase.RECORDING || state.value.phase == RecorderPhase.PAUSED) return
        document.value?.close()
        document.value = null
        state.update { it.copy(book = null, startPage = 0, page = 0) }
        viewModelScope.launch { scripts.set(route.workId, null) }
    }

    fun onPage(page: Int) {
        if (page == state.value.page) return
        state.update { it.copy(page = page) }
        pageChanges.value = page
    }

    /**
     * A recording already on the phone (MP3, M4A/AAC, OGG, FLAC or WAV): copied in, measured, and shown for listening
     * and naming like a fresh recording.
     */
    fun importAudio(uri: String) {
        if (state.value.phase != RecorderPhase.READY) return
        viewModelScope.launch {
            val picked = withContext(Dispatchers.IO) { runCatching { copyAudio(Uri.parse(uri)) }.getOrNull() }
            if (picked == null) {
                events.send(VoicesEvent.Done(R.string.recorder_audio_unsupported))
                return@launch
            }
            val (copy, durationMs, name) = picked
            file.delete()
            file = copy
            state.update { s ->
                s.copy(
                    phase = RecorderPhase.REVIEW, elapsedMs = durationMs, playedMs = 0, imported = true, levels = emptyList(),
                    title = name?.takeIf { it.isNotBlank() }?.take(120) ?: s.title,
                )
            }
            analytics.track("voice_chapter_imported", "recorder", mapOf("seconds" to durationMs / 1000))
        }
    }

    /** The copy, its length and its name without the extension; null when it is not audio we can publish. */
    private fun copyAudio(uri: Uri): Triple<File, Long, String?>? {
        val resolver = context.contentResolver
        val type = resolver.getType(uri).orEmpty().lowercase()
        val name = resolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
            if (c.moveToFirst()) c.getString(0) else null
        }
        val extension = name?.substringAfterLast('.', "")?.lowercase().orEmpty()
        if (type !in AUDIO_TYPES && extension !in AUDIO_EXTENSIONS) return null
        val copy = newFile(extension.takeIf { it in AUDIO_EXTENSIONS } ?: "audio")
        resolver.openInputStream(uri)?.use { input -> copy.outputStream().use { input.copyTo(it) } } ?: return null
        val duration = runCatching {
            MediaMetadataRetriever().run {
                try {
                    setDataSource(copy.absolutePath)
                    extractMetadata(MediaMetadataRetriever.METADATA_KEY_DURATION)?.toLongOrNull()
                } finally {
                    release()
                }
            }
        }.getOrNull()
        if (duration == null || duration < 1000) {
            copy.delete()
            return null
        }
        return Triple(copy, duration, name?.substringBeforeLast('.'))
    }
    private var ticker: Job? = null
    private var player: MediaPlayer? = null
    private var segmentStart = 0L
    private var recordedBefore = 0L

    fun onTitle(title: String) = state.update { it.copy(title = title.take(120)) }

    fun record() {
        when (state.value.phase) {
            RecorderPhase.READY -> runCatching { recorder.start(file) }.onSuccess {
                recordedBefore = 0
                segmentStart = SystemClock.elapsedRealtime()
                state.update { it.copy(phase = RecorderPhase.RECORDING, elapsedMs = 0, levels = emptyList()) }
                tick()
            }.onFailure { e -> viewModelScope.launch { events.send(VoicesEvent.Failed(e)) } }
            RecorderPhase.RECORDING -> { // pause
                recorder.pause()
                recordedBefore += SystemClock.elapsedRealtime() - segmentStart
                ticker?.cancel()
                state.update { it.copy(phase = RecorderPhase.PAUSED, elapsedMs = recordedBefore) }
            }
            RecorderPhase.PAUSED -> {
                recorder.resume()
                segmentStart = SystemClock.elapsedRealtime()
                state.update { it.copy(phase = RecorderPhase.RECORDING) }
                tick()
            }
            else -> Unit
        }
    }

    private fun tick() {
        ticker?.cancel()
        ticker = viewModelScope.launch {
            while (isActive) {
                val level = recorder.level()
                state.update { s ->
                    s.copy(elapsedMs = recordedBefore + SystemClock.elapsedRealtime() - segmentStart, levels = (s.levels + level).takeLast(LEVELS))
                }
                if (state.value.elapsedMs >= MAX_MS) {
                    finish()
                    break
                }
                delay(80)
            }
        }
    }

    /** Stops recording and lets the reader listen before saving. */
    fun finish() {
        val phase = state.value.phase
        if (phase != RecorderPhase.RECORDING && phase != RecorderPhase.PAUSED) return
        if (phase == RecorderPhase.RECORDING) recordedBefore += SystemClock.elapsedRealtime() - segmentStart
        ticker?.cancel()
        recorder.stop()
        state.update { it.copy(phase = RecorderPhase.REVIEW, elapsedMs = recordedBefore) }
    }

    fun togglePreview() {
        if (state.value.phase != RecorderPhase.REVIEW) return
        val p = player
        if (p != null && p.isPlaying) {
            p.pause()
            state.update { it.copy(playing = false) }
            return
        }
        val mp = p ?: MediaPlayer().apply {
            setDataSource(file.absolutePath)
            prepare()
            setOnCompletionListener { state.update { s -> s.copy(playing = false, playedMs = 0) } }
        }.also { player = it }
        mp.start()
        state.update { it.copy(playing = true) }
        viewModelScope.launch {
            while (player?.isPlaying == true) {
                state.update { it.copy(playedMs = player?.currentPosition?.toLong() ?: 0) }
                delay(200)
            }
        }
    }

    /** Throws the recording away and starts over. */
    fun again() {
        releasePlayer()
        file.delete()
        file = newFile("m4a")
        state.update { it.copy(phase = RecorderPhase.READY, elapsedMs = 0, levels = emptyList(), playedMs = 0, progress = 0f, imported = false) }
    }

    fun save() {
        val s = state.value
        if (s.phase != RecorderPhase.REVIEW || s.title.isBlank()) return
        releasePlayer()
        state.update { it.copy(phase = RecorderPhase.UPLOADING, progress = 0f) }
        viewModelScope.launch {
            val ok = events.attempt {
                voices.addChapter(route.workId, file, s.title.trim(), max(1000L, s.elapsedMs)) { p -> state.update { it.copy(progress = p) } }
            } != null
            if (ok) {
                analytics.track(
                    "voice_chapter_recorded", "studio",
                    mapOf("seconds" to s.elapsedMs / 1000, "from_book" to (s.book != null), "imported" to s.imported),
                )
                s.book?.let { scripts.set(route.workId, VoiceScript(it.id, s.page)) } // the next chapter starts here
                file.delete()
                saved.send(Unit)
            } else {
                state.update { it.copy(phase = RecorderPhase.REVIEW) } // keep the recording; try again
            }
        }
    }

    private fun releasePlayer() {
        player?.release()
        player = null
        state.update { it.copy(playing = false) }
    }

    override fun onCleared() {
        ticker?.cancel()
        recorder.stop()
        releasePlayer()
        document.value?.close()
        if (state.value.phase != RecorderPhase.UPLOADING) runCatching { file.delete() }
    }

    companion object {
        const val LEVELS = 48

        /** What the server takes for a chapter (it checks the content itself). */
        val AUDIO_TYPES = setOf(
            "audio/mpeg", "audio/mp3", "audio/mp4", "audio/x-m4a", "audio/m4a", "audio/aac", "audio/x-aac",
            "audio/ogg", "audio/opus", "application/ogg", "audio/flac", "audio/x-flac", "audio/wav", "audio/x-wav", "audio/wave",
        )
        val AUDIO_EXTENSIONS = setOf("mp3", "m4a", "mp4", "aac", "ogg", "oga", "opus", "flac", "wav")
        /** Two hours a chapter. */
        const val MAX_MS = 2 * 60 * 60 * 1000L
    }
}
