package com.mid.varagh.core.data.annotation

import com.mid.varagh.core.domain.repository.AnnotationRepository
import com.mid.varagh.core.model.AnnotationColor
import com.mid.varagh.core.model.AnnotationKind
import com.mid.varagh.core.model.NormalizedPoint
import com.mid.varagh.core.model.NormalizedRect
import com.mid.varagh.core.model.PageAnnotation
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import java.io.File

/**
 * Annotations of store downloads: one small JSON file per book in app-private storage, next to the
 * protected book itself. Writes are atomic (temporary file, then rename) so a crash cannot leave a
 * half-written file, and a damaged file is set aside instead of crashing the reader.
 */
class SidecarAnnotationRepository(private val directory: File) : AnnotationRepository {

    private val json = Json { ignoreUnknownKeys = true; encodeDefaults = true }
    private val writeLock = Mutex()
    private val changes = MutableStateFlow(0L)

    override fun observe(bookId: Long): Flow<List<PageAnnotation>> =
        changes.map { read(bookId) }.distinctUntilChanged().flowOn(Dispatchers.IO)

    override suspend fun apply(bookId: Long, add: List<PageAnnotation>, removeIds: Set<String>) {
        writeLock.withLock {
            withContext(Dispatchers.IO) {
                val updated = read(bookId).filterNot { it.id in removeIds || it.id in add.map(PageAnnotation::id) } + add
                write(bookId, updated)
            }
            changes.update { it + 1 }
        }
    }

    override suspend fun clear(bookId: Long) {
        writeLock.withLock {
            withContext(Dispatchers.IO) { file(bookId).delete() }
            changes.update { it + 1 }
        }
    }

    private fun file(bookId: Long) = File(directory, "$bookId.json")

    private fun read(bookId: Long): List<PageAnnotation> {
        val file = file(bookId)
        if (!file.isFile) return emptyList()
        return try {
            json.decodeFromString(StoredFile.serializer(), file.readText()).items.mapNotNull { runCatching { it.toModel() }.getOrNull() }
        } catch (e: Exception) {
            file.renameTo(File(directory, "$bookId.json.damaged")) // keep it for inspection, start clean
            emptyList()
        }
    }

    private fun write(bookId: Long, items: List<PageAnnotation>) {
        directory.mkdirs()
        val temp = File(directory, "$bookId.json.tmp")
        temp.writeText(json.encodeToString(StoredFile.serializer(), StoredFile(items = items.map(StoredAnnotation::of))))
        if (items.isEmpty()) {
            temp.delete()
            file(bookId).delete()
        } else if (!temp.renameTo(file(bookId))) {
            file(bookId).delete()
            check(temp.renameTo(file(bookId))) { "Could not save annotations" }
        }
    }

    @Serializable
    private data class StoredFile(val version: Int = 1, val items: List<StoredAnnotation>)

    @Serializable
    private data class StoredRect(val l: Float, val t: Float, val r: Float, val b: Float)

    @Serializable
    private data class StoredPoint(val x: Float, val y: Float)

    @Serializable
    private data class StoredAnnotation(
        val id: String,
        val page: Int,
        val kind: String,
        val color: String,
        val rects: List<StoredRect> = emptyList(),
        val strokes: List<List<StoredPoint>> = emptyList(),
        val strokeWidth: Float = 0f,
        val point: StoredPoint? = null,
        val text: String? = null,
        val createdAt: Long,
    ) {
        fun toModel() = PageAnnotation(
            id = id,
            page = page,
            kind = AnnotationKind.valueOf(kind),
            color = AnnotationColor.valueOf(color),
            rects = rects.map { NormalizedRect(it.l, it.t, it.r, it.b) },
            strokes = strokes.map { s -> s.map { NormalizedPoint(it.x, it.y) } },
            strokeWidth = strokeWidth,
            point = point?.let { NormalizedPoint(it.x, it.y) },
            text = text,
            createdAt = createdAt,
        )

        companion object {
            fun of(a: PageAnnotation) = StoredAnnotation(
                id = a.id,
                page = a.page,
                kind = a.kind.name,
                color = a.color.name,
                rects = a.rects.map { StoredRect(it.left, it.top, it.right, it.bottom) },
                strokes = a.strokes.map { s -> s.map { StoredPoint(it.x, it.y) } },
                strokeWidth = a.strokeWidth,
                point = a.point?.let { StoredPoint(it.x, it.y) },
                text = a.text,
                createdAt = a.createdAt,
            )
        }
    }
}
