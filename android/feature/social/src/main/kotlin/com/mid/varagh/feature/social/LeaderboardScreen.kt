package com.mid.varagh.feature.social

import com.mid.varagh.core.designsystem.component.VaraghConnectionError
import com.mid.varagh.core.designsystem.component.GoldMemberCheck
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import coil3.compose.AsyncImage
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghEmptyState
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.errorMessageRes
import com.mid.varagh.core.designsystem.component.formatNumber
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.domain.repository.LeaderboardRepository
import com.mid.varagh.core.model.Leaderboard
import com.mid.varagh.core.model.LeaderboardEntry
import com.mid.varagh.core.model.LeaderboardMe
import com.mid.varagh.core.model.LeaderboardPeriod
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject
import com.mid.varagh.core.designsystem.R as DesignR

data class LeaderboardUiState(
    val period: LeaderboardPeriod = LeaderboardPeriod.WEEK,
    val board: Leaderboard? = null,
    val loading: Boolean = true,
    val error: Throwable? = null,
)

@HiltViewModel
class LeaderboardViewModel @Inject constructor(
    private val leaderboard: LeaderboardRepository,
) : ViewModel() {
    private val _state = MutableStateFlow(LeaderboardUiState())
    val state: StateFlow<LeaderboardUiState> = _state.asStateFlow()
    private var job: Job? = null

    init {
        load()
    }

    fun onPeriod(period: LeaderboardPeriod) {
        if (period == _state.value.period) return
        _state.update { it.copy(period = period) }
        load()
    }

    fun load() {
        job?.cancel()
        job = viewModelScope.launch {
            val period = _state.value.period
            _state.update { it.copy(loading = true, error = null) }
            try {
                val board = leaderboard.top(period)
                _state.update { it.copy(board = board, loading = false) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loading = false, error = e) }
            }
        }
    }
}

/** «پرمطالعه‌ترین‌ها»: readers ranked by reading time, open to everyone. */
@Composable
internal fun LeaderboardScreenRoute(
    onBack: () -> Unit,
    onOpenReader: ((String) -> Unit)?,
    onSignIn: (() -> Unit)?,
    viewModel: LeaderboardViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    LeaderboardScreen(state, onBack, viewModel::onPeriod, viewModel::load, onOpenReader, onSignIn)
}

@Composable
internal fun LeaderboardScreen(
    state: LeaderboardUiState,
    onBack: () -> Unit,
    onPeriod: (LeaderboardPeriod) -> Unit,
    onRetry: () -> Unit,
    onOpenReader: ((String) -> Unit)?,
    onSignIn: (() -> Unit)?,
) {
    Scaffold(
        topBar = {
            VaraghTopAppBar(
                title = stringResource(R.string.leaderboard_title),
                centered = false,
                onBack = onBack,
                backContentDescription = stringResource(DesignR.string.common_back),
            )
        },
    ) { padding ->
        Column(Modifier.padding(padding).fillMaxSize()) {
            LazyRow(
                contentPadding = PaddingValues(horizontal = VaraghSpacing.ScreenGutter),
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Small),
            ) {
                items(LeaderboardPeriod.entries) { p ->
                    FilterChip(
                        selected = state.period == p,
                        onClick = { onPeriod(p) },
                        label = { Text(stringResource(p.labelRes())) },
                        modifier = Modifier.testTag("leaderboard_period_${p.wire}"),
                    )
                }
            }
            val board = state.board
            when {
                state.loading && board == null -> VaraghLoading()
                state.error is VaraghException.Network && board == null -> VaraghConnectionError(onRetry)
                state.error != null && board == null -> VaraghEmptyState(
                    icon = if (state.error is VaraghException.Network) VaraghIcons.Offline else VaraghIcons.Error,
                    title = stringResource(errorMessageRes(state.error)),
                    actionLabel = stringResource(DesignR.string.common_retry),
                    onAction = onRetry,
                )
                board != null -> LazyColumn(
                    modifier = Modifier.fillMaxSize().testTag("leaderboard_list"),
                    contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
                    verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
                ) {
                    board.me?.let { me -> item(key = "me") { MeCard(me, onSignIn) } }
                    if (board.entries.isEmpty()) {
                        item(key = "empty") {
                            VaraghCard(horizontalAlignment = Alignment.CenterHorizontally) {
                                Text(
                                    stringResource(R.string.leaderboard_empty),
                                    style = MaterialTheme.typography.bodyLarge,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                        }
                    } else {
                        item(key = "list") {
                            VaraghCard(contentPadding = PaddingValues(vertical = VaraghSpacing.Small)) {
                                board.entries.forEach { EntryRow(it, onOpenReader) }
                            }
                        }
                    }
                    item(key = "how") {
                        Text(
                            stringResource(R.string.leaderboard_how),
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.padding(horizontal = VaraghSpacing.Small),
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun MeCard(me: LeaderboardMe, onSignIn: (() -> Unit)?) {
    val time = readingTime(me.minutes)
    VaraghCard(containerColor = MaterialTheme.colorScheme.surfaceVariant, modifier = Modifier.testTag("leaderboard_me")) {
        val rank = me.rank
        val text = when {
            !me.signedIn -> stringResource(R.string.leaderboard_me_signed_out, time)
            rank != null -> stringResource(R.string.leaderboard_me_rank, formatNumber(rank.toLong(), currentLocale()), time)
            else -> stringResource(R.string.leaderboard_me_unranked)
        }
        Text(text, style = MaterialTheme.typography.bodyLarge)
        if (!me.signedIn && onSignIn != null) {
            TextButton(onClick = onSignIn, contentPadding = PaddingValues(0.dp)) { Text(stringResource(R.string.leaderboard_sign_in)) }
        }
    }
}

@Composable
private fun EntryRow(entry: LeaderboardEntry, onOpenReader: ((String) -> Unit)?) {
    val name = entry.displayName ?: entry.username
    Row(
        Modifier
            .fillMaxWidth()
            .then(if (onOpenReader != null) coreadingReaderClick(entry.username, entry.isMe) { onOpenReader(entry.username) } else Modifier)
            .background(if (entry.isMe) MaterialTheme.colorScheme.surfaceVariant else MaterialTheme.colorScheme.surface)
            .padding(horizontal = VaraghSpacing.CardPadding, vertical = VaraghSpacing.Small),
        horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        RankBadge(entry.rank)
        Box(
            Modifier.size(40.dp).clip(CircleShape).background(MaterialTheme.colorScheme.surfaceVariant),
            contentAlignment = Alignment.Center,
        ) {
            Text(name.take(1).uppercase(), style = MaterialTheme.typography.titleMedium)
            entry.avatarUrl?.let { AsyncImage(model = it, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.fillMaxSize()) }
        }
        Column(Modifier.weight(1f)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(
                    if (entry.isMe) stringResource(R.string.leaderboard_you, name) else name,
                    style = MaterialTheme.typography.titleMedium,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.weight(1f, fill = false),
                )
                GoldMemberCheck(entry.goldUntil)
            }
            Text(
                "@${entry.username}",
                style = MaterialTheme.typography.bodySmall.copy(textDirection = TextDirection.Ltr),
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 1,
            )
        }
        Text(readingTime(entry.minutes), style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.SemiBold)
    }
}

/** The first three stand out in the theme's colour (gold is kept for members). */
@Composable
private fun RankBadge(rank: Int) {
    val top = rank <= 3
    Box(
        Modifier
            .size(30.dp)
            .clip(CircleShape)
            .background(if (top) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.surface),
        contentAlignment = Alignment.Center,
    ) {
        Text(
            formatNumber(rank.toLong(), currentLocale()),
            style = MaterialTheme.typography.labelLarge,
            fontWeight = FontWeight.Bold,
            color = if (top) MaterialTheme.colorScheme.onPrimary else MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

/** "45 دقیقه" or "3 ساعت و 20 دقیقه", in the UI's digits. */
@Composable
private fun readingTime(minutes: Int): String {
    val locale = currentLocale()
    val h = minutes / 60
    val m = minutes % 60
    return when {
        h == 0 -> stringResource(R.string.leaderboard_minutes, formatNumber(m.toLong(), locale))
        m == 0 -> stringResource(R.string.leaderboard_hours, formatNumber(h.toLong(), locale))
        else -> stringResource(R.string.leaderboard_hours_minutes, formatNumber(h.toLong(), locale), formatNumber(m.toLong(), locale))
    }
}

private fun LeaderboardPeriod.labelRes(): Int = when (this) {
    LeaderboardPeriod.WEEK -> R.string.leaderboard_week
    LeaderboardPeriod.MONTH -> R.string.leaderboard_month
    LeaderboardPeriod.ALL -> R.string.leaderboard_all
}
