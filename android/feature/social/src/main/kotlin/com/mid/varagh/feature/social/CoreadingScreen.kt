package com.mid.varagh.feature.social

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.navigation.toRoute
import com.mid.varagh.core.designsystem.component.*
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.Coreading
import com.mid.varagh.core.model.CoreadingGroup
import com.mid.varagh.feature.social.navigation.CoreadingRoute
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject
import kotlin.math.roundToInt

@HiltViewModel
internal class CoreadingViewModel @Inject constructor(
    savedState: SavedStateHandle,
    private val social: SocialRepository,
) : ViewModel() {
    val route = savedState.toRoute<CoreadingRoute>()
    val plan = MutableStateFlow<Coreading?>(null)
    val error = MutableStateFlow<Throwable?>(null)
    val busy = MutableStateFlow(false)

    fun refresh() = run { social.coreading(route.bookId) }

    fun change(action: String, groupId: String? = null, name: String? = null, days: Int? = null, username: String? = null) =
        run { social.changeCoreading(route.bookId, action, groupId, name, days, username?.trim()?.removePrefix("@")) }

    private fun run(action: suspend () -> Coreading) {
        if (busy.value) return
        busy.value = true
        viewModelScope.launch {
            error.value = null
            try {
                plan.value = action()
            } catch (failure: CancellationException) {
                throw failure
            } catch (failure: Exception) {
                error.value = failure
            } finally {
                busy.value = false
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun CoreadingScreen(
    onBack: () -> Unit,
    onSignIn: () -> Unit,
    onProfile: (String) -> Unit,
    onChat: (CoreadingGroup, String) -> Unit,
    viewModel: CoreadingViewModel = hiltViewModel(),
) {
    val plan by viewModel.plan.collectAsStateWithLifecycle()
    val error by viewModel.error.collectAsStateWithLifecycle()
    val busy by viewModel.busy.collectAsStateWithLifecycle()
    var form by rememberSaveable { mutableStateOf<String?>(null) }
    LaunchedEffect(Unit) { viewModel.refresh() }
    androidx.lifecycle.compose.LifecycleEventEffect(androidx.lifecycle.Lifecycle.Event.ON_RESUME) { viewModel.refresh() }

    Scaffold(topBar = {
        TopAppBar(title = { Text(stringResource(R.string.coreading_title)) }, navigationIcon = {
            IconButton(onClick = onBack) { Icon(VaraghIcons.Back, stringResource(com.mid.varagh.core.designsystem.R.string.common_back)) }
        }, actions = {
            TextButton(onClick = viewModel::refresh, enabled = !busy) { Text(stringResource(R.string.coreading_refresh)) }
        })
    }) { padding ->
        LazyColumn(Modifier.fillMaxSize().padding(padding), contentPadding = PaddingValues(20.dp),
            verticalArrangement = Arrangement.spacedBy(16.dp)) {
            if (busy) item { LinearProgressIndicator(Modifier.fillMaxWidth()) }
            error?.let { failure ->
                item {
                    Text(stringResource(errorMessageRes(failure)), color = MaterialTheme.colorScheme.error)
                    if (failure is VaraghException.Unauthorized) {
                        TextButton(onClick = onSignIn) { Text(stringResource(R.string.social_sign_in)) }
                    }
                }
            }
            val current = plan
            if (current != null) {
                item {
                    Text(current.title, style = MaterialTheme.typography.headlineSmall)
                    Text(stringResource(R.string.coreading_privacy), color = MaterialTheme.colorScheme.onSurfaceVariant)
                    Button(onClick = { form = "" }, enabled = !busy) { Text(stringResource(R.string.coreading_create)) }
                }
                items(current.invites, key = { "invite-" + it.id }) { invitation ->
                    VaraghCard(title = stringResource(R.string.coreading_invited, invitation.name)) {
                        invitation.ownerUsername?.let { username ->
                            TextButton(onClick = { onProfile(username) }) {
                                Text(stringResource(R.string.coreading_inviter_profile, invitation.ownerName ?: username))
                            }
                        }
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            Button(onClick = { viewModel.change("accept", invitation.id) }, enabled = !busy) {
                                Text(stringResource(R.string.coreading_accept))
                            }
                            TextButton(onClick = { viewModel.change("decline", invitation.id) }, enabled = !busy) {
                                Text(stringResource(R.string.coreading_decline))
                            }
                        }
                    }
                }
                items(current.groups, key = { it.id }) { group ->
                    CoreadingGroupCard(group, busy, onProfile,
                        onChat = { onChat(group, current.title) },
                        onInvite = { form = group.id },
                        onLeave = { viewModel.change("leave", group.id) })
                }
            }
        }
    }

    form?.let { groupId ->
        CoreadingForm(
            creating = groupId.isEmpty(), initialUsername = viewModel.route.invitee.orEmpty(),
            onDismiss = { form = null },
            onSubmit = { name, days, username ->
                form = null
                if (groupId.isEmpty()) viewModel.change("create", name = name, days = days, username = username.takeIf(String::isNotBlank))
                else viewModel.change("invite", groupId, username = username)
            },
        )
    }
}

@Composable
private fun CoreadingGroupCard(group: CoreadingGroup, busy: Boolean, onProfile: (String) -> Unit, onInvite: () -> Unit, onLeave: () -> Unit, onChat: () -> Unit) {
    val locale = currentLocale()
    fun number(n: Int) = formatNumber(n.toLong(), locale)
    VaraghCard(title = group.name) {
        Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Text(stringResource(R.string.coreading_day, number(group.day), number(group.days)),
                style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary)
            Text(stringResource(R.string.coreading_target, number((group.target * 100).roundToInt())),
                style = MaterialTheme.typography.titleLarge)
            VaraghProgressBar(group.target)
            Button(onClick = onChat, modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(R.string.coreading_chat))
            }
            group.members.sortedWith(compareByDescending<com.mid.varagh.core.model.CoreadingMember> { it.me }
                .thenByDescending { it.progress }).forEach { person ->
                val pace = when (person.pace) {
                    "behind" -> R.string.coreading_behind
                    "ahead" -> R.string.coreading_ahead
                    else -> R.string.coreading_on_track
                }
                HorizontalDivider()
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                    Column(Modifier.weight(1f)) {
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            TextButton(onClick = { onProfile(person.username) }, contentPadding = PaddingValues(0.dp)) {
                                Text(if (person.me) stringResource(R.string.coreading_you) else person.name)
                            }
                            GoldMemberCheck(person.goldUntil)
                        }
                        VaraghProgressBar(person.progress)
                    }
                    Column(horizontalAlignment = Alignment.End) {
                        Text(stringResource(R.string.coreading_percent, number((person.progress * 100).roundToInt())))
                        Text(stringResource(pace), style = MaterialTheme.typography.labelMedium,
                            color = if (person.pace == "behind") MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.primary)
                    }
                }
            }
            TextButton(onClick = if (group.owner) onInvite else onLeave, enabled = !busy) {
                Text(stringResource(if (group.owner) R.string.coreading_invite else R.string.coreading_leave))
            }
        }
    }
}

@Composable
private fun CoreadingForm(creating: Boolean, initialUsername: String, onDismiss: () -> Unit, onSubmit: (String, Int, String) -> Unit) {
    var name by rememberSaveable { mutableStateOf("") }
    var days by rememberSaveable { mutableStateOf("14") }
    var username by rememberSaveable { mutableStateOf(initialUsername) }
    val duration = days.map { it.digitToIntOrNull()?.toString() ?: "" }.joinToString("").toIntOrNull()
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(if (creating) R.string.coreading_create else R.string.coreading_invite)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                if (creating) {
                    OutlinedTextField(name, { name = it.take(80) }, label = { Text(stringResource(R.string.coreading_name)) }, singleLine = true)
                    OutlinedTextField(days, { days = it.filter(Char::isDigit).take(2) }, label = { Text(stringResource(R.string.coreading_days)) },
                        singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
                }
                OutlinedTextField(username, { username = it.take(64) }, label = { Text(stringResource(R.string.coreading_username)) }, singleLine = true)
            }
        },
        confirmButton = {
            TextButton(
                onClick = { onSubmit(name.trim(), duration ?: 14, username.trim()) },
                enabled = if (creating) name.isNotBlank() && duration != null && duration in 2..90 else username.isNotBlank(),
            ) { Text(stringResource(if (creating) R.string.coreading_create else R.string.coreading_invite)) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.coreading_cancel)) } },
    )
}
