package com.mid.varagh.feature.audio

import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject

@HiltViewModel
class OfflineShelfViewModel @Inject constructor(archive: OfflineAudio) : ViewModel() {
    val titles = archive.titles
}

@Composable
fun OfflineShelf(onOpen: (String, String) -> Unit) {
    val model: OfflineShelfViewModel = androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel()
    val titles by model.titles.collectAsStateWithLifecycle(emptyList())
    var expanded by remember { mutableStateOf(false) }
    if (titles.isNotEmpty()) {
        androidx.compose.foundation.layout.Box(Modifier.statusBarsPadding()) {
            TextButton(onClick = { expanded = true }) { Text(stringResource(R.string.offline_shelf)) }
            DropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
                titles.forEach { (id,title) ->
                    DropdownMenuItem(text = { Text(title) }, onClick = { expanded = false; onOpen(id,title) })
                }
            }
        }
    }
}
