package com.mid.varagh.feature.history.yearreview

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.material3.Icon
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.component.VaraghLoading
import com.mid.varagh.core.designsystem.component.VaraghTopAppBar
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.designsystem.component.formatYear
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.feature.history.R

/**
 * «گزارش سال‌های قبل»: one row per year with reading. [showDebugPreview] (debug builds only) adds the current
 * year, so the report can be checked outside its 15 Esfand to 15 Farvardin window.
 */
@Composable
internal fun YearArchiveScreenRoute(
    onBack: () -> Unit,
    onOpenYear: (year: Int, source: String) -> Unit,
    showDebugPreview: Boolean,
    viewModel: YearArchiveViewModel = hiltViewModel(),
) {
    val state by viewModel.uiState.collectAsStateWithLifecycle()
    val locale = currentLocale()
    Scaffold(topBar = { VaraghTopAppBar(title = stringResource(R.string.year_archive_title), onBack = onBack) }) { padding ->
        if (state.loading) {
            VaraghLoading(Modifier.padding(padding))
            return@Scaffold
        }
        LazyColumn(
            Modifier
                .fillMaxSize()
                .padding(padding)
                .testTag("year_archive"),
            contentPadding = PaddingValues(VaraghSpacing.ScreenGutter),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.CardGap),
        ) {
            item {
                VaraghCard(contentPadding = PaddingValues(vertical = VaraghSpacing.XSmall)) {
                    if (state.years.isEmpty()) {
                        Text(
                            stringResource(R.string.year_archive_empty),
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.padding(VaraghSpacing.CardPadding),
                        )
                    }
                    state.years.forEach { year ->
                        YearRow(stringResource(R.string.year_archive_row, formatYear(year, locale))) { onOpenYear(year, "history") }
                    }
                    val current = state.currentYear
                    if (showDebugPreview && current != null) {
                        YearRow(stringResource(R.string.year_archive_debug, formatYear(current, locale))) { onOpenYear(current, "debug") }
                    }
                }
            }
        }
    }
}

@Composable
private fun YearRow(title: String, onClick: () -> Unit) {
    ListItem(
        headlineContent = { Text(title) },
        leadingContent = { Icon(VaraghIcons.Streak, contentDescription = null) },
        trailingContent = { Icon(VaraghIcons.Chevron, contentDescription = null) },
        colors = ListItemDefaults.colors(containerColor = Color.Transparent),
        modifier = Modifier.clickable(onClick = onClick),
    )
}
