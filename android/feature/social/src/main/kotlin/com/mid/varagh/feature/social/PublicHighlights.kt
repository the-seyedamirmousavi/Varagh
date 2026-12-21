package com.mid.varagh.feature.social

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.CommentReplyButton
import com.mid.varagh.core.designsystem.component.CommentsPage
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.PageAnnotation
import com.mid.varagh.core.model.PublicHighlight
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class PublicHighlightsViewModel @Inject constructor(
    private val social: SocialRepository,
    auth: AuthRepository,
) : ViewModel() {
    val authState = auth.authState

    suspend fun load(book: String, page: Int, edition: String) = social.publicHighlights(book, page, edition)
    suspend fun post(book: String, page: Int, edition: String, body: String, reply: String?, rects: List<List<Float>>) =
        social.postPublicHighlight(book, page, edition, body, reply, rects)
}

@Composable
fun PublicHighlightDiscussion(
    book: String,
    page: Int,
    edition: String,
    highlight: PageAnnotation?,
    number: Int,
    onDismiss: () -> Unit,
    onSignIn: () -> Unit,
    onProfile: (String) -> Unit,
    viewModel: PublicHighlightsViewModel = hiltViewModel(),
) {
    val auth by viewModel.authState.collectAsStateWithLifecycle(initialValue = null)
    val signedIn = auth is AuthState.SignedIn
    val publicThreadId = highlight?.id?.takeIf { it.startsWith("public:") }?.removePrefix("public:")
    var notes by remember(book, page, edition) { mutableStateOf<List<PublicHighlight>?>(null) }
    var error by remember(book, page, edition) { mutableStateOf<Throwable?>(null) }
    var reply by remember(highlight?.id) { mutableStateOf<PublicHighlight?>(null) }
    var draft by rememberSaveable(highlight?.id) { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    LaunchedEffect(book, page, edition, auth) {
        if (auth == null) return@LaunchedEffect
        try {
            error = null
            notes = viewModel.load(book, page, edition)
        } catch (failure: CancellationException) {
            throw failure
        } catch (failure: Exception) {
            error = failure
        }
    }

    val visibleNotes = notes.orEmpty().filter { note ->
        highlight == null || if (publicThreadId != null) {
            note.id == publicThreadId
        } else note.rects.any { box ->
            box.size == 4 && highlight.rects.any { rect ->
                val width = minOf(rect.right, box[2]) - maxOf(rect.left, box[0])
                val height = minOf(rect.bottom, box[3]) - maxOf(rect.top, box[1])
                width > 0 && height > 0 && width * height >=
                    minOf(rect.width * rect.height, (box[2] - box[0]) * (box[3] - box[1])) * .5f
            }
        }
    }
    val numberText = java.text.NumberFormat.getIntegerInstance().format(number)
    CommentsPage(
        title = if (highlight == null) stringResource(R.string.public_highlights)
            else stringResource(R.string.public_highlight_discussion, numberText),
        onBack = onDismiss,
        footer = {
            HorizontalDivider()
            Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 10.dp)) {
                if (!signedIn) {
                    if (auth != null) {
                        Button(onClick = onSignIn, modifier = Modifier.fillMaxWidth()) {
                            Text(stringResource(R.string.public_highlight_sign_in))
                        }
                    }
                } else if (highlight != null || reply != null) {
                    reply?.let { parent ->
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text(stringResource(R.string.coreading_chat_reply_to, parent.name),
                                modifier = Modifier.weight(1f), style = MaterialTheme.typography.labelMedium)
                            TextButton(onClick = { reply = null }, enabled = !busy) {
                                Text(stringResource(R.string.coreading_cancel))
                            }
                        }
                    }
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(
                            value = draft, onValueChange = { draft = it.take(1500) },
                            modifier = Modifier.weight(1f), enabled = !busy, maxLines = 4,
                            shape = MaterialTheme.shapes.large,
                            placeholder = { Text(stringResource(R.string.public_highlight_note)) },
                        )
                        TextButton(enabled = !busy && draft.isNotBlank(), onClick = {
                            busy = true
                            scope.launch {
                                try {
                                    error = null
                                    notes = viewModel.post(book, page, edition, draft, reply?.id ?: publicThreadId,
                                        highlight?.rects.orEmpty().map { listOf(it.left, it.top, it.right, it.bottom) })
                                    draft = ""
                                    reply = null
                                } catch (failure: CancellationException) {
                                    throw failure
                                } catch (failure: Exception) {
                                    error = failure
                                } finally {
                                    busy = false
                                }
                            }
                        }) { Text(stringResource(R.string.coreading_chat_send)) }
                    }
                }
            }
        },
    ) {
        item(key = "status") {
            Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp)) {
                val failure = error
                when {
                    failure != null -> {
                        Text(stringResource(errorMessageRes(failure)), color = MaterialTheme.colorScheme.error)
                    }
                    notes == null -> LinearProgressIndicator(Modifier.fillMaxWidth())
                    visibleNotes.isEmpty() -> Text(stringResource(if (highlight == null) R.string.public_highlights_no_page_comments else R.string.public_highlight_no_comments),
                        style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        items(visibleNotes, key = { it.id }) { note ->
            Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp)) {
                HighlightComment(note, onProfile, if (signedIn) { { reply = note } } else null)
                note.replies.forEach { answer ->
                    Box(Modifier.padding(start = 40.dp, top = 12.dp)) { HighlightComment(answer, onProfile) }
                }
            }
        }
    }
}

@Composable
private fun HighlightComment(note: PublicHighlight, onProfile: (String) -> Unit, onReply: (() -> Unit)? = null) {
    val openProfile = { onProfile(note.username) }
    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        ActivityAvatar(note.name, note.avatarUrl, openProfile)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
            Row(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalAlignment = Alignment.CenterVertically) {
                Text(note.name, modifier = Modifier.clickable(onClick = openProfile), style = MaterialTheme.typography.titleSmall)
                GoldMemberCheck(note.goldUntil)
            }
            Text(note.body, style = MaterialTheme.typography.bodyMedium)
            onReply?.let { CommentReplyButton(stringResource(R.string.coreading_chat_reply), onClick = it) }
        }
    }
}
