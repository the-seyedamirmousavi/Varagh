package com.mid.varagh.feature.store

import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.model.BookEdition
import com.mid.varagh.core.model.BookAccessLevel
import com.mid.varagh.core.model.StoreBookDetail
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.Locale

/** A book in several languages: which one is offered first, and that the download is of the language picked. */
class StoreEditionsTest {
    private val persian = BookEdition("fa", "صد سال تنهایی", 420, 3_000, "sha-fa", original = true)
    private val english = BookEdition("en", "One Hundred Years of Solitude", 410, 3_500, "sha-en", original = false)
    private val arabic = BookEdition("ar", "مئة عام من العزلة", 400, 3_200, null, original = false)

    private fun detail(vararg editions: BookEdition) = StoreBookDetail(
        id = "b", title = "صد سال تنهایی", author = "مارکز", description = null, language = "fa", pageCount = 420, coverUrl = null,
        access = BookAccessLevel.FREE, hasPdf = true, hasAudiobook = false, audioTrackCount = 0, audioDurationMs = 0,
        contentVersion = 3, categories = emptyList(), owned = null, editions = editions.toList(),
    )

    @Test
    fun theAppsLanguageIsOfferedFirst_elseTheOriginal() {
        val editions = listOf(persian, english, arabic)
        assertEquals("en", StoreBookViewModel.preferredLanguage(editions, appLanguage = "en"))
        assertEquals("fa", StoreBookViewModel.preferredLanguage(editions, appLanguage = "de"))
        assertEquals("pt-BR", StoreBookViewModel.preferredLanguage(listOf(persian, english.copy(language = "pt-BR")), appLanguage = "pt"))
        assertNull(StoreBookViewModel.preferredLanguage(emptyList(), appLanguage = "fa"))
    }

    @Test
    fun theDownloadIsOfThePickedLanguage() {
        val d = detail(persian, english, arabic)
        assertTrue(d.isMultilingual)

        val en = d.download(english, grantedAt = 5)!!
        assertEquals("en", en.language)
        assertEquals("sha-en", en.pdfSha256)
        assertEquals(3_500L, en.pdfSizeBytes)
        assertEquals("One Hundred Years of Solitude", en.book.title) // the library shows the title in that language

        val original = d.download(persian, grantedAt = 5)!!
        assertNull("the original keeps the download it always had", original.language)
        assertEquals("sha-fa", original.pdfSha256)

        // without a checksum (not yet allowed to download) there is nothing to verify, so no download
        assertNull(d.download(arabic, grantedAt = 5))
    }

    @Test
    fun theSelectionFallsBackToTheOriginal_andKnowsWhatIsAlreadyInTheLibrary() {
        val state = StoreBookUiState(detail = detail(persian, english), loading = false, downloaded = setOf(PurchasedContentRepository.ORIGINAL))
        assertEquals("fa", state.selectedEdition?.language)
        assertTrue(state.isDownloaded(persian))
        assertFalse(state.isDownloaded(english))

        val picked = state.copy(selectedLanguage = "en", downloaded = setOf("en"))
        assertEquals("en", picked.selectedEdition?.language)
        assertTrue(picked.isDownloaded(english))
        assertFalse(picked.isDownloaded(persian))
        assertFalse(StoreBookUiState(detail = detail(persian), loading = false).detail!!.isMultilingual)
    }

    @Test
    fun languagesAreNamedInTheirOwnLanguageOrInTheApps() {
        assertEquals("English", languageName("en", inLanguageOf = null))
        assertEquals("فارسی", languageName("fa", inLanguageOf = null))
        assertEquals("انگلیسی", languageName("en", inLanguageOf = Locale.forLanguageTag("fa")))
        assertEquals("Persian", languageName("fa", inLanguageOf = Locale.ENGLISH))
    }

    @Test
    fun localizedCoverUsesPersianWhenMissingAndKeepsTheSelectedEdition() {
        val fa = persian.copy(coverUrl = "https://example.test/fa.png")
        val en = english.copy(author = "García Márquez")
        val book = detail(fa, en).copy(coverUrl = "https://example.test/original.png")
        assertEquals(fa.coverUrl, book.coverFor(en))
        assertEquals(fa.coverUrl, book.coverFor(en.copy(coverUrl = " ")))
        assertEquals(en.title, book.download(en, 0)?.book?.title)
        assertEquals(en.author, book.download(en, 0)?.book?.author)
        assertEquals(fa.coverUrl, book.download(en, 0)?.book?.coverUrl)
        val withCover = en.copy(coverUrl = "https://example.test/en.png")
        assertEquals(withCover.coverUrl, book.coverFor(withCover))
        assertEquals(book.coverUrl, book.copy(editions = emptyList()).coverFor(en))
        assertNull(detail(en).coverFor(en))
    }
}
