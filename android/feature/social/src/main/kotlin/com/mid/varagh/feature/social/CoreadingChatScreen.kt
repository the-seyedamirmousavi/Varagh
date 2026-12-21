package com.mid.varagh.feature.social

import com.mid.varagh.core.designsystem.component.CommentReplyButton
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.repeatOnLifecycle
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.CoreadingMessage
import com.mid.varagh.core.model.CoreadingMessages
import com.mid.varagh.feature.social.navigation.CoreadingChatRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import java.util.UUID
import javax.inject.Inject

@HiltViewModel
internal class CoreadingChatViewModel @Inject constructor(
    state: SavedStateHandle,
    private val repository: SocialRepository,
) : ViewModel() {
    val route = state.toRoute<CoreadingChatRoute>()
    val messages = MutableStateFlow<List<CoreadingMessage>?>(null)
    val before = MutableStateFlow<Long?>(null)
    val failure = MutableStateFlow<Throwable?>(null)
    val sending = MutableStateFlow(false)
    private var loading = false

    suspend fun refresh() {
        if (loading || sending.value) return
        loading = true
        try {
            val page = repository.coreadingMessages(route.groupId)
            if (messages.value == null || messages.value.orEmpty().size <= 40) before.value = page.before
            merge(page)
        } catch (error: CancellationException) {
            throw error
        } catch (error: Exception) {
            if (error is VaraghException.NotFound || error is VaraghException.Unauthorized) {
                messages.value = null
                before.value = null
            }
            failure.value = error
        } finally {
            loading = false
        }
    }

    fun older() {
        val cursor = before.value ?: return
        if (loading) return
        loading = true
        viewModelScope.launch {
            try {
                val page = repository.coreadingMessages(route.groupId, cursor)
                merge(page)
                before.value = page.before
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                failure.value = error
            } finally {
                loading = false
            }
        }
    }

    fun send(body: String, clientId: String, replyTo: Long?, spoiler: Boolean, sent: () -> Unit) {
        if (sending.value || body.isBlank()) return
        sending.value = true
        viewModelScope.launch {
            try {
                val page = repository.sendCoreadingMessage(route.groupId, body.trim(), clientId, replyTo, spoiler)
                if (messages.value.orEmpty().size <= 40) before.value = page.before
                merge(page)
                sent()
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                failure.value = error
            } finally {
                sending.value = false
            }
        }
    }

    private fun merge(page: CoreadingMessages) {
        messages.value = (messages.value.orEmpty() + page.items).associateBy { it.id }.values.sortedBy { it.id }
        failure.value = null
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun CoreadingChatScreen(onBack: () -> Unit, viewModel: CoreadingChatViewModel = hiltViewModel()) {
    val messages by viewModel.messages.collectAsStateWithLifecycle()
    val older by viewModel.before.collectAsStateWithLifecycle()
    val failure by viewModel.failure.collectAsStateWithLifecycle()
    val sending by viewModel.sending.collectAsStateWithLifecycle()
    val lifecycle = LocalLifecycleOwner.current.lifecycle
    val list = rememberLazyListState()
    val route = viewModel.route
    var draft by rememberSaveable { mutableStateOf("") }
    var spoiler by rememberSaveable { mutableStateOf(false) }
    var replyTo by rememberSaveable { mutableStateOf<Long?>(null) }
    var requestId by rememberSaveable { mutableStateOf(UUID.randomUUID().toString()) }

    LaunchedEffect(lifecycle, viewModel) {
        lifecycle.repeatOnLifecycle(Lifecycle.State.STARTED) {
            while (true) {
                viewModel.refresh()
                delay(6000)
            }
        }
    }

    val openPrompt = stringResource(R.string.coreading_chat_prompt_opinion)
    val chapterPrompt = stringResource(R.string.coreading_chat_prompt_chapter)
    val target = formatNumber(route.targetPercent.toLong(), currentLocale())
    Scaffold(
        modifier = Modifier.imePadding(),
        topBar = {
            TopAppBar(
                title = { Text(route.groupName, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    IconButton(onClick = onBack) {
                        Icon(VaraghIcons.Back, stringResource(com.mid.varagh.core.designsystem.R.string.common_back))
                    }
                },
            )
        },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            Surface(color = MaterialTheme.colorScheme.secondaryContainer, modifier = Modifier.fillMaxWidth()) {
                Column(Modifier.padding(horizontal = 20.dp, vertical = 12.dp)) {
                    Text(route.bookTitle, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    Text(stringResource(R.string.coreading_target, target), style = MaterialTheme.typography.bodySmall)
                }
            }
            failure?.let {
                Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error,
                    modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp))
            }
            val current = messages
            when {
                current == null -> Box(Modifier.weight(1f).fillMaxWidth(), contentAlignment = Alignment.Center) {
                    if (failure == null) CircularProgressIndicator()
                }
                current.isEmpty() -> Column(
                    Modifier.weight(1f).fillMaxWidth().padding(24.dp),
                    verticalArrangement = Arrangement.Center,
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    Text(stringResource(R.string.coreading_chat_empty), style = MaterialTheme.typography.titleMedium)
                    TextButton(onClick = { draft = openPrompt; requestId = UUID.randomUUID().toString() }) { Text(openPrompt) }
                    TextButton(onClick = { draft = chapterPrompt; requestId = UUID.randomUUID().toString() }) { Text(chapterPrompt) }
                }
                else -> LazyColumn(
                    Modifier.weight(1f).fillMaxWidth(),
                    state = list, reverseLayout = true, contentPadding = PaddingValues(16.dp),
                    verticalArrangement = Arrangement.spacedBy(10.dp),
                ) {
                    items(current.asReversed(), key = { it.id }) { message ->
                        ChatBubble(message) { replyTo = message.id; requestId = UUID.randomUUID().toString() }
                    }
                    if (older != null) item {
                        TextButton(onClick = viewModel::older) { Text(stringResource(R.string.coreading_chat_older)) }
                    }
                }
            }
            if (current != null) {
                HorizontalDivider()
                Column(Modifier.padding(horizontal = 16.dp, vertical = 8.dp)) {
                    replyTo?.let { id ->
                        val replied = current.firstOrNull { it.id == id }
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text(
                                stringResource(R.string.coreading_chat_reply_to, replied?.name.orEmpty()),
                                Modifier.weight(1f), style = MaterialTheme.typography.labelLarge,
                            )
                            TextButton(onClick = { replyTo = null; requestId = UUID.randomUUID().toString() }, enabled = !sending) {
                                Text(stringResource(R.string.coreading_cancel))
                            }
                        }
                    }
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(
                            value = draft,
                            onValueChange = { draft = it.take(1500); requestId = UUID.randomUUID().toString() },
                            label = { Text(stringResource(R.string.coreading_chat_message)) },
                            maxLines = 4, modifier = Modifier.weight(1f), enabled = !sending,
                        )
                        Button(
                            onClick = {
                                viewModel.send(draft, requestId, replyTo, spoiler) {
                                    draft = ""
                                    spoiler = false
                                    replyTo = null
                                    requestId = UUID.randomUUID().toString()
                                }
                            },
                            enabled = draft.isNotBlank() && !sending,
                        ) { Text(stringResource(R.string.coreading_chat_send)) }
                    }
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Checkbox(checked = spoiler, onCheckedChange = { spoiler = it; requestId = UUID.randomUUID().toString() }, enabled = !sending)
                        Text(stringResource(R.string.coreading_chat_spoiler), style = MaterialTheme.typography.labelMedium)
                    }
                }
            }
        }
    }
}

@Composable
private fun ChatBubble(message: CoreadingMessage, onReply: () -> Unit) {
    var revealed by rememberSaveable(message.id) { mutableStateOf(false) }
    val showBody = !message.spoiler || revealed || message.me
    Column(
        Modifier.fillMaxWidth(),
        horizontalAlignment = if (message.me) Alignment.End else Alignment.Start,
    ) {
        Surface(
            modifier = Modifier.fillMaxWidth(.86f),
            color = if (message.me) MaterialTheme.colorScheme.primaryContainer else MaterialTheme.colorScheme.surfaceVariant,
            shape = RoundedCornerShape(18.dp),
        ) {
            Column(Modifier.padding(horizontal = 14.dp, vertical = 8.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(if (message.me) stringResource(R.string.coreading_you) else message.name.orEmpty(),
                        style = MaterialTheme.typography.labelLarge)
                    GoldMemberCheck(message.goldUntil)
                }
                if (showBody) {
                    message.quoted?.let {
                        Text(it, style = MaterialTheme.typography.bodySmall, maxLines = 2, overflow = TextOverflow.Ellipsis,
                            color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    Text(message.body, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.padding(top = 4.dp))
                } else {
                    TextButton(onClick = { revealed = true }) { Text(stringResource(R.string.coreading_chat_reveal)) }
                }
                CommentReplyButton(stringResource(R.string.coreading_chat_reply), onClick = onReply)
            }
        }
    }
}
