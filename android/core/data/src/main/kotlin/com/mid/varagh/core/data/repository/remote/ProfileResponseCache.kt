package com.mid.varagh.core.data.repository.remote

import android.content.Context
import com.mid.varagh.core.network.model.PublicReaderDto
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.serialization.json.Json

@Singleton
class ProfileResponseCache @Inject constructor(
    @ApplicationContext context: Context,
    private val json: Json,
) {
    private val preferences = context.getSharedPreferences("reader_profile_cache", Context.MODE_PRIVATE)

    data class Entry(val age: Long, val profile: PublicReaderDto)

    @Synchronized
    fun get(key: String): Entry? {
        val raw = preferences.getString(key, null) ?: return null
        val savedAt = raw.substringBefore('\n').toLongOrNull() ?: return null
        val age = System.currentTimeMillis() - savedAt
        if (age !in 0..86_400_000) {
            remove(key)
            return null
        }
        return runCatching {
            Entry(age, json.decodeFromString(PublicReaderDto.serializer(), raw.substringAfter('\n')))
        }.getOrNull()
    }

    @Synchronized
    fun put(key: String, profile: PublicReaderDto) {
        val payload = json.encodeToString(PublicReaderDto.serializer(), profile)
        if (payload.length > 128_000) {
            remove(key)
            return
        }
        val editor = preferences.edit()
        val older = preferences.all.entries.filter { it.key != key }
            .sortedByDescending { (it.value as? String)?.substringBefore('\n')?.toLongOrNull() ?: 0L }
        older.drop(23).forEach { editor.remove(it.key) }
        editor.putString(key, "${System.currentTimeMillis()}\n$payload").apply()
    }

    @Synchronized
    fun remove(key: String) {
        preferences.edit().remove(key).apply()
    }

    @Synchronized
    fun invalidate() {
        preferences.edit().clear().apply()
    }
}
