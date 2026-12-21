package com.mid.varagh.feature.store

import com.mid.varagh.core.designsystem.component.ViewAllButton
import androidx.compose.foundation.clickable
import com.mid.varagh.core.designsystem.component.CommentsPage
import androidx.compose.foundation.lazy.items
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.component.rememberDateFormatter
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.BookReview
import com.mid.varagh.core.model.BookReviews
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.feature.store.navigation.StoreBookRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class BookReviewsUiState(
    val reviews: BookReviews? = null,
    val loading: Boolean = true,
    val saving: Boolean = false,
    val error: Throwable? = null,
    /** Writing a review needs an account; builds without accounts only show them. */
    val canWrite: Boolean = true,
)

sealed interface BookReviewsEvent {
    data object SignIn : BookReviewsEvent
    data class Message(val text: Int) : BookReviewsEvent
}

/** «نظر خواننده‌ها» on a store book's page. */
@HiltViewModel
class BookReviewsViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    private val store: StoreRepository,
    private val auth: AuthRepository,
    private val analytics: Analytics,
    private val flags: FeatureFlags,
) : ViewModel() {
    private val bookId: String = savedStateHandle.toRoute<StoreBookRoute>().bookId
    private val _state = MutableStateFlow(BookReviewsUiState(canWrite = flags.isAuthEnabled))
    val state: StateFlow<BookReviewsUiState> = _state.asStateFlow()
    private val events = Channel<BookReviewsEvent>(Channel.BUFFERED)
    val eventFlow: Flow<BookReviewsEvent> = events.receiveAsFlow()

    private var signedIn = false

    init {
        load()
        viewModelScope.launch { auth.authState.collect { signedIn = it is AuthState.SignedIn } }
    }

    /** True when the reader may write now; without an account they are asked to sign in first. */
    fun startWriting(): Boolean {
        if (!flags.isAuthEnabled) return false
        if (!signedIn) events.trySend(BookReviewsEvent.SignIn)
        return signedIn
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(loading = it.reviews == null, error = null) }
            try {
                val r = store.reviews(bookId)
                _state.update { it.copy(loading = false, reviews = r) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e) }
            }
        }
    }

    fun save(stars: Int, body: String) = act {
        val r = store.saveReview(bookId, stars, body)
        analytics.track("book_review_saved", "book_detail", mapOf("book_id" to bookId, "stars" to stars, "words" to body.isNotBlank()))
        _state.update { it.copy(reviews = r) }
        events.send(BookReviewsEvent.Message(R.string.reviews_saved))
    }

    fun deleteMine() = act {
        _state.update { it.copy(reviews = store.deleteReview(bookId)) }
        events.send(BookReviewsEvent.Message(R.string.reviews_deleted))
    }

    fun report(reviewId: String, reason: String) = act {
        store.reportReview(reviewId, reason)
        events.send(BookReviewsEvent.Message(R.string.reviews_reported))
    }

    private fun act(block: suspend () -> Unit) {
        if (_state.value.saving) return
        viewModelScope.launch {
            _state.update { it.copy(saving = true) }
            try {
                block()
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Unauthorized) {
                events.send(BookReviewsEvent.SignIn)
            } catch (e: Exception) {
                events.send(BookReviewsEvent.Message(errorMessageRes(e)))
            } finally {
                _state.update { it.copy(saving = false) }
            }
        }
    }
}

/** The reviews section of a store book's page: the average, the reader's own review, everyone's words. */
@Composable
internal fun BookReviewsSection(onSignIn: () -> Unit, onAuthor: (String) -> Unit = {}, viewModel: BookReviewsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val context = LocalContext.current
    var message by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(viewModel) {
        viewModel.eventFlow.collect { e ->
            when (e) {
                BookReviewsEvent.SignIn -> onSignIn()
                is BookReviewsEvent.Message -> message = context.getString(e.text)
            }
        }
    }
    var writing by rememberSaveable { mutableStateOf(false) }
    var reporting by remember { mutableStateOf<String?>(null) }
    BookReviewsContent(
        state = state,
        message = message,
        onWrite = { if (viewModel.startWriting()) writing = true },
        onReport = { reporting = it },
        onRetry = viewModel::load,
        onAuthor = onAuthor,
    )
    if (writing) {
        val mine = state.reviews?.mine
        ReviewDialog(
            initialStars = mine?.stars ?: 0,
            initialBody = mine?.body.orEmpty(),
            canDelete = mine != null,
            onDismiss = { writing = false },
            onSave = { stars, body -> writing = false; viewModel.save(stars, body) },
            onDelete = { writing = false; viewModel.deleteMine() },
        )
    }
    reporting?.let { id ->
        ReportDialog(onDismiss = { reporting = null }, onReport = { reason -> reporting = null; viewModel.report(id, reason) })
    }
}

@Composable
internal fun BookReviewsContent(
    state: BookReviewsUiState,
    message: String?,
    onWrite: () -> Unit,
    onReport: (String) -> Unit,
    onRetry: () -> Unit,
    onAuthor: (String) -> Unit = {},
) {
    val locale = currentLocale()
    var showAll by rememberSaveable { mutableStateOf(false) }
    Column(Modifier.fillMaxWidth().testTag("book_reviews"), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
        Text(stringResource(R.string.reviews_title), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        val r = state.reviews
        when {
            r == null && state.loading -> Text(stringResource(R.string.reviews_loading), color = MaterialTheme.colorScheme.onSurfaceVariant)
            r == null -> TextButton(onClick = onRetry, contentPadding = androidx.compose.foundation.layout.PaddingValues(0.dp)) {
                Text(stringResource(errorMessageRes(state.error)) + " · " + stringResource(com.mid.varagh.core.designsystem.R.string.common_retry))
            }
            else -> {
                Summary(r)
                if (state.canWrite) {
                    OutlinedButton(onClick = onWrite, enabled = !state.saving, modifier = Modifier.fillMaxWidth().testTag("write_review")) {
                        Icon(VaraghIcons.Star, contentDescription = null, modifier = Modifier.size(18.dp))
                        Text(
                            stringResource(if (r.mine != null) R.string.reviews_edit_mine else R.string.reviews_write),
                            modifier = Modifier.padding(start = 6.dp),
                        )
                    }
                }
                message?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
                if (r.items.isEmpty()) {
                    Text(stringResource(R.string.reviews_empty), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                val shown = r.items.take(COLLAPSED)
                shown.forEachIndexed { i, review ->
                    if (i > 0) HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)
                    ReviewItem(review, onReport = { onReport(review.id) }, onAuthor = onAuthor)
                }
                if (r.items.size > COLLAPSED) {
                    ViewAllButton(stringResource(R.string.reviews_show_all, formatNumber(r.items.size.toLong(), locale)), onClick = { showAll = true })
                }
            }
        }
    }
    if (showAll) {
        CommentsPage(stringResource(R.string.reviews_title), onBack = { showAll = false }) {
            items(state.reviews?.items.orEmpty(), key = { it.id }) { review ->
                Column(Modifier.padding(horizontal = VaraghSpacing.ScreenGutter)) {
                    ReviewItem(review, onReport = { onReport(review.id) },
                        onAuthor = { showAll = false; onAuthor(it) })
                    HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)
                }
            }
        }
    }
}

@Composable
private fun Summary(r: BookReviews) {
    val locale = currentLocale()
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
        Column(horizontalAlignment = Alignment.CenterHorizontally) {
            Text(r.average?.let { String.format(locale, "%.1f", it) } ?: "—", style = MaterialTheme.typography.displaySmall, fontWeight = FontWeight.Black)
            Stars(r.average?.let { Math.round(it).toInt() } ?: 0, size = 14)
            Text(
                stringResource(R.string.reviews_count, formatNumber(r.count.toLong(), locale)),
                style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
            val top = (r.stars.values.maxOrNull() ?: 0).coerceAtLeast(1)
            for (s in 5 downTo 1) {
                val n = r.stars[s] ?: 0
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(formatNumber(s.toLong(), locale), style = MaterialTheme.typography.labelSmall, modifier = Modifier.width(12.dp))
                    Box(Modifier.weight(1f).height(6.dp).clip(RoundedCornerShape(3.dp)).background(MaterialTheme.colorScheme.surfaceVariant)) {
                        Box(Modifier.fillMaxWidth(n.toFloat() / top).height(6.dp).clip(RoundedCornerShape(3.dp)).background(MaterialTheme.colorScheme.primary))
                    }
                }
            }
        }
    }
}

@Composable
private fun Stars(count: Int, size: Int = 16) {
    Row {
        for (i in 1..5) {
            Icon(
                if (i <= count) VaraghIcons.Star else VaraghIcons.StarOutline, contentDescription = null,
                tint = MaterialTheme.colorScheme.onSurface, modifier = Modifier.size(size.dp),
            )
        }
    }
}

@Composable
private fun ReviewItem(review: BookReview, onReport: () -> Unit, onAuthor: (String) -> Unit) {
    val dates = rememberDateFormatter()
    var menu by remember { mutableStateOf(false) }
    val username = review.author?.username.orEmpty()
    val authorClick = if (username.isBlank()) Modifier else Modifier.clickable { onAuthor(username) }
    val name = review.author?.displayName ?: stringResource(R.string.reviews_someone)
    Column(Modifier.fillMaxWidth().padding(vertical = 2.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
            Box(Modifier.size(32.dp).clip(CircleShape).then(authorClick).background(MaterialTheme.colorScheme.surfaceVariant), contentAlignment = Alignment.Center) {
                Text(name.take(1).uppercase(), style = MaterialTheme.typography.labelLarge)
                review.author?.avatarUrl?.let { AsyncImage(model = it, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.size(32.dp)) }
            }
            Column(Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(if (review.mine) stringResource(R.string.reviews_mine, name) else name,
                        style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, modifier = authorClick)
                    GoldMemberCheck(review.author?.goldUntil)
                }
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    if (review.stars > 0) Stars(review.stars, size = 12)
                    Text(dates.date(review.updatedAt), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            if (!review.mine) {
                Box {
                    IconButton(onClick = { menu = true }, modifier = Modifier.size(32.dp)) {
                        Icon(VaraghIcons.Report, contentDescription = stringResource(R.string.reviews_report), modifier = Modifier.size(18.dp),
                            tint = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                        DropdownMenuItem(text = { Text(stringResource(R.string.reviews_report)) }, onClick = { menu = false; onReport() })
                    }
                }
            }
        }
        if (review.hidden) {
            Text(stringResource(R.string.reviews_hidden_note), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error)
        }
        review.body?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
    }
}

@Composable
private fun ReviewDialog(
    initialStars: Int,
    initialBody: String,
    canDelete: Boolean,
    onDismiss: () -> Unit,
    onSave: (Int, String) -> Unit,
    onDelete: () -> Unit,
) {
    var stars by rememberSaveable { mutableIntStateOf(initialStars) }
    var body by rememberSaveable { mutableStateOf(initialBody) }
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag("review_dialog"),
        title = { Text(stringResource(R.string.reviews_dialog_title)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small)) {
                Row {
                    for (n in 1..5) {
                        IconButton(onClick = { stars = n }, modifier = Modifier.testTag("review_star_$n")) {
                            Icon(
                                if (n <= stars) VaraghIcons.Star else VaraghIcons.StarOutline,
                                contentDescription = stringResource(R.string.reviews_star, n), tint = MaterialTheme.colorScheme.onSurface,
                            )
                        }
                    }
                }
                OutlinedTextField(
                    value = body,
                    onValueChange = { if (it.length <= 2000) body = it },
                    placeholder = { Text(stringResource(R.string.reviews_body_hint)) },
                    modifier = Modifier.fillMaxWidth().heightIn(min = 120.dp).testTag("review_body"),
                )
                if (canDelete) {
                    TextButton(onClick = onDelete) { Text(stringResource(R.string.reviews_delete), color = MaterialTheme.colorScheme.error) }
                }
            }
        },
        confirmButton = {
            TextButton(onClick = { onSave(stars, body) }, enabled = stars in 1..5, modifier = Modifier.testTag("review_save")) {
                Text(stringResource(R.string.reviews_save))
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.reviews_cancel)) } },
    )
}

@Composable
private fun ReportDialog(onDismiss: () -> Unit, onReport: (String) -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.reviews_report)) },
        text = {
            Column {
                listOf(
                    "SPOILER" to R.string.reviews_reason_spoiler, "INAPPROPRIATE" to R.string.reviews_reason_inappropriate,
                    "SPAM" to R.string.reviews_reason_spam, "OTHER" to R.string.reviews_reason_other,
                ).forEach { (key, label) ->
                    TextButton(onClick = { onReport(key) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(label)) }
                }
            }
        },
        confirmButton = {},
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.reviews_cancel)) } },
    )
}

private const val COLLAPSED = 3
