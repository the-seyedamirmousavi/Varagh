package com.mid.varagh.feature.profile

import android.content.Intent
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SmallFloatingActionButton
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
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
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton
import com.mid.varagh.core.designsystem.component.VaraghStatRow
import com.mid.varagh.core.designsystem.component.VaraghTextButton
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.motion.AppearAnimated
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.FeatureFlags
import com.mid.varagh.core.model.PremiumOffer
import com.mid.varagh.core.model.PremiumStatus
import com.mid.varagh.core.model.UserProfile
import java.io.File
import com.mid.varagh.core.designsystem.R as DesignR

/**
 * The creator's page, drawn into the profile by «صداها» once business mode is on: one profile, not a profile and a
 * page. Every part draws nothing when it does not apply (business mode off, or a reader who is not signed in).
 */
class CreatorPageSlots(
    /** Inside the profile card, under the reader's numbers: what kind of creator, their numbers, record a new voice. */
    val header: @Composable () -> Unit,
    /** Below the card: the creator's recordings. */
    val works: @Composable () -> Unit,
    /** For a signed-in reader who is not a creator yet: how to publish their own voice. */
    val become: @Composable () -> Unit,
)

@Composable
internal fun ProfileScreenRoute(
    onSignIn: () -> Unit,
    onSettings: (() -> Unit)? = null,
    onInvite: (() -> Unit)? = null,
    onCompleteProfile: () -> Unit = {},
    /** The creator's page (business mode); it draws nothing while business mode is off. */
    creatorPage: CreatorPageSlots? = null,
    signedInProfile: (@Composable (String, () -> Unit) -> Unit)? = null,
    viewModel: ProfileViewModel = hiltViewModel(),
) {
    val hub by viewModel.hub.collectAsStateWithLifecycle()
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val account = state.auth as? AuthState.SignedIn
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    var welcome by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(viewModel) {
        viewModel.eventFlow.collect { event ->
            when (event) {
                is ProfileEvent.Failed -> snackbar.showSnackbar(context.getString(errorMessageRes(event.error)))
                is ProfileEvent.PremiumWelcome -> welcome = true
                is ProfileEvent.OpenPayment -> runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(event.url))) }
            }
        }
    }
    val premium by viewModel.premiumOffer.collectAsStateWithLifecycle()
    val sheetOpen by viewModel.purchaseSheet.collectAsStateWithLifecycle()
    val paymentStarting by viewModel.paymentStarting.collectAsStateWithLifecycle()
    LifecycleResumeEffect(viewModel) {
        viewModel.refreshPremium()
        onPauseOrDispose {}
    }
    if (sheetOpen) GoldPurchaseSheet(premium, paymentStarting, onBuy = viewModel::onBuy, onDismiss = viewModel::onGoldDismissed)
    if (welcome) GoldWelcomeDialog(onDismiss = { welcome = false })
    if (account != null && account.username.isNotBlank() && signedInProfile != null) {
        signedInProfile(account.username, viewModel::onOpenGold)
        androidx.compose.material3.SnackbarHost(snackbar)
        return
    }
    val avatarPicker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        uri?.let { viewModel.onAvatarPicked(it.toString()) }
    }
    ProfileScreen(
        state = state,
        premium = premium,
        flags = viewModel.featureFlags,
        snackbarHostState = snackbar,
        onPickAvatar = { avatarPicker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) },
        onSaveProfile = viewModel::onSaveProfile,
        onSignIn = onSignIn,
        onOpenGold = viewModel::onOpenGold,
        hub = hub,
        onSettings = onSettings,
        onInvite = onInvite,
        creatorPage = creatorPage,
        onCompleteProfile = onCompleteProfile,
    )
}

@Composable
internal fun ProfileScreen(
    state: ProfileUiState,
    premium: PremiumOffer?,
    flags: FeatureFlags,
    snackbarHostState: SnackbarHostState,
    onPickAvatar: () -> Unit,
    onSaveProfile: (String, String, String) -> Unit,
    onSignIn: () -> Unit,
    onOpenGold: () -> Unit = {},
    hub: VoicesHub? = null,
    onSettings: (() -> Unit)? = null,
    onInvite: (() -> Unit)? = null,
    onCompleteProfile: () -> Unit = {},
    creatorPage: CreatorPageSlots? = null,
    now: Long = System.currentTimeMillis(),
    animatePremium: Boolean = true,
) {
    val member = premium?.status?.takeIf { it.active }
    var editing by rememberSaveable { mutableStateOf(false) }
    // Not signed in on a build with accounts: a guest. No name, username or photo until the reader has an account.
    val guest = flags.isAuthEnabled && state.auth !is AuthState.SignedIn
    Scaffold(
        topBar = {
            VaraghTopAppBar(title = stringResource(R.string.profile_title), actions = {
                onSettings?.let {
                    androidx.compose.material3.IconButton(onClick = it, modifier = Modifier.testTag("profile_settings")) {
                        Icon(VaraghIcons.Settings, contentDescription = stringResource(R.string.profile_settings))
                    }
                }
            })
        },
        snackbarHost = { SnackbarHost(snackbarHostState) },
    ) { padding ->
        if (state.loading) {
            VaraghLoading(Modifier.padding(padding))
            return@Scaffold
        }
        Column(
            Modifier
                .fillMaxSize()
                .padding(padding)
                .verticalScroll(rememberScrollState())
                .padding(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
        ) {
            if (guest) {
                AppearAnimated(0) { GuestCard(state, onSignIn) }
                return@Column
            }
            AppearAnimated(0) {
                HeaderCard(
                    state, member, now, animatePremium, onPickAvatar, onEdit = { editing = true },
                    showUsername = flags.isPublicProfileEnabled,
                    // signed out: sign in first; no way of paying switched on in the panel: gold comes from inviting friends
                    onOpenGold = when {
                        state.auth is AuthState.SignedOut && flags.isAuthEnabled -> onSignIn
                        premium != null && premium.methods.isEmpty() && onInvite != null -> onInvite
                        else -> onOpenGold
                    }.takeIf { flags.isPremiumOfferVisible },
                    creator = creatorPage?.header?.takeIf { state.auth is AuthState.SignedIn },
                )
            }
            if (state.auth is AuthState.SignedOut && flags.isVoicesEnabled) {
                AppearAnimated(1) { GoldSignInCard(onSignIn) }
            }
            if (com.mid.varagh.feature.profile.setup.profileCompleteness(state.profile) < 100) {
                AppearAnimated(1) { CompletenessCard(state.profile, onCompleteProfile) }
            }
            if (creatorPage != null && state.auth is AuthState.SignedIn) {
                creatorPage.become()
                creatorPage.works()
            }
            if (onInvite != null && state.auth is AuthState.SignedIn) {
                AppearAnimated(1) { InviteRow(hub, onInvite) }
            }
        }
    }
    if (editing && !guest) {
        EditProfileDialog(
            profile = state.profile,
            showUsername = flags.isPublicProfileEnabled,
            onSave = { name, username, bio ->
                editing = false
                onSaveProfile(name, username, bio)
            },
            onDismiss = { editing = false },
        )
    }
}

@Composable
private fun HeaderCard(
    state: ProfileUiState,
    member: PremiumStatus?,
    now: Long,
    animate: Boolean,
    onPickAvatar: () -> Unit,
    onEdit: () -> Unit,
    showUsername: Boolean,
    onOpenGold: (() -> Unit)?,
    creator: (@Composable () -> Unit)? = null,
) {
    // A gold member's card is the same card, dressed in gold, with the membership at its foot.
    // A creator's page is part of the same card too: their kind, numbers and a new recording under the reader's numbers.
    if (member != null) {
        GoldProfileCard(animate) {
            HeaderContent(state, gold = true, onPickAvatar, onEdit, showUsername)
            creator?.invoke()
            GoldMembershipStrip(member, now, Modifier.padding(top = VaraghSpacing.Medium))
        }
    } else {
        VaraghCard(horizontalAlignment = Alignment.CenterHorizontally) {
            HeaderContent(state, gold = false, onPickAvatar, onEdit, showUsername, onOpenGold)
            creator?.invoke()

        }
    }
}

@Composable
private fun HeaderContent(state: ProfileUiState, gold: Boolean, onPickAvatar: () -> Unit, onEdit: () -> Unit, showUsername: Boolean, onOpenGold: (() -> Unit)? = null) {
    val profile = state.profile
    val locale = currentLocale()
    Box(contentAlignment = Alignment.BottomEnd) {
        GoldAvatarFrame(gold, Modifier.size(if (gold) 118.dp else 104.dp)) { Avatar(profile, Modifier.fillMaxSize()) }
        SmallFloatingActionButton(
            onClick = onPickAvatar,
            containerColor = MaterialTheme.colorScheme.primary,
            contentColor = MaterialTheme.colorScheme.onPrimary,
            modifier = Modifier.testTag("pick_avatar"),
        ) {
            Icon(VaraghIcons.Camera, contentDescription = stringResource(R.string.profile_change_photo))
        }
    }
    Text(
        text = profile.displayName.ifBlank { stringResource(R.string.profile_default_name) },
        style = MaterialTheme.typography.headlineSmall,
        textAlign = TextAlign.Center,
        modifier = Modifier
            .padding(top = VaraghSpacing.Medium)
            .testTag("profile_name"),
    )
    if (gold) GoldPill(Modifier.padding(top = VaraghSpacing.XSmall))
    if (showUsername && profile.username.isNotBlank()) {
        Text(
            "@${profile.username}",
            style = MaterialTheme.typography.bodyLarge.copy(textDirection = TextDirection.Ltr),
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    if (profile.bio.isNotBlank()) {
        Text(
            profile.bio,
            style = MaterialTheme.typography.bodyLarge,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(top = VaraghSpacing.Small),
        )
    }
    Row(verticalAlignment = Alignment.CenterVertically) {
        VaraghTextButton(text = stringResource(R.string.profile_edit), onClick = onEdit, modifier = Modifier.testTag("edit_profile"))
        onOpenGold?.let {
            VaraghTextButton(text = stringResource(R.string.gold_join_title), onClick = it, modifier = Modifier.testTag("gold_join"))
        }
    }
    VaraghStatRow(
        stats = listOf(
            formatNumber(state.stats.totalBooksFinished.toLong(), locale) to stringResource(R.string.profile_stat_finished),
            formatNumber(state.stats.totalPagesRead.toLong(), locale) to stringResource(R.string.profile_stat_pages),
            formatNumber(state.stats.currentStreakDays.toLong(), locale) to stringResource(R.string.profile_stat_streak),
        ),
        modifier = Modifier.padding(top = VaraghSpacing.Small),
    )
}

@Composable
private fun Avatar(profile: UserProfile, modifier: Modifier = Modifier) {
    Box(
        modifier
            .clip(CircleShape)
            .background(MaterialTheme.colorScheme.surfaceVariant),
        contentAlignment = Alignment.Center,
    ) {
        val initial = profile.displayName.trim().firstOrNull()?.uppercase()
        if (initial != null) {
            Text(initial, style = MaterialTheme.typography.displaySmall)
        } else {
            Icon(VaraghIcons.ProfileOutlined, contentDescription = null, modifier = Modifier.size(48.dp))
        }
        profile.avatarPath?.let {
            AsyncImage(
                model = File(it),
                contentDescription = stringResource(R.string.profile_photo),
                contentScale = ContentScale.Crop,
                modifier = Modifier.fillMaxSize(),
            )
        }
    }
}

@Composable
internal fun EditProfileScreenRoute(
    onBack: () -> Unit,
    viewModel: ProfileViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val context = LocalContext.current
    var saving by androidx.compose.runtime.remember { mutableStateOf(false) }
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        uri?.let { viewModel.onAvatarPicked(it.toString()) }
    }
    LaunchedEffect(viewModel) {
        viewModel.eventFlow.collect { event ->
            if (event is ProfileEvent.Failed) {
                saving = false
                snackbar.showSnackbar(context.getString(errorMessageRes(event.error)))
            }
        }
    }
    Scaffold(
        topBar = {
            com.mid.varagh.core.designsystem.component.VaraghTopAppBar(
                title = stringResource(R.string.profile_edit),
                onBack = onBack,
                backContentDescription = stringResource(DesignR.string.common_back),
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        if (state.loading || (viewModel.featureFlags.isAuthEnabled && state.auth == null)) {
            com.mid.varagh.core.designsystem.component.VaraghLoading(Modifier.padding(padding))
        } else {
            val profile = state.profile
            var name by rememberSaveable { mutableStateOf(profile.displayName) }
            var username by rememberSaveable { mutableStateOf(profile.username) }
            var bio by rememberSaveable { mutableStateOf(profile.bio) }
            val showUsername = viewModel.featureFlags.isPublicProfileEnabled
            val usernameValid = !showUsername || username == profile.username || ProfileViewModel.isValidUsername(username)
            Column(
                Modifier.padding(padding).fillMaxWidth().verticalScroll(rememberScrollState())
                    .padding(VaraghSpacing.ScreenGutter),
                verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
            ) {
                Column(Modifier.fillMaxWidth(), horizontalAlignment = Alignment.CenterHorizontally) {
                    Avatar(profile, Modifier.size(88.dp))
                    TextButton(onClick = {
                        picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
                    }, enabled = !saving) {
                        Text(stringResource(R.string.profile_change_avatar))
                    }
                }
                OutlinedTextField(name, { name = it.take(ProfileViewModel.MAX_NAME) },
                    modifier = Modifier.fillMaxWidth().testTag("field_name"), singleLine = true, enabled = !saving,
                    label = { Text(stringResource(R.string.profile_field_name)) })
                if (showUsername) {
                    OutlinedTextField(username, { username = it.take(USERNAME_INPUT_LIMIT) },
                        modifier = Modifier.fillMaxWidth(), singleLine = true, enabled = !saving, isError = !usernameValid,
                        textStyle = MaterialTheme.typography.bodyLarge.copy(textDirection = TextDirection.Ltr),
                        label = { Text(stringResource(R.string.profile_field_username)) },
                        supportingText = { Text(stringResource(R.string.profile_username_hint)) })
                }
                OutlinedTextField(bio, { bio = it.take(ProfileViewModel.MAX_BIO) },
                    modifier = Modifier.fillMaxWidth(), minLines = 3, maxLines = 5, enabled = !saving,
                    label = { Text(stringResource(R.string.profile_field_bio)) })
                com.mid.varagh.core.designsystem.component.VaraghPrimaryButton(
                    text = stringResource(DesignR.string.common_save),
                    onClick = {
                        saving = true
                        viewModel.saveProfile(name, username, bio, onBack)
                    },
                    enabled = usernameValid && !saving && (!viewModel.featureFlags.isAuthEnabled || state.auth is AuthState.SignedIn),
                    modifier = Modifier.fillMaxWidth().testTag("save_profile"),
                )
            }
        }
    }
}

@Composable
private fun EditProfileDialog(
    profile: UserProfile,
    showUsername: Boolean,
    onSave: (String, String, String) -> Unit,
    onDismiss: () -> Unit,
) {
    var name by rememberSaveable { mutableStateOf(profile.displayName) }
    var username by rememberSaveable { mutableStateOf(profile.username) }
    var bio by rememberSaveable { mutableStateOf(profile.bio) }
    val usernameValid = ProfileViewModel.isValidUsername(username)
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.profile_edit)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
                OutlinedTextField(
                    value = name,
                    onValueChange = { name = it.take(ProfileViewModel.MAX_NAME) },
                    label = { Text(stringResource(R.string.profile_field_name)) },
                    singleLine = true,
                    modifier = Modifier.testTag("field_name"),
                )
                // the handle belongs to public profiles, which this version does not have
                if (showUsername) {
                    OutlinedTextField(
                        value = username,
                        onValueChange = { username = it.take(USERNAME_INPUT_LIMIT) },
                        label = { Text(stringResource(R.string.profile_field_username)) },
                        supportingText = { Text(stringResource(R.string.profile_username_hint)) },
                        isError = !usernameValid,
                        singleLine = true,
                        textStyle = MaterialTheme.typography.bodyLarge.copy(textDirection = TextDirection.Ltr),
                    )
                }
                OutlinedTextField(
                    value = bio,
                    onValueChange = { bio = it.take(ProfileViewModel.MAX_BIO) },
                    label = { Text(stringResource(R.string.profile_field_bio)) },
                    minLines = 2,
                )
            }
        },
        confirmButton = {
            TextButton(enabled = usernameValid || !showUsername, onClick = { onSave(name, username, bio) }, modifier = Modifier.testTag("save_profile")) {
                Text(stringResource(DesignR.string.common_save))
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(DesignR.string.common_cancel)) } },
    )
}

private const val USERNAME_INPUT_LIMIT = 24

/** Inviting friends: five friends make three months of gold (words, not gold colour: gold is for members). */
@Composable
private fun InviteRow(hub: VoicesHub?, onClick: () -> Unit) {
    val locale = currentLocale()
    Row(
        Modifier.fillMaxWidth().clip(androidx.compose.foundation.shape.RoundedCornerShape(22.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f)).clickable(onClick = onClick).padding(VaraghSpacing.Medium).testTag("hub_invite"),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Text("🤝", style = MaterialTheme.typography.headlineSmall)
        Column(Modifier.weight(1f)) {
            val title = hub?.rewardDays?.let { days ->
                if (hub.inviteGoal <= 1) {
                    stringResource(R.string.profile_hub_invite_each, formatNumber(days.toLong(), locale))
                } else {
                    stringResource(R.string.profile_hub_invite_every, formatNumber(hub.inviteGoal.toLong(), locale), formatNumber(days.toLong(), locale))
                }
            } ?: stringResource(R.string.profile_hub_invite)
            Text(title, style = MaterialTheme.typography.titleSmall, fontWeight = androidx.compose.ui.text.font.FontWeight.Bold)
            hub?.invited?.takeIf { hub.inviteGoal > 1 }?.let {
                Text(
                    stringResource(R.string.profile_hub_invite_progress, formatNumber(it.toLong(), locale), formatNumber(hub.inviteGoal.toLong(), locale)),
                    color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodySmall,
                )
            }
        }
        Icon(VaraghIcons.Chevron, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** "Your profile is 50% complete": what is missing, and the guide that fills it. */
@Composable
private fun CompletenessCard(profile: UserProfile, onComplete: () -> Unit) {
    val percent = com.mid.varagh.feature.profile.setup.profileCompleteness(profile)
    val names = mapOf("photo" to R.string.profile_check_photo, "name" to R.string.profile_check_name, "username" to R.string.profile_check_username, "bio" to R.string.profile_check_bio)
    Column(
        Modifier.fillMaxWidth().clip(androidx.compose.foundation.shape.RoundedCornerShape(22.dp))
            .background(MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.45f)).clickable(onClick = onComplete).padding(VaraghSpacing.Medium)
            .testTag("profile_completeness"),
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(
                stringResource(R.string.profile_complete_title, formatNumber(percent.toLong(), currentLocale())),
                style = MaterialTheme.typography.titleSmall, fontWeight = androidx.compose.ui.text.font.FontWeight.Bold, modifier = Modifier.weight(1f),
            )
            Text(stringResource(R.string.profile_complete_action), style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary)
        }
        androidx.compose.material3.LinearProgressIndicator(progress = { percent / 100f }, modifier = Modifier.fillMaxWidth().height(6.dp).clip(androidx.compose.foundation.shape.RoundedCornerShape(3.dp)))
        Text(
            com.mid.varagh.feature.profile.setup.profileChecklist(profile).filterValues { !it }.keys.mapNotNull(names::get).map { stringResource(it) }.joinToString(" · "),
            style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

/** A guest: no profile of their own yet, only the reading on this phone, and the way to an account. */
@Composable
private fun GuestCard(state: ProfileUiState, onSignIn: () -> Unit) {
    val locale = currentLocale()
    VaraghCard(horizontalAlignment = Alignment.CenterHorizontally, modifier = Modifier.testTag("profile_guest")) {
        Box(
            Modifier
                .size(104.dp)
                .clip(CircleShape)
                .background(MaterialTheme.colorScheme.surfaceVariant),
            contentAlignment = Alignment.Center,
        ) {
            Icon(VaraghIcons.ProfileOutlined, contentDescription = null, modifier = Modifier.size(48.dp))
        }
        Text(
            stringResource(R.string.profile_guest_name),
            style = MaterialTheme.typography.headlineSmall,
            textAlign = TextAlign.Center,
            modifier = Modifier
                .padding(top = VaraghSpacing.Medium)
                .testTag("profile_name"),
        )
        Text(
            stringResource(R.string.profile_guest_body),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(top = VaraghSpacing.Small),
        )
        VaraghPrimaryButton(
            text = stringResource(R.string.profile_guest_action),
            onClick = onSignIn,
            modifier = Modifier
                .fillMaxWidth()
                .padding(top = VaraghSpacing.Large)
                .testTag("profile_guest_signin"),
        )
        VaraghStatRow(
            stats = listOf(
                formatNumber(state.stats.totalBooksFinished.toLong(), locale) to stringResource(R.string.profile_stat_finished),
                formatNumber(state.stats.totalPagesRead.toLong(), locale) to stringResource(R.string.profile_stat_pages),
                formatNumber(state.stats.currentStreakDays.toLong(), locale) to stringResource(R.string.profile_stat_streak),
            ),
            modifier = Modifier.padding(top = VaraghSpacing.Large),
        )
    }
}

/** Not signed in: what an account brings (gold among it, as words, not as colour), and the way in. */
@Composable
private fun GoldSignInCard(onSignIn: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().clip(androidx.compose.foundation.shape.RoundedCornerShape(24.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f)).padding(VaraghSpacing.Large).testTag("profile_gold_signin"),
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        Text(stringResource(R.string.profile_gold_signin_title), style = MaterialTheme.typography.titleLarge, fontWeight = androidx.compose.ui.text.font.FontWeight.Black)
        Text(stringResource(R.string.profile_gold_signin_body), color = MaterialTheme.colorScheme.onSurfaceVariant, style = MaterialTheme.typography.bodyMedium)
        androidx.compose.material3.Button(onClick = onSignIn, modifier = Modifier.fillMaxWidth().height(52.dp).testTag("profile_gold_signin_button")) {
            Text(stringResource(R.string.profile_gold_signin_action), fontWeight = androidx.compose.ui.text.font.FontWeight.Bold)
        }
    }
}


@Composable
fun GoldPurchaseOverlay(
    onSignIn: () -> Unit,
    onDismiss: () -> Unit,
    viewModel: ProfileViewModel = hiltViewModel(),
) {
    val profile by viewModel.uiState.collectAsStateWithLifecycle()
    val premium by viewModel.premiumOffer.collectAsStateWithLifecycle()
    val busy by viewModel.paymentStarting.collectAsStateWithLifecycle()
    val context = LocalContext.current

    LifecycleResumeEffect(viewModel) {
        viewModel.refreshPremium()
        onPauseOrDispose {}
    }

    LaunchedEffect(viewModel) {
        viewModel.eventFlow.collect { event ->
            when (event) {
                is ProfileEvent.OpenPayment -> runCatching {
                    context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(event.url)))
                }
                is ProfileEvent.Failed -> android.widget.Toast.makeText(
                    context, errorMessageRes(event.error), android.widget.Toast.LENGTH_SHORT,
                ).show()
                is ProfileEvent.PremiumWelcome -> Unit
            }
        }
    }

    if (profile.auth is AuthState.SignedIn) {
        GoldPurchaseSheet(premium, busy, onBuy = viewModel::onBuy, onDismiss = onDismiss)
    } else if (profile.auth == AuthState.SignedOut) {
        LaunchedEffect(Unit) {
            onDismiss()
            onSignIn()
        }
    }
}
