package com.mid.varagh.ui

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import com.mid.varagh.R
import com.mid.varagh.core.designsystem.component.VaraghPrimaryButton

@Composable
internal fun TermsScreen(terms: com.mid.varagh.core.model.AppTerms?, onAccept: () -> Unit) {
    val language = androidx.compose.ui.platform.LocalConfiguration.current.locales[0].language
    val text = (if (language == "fa") terms?.fa else terms?.en).orEmpty()
        .ifBlank { stringResource(R.string.terms_body) }
    Surface(Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize().safeDrawingPadding().padding(24.dp),
            verticalArrangement = Arrangement.spacedBy(16.dp)) {
            Text(stringResource(R.string.terms_title), style = MaterialTheme.typography.headlineMedium)
            Text(
                text,
                modifier = Modifier.weight(1f).fillMaxWidth().verticalScroll(rememberScrollState()),
                style = MaterialTheme.typography.bodyLarge,
            )
            VaraghPrimaryButton(stringResource(R.string.terms_accept), onClick = onAccept,
                modifier = Modifier.fillMaxWidth())
        }
    }
}
