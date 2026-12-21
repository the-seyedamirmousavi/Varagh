package com.mid.varagh.feature.social

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.model.CoreadingInvitation
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
internal class CoreadingInboxViewModel @Inject constructor(private val social: SocialRepository) : ViewModel() {
    val items = MutableStateFlow<List<CoreadingInvitation>?>(null)
    val error = MutableStateFlow<Throwable?>(null)
    val busy = MutableStateFlow(false)

    fun refresh() = request { }
    fun respond(invite: CoreadingInvitation, accept: Boolean, completed: () -> Unit = {}) = request {
        social.changeCoreading(invite.bookId, if (accept) "accept" else "decline", invite.id)
        completed()
    }

    private fun request(action: suspend () -> Unit) {
        if (busy.value) return
        busy.value = true
        viewModelScope.launch {
            error.value = null
            try {
                action()
                items.value = social.coreadingInvitations()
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
internal fun CoreadingInboxScreen(onBack: () -> Unit, onBook: (String) -> Unit, onProfile: (String) -> Unit, onSignIn: () -> Unit,
    viewModel: CoreadingInboxViewModel = hiltViewModel()) {
    val invites by viewModel.items.collectAsStateWithLifecycle()
    val error by viewModel.error.collectAsStateWithLifecycle()
    val busy by viewModel.busy.collectAsStateWithLifecycle()
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { viewModel.refresh() }
    Scaffold(topBar = {
        TopAppBar(title = { Text(stringResource(R.string.coreading_invite_inbox)) }, navigationIcon = {
            IconButton(onClick = onBack) { Icon(VaraghIcons.Back, stringResource(com.mid.varagh.core.designsystem.R.string.common_back)) }
        })
    }) { padding ->
        LazyColumn(Modifier.fillMaxSize().padding(padding), contentPadding = PaddingValues(20.dp),
            verticalArrangement = Arrangement.spacedBy(14.dp)) {
            if (busy) item { LinearProgressIndicator(Modifier.fillMaxWidth()) }
            error?.let { failure ->
                item {
                    Text(stringResource(errorMessageRes(failure)))
                    TextButton(onClick = if (failure is VaraghException.Unauthorized) onSignIn else viewModel::refresh) {
                        Text(stringResource(if (failure is VaraghException.Unauthorized) R.string.social_sign_in else R.string.coreading_refresh))
                    }
                }
            }
            if (invites?.isEmpty() == true) item { Text(stringResource(R.string.coreading_no_invites)) }
            items(invites.orEmpty(), key = { it.id }) { invite ->
                VaraghCard(title = invite.name) {
                    Text(invite.bookTitle, style = MaterialTheme.typography.titleMedium)
                    TextButton(onClick = { onProfile(invite.ownerUsername) }) {
                        Text(stringResource(R.string.coreading_inviter_profile, invite.ownerName.ifBlank { invite.ownerUsername }))
                    }
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        Button(onClick = { viewModel.respond(invite, true) { onBook(invite.bookId) } }, enabled = !busy) {
                            Text(stringResource(R.string.coreading_accept))
                        }
                        TextButton(onClick = { viewModel.respond(invite, false) }, enabled = !busy) {
                            Text(stringResource(R.string.coreading_decline))
                        }
                    }
                }
            }
        }
    }
}
