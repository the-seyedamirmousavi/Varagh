package com.mid.varagh.feature.store

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.model.StoreCategory

internal fun String.genreKey() = lowercase().replace('ي','ی').replace('ك','ک')
    .filter { it.isLetterOrDigit() }

// Match complete labels or tokens, never fragments such as معما in معماری.
private val slugHash = Regex("-[a-f0-9]{10}$")
private val separators = Regex("[^\\p{L}\\p{N}]+")
private val genreTerms = buildMap {
    fun group(id: Int, labels: String) {
        labels.split('|').forEach { put(it.genreKey(), id) }
    }
    group(R.string.genre_art, "معماری|معماری ایرانی|هنر|هنرهای|هنری|عکاسی|موسیقی|سینما|نقاشی|طراحی|مد|architecture|architectural|architects|art|arts|photography|music|cinema|fine arts|opera|fashion|movie|films")
    group(R.string.genre_young, "کودک|کودکان|نوجوان|نوجوانان|child|children|juvenile|young adult|youth|scouts")
    group(R.string.genre_stories, "داستان|داستانی|داستان کوتاه|رمان|عاشقانه|تخیلی|فانتزی|جنایی|معما|معمایی|ماجراجویی|ترسناک|وحشت|کارآگاهی|fiction|romance|mystery|crime|adventure|horror|fantasy|stories|novel|novels|detective|thrillers|western|science fiction|science fiction fantasy|science fiction and fantasy|historical fiction|historical novels|علمی تخیلی|علمی تخیلی و فانتزی")
    group(R.string.genre_literature, "ادبیات|شعر|شاعران|طنز|نمایشنامه|نثر|افسانه|اساطیر|literature|poetry|poems|humor|humour|drama|dramas|plays|essays|literary|classics|legends|mythology|folklore|verse|poesia|nouvelles|teatro|prosa")
    group(R.string.genre_history, "تاریخ|تاریخی|زندگینامه|خاطرات|سفر|سفرنامه|جغرافیا|جنگ|history|biography|biographies|autobiography|memoirs|travel|geography|warfare|war|antiquity|archaeology")
    group(R.string.genre_society, "جامعه|سیاست|فلسفه|روانشناسی|اخلاق|دین|معنویت|فرهنگ|اقتصاد|حقوق|غیرداستانی|nonfiction|crime nonfiction|non fiction|society|culture|politics|philosophy|psychology|religion|social|ethics|economics|sociology|law|business|psychiatry|anthropology|family|journalism|buddhism|christianity|hinduism|judaism|atheism|slavery|suffrage")
    group(R.string.genre_science, "علم|علوم|طبیعت|پزشکی|فناوری|جانوران|ریاضی|آموزش|کامپیوتر|science|nature|medical|medicine|technology|animals|mathematics|education|computer|chemistry|biology|botany|zoology|physics|physiology|engineering|research|health|environmental|horticulture|reference")
}

internal fun StoreCategory.genreGroup(): Int {
    val code = slug.removePrefix("pg-").removePrefix("category-").replace(slugHash, "")
    val names = listOf(name, code)
    for (label in names) genreTerms[label.genreKey()]?.let { return it }
    for (label in names) {
        val tokens = label.lowercase().split(separators).filter { it.isNotBlank() }
        val matches = tokens.mapNotNull { genreTerms[it.genreKey()] }
        if (R.string.genre_young in matches || "young adult" in tokens.joinToString(" ")) return R.string.genre_young
        if ("nonfiction" in tokens || tokens.windowed(2).any { it == listOf("non", "fiction") }) return R.string.genre_society
        if ("fiction" in tokens || "novels" in tokens) return R.string.genre_stories
        matches.firstOrNull()?.let { return it }
    }
    return R.string.genre_other
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun GenrePicker(categories: List<StoreCategory>, selected: Set<String>, apply: (Set<String>) -> Unit) {
    var open by rememberSaveable { mutableStateOf(false) }
    val chosen = categories.filter { it.slug in selected }
    val summary = when {
        selected.isEmpty() -> stringResource(R.string.store_filter_genre_all)
        chosen.size == 1 && selected.size == 1 -> chosen.first().name
        else -> stringResource(R.string.genre_count, selected.size)
    }
    Row(Modifier.fillMaxWidth().padding(horizontal = VaraghSpacing.ScreenGutter),
        verticalAlignment = Alignment.CenterVertically) {
        OutlinedButton(onClick = { open = true }, modifier = Modifier.weight(1f)) {
            Text(stringResource(R.string.genre_title))
            Spacer(Modifier.width(12.dp))
            Text(summary, Modifier.weight(1f), maxLines = 1, overflow = TextOverflow.Ellipsis,
                color = MaterialTheme.colorScheme.onSurfaceVariant)
            Text("⌄")
        }
        if (selected.isNotEmpty()) TextButton(onClick = { apply(emptySet()) }) {
            Text(stringResource(R.string.genre_clear))
        }
    }
    if (!open) return
    var draft by rememberSaveable { mutableStateOf(selected.toList()) }
    var query by rememberSaveable { mutableStateOf("") }
    var expanded by rememberSaveable { mutableStateOf<Int?>(null) }
    val buckets = remember(categories, query) {
        val q = query.genreKey()
        categories.distinctBy { it.slug }.filter { q in it.name.genreKey() || q in it.slug.genreKey() }
            .groupBy { it.genreGroup() }.entries.sortedBy { it.key == R.string.genre_other }
    }
    ModalBottomSheet(onDismissRequest = { open = false },
        sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)) {
        Column(Modifier.fillMaxWidth().fillMaxHeight(.85f).padding(horizontal = VaraghSpacing.ScreenGutter)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(stringResource(R.string.genre_title), Modifier.weight(1f), style = MaterialTheme.typography.titleLarge)
                TextButton(enabled = draft.isNotEmpty(), onClick = { draft = emptyList() }) {
                    Text(stringResource(R.string.genre_clear))
                }
            }
            OutlinedTextField(query, { query = it }, Modifier.fillMaxWidth(), singleLine = true,
                placeholder = { Text(stringResource(R.string.genre_search)) },
                trailingIcon = { if (query.isNotEmpty()) TextButton(onClick = { query = "" }) {
                    Text(stringResource(R.string.genre_clear))
                } })
            LazyColumn(Modifier.weight(1f).fillMaxWidth()) {
                if (buckets.isEmpty()) item {
                    Text(stringResource(R.string.genre_empty), Modifier.padding(vertical = 24.dp))
                }
                buckets.forEach { (id, list) ->
                    val shown = query.isNotBlank() || expanded == id
                    item(key = id) {
                        val count = list.count { it.slug in draft }
                        TextButton(onClick = { expanded = if (shown) null else id },
                            enabled = query.isBlank(), modifier = Modifier.fillMaxWidth()) {
                            Text(stringResource(id), Modifier.weight(1f), color = MaterialTheme.colorScheme.onSurface)
                            if (count > 0) Text(stringResource(R.string.genre_count, count), color = MaterialTheme.colorScheme.primary)
                            else Text(list.size.toString())
                            if (query.isBlank()) Text(if (shown) "  −" else "  +")
                        }
                    }
                    if (shown) items(list, key = { it.slug }) { genre ->
                        val checked = genre.slug in draft
                        Row(Modifier.fillMaxWidth().toggleable(checked, role = Role.Checkbox) {
                            draft = if (it) draft + genre.slug else draft - genre.slug
                        }.heightIn(min = 48.dp).padding(horizontal = 16.dp), verticalAlignment = Alignment.CenterVertically) {
                            Checkbox(checked, onCheckedChange = null)
                            Spacer(Modifier.width(12.dp))
                            Text(genre.name)
                        }
                    }
                }
            }
            Button(onClick = { open = false; apply(draft.toSet()) },
                modifier = Modifier.fillMaxWidth().padding(vertical = 12.dp)) {
                Text(if (draft.isEmpty()) stringResource(R.string.store_filter_genre_all)
                    else stringResource(R.string.genre_apply, draft.size))
            }
        }
    }
}
