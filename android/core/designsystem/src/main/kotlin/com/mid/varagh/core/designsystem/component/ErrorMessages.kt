package com.mid.varagh.core.designsystem.component

import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.mid.varagh.core.designsystem.icon.VaraghIcons
import androidx.annotation.StringRes
import com.mid.varagh.core.designsystem.R
import com.mid.varagh.core.domain.VaraghException

/** User-facing message for any failure. Unknown errors get a generic, non-technical message. */
@StringRes
fun errorMessageRes(error: Throwable?): Int = when (error) {
    is VaraghException.Network -> R.string.error_network
    is VaraghException.Unauthorized -> R.string.error_unauthorized
    is VaraghException.FileUnavailable -> R.string.error_file_unavailable
    is VaraghException.InvalidFile -> R.string.error_invalid_file
    is VaraghException.DifferentFile -> R.string.error_different_file
    is VaraghException.InvalidBackup -> R.string.error_invalid_backup
    is VaraghException.ProtectedContent -> R.string.error_protected_content
    is VaraghException.WriteAccessRequired -> R.string.error_write_access
    else -> R.string.error_generic
}

@Composable
fun VaraghConnectionError(onRetry: () -> Unit, modifier: Modifier = Modifier) {
    VaraghEmptyState(
        icon = VaraghIcons.Offline,
        title = stringResource(R.string.error_offline_title),
        message = stringResource(R.string.error_network),
        actionLabel = stringResource(R.string.common_retry),
        onAction = onRetry,
        modifier = modifier,
    )
}
