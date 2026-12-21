package com.mid.varagh.feature.library

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.width
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.mid.varagh.core.designsystem.component.VaraghCard
import com.mid.varagh.core.designsystem.theme.VaraghSpacing
import com.mid.varagh.core.domain.repository.LibraryPreparation
import com.mid.varagh.core.model.BookWithProgress
import com.mid.varagh.core.model.LibrarySort
import java.util.Locale

internal sealed interface ShelfBook {
    val key: String
    val title: String
    val addedAt: Long
    val lastActivity: Long

    data class Download(
        val value: BookWithProgress,
        val catalogId: String?,
        val requests: List<LibraryPreparation> = emptyList(),
        val localEditionCount: Int = 1,
    ) : ShelfBook {
        override val key get() = catalogId?.let { "catalog_$it" } ?: "book_${value.book.id}"
        override val title get() = value.book.title
        override val addedAt get() = value.book.addedAt
        override val lastActivity get() = value.book.lastOpenedAt ?: addedAt
    }

    data class Preparation(val requests: List<LibraryPreparation>) : ShelfBook {
        val book get() = requests.first()
        override val key get() = "catalog_${book.bookId}"
        val preparing get() = requests.any { it.status != "READY" }
        override val title get() = book.title
        override val addedAt get() = book.updatedAt
        override val lastActivity get() = addedAt
    }
}

internal fun libraryShelf(
    books: List<BookWithProgress>,
    requests: List<LibraryPreparation>,
    sort: LibrarySort,
    catalogIds: Map<Long, String>,
): List<ShelfBook> {
    val requestsByBook = requests.groupBy(LibraryPreparation::bookId).toMutableMap()
    val downloads = books.map { item ->
        ShelfBook.Download(item, catalogIds[item.book.id] ?: item.book.remoteId)
    }.groupBy(ShelfBook.Download::key).values.map { editions ->
        val displayed = editions.maxBy { it.lastActivity }
        displayed.copy(
            requests = displayed.catalogId?.let(requestsByBook::remove).orEmpty(),
            localEditionCount = editions.size,
        )
    }

    val shelf = downloads + requestsByBook.values.map { ShelfBook.Preparation(it) }
    return when (sort) {
        LibrarySort.TITLE -> shelf.sortedWith(compareBy<ShelfBook, String>(String.CASE_INSENSITIVE_ORDER) { it.title })
        LibrarySort.DATE_ADDED -> shelf.sortedByDescending(ShelfBook::addedAt)
        LibrarySort.LAST_OPENED -> shelf.sortedByDescending(ShelfBook::lastActivity)
    }
}

@Composable
internal fun PreparationShelfItem(
    item: ShelfBook.Preparation,
    onOpen: ((String) -> Unit)?,
    grid: Boolean,
) {
    val book = item.book
    val open = onOpen?.let { navigate -> { navigate(book.bookId) } }
    val tag = Modifier.testTag(item.key)
    if (grid) {
        Column(
            modifier = if (open == null) tag else tag.clickable(onClick = open),
            verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall),
        ) {
            LibraryPreparationArtwork(book, Modifier.fillMaxWidth(), item.preparing)
            PreparationDetails(item, grid = true)
        }
    } else {
        VaraghCard(
            onClick = open,
            contentPadding = PaddingValues(VaraghSpacing.Medium),
            modifier = tag,
        ) {
            Row(
                horizontalArrangement = Arrangement.spacedBy(VaraghSpacing.Medium),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                LibraryPreparationArtwork(book, Modifier.width(56.dp), item.preparing)
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(VaraghSpacing.XSmall)) {
                    PreparationDetails(item, grid = false)
                }
            }
        }
    }
}

@Composable
private fun PreparationDetails(item: ShelfBook.Preparation, grid: Boolean) {
    Text(
        item.title,
        style = if (grid) MaterialTheme.typography.titleSmall else MaterialTheme.typography.titleMedium,
        maxLines = 2,
        overflow = TextOverflow.Ellipsis,
    )
    item.book.author?.let { author ->
        Text(
            author,
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
        )
    }
    PreparationLabels(item.requests)
}

@Composable
internal fun PreparationLabels(requests: List<LibraryPreparation>, onOpen: (() -> Unit)? = null) {
    requests.forEach { request ->
        val language = Locale.forLanguageTag(request.language)
        val stage = when (request.status) {
            "READY" -> R.string.preparation_ready
            "TRANSLATE" -> R.string.preparation_translate
            "BUILD_COVER", "BUILD_POSTER" -> R.string.preparation_cover
            "QUALITY_CONTROL" -> R.string.preparation_quality
            "REQUESTED" -> R.string.preparation_waiting
            else -> R.string.preparation_working
        }
        val statusText = stringResource(stage)
        Text(
            if (request.status == "REQUESTED") statusText else language.getDisplayName(language) + " · " + statusText,
            style = MaterialTheme.typography.labelMedium,
            color = MaterialTheme.colorScheme.primary,
            modifier = if (onOpen == null) Modifier else Modifier.clickable(onClick = onOpen),
        )
    }
}
