package com.mid.varagh.feature.profile.setup

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.animation.AnimatedContent
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.AvatarStore
import com.mid.varagh.core.domain.repository.ProfileSetupRepository
import com.mid.varagh.core.domain.repository.UserProfileRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.UserProfile
import com.mid.varagh.feature.profile.ProfileViewModel
import com.mid.varagh.feature.profile.R
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.io.File
import javax.inject.Inject

/** How complete a reader's own profile is: photo, name, username, a few words. */
fun profileChecklist(p: UserProfile): Map<String, Boolean> = linkedMapOf(
    "photo" to (p.avatarPath != null),
    "name" to p.displayName.isNotBlank(),
    "username" to p.username.isNotBlank(),
    "bio" to p.bio.isNotBlank(),
)

fun profileCompleteness(p: UserProfile): Int = profileChecklist(p).values.count { it } * 100 / 4

/** Whether to open the first-run guide: not done or skipped yet, and the profile is not complete. */
@HiltViewModel
class ProfileSetupGateViewModel @Inject constructor(
    setup: ProfileSetupRepository,
    profiles: UserProfileRepository,
    auth: AuthRepository,
    flags: FeatureFlags,
) : ViewModel() {
    /** Only for a signed-in reader: a guest has no profile to complete (the guest card asks them to sign in instead). */
    val shouldShow: StateFlow<Boolean> = combine(setup.done, profiles.observeProfile(), auth.authState) { done, p, a ->
        !done && profileCompleteness(p) < 100 && (!flags.isAuthEnabled || a is AuthState.SignedIn)
    }.stateIn(viewModelScope, SharingStarted.Eagerly, false)
}

enum class SetupStep { HELLO, ABOUT, ROLE }

data class SetupUiState(
    val step: SetupStep = SetupStep.HELLO,
    val name: String = "",
    val username: String = "",
    val bio: String = "",
    val avatarPath: String? = null,
    val loaded: Boolean = false,
)

@HiltViewModel
class ProfileSetupViewModel @Inject constructor(
    private val profiles: UserProfileRepository,
    private val avatars: AvatarStore,
    private val setup: ProfileSetupRepository,
    private val analytics: Analytics,
    val featureFlags: FeatureFlags,
) : ViewModel() {
    private val state = MutableStateFlow(SetupUiState())
    val uiState: StateFlow<SetupUiState> = state.asStateFlow()

    init {
        viewModelScope.launch {
            val p = profiles.observeProfile().first()
            state.update { it.copy(name = p.displayName, username = p.username, bio = p.bio, avatarPath = p.avatarPath, loaded = true) }
            analytics.track("profile_setup_shown", SCREEN)
        }
    }

    fun onName(v: String) = state.update { it.copy(name = v.take(ProfileViewModel.MAX_NAME)) }
    fun onUsername(v: String) = state.update { it.copy(username = ProfileViewModel.normalizeUsername(v)) }
    fun onBio(v: String) = state.update { it.copy(bio = v.take(ProfileViewModel.MAX_BIO)) }

    fun onAvatar(uri: String) {
        viewModelScope.launch {
            runCatching {
                val old = state.value.avatarPath
                val path = avatars.saveAvatar(uri)
                profiles.updateProfile { it.copy(avatarPath = path) }
                avatars.deleteAvatar(old)
                state.update { it.copy(avatarPath = path) }
            }
        }
    }

    /** Saves what was typed and goes on; after the last step the guide is done. */
    fun next(then: () -> Unit = {}) {
        viewModelScope.launch {
            val s = state.value
            runCatching {
                profiles.updateProfile { it.copy(displayName = s.name.trim(), username = s.username, bio = s.bio.trim()) }
            }
            val next = SetupStep.entries.getOrNull(s.step.ordinal + 1)
            if (next == null) {
                finish("done")
                then()
            } else {
                state.update { it.copy(step = next) }
            }
        }
    }

    fun back() = state.update { s -> s.copy(step = SetupStep.entries.getOrNull(s.step.ordinal - 1) ?: s.step) }

    fun finish(how: String) {
        viewModelScope.launch {
            setup.markDone()
            analytics.track("profile_setup_finished", SCREEN, mapOf("how" to how, "step" to state.value.step.name.lowercase()))
        }
    }

    private companion object {
        const val SCREEN = "profile_setup"
    }
}

/**
 * The first-run guide: a photo and a name, a username and a few words, then "reader or creator?" (a creator goes on
 * to business mode). Every step can be skipped; the guide does not come back once finished or skipped.
 */
@Composable
internal fun ProfileSetupRoute(onClose: () -> Unit, onCreator: (() -> Unit)?, viewModel: ProfileSetupViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri -> uri?.let { viewModel.onAvatar(it.toString()) } }
    ProfileSetupScreen(
        state = state,
        onPickAvatar = { picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) },
        onName = viewModel::onName, onUsername = viewModel::onUsername, onBio = viewModel::onBio,
        onNext = { viewModel.next(onClose) },
        onBack = viewModel::back,
        onSkip = { viewModel.finish("skipped"); onClose() },
        onCreator = onCreator?.let { open -> { viewModel.next { onClose(); open() } } },
        showUsername = viewModel.featureFlags.useRemoteBackend,
    )
}

@Composable
internal fun ProfileSetupScreen(
    state: SetupUiState,
    onPickAvatar: () -> Unit,
    onName: (String) -> Unit,
    onUsername: (String) -> Unit,
    onBio: (String) -> Unit,
    onNext: () -> Unit,
    onBack: () -> Unit,
    onSkip: () -> Unit,
    onCreator: (() -> Unit)?,
    showUsername: Boolean = true,
) {
    Column(
        Modifier.fillMaxSize().background(MaterialTheme.colorScheme.background)
            .statusBarsPadding().navigationBarsPadding().imePadding().testTag("profile_setup"),
    ) {
        Row(Modifier.fillMaxWidth().padding(horizontal = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            if (state.step != SetupStep.HELLO) TextButton(onClick = onBack) { Text(stringResource(R.string.setup_back), color = MaterialTheme.colorScheme.onSurfaceVariant) }
            Spacer(Modifier.weight(1f))
            TextButton(onClick = onSkip, modifier = Modifier.testTag("setup_skip")) { Text(stringResource(R.string.setup_skip), color = MaterialTheme.colorScheme.onSurfaceVariant) }
        }
        LinearProgressIndicator(
            progress = { (state.step.ordinal + 1) / SetupStep.entries.size.toFloat() },
            modifier = Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter).height(6.dp).clip(RoundedCornerShape(3.dp)),
        )
        AnimatedContent(state.step, modifier = Modifier.weight(1f), label = "setup") { step ->
            Column(
                Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(VaraghSpacing.ScreenGutter),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            ) {
                when (step) {
                    SetupStep.HELLO -> {
                        Title(R.string.setup_hello_title, R.string.setup_hello_body)
                        Box(
                            Modifier.size(132.dp).clip(CircleShape).border(2.dp, MaterialTheme.colorScheme.outline, CircleShape).background(MaterialTheme.colorScheme.surfaceVariant)
                                .clickable(onClick = onPickAvatar).testTag("setup_avatar"),
                            contentAlignment = Alignment.Center,
                        ) {
                            if (state.avatarPath != null) {
                                AsyncImage(model = File(state.avatarPath), contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize())
                            } else {
                                Column(horizontalAlignment = Alignment.CenterHorizontally) {
                                    Icon(VaraghIcons.ProfileOutlined, contentDescription = null, modifier = Modifier.size(44.dp))
                                    Text(stringResource(R.string.setup_add_photo), style = MaterialTheme.typography.labelMedium)
                                }
                            }
                        }
                        Input(state.name, onName, R.string.setup_name, "setup_name")
                    }
                    SetupStep.ABOUT -> {
                        Title(R.string.setup_about_title, R.string.setup_about_body)
                        if (showUsername) Input(state.username, onUsername, R.string.setup_username, "setup_username", ltr = true, prefix = "@")
                        Input(state.bio, onBio, R.string.setup_bio, "setup_bio", singleLine = false)
                    }
                    SetupStep.ROLE -> {
                        Title(R.string.setup_role_title, R.string.setup_role_body)
                        RoleCard("📚", R.string.setup_role_reader, R.string.setup_role_reader_body, "setup_reader", onNext)
                        if (onCreator != null) RoleCard("🎙", R.string.setup_role_creator, R.string.setup_role_creator_body, "setup_creator", onCreator)
                    }
                }
            }
        }
        if (state.step != SetupStep.ROLE) {
            Button(
                onClick = onNext,
                modifier = Modifier.fillMaxWidth().padding(VaraghSpacing.ScreenGutter).height(54.dp).testTag("setup_next"),
            ) { Text(stringResource(R.string.setup_next), fontWeight = FontWeight.Bold) }
        }
    }
}

@Composable
private fun Title(title: Int, body: Int) {
    Spacer(Modifier.height(VaraghSpacing.Large))
    Text(stringResource(title), style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Black, textAlign = TextAlign.Center)
    Text(stringResource(body), color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodyLarge, textAlign = TextAlign.Center)
    Spacer(Modifier.height(VaraghSpacing.Small))
}

@Composable
private fun Input(value: String, onChange: (String) -> Unit, label: Int, tag: String, singleLine: Boolean = true, ltr: Boolean = false, prefix: String? = null) {
    OutlinedTextField(
        value = value, onValueChange = onChange, label = { Text(stringResource(label)) }, singleLine = singleLine, minLines = if (singleLine) 1 else 3,
        prefix = prefix?.let { { Text(it) } },
        textStyle = MaterialTheme.typography.bodyLarge.copy(textDirection = if (ltr) TextDirection.Ltr else TextDirection.Content),
        modifier = Modifier.fillMaxWidth().testTag(tag),
    )
}

@Composable
private fun RoleCard(emoji: String, title: Int, body: Int, tag: String, onClick: () -> Unit) {
    Row(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(24.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
            .border(1.dp, MaterialTheme.colorScheme.outlineVariant, RoundedCornerShape(24.dp)).clickable(onClick = onClick).padding(VaraghSpacing.Large).testTag(tag),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Text(emoji, style = MaterialTheme.typography.headlineMedium)
        Column(Modifier.weight(1f)) {
            Text(stringResource(title), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            Text(stringResource(body), color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodySmall)
        }
        Icon(VaraghIcons.Chevron, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}
