package com.mid.varagh.ui

import android.content.Context
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.OffsetMapping
import androidx.compose.ui.text.input.TransformedText
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import com.mid.varagh.core.data.repository.remote.ProfileResponseCache
import com.mid.varagh.core.designsystem.component.currentLocale
import com.mid.varagh.core.network.VaraghApi
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.IOException
import java.text.NumberFormat
import java.util.Locale
import javax.inject.Inject
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okio.BufferedSink

@Serializable
internal data object PublishBookRoute

@HiltViewModel
internal class PublishBookViewModel @Inject constructor(
    @ApplicationContext private val context: Context,
    private val api: VaraghApi,
    private val profiles: ProfileResponseCache,
) : ViewModel() {
    enum class State { Ready, Uploading, Done, Failed, SalesUnavailable }
    val state = MutableStateFlow(State.Ready)
    val genres = MutableStateFlow<List<com.mid.varagh.core.network.model.CategoryDto>>(emptyList())

    init {
        viewModelScope.launch {
            try {
                genres.value = api.storeCategories()
            } catch (e: CancellationException) {
                throw e
            } catch (_: Exception) {
                state.value = State.Failed
            }
        }
    }

    fun publish(title: String, author: String, uri: Uri, cover: Uri, description: String, price: String, genre: String) {
        if (state.value == State.Uploading || state.value == State.Done) return
        state.value = State.Uploading
        viewModelScope.launch {
            try {
                if (api.readerBookCapabilities()["sales"] != true) {
                    state.value = State.SalesUnavailable
                    return@launch
                }
                fun upload(uri: Uri, mediaType: String, limit: Int) = object : RequestBody() {
                    override fun contentType() = mediaType.toMediaType()
                    override fun writeTo(sink: BufferedSink) {
                        val input = context.contentResolver.openInputStream(uri) ?: throw IOException("PDF unavailable")
                        input.use {
                            val buffer = ByteArray(8192)
                            var bytes = 0
                            while (true) {
                                val count = it.read(buffer)
                                if (count < 0) break
                                bytes += count
                                if (bytes > limit) throw IOException("File exceeds upload limit")
                                sink.write(buffer, 0, count)
                            }
                        }
                    }
                }
                val response = api.publishReaderBook(
                    title.trim().toRequestBody(),
                    author.trim().takeIf(String::isNotEmpty)?.toRequestBody(),
                    "1".toRequestBody(),
                    description.trim().toRequestBody(), price.toRequestBody(), genre.toRequestBody(),
                    MultipartBody.Part.createFormData("file", "book.pdf", upload(uri, "application/pdf", 25 * 1024 * 1024)),
                    MultipartBody.Part.createFormData("cover", "cover", upload(cover, context.contentResolver.getType(cover) ?: "application/octet-stream", 5 * 1024 * 1024)),
                )
                if (response.isSuccessful) {
                    profiles.invalidate()
                    state.value = State.Done
                } else {
                    state.value = State.Failed
                }
            } catch (error: CancellationException) {
                throw error
            } catch (error: retrofit2.HttpException) {
                state.value = if (error.code() == 404) State.SalesUnavailable else State.Failed
            } catch (_: Exception) {
                state.value = State.Failed
            }
        }
    }
}

private class RialVisualTransformation(private val locale: Locale) : VisualTransformation {
    override fun filter(text: AnnotatedString): TransformedText {
        val raw = text.text
        if (raw.isEmpty()) return TransformedText(text, OffsetMapping.Identity)

        val number = raw.toLongOrNull()
        val formatted = if (number != null) {
            NumberFormat.getIntegerInstance(locale).format(number)
        } else {
            raw
        }

        val offsetMapping = object : OffsetMapping {
            override fun originalToTransformed(offset: Int): Int {
                if (offset <= 0) return 0
                val clamped = offset.coerceAtMost(raw.length)
                val remaining = raw.length - clamped
                val commasToRight = remaining / 3
                val totalCommas = (raw.length - 1) / 3
                val commasToLeft = totalCommas - commasToRight
                return clamped + commasToLeft
            }

            override fun transformedToOriginal(offset: Int): Int {
                if (offset <= 0) return 0
                val clamped = offset.coerceAtMost(formatted.length)
                var separatorsBefore = 0
                for (i in 0 until clamped) {
                    val c = formatted[i]
                    if (!c.isDigit()) {
                        separatorsBefore++
                    }
                }
                return (clamped - separatorsBefore).coerceIn(0, raw.length)
            }
        }

        return TransformedText(AnnotatedString(formatted), offsetMapping)
    }
}

private fun convert3DigitsToPersianWords(number: Int): String {
    if (number <= 0) return ""
    val ones = arrayOf("", "یک", "دو", "سه", "چهار", "پنج", "شش", "هفت", "هشت", "نه")
    val teens = arrayOf("ده", "یازده", "دوازده", "سیزده", "چهارده", "پانزده", "شانزده", "هفده", "هجده", "نوزده")
    val tens = arrayOf("", "", "بیست", "سی", "چهل", "پنجاه", "شصت", "هفتاد", "هشتاد", "نود")
    val hundreds = arrayOf("", "صد", "دویست", "سیصد", "چهارصد", "پانصد", "ششصد", "هفتصد", "هشتصد", "نهصد")

    val h = number / 100
    val rem = number % 100
    val t = rem / 10
    val o = rem % 10

    val parts = mutableListOf<String>()
    if (h > 0) parts.add(hundreds[h])

    if (rem in 10..19) {
        parts.add(teens[rem - 10])
    } else {
        if (t > 0) parts.add(tens[t])
        if (o > 0) parts.add(ones[o])
    }

    return parts.joinToString(" و ")
}

internal fun formatTomanToPersianWords(toman: Long): String {
    if (toman <= 0) return ""

    val billion = (toman / 1_000_000_000L).toInt()
    val million = ((toman % 1_000_000_000L) / 1_000_000L).toInt()
    val thousand = ((toman % 1_000_000L) / 1_000L).toInt()
    val remainder = (toman % 1_000L).toInt()

    val parts = mutableListOf<String>()

    if (billion > 0) {
        val bStr = convert3DigitsToPersianWords(billion)
        parts.add("$bStr میلیارد")
    }
    if (million > 0) {
        val mStr = convert3DigitsToPersianWords(million)
        parts.add("$mStr میلیون")
    }
    if (thousand > 0) {
        val tStr = convert3DigitsToPersianWords(thousand)
        parts.add("$tStr هزار")
    }
    if (remainder > 0) {
        val rStr = convert3DigitsToPersianWords(remainder)
        parts.add(rStr)
    }

    return if (parts.isNotEmpty()) parts.joinToString(" و ") + " تومان" else ""
}

@Composable
internal fun PublishBookDialog(onClose: () -> Unit, model: PublishBookViewModel = hiltViewModel()) {
    var title by rememberSaveable { mutableStateOf("") }
    var author by rememberSaveable { mutableStateOf("") }
    var pdf by rememberSaveable { mutableStateOf<Uri?>(null) }
    var cover by rememberSaveable { mutableStateOf<Uri?>(null) }
    var description by rememberSaveable { mutableStateOf("") }
    var priceRial by rememberSaveable { mutableStateOf("") }
    var genre by rememberSaveable { mutableStateOf("") }
    var genresOpen by rememberSaveable { mutableStateOf(false) }
    val genres by model.genres.collectAsStateWithLifecycle()
    var rights by rememberSaveable { mutableStateOf(false) }
    val state by model.state.collectAsStateWithLifecycle()
    val uploading = state == PublishBookViewModel.State.Uploading
    val locale = currentLocale()
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { picked ->
        if (picked != null) pdf = picked
    }
    val coverPicker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { picked ->
        if (picked != null) cover = picked
    }
    LaunchedEffect(state) {
        if (state == PublishBookViewModel.State.Done) onClose()
    }
    val priceRialLong = priceRial.toLongOrNull() ?: 0L
    val priceTomanLong = priceRialLong / 10L
    val isPriceEntered = priceRial.isNotEmpty()
    val isPriceValid = priceTomanLong in 1_000L..10_000_000L

    Surface(shape = MaterialTheme.shapes.extraLarge) {
        Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(20.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text("انتشار کتاب", style = MaterialTheme.typography.titleLarge)
            OutlinedTextField(title, { title = it.take(300) }, label = { Text("نام کتاب") },
                enabled = !uploading, modifier = Modifier.fillMaxWidth(), singleLine = true)
            OutlinedTextField(author, { author = it.take(200) }, label = { Text("نویسنده (اختیاری)") },
                enabled = !uploading, modifier = Modifier.fillMaxWidth(), singleLine = true)
            OutlinedTextField(description, { description = it.take(5000) }, label = { Text("توضیحات کتاب") },
                enabled = !uploading, modifier = Modifier.fillMaxWidth(), maxLines = 4)
            OutlinedTextField(
                value = priceRial,
                onValueChange = { value -> priceRial = value.mapNotNull { it.digitToIntOrNull() }.joinToString("").take(10) },
                label = { Text("قیمت (ریال)") },
                placeholder = { Text("مثلاً ۱۰۰,۰۰۰") },
                trailingIcon = {
                    Text(
                        text = "ریال",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.padding(end = 8.dp)
                    )
                },
                visualTransformation = remember(locale) { RialVisualTransformation(locale) },
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                isError = isPriceEntered && !isPriceValid,
                supportingText = {
                    if (isPriceEntered) {
                        if (priceRialLong < 10_000L) {
                            Text("حداقل قیمت ۱۰,۰۰۰ ریال (۱,۰۰۰ تومان) است", color = MaterialTheme.colorScheme.error)
                        } else if (priceRialLong > 100_000_000L) {
                            Text("حداکثر قیمت ۱۰۰,۰۰۰,۰۰۰ ریال (۱۰ میلیون تومان) است", color = MaterialTheme.colorScheme.error)
                        } else {
                            val wordsToman = formatTomanToPersianWords(priceTomanLong)
                            if (wordsToman.isNotEmpty()) {
                                Text(
                                    text = wordsToman,
                                    color = Color(0xFF2E7D32),
                                    style = MaterialTheme.typography.bodySmall
                                )
                            }
                        }
                    }
                },
                enabled = !uploading,
                singleLine = true,
                modifier = Modifier.fillMaxWidth()
            )
            androidx.compose.foundation.layout.Box {
                TextButton(enabled = !uploading && genres.isNotEmpty(), onClick = { genresOpen = true }) {
                    Text(genres.firstOrNull { it.slug == genre }?.nameFa ?: "انتخاب ژانر")
                }
                DropdownMenu(expanded = genresOpen, onDismissRequest = { genresOpen = false }) {
                    genres.forEach { category ->
                        DropdownMenuItem(text = { Text(category.nameFa.ifBlank { category.nameEn }) },
                            onClick = { genre = category.slug; genresOpen = false })
                    }
                }
            }
            TextButton(onClick = { picker.launch(arrayOf("application/pdf")) }, enabled = !uploading) {
                Text(if (pdf == null) "انتخاب PDF تا ۲۵ مگابایت" else "PDF انتخاب شد · تغییر فایل")
            }
            TextButton(onClick = { coverPicker.launch(arrayOf("image/jpeg", "image/png")) }, enabled = !uploading) {
                Text(if (cover == null) "انتخاب تصویر جلد" else "جلد انتخاب شد · تغییر تصویر")
            }
            Row(verticalAlignment = Alignment.CenterVertically) {
                Checkbox(rights, { rights = it }, enabled = !uploading)
                Text("حق انتشار عمومی این کتاب را دارم.", style = MaterialTheme.typography.bodyMedium)
            }
            if (state == PublishBookViewModel.State.Failed) {
                Text("انتشار انجام نشد. فایل PDF و اتصال اینترنت را بررسی کن.", color = MaterialTheme.colorScheme.error)
            }
            if (state == PublishBookViewModel.State.SalesUnavailable) {
                Text("فروش کتاب کاربران هنوز روی سرور فعال نیست.", color = MaterialTheme.colorScheme.error)
            }
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Button(
                    onClick = {
                        val priceTomanString = priceTomanLong.toString()
                        model.publish(title, author, requireNotNull(pdf), requireNotNull(cover), description, priceTomanString, genre)
                    },
                    enabled = title.isNotBlank() && description.isNotBlank() && isPriceValid &&
                        genre.isNotBlank() && pdf != null && cover != null && rights && !uploading
                ) {
                    Text(if (uploading) "در حال بارگذاری…" else "انتشار در فروشگاه")
                }
                TextButton(onClick = onClose, enabled = !uploading) { Text("بستن") }
            }
        }
    }
}

