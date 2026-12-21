package com.mid.varagh.feature.voices.page

import androidx.compose.foundation.background
import androidx.compose.material3.HorizontalDivider
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.BusinessRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.model.AuthState
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.model.VoiceSummary
import com.mid.varagh.feature.voices.R
import com.mid.varagh.feature.voices.SectionTitle
import com.mid.varagh.feature.voices.VoiceRow
import com.mid.varagh.feature.voices.studio.StatusBadge
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

// ---------------------------------------------------------------------------------------------
// The creator's own page is part of their profile, not a second place: once business mode is on, the profile card
// carries their kind, numbers and the button for a new recording, and their recordings follow below in the order they
// choose (like a page on Instagram). A reader who is not a creator yet sees how to become one. Nothing about money: that
// is followed on the website. Every part below shares one MyPageViewModel (the profile's back stack entry).
// ---------------------------------------------------------------------------------------------

data class MyPageUiState(
    val loading: Boolean = true,
    /** Business mode is on: the page exists. */
    val businessOn: Boolean = false,
    /** What listeners see: the numbers and the business card (null until loaded, or when it failed). */
    val page: CreatorProfile? = null,
    /** Every recording, drafts included, in the page's order. */
    val works: List<VoiceSummary> = emptyList(),
    /** Putting the recordings in order: the order being made, null when not ordering. */
    val ordering: List<VoiceSummary>? = null,
    val saving: Boolean = false,
    val error: Throwable? = null,
    /** This week against last week, for the creator (null until loaded). */
    val stats: com.mid.varagh.core.model.CreatorStats? = null,
    /** Likes, reviews, comments, replies and milestones on their recordings. */
    val activity: com.mid.varagh.core.model.CreatorActivityPage? = null,
)

@HiltViewModel
class MyPageViewModel @Inject constructor(
    private val voices: VoiceRepository,
    private val business: BusinessRepository,
    private val auth: AuthRepository,
    private val analytics: Analytics,
) : ViewModel() {
    private val state = MutableStateFlow(MyPageUiState(businessOn = business.profile.value?.enabled == true))

    /** Signed in: the profile is a reader's own, who may become a creator. */
    val signedIn: StateFlow<Boolean> = auth.authState.map { it is AuthState.SignedIn }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), false)
    val uiState: StateFlow<MyPageUiState> = state.asStateFlow()

    private var refreshing: Job? = null

    /** Asks the server again; several parts of the profile ask when it is shown, one request answers them all. */
    fun refresh() {
        if (refreshing?.isActive == true) return
        refreshing = viewModelScope.launch {
            val signedIn = auth.authState.first() as? AuthState.SignedIn
            if (signedIn == null) {
                state.value = MyPageUiState(loading = false)
                return@launch
            }
            try {
                val on = business.refresh().enabled
                if (!on) {
                    val activity = voices.activity()
                    state.value = MyPageUiState(loading = false, activity = activity)
                    return@launch
                }
                val works = voices.mine()
                val page = runCatching { voices.creator(signedIn.username) }.getOrNull()
                // what listeners did: a part of the page that must never keep the rest from showing
                val stats = runCatching { voices.creatorStats() }.getOrNull()
                val activity = runCatching { voices.activity() }.getOrNull()
                state.update {
                    it.copy(
                        loading = false, businessOn = true, works = works, page = page ?: it.page, error = null,
                        stats = stats ?: it.stats, activity = activity ?: it.activity,
                    )
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: VaraghException.Unauthorized) {
                state.value = MyPageUiState(loading = false)
            } catch (e: Exception) {
                state.update { it.copy(loading = false, error = e) }
            }
        }
    }

    /** The creator has seen what is new. */
    fun markActivityRead(id: Long? = null) {
        val a = state.value.activity ?: return
        state.update { it.copy(activity = a.copy(unread = if (id == null) 0 else (a.unread - a.items.count { row -> row.id == id && row.unread }).coerceAtLeast(0), items = a.items.map { row -> if (id == null || row.id == id) row.copy(unread = false) else row })) }
        viewModelScope.launch { runCatching { voices.markActivityRead(id) }.onFailure { refresh() } }
    }

    fun startOrdering() = state.update { it.copy(ordering = it.works, error = null) }

    fun cancelOrdering() = state.update { it.copy(ordering = null) }

    /** Moves the recording at [index] one place up ([by] -1) or down (+1). */
    fun move(index: Int, by: Int) = state.update { s ->
        val list = s.ordering?.toMutableList() ?: return@update s
        val to = index + by
        if (index !in list.indices || to !in list.indices) return@update s
        list.add(to, list.removeAt(index))
        s.copy(ordering = list)
    }

    fun saveOrder() {
        val order = state.value.ordering ?: return
        if (state.value.saving) return
        viewModelScope.launch {
            state.update { it.copy(saving = true) }
            try {
                val works = voices.reorderMine(order.map { it.id })
                state.update { it.copy(saving = false, ordering = null, works = works, page = it.page?.copy(works = works.filter { w -> w.status == "PUBLISHED" })) }
                analytics.track("page_reordered", "profile", mapOf("count" to works.size))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                state.update { it.copy(saving = false, error = e) }
            }
        }
    }
}

@Composable
private fun RefreshOnResume(viewModel: MyPageViewModel) {
    LifecycleResumeEffect(viewModel) {
        viewModel.refresh()
        onPauseOrDispose {}
    }
}

/** Inside the profile card, under the reader's numbers: the creator's kind and numbers, a new recording, the page as listeners see it. */
@Composable
fun MyPageHeader(onNew: () -> Unit, onSeeAsListener: (String) -> Unit, viewModel: MyPageViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    RefreshOnResume(viewModel)
    if (state.businessOn) MyPageHeaderContent(state, onNew, onSeeAsListener)
}

/** Below the profile card: the creator's recordings, in the page's order. [onOpenWork]: a published one where listeners talk about it, a draft in the studio. */
@Composable
fun MyPageWorks(onActivityWork: (String) -> Unit, onOpenWork: (VoiceSummary) -> Unit, viewModel: MyPageViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    RefreshOnResume(viewModel)
    if (!state.businessOn && state.activity?.items.isNullOrEmpty()) return
    Column(Modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Large)) {
        CreatorPulse(
            state.stats, state.activity,
            onOpenWork = onActivityWork,
            onMarkRead = viewModel::markActivityRead,
        )
        if (state.businessOn) MyPageWorksContent(
            state, onOpenWork,
            onStartOrdering = viewModel::startOrdering, onMove = viewModel::move, onSaveOrder = viewModel::saveOrder, onCancelOrdering = viewModel::cancelOrdering,
        )
    }
}

/** A signed-in reader who is not a creator yet: their voice can be published too (the studio turns business mode on). */
@Composable
fun BecomeCreatorCard(onStart: () -> Unit, viewModel: MyPageViewModel = hiltViewModel()) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val signedIn by viewModel.signedIn.collectAsStateWithLifecycle()
    RefreshOnResume(viewModel)
    if (!signedIn || state.loading || state.businessOn) return
    BecomeCreatorContent(onStart)
}

/** The page in one piece (the header and the recordings), as the profile draws it. */
@Composable
internal fun MyPage(
    state: MyPageUiState,
    onNew: () -> Unit,
    onOpenWork: (VoiceSummary) -> Unit,
    onSeeAsListener: (String) -> Unit,
    onStartOrdering: () -> Unit,
    onMove: (Int, Int) -> Unit,
    onSaveOrder: () -> Unit,
    onCancelOrdering: () -> Unit,
    modifier: Modifier = Modifier,
) {
    Column(modifier.fillMaxWidth().testTag("my_page"), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
        Column(horizontalAlignment = Alignment.CenterHorizontally) { MyPageHeaderContent(state, onNew, onSeeAsListener) }
        MyPageWorksContent(state, onOpenWork, onStartOrdering, onMove, onSaveOrder, onCancelOrdering)
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun MyPageHeaderContent(state: MyPageUiState, onNew: () -> Unit, onSeeAsListener: (String) -> Unit) {
    val locale = currentLocale()
    val p = state.page
    HorizontalDivider(Modifier.padding(vertical = VaraghSpacing.Medium), color = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.6f))
    Column(
        Modifier.fillMaxWidth().testTag("my_page_header"),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
    ) {
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp, Alignment.CenterHorizontally)) {
            Text(
                p?.business?.let { b -> b.kindName.ifBlank { stringResource(com.mid.varagh.feature.voices.business.kindName(b.kind)) } } ?: stringResource(R.string.page_creator),
                style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.onPrimary,
                modifier = Modifier.clip(CircleShape).background(MaterialTheme.colorScheme.primary).padding(horizontal = 12.dp, vertical = 3.dp),
            )
            p?.business?.city?.let { Text("📍 $it", style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.onSurfaceVariant) }
        }
        p?.business?.headline?.let { Text(it, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold, textAlign = TextAlign.Center) }
        Row(Modifier.padding(vertical = VaraghSpacing.Small), horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.XLarge)) {
            Count(formatNumber((p?.workCount ?: state.works.count { it.status == "PUBLISHED" }).toLong(), locale), stringResource(R.string.creator_stat_works))
            Count(formatNumber((p?.listeners ?: 0).toLong(), locale), stringResource(R.string.creator_stat_listeners))
            Count(formatNumber((p?.followers ?: 0).toLong(), locale), stringResource(R.string.creator_stat_followers))
        }
        Button(onClick = onNew, modifier = Modifier.fillMaxWidth().height(52.dp).testTag("page_new")) {
            Icon(VaraghIcons.Mic, contentDescription = null, modifier = Modifier.size(18.dp))
            Spacer(Modifier.width(6.dp))
            Text(stringResource(R.string.page_new), fontWeight = FontWeight.Bold)
        }
        p?.creator?.username?.let { u ->
            TextButton(onClick = { onSeeAsListener(u) }, modifier = Modifier.testTag("page_as_listener")) { Text(stringResource(R.string.page_as_listener)) }
        }
    }
}

@Composable
internal fun MyPageWorksContent(
    state: MyPageUiState,
    onOpenWork: (VoiceSummary) -> Unit,
    onStartOrdering: () -> Unit,
    onMove: (Int, Int) -> Unit,
    onSaveOrder: () -> Unit,
    onCancelOrdering: () -> Unit,
) {
    val ordering = state.ordering
    Column(Modifier.fillMaxWidth().testTag("my_page_works"), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium)) {
        SectionTitle(stringResource(R.string.page_works), Modifier.padding(top = VaraghSpacing.Small)) {
            when {
                ordering != null -> Row {
                    TextButton(onClick = onCancelOrdering, enabled = !state.saving) { Text(stringResource(R.string.page_order_cancel)) }
                    TextButton(onClick = onSaveOrder, enabled = !state.saving, modifier = Modifier.testTag("page_order_save")) {
                        Text(stringResource(R.string.page_order_save), fontWeight = FontWeight.Bold)
                    }
                }
                state.works.size > 1 -> TextButton(onClick = onStartOrdering, modifier = Modifier.testTag("page_order")) { Text(stringResource(R.string.page_order)) }
            }
        }
        if (ordering != null) {
            Text(stringResource(R.string.page_order_hint), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        state.error?.let { Text(stringResource(errorMessageRes(it)), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall) }
        if (state.works.isEmpty() && !state.loading) {
            Text(stringResource(R.string.page_empty), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        (ordering ?: state.works).forEachIndexed { i, w ->
            VoiceRow(
                w, onOpen = { if (ordering == null) onOpenWork(w) }, modifier = Modifier.testTag("page_work_$i"),
                trailing = {
                    if (ordering != null) {
                        Row {
                            IconButton(onClick = { onMove(i, -1) }, enabled = i > 0) { Icon(VaraghIcons.MoveUp, contentDescription = stringResource(R.string.studio_move_up)) }
                            IconButton(onClick = { onMove(i, 1) }, enabled = i < ordering.lastIndex) { Icon(VaraghIcons.MoveDown, contentDescription = stringResource(R.string.studio_move_down)) }
                        }
                    } else {
                        StatusBadge(w.status)
                    }
                },
            )
        }
    }
}

@Composable
internal fun BecomeCreatorContent(onStart: () -> Unit) {
    Row(
        Modifier.fillMaxWidth().clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
            .clickable(onClick = onStart).padding(VaraghSpacing.Medium).testTag("become_creator"),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
    ) {
        Box(Modifier.size(44.dp).clip(CircleShape).background(MaterialTheme.colorScheme.primary), contentAlignment = Alignment.Center) {
            Icon(VaraghIcons.Mic, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimary, modifier = Modifier.size(22.dp))
        }
        Column(Modifier.weight(1f)) {
            Text(stringResource(R.string.page_become_title), style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
            Text(stringResource(R.string.page_become_body), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Text(stringResource(R.string.voices_record), style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
    }
}

@Composable
private fun Count(value: String, label: String) {
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Text(value, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(label, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}
