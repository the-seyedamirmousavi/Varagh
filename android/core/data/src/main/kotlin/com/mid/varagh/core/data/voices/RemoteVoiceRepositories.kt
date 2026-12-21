package com.mid.varagh.core.data.voices

import com.mid.varagh.core.data.remote.apiCall
import com.mid.varagh.core.domain.repository.BusinessRepository
import com.mid.varagh.core.domain.repository.ProfileSetupRepository
import com.mid.varagh.core.domain.repository.ReferralRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.domain.repository.VoiceScriptRepository
import com.mid.varagh.core.model.BusinessCard
import com.mid.varagh.core.model.BusinessDraft
import com.mid.varagh.core.model.BusinessKind
import com.mid.varagh.core.model.BusinessProfile
import com.mid.varagh.core.model.CreatorProfile
import com.mid.varagh.core.model.ExplorePage
import com.mid.varagh.core.model.ReferralState
import com.mid.varagh.core.model.ReportReason
import com.mid.varagh.core.model.SuggestedCreator
import com.mid.varagh.core.model.VoiceAccess
import com.mid.varagh.core.model.VoiceCategory
import com.mid.varagh.core.model.VoiceChapter
import com.mid.varagh.core.model.VoiceComment
import com.mid.varagh.core.model.VoiceCreator
import com.mid.varagh.core.model.VoiceDetail
import com.mid.varagh.core.model.VoiceDraft
import com.mid.varagh.core.model.VoiceProgress
import com.mid.varagh.core.model.VoiceRights
import com.mid.varagh.core.model.VoiceScript
import com.mid.varagh.core.model.VoiceSearchResult
import com.mid.varagh.core.model.VoiceSummary
import com.mid.varagh.core.network.VaraghApi
import com.mid.varagh.core.network.VoicesApi
import com.mid.varagh.core.network.model.BusinessDto
import com.mid.varagh.core.network.model.BusinessPatchDto
import com.mid.varagh.core.network.model.ChapterOrderRequest
import com.mid.varagh.core.network.model.ChapterTitleRequest
import com.mid.varagh.core.network.model.CommentRequest
import com.mid.varagh.core.network.model.EnabledRequest
import com.mid.varagh.core.network.model.PublishRequest
import com.mid.varagh.core.network.model.RedeemRequest
import com.mid.varagh.core.network.model.ReferralDto
import com.mid.varagh.core.network.model.ReportRequest
import com.mid.varagh.core.network.model.VoiceCommentDto
import com.mid.varagh.core.network.model.VoiceCreatorDto
import com.mid.varagh.core.network.model.VoiceDraftDto
import com.mid.varagh.core.network.model.VoiceDto
import com.mid.varagh.core.network.model.WorkOrderRequest
import okhttp3.MediaType
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okio.BufferedSink
import okio.source
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.core.edit
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.map
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class RemoteVoiceRepository @Inject constructor(
    private val api: VoicesApi,
    private val main: VaraghApi,
    private val auth: com.mid.varagh.core.domain.repository.AuthRepository,
    @dagger.hilt.android.qualifiers.ApplicationContext context: android.content.Context,
    private val json: kotlinx.serialization.json.Json,
) : VoiceRepository {

    private val exploreCache = context.getSharedPreferences("podcast_explore", android.content.Context.MODE_PRIVATE)

    override suspend fun categories() = apiCall { api.categories() }.map { VoiceCategory(it.slug, it.name, it.emoji, it.count) }

    override suspend fun explore(): ExplorePage = exploreResponse().let { d ->
        ExplorePage(
            spotlight = d.spotlight?.toSummary(),
            forYou = d.forYou.map { it.toSummary() },
            trending = d.trending.map { it.toSummary() },
            newVoices = d.newVoices.map { it.toSummary() },
            topRated = d.topRated.map { it.toSummary() },
            categories = d.categories.map { VoiceCategory(it.slug, it.name, it.emoji, it.count) },
            creators = d.creators.map { SuggestedCreator(it.toCreator(), it.workCount) },
            weeklyCreators = d.weeklyCreators.map {
                com.mid.varagh.core.model.WeeklyCreator(
                    VoiceCreator(it.id, it.username, it.displayName.ifBlank { it.username }, it.avatarUrl, it.goldUntil), it.weekListeners, it.weekLikes, it.weekComments,
                )
            },
        )
    }


    private suspend fun exploreResponse(): com.mid.varagh.core.network.model.ExploreDto {
        val account = auth.authState.first()
        val key = when (account) {
            is com.mid.varagh.core.model.AuthState.SignedIn -> account.userId.takeIf(String::isNotBlank)
            else -> "guest"
        }
        val serializer = com.mid.varagh.core.network.model.ExploreDto.serializer()
        return try {
            apiCall { api.explore() }.also { response ->
                if (key != null && auth.authState.first() == account) {
                    val payload = json.encodeToString(serializer, response)
                    exploreCache.edit().putString(key, "${System.currentTimeMillis()}\n$payload").apply()
                }
            }
        } catch (error: com.mid.varagh.core.domain.VaraghException.Network) {
            val raw = key?.let { exploreCache.getString(it, null) } ?: throw error
            val savedAt = raw.substringBefore('\n').toLongOrNull() ?: throw error
            if (System.currentTimeMillis() - savedAt !in 0..86_400_000 || auth.authState.first() != account) throw error
            runCatching { json.decodeFromString(serializer, raw.substringAfter('\n')) }.getOrElse { throw error }
        }
    }

    override suspend fun setLiked(id: String, liked: Boolean) =
        apiCall { if (liked) api.like(id) else api.unlike(id) }.let { com.mid.varagh.core.model.VoiceLike(it.liked, it.likeCount) }

    override suspend fun activity() = apiCall { api.activity() }.let { p ->
        com.mid.varagh.core.model.CreatorActivityPage(
            unread = p.unread,
            items = p.items.map {
                com.mid.varagh.core.model.CreatorActivity(
                    id = it.id, kind = it.kind, detail = it.detail, workId = it.work?.id, workTitle = it.work?.title,
                    actor = it.actor?.toCreator(), createdAt = it.createdAt, unread = it.unread,
                )
            },
        )
    }

    override suspend fun markActivityRead(id: Long?) = apiCall { api.activityRead(id) }

    override suspend fun creatorStats() = apiCall { api.creatorStats() }.let { s ->
        com.mid.varagh.core.model.CreatorStats(
            works = s.works, listeners = s.listeners, likes = s.likes, comments = s.comments, listenedMinutes = s.listenedMinutes,
            rating = s.rating,
            thisWeek = com.mid.varagh.core.model.CreatorWeek(s.thisWeek.listeners, s.thisWeek.likes, s.thisWeek.comments),
            lastWeek = com.mid.varagh.core.model.CreatorWeek(s.lastWeek.listeners, s.lastWeek.likes, s.lastWeek.comments),
            bestThisWeek = s.bestThisWeek?.toSummary(),
        )
    }

    override suspend fun category(slug: String) = apiCall { api.category(slug) }.map { it.toSummary() }

    override suspend fun search(query: String) = apiCall { api.search(query) }.let { d ->
        VoiceSearchResult(d.works.map { it.toSummary() }, d.creators.map { it.toCreator() })
    }

    override suspend fun creator(username: String): CreatorProfile = apiCall { api.creator(username) }.let { d ->
        CreatorProfile(
            creator = VoiceCreator(d.id, d.username, d.displayName.ifBlank { d.username }, d.avatarUrl, d.goldUntil),
            bio = d.bio, followers = d.followers, following = d.following, followedByMe = d.followedByMe, isMe = d.isMe,
            workCount = d.workCount, listeners = d.listeners, rating = d.rating, works = d.works.map { it.toSummary() },
            business = d.business?.let { b ->
                BusinessCard(
                    kind = BusinessKind.entries.firstOrNull { it.name == b.kind } ?: BusinessKind.OTHER, kindName = b.kindName,
                    headline = b.headline, about = b.about, city = b.city, website = b.website, instagram = b.instagram, telegram = b.telegram,
                    youtube = b.youtube, contactEmail = b.contactEmail, verified = b.verified == true,
                )
            },
        )
    }

    override suspend fun detail(id: String) = apiCall { api.voice(id) }.toDetail()

    override suspend fun comments(id: String) = apiCall { api.comments(id) }.map { it.toComment() }

    override suspend fun mine() = apiCall { api.mine() }.map { it.toSummary() }

    override suspend fun reorderMine(ids: List<String>) = apiCall { api.reorderMine(WorkOrderRequest(ids)) }.map { it.toSummary() }

    override suspend fun create(draft: VoiceDraft) = apiCall { api.create(draft.toDto()) }.toDetail()

    override suspend fun update(id: String, draft: VoiceDraft) = apiCall { api.update(id, draft.toDto()) }.toDetail()

    override suspend fun uploadCover(id: String, image: File) = apiCall {
        api.uploadCover(id, MultipartBody.Part.createFormData("file", image.name, ProgressBody(image, "image/png".toMediaType()) {}))
    }.toDetail()

    override suspend fun addChapter(id: String, recording: File, title: String, durationMs: Long, onProgress: (Float) -> Unit) = apiCall {
        // in pieces: a shaky mobile line costs one piece, not the whole recording (and a second try goes on from there)
        val token = PieceUploader(api).upload(recording, onProgress)
        if (token != null) {
            api.addUploadedChapter(id, token.toRequestBody(TEXT), title.toRequestBody(TEXT), durationMs.toString().toRequestBody(TEXT))
        } else {
            // a server that does not take pieces yet: the whole file at once, as before
            api.addChapter(
                id,
                MultipartBody.Part.createFormData("file", recording.name, ProgressBody(recording, "audio/mp4".toMediaType(), onProgress)),
                title.toRequestBody(TEXT),
                durationMs.toString().toRequestBody(TEXT),
            )
        }
    }.toDetail()

    override suspend fun renameChapter(id: String, chapterId: String, title: String) = apiCall { api.renameChapter(id, chapterId, ChapterTitleRequest(title)) }.toDetail()

    override suspend fun reorderChapters(id: String, chapterIds: List<String>) = apiCall { api.reorder(id, ChapterOrderRequest(chapterIds)) }.toDetail()

    override suspend fun deleteChapter(id: String, chapterId: String) = apiCall { api.deleteChapter(id, chapterId) }.toDetail()

    override suspend fun publish(id: String) = apiCall { api.publish(id, PublishRequest(rightsConfirmed = true)) }.toDetail()

    override suspend fun unpublish(id: String) = apiCall { api.unpublish(id) }.toDetail()

    override suspend fun delete(id: String) = apiCall { api.delete(id) }

    override suspend fun comment(id: String, body: String, stars: Int?, parentId: String?) {
        apiCall { api.comment(id, CommentRequest(body, stars, parentId)) }
    }

    override suspend fun deleteComment(id: String, commentId: String) = apiCall { api.deleteComment(id, commentId) }

    override suspend fun report(targetType: String, targetId: String, reason: ReportReason, details: String?) =
        apiCall { api.report(ReportRequest(targetType, targetId, reason.name, details)) }

    override suspend fun follow(userId: String) = apiCall { main.follow(userId) }

    override suspend fun unfollow(userId: String) = apiCall { main.unfollow(userId) }

    private companion object {
        val TEXT = "text/plain".toMediaType()
    }
}

/** A file body that reports how much of it was sent, so the studio can show an upload bar. */
internal class ProgressBody(private val file: File, private val type: MediaType, private val onProgress: (Float) -> Unit) : RequestBody() {
    override fun contentType() = type

    override fun contentLength() = file.length()

    override fun writeTo(sink: BufferedSink) {
        val total = file.length().coerceAtLeast(1)
        var sent = 0L
        file.source().use { source ->
            val buffer = okio.Buffer()
            while (true) {
                val read = source.read(buffer, 64 * 1024)
                if (read == -1L) break
                sink.write(buffer, read)
                sent += read
                onProgress((sent.toFloat() / total).coerceIn(0f, 1f))
            }
        }
    }
}

@Singleton
class RemoteReferralRepository @Inject constructor(private val api: VoicesApi) : ReferralRepository {
    override suspend fun state() = apiCall { api.referral() }.toState()

    override suspend fun redeem(code: String) = apiCall { api.redeemReferral(RedeemRequest(code.trim())) }.toState()

    private fun ReferralDto.toState() = ReferralState(code, link, every, rewardDays, qualified, pending, progress, rewards, minMinutes, invitedBy, canRedeem)
}

internal fun VoiceCreatorDto.toCreator() = VoiceCreator(id, username, displayName.ifBlank { username }, avatarUrl, goldUntil)

internal fun VoiceDto.toSummary() = VoiceSummary(
    id = id, title = title, category = category, language = language, coverUrl = coverUrl,
    access = if (access.equals("GOLD", ignoreCase = true)) VoiceAccess.GOLD else VoiceAccess.FREE,
    chapterCount = chapterCount, durationMs = durationMs, listeners = listeners, rating = rating, ratingCount = ratingCount,
    commentCount = commentCount, publishedAt = publishedAt, creator = creator?.toCreator(), status = status, likeCount = likeCount,
)

internal fun VoiceDto.toDetail() = VoiceDetail(
    summary = toSummary(),
    description = description,
    rights = VoiceRights.entries.firstOrNull { it.name == rights } ?: VoiceRights.OWN,
    rightsNote = rightsNote,
    chapters = chapters.map { VoiceChapter(it.id, it.position, it.title, it.durationMs, it.streamUrl) },
    canListen = canListen, mine = mine,
    progress = progress?.let { VoiceProgress(it.chapterId, it.positionMs, it.completed) },
    myStars = myStars, completionRate = completionRate, likeCount = likeCount, likedByMe = likedByMe,
)

internal fun VoiceCommentDto.toComment(): VoiceComment = VoiceComment(
    id = id, body = body, stars = stars, createdAt = createdAt, author = author?.toCreator(), byCreator = byCreator, mine = mine,
    hidden = hidden == true, replies = replies.map { it.toComment() },
)

internal fun VoiceDraft.toDto() = VoiceDraftDto(title, description, category, language, access?.name, rights?.name, rightsNote)

@Singleton
class RemoteBusinessRepository @Inject constructor(
    private val api: VoicesApi,
    private val profiles: com.mid.varagh.core.data.repository.remote.ProfileResponseCache,
) : BusinessRepository {
    private val state = MutableStateFlow<BusinessProfile?>(null)
    override val profile: StateFlow<BusinessProfile?> = state.asStateFlow()

    override suspend fun refresh() = remember(apiCall { api.business() })

    override suspend fun setEnabled(enabled: Boolean) = remember(apiCall { api.setBusinessEnabled(EnabledRequest(enabled)) }).also { profiles.invalidate() }

    override suspend fun update(draft: BusinessDraft) = remember(
        apiCall {
            api.updateBusiness(
                BusinessPatchDto(
                    draft.kind?.name, draft.brandName, draft.headline, draft.about, draft.categories, draft.city, draft.website,
                    draft.instagram, draft.telegram, draft.youtube, draft.contactEmail,
                ),
            )
        },
    ).also { profiles.invalidate() }

    override suspend fun dashboardLink(): String = apiCall { api.dashboardLink() }.url

    override fun clear() {
        state.value = null
    }

    private fun remember(d: BusinessDto): BusinessProfile = BusinessProfile(
        enabled = d.enabled, kind = BusinessKind.entries.firstOrNull { it.name == d.kind } ?: BusinessKind.OTHER, brandName = d.brandName,
        headline = d.headline, about = d.about, categories = d.categories, city = d.city, website = d.website, instagram = d.instagram,
        telegram = d.telegram, youtube = d.youtube, contactEmail = d.contactEmail, payoutName = d.payoutName, ibanLast4 = d.ibanLast4,
        verified = d.verified, checklist = d.checklist, completeness = d.completeness,
    ).also { state.value = it }
}

/** "bookId:page" per voice, on this phone. */
@Singleton
class DataStoreVoiceScriptRepository @Inject constructor(private val store: DataStore<Preferences>) : VoiceScriptRepository {
    override fun observe(workId: String): Flow<VoiceScript?> = store.data.map { prefs ->
        prefs[key(workId)]?.split(':')?.takeIf { it.size == 2 }?.let { (book, page) ->
            val id = book.toLongOrNull() ?: return@let null
            VoiceScript(id, page.toIntOrNull()?.coerceAtLeast(0) ?: 0)
        }
    }

    override suspend fun set(workId: String, script: VoiceScript?) {
        store.edit { if (script == null) it.remove(key(workId)) else it[key(workId)] = "${script.bookId}:${script.page.coerceAtLeast(0)}" }
    }

    private fun key(workId: String) = stringPreferencesKey("voice_script_$workId")
}

/** The first-run guide's flag, on this phone. */
@Singleton
class DataStoreProfileSetupRepository @Inject constructor(private val store: DataStore<Preferences>) : ProfileSetupRepository {
    override val done: Flow<Boolean> = store.data.map { it[KEY] == true }

    override suspend fun markDone() {
        store.edit { it[KEY] = true }
    }

    private companion object {
        val KEY = booleanPreferencesKey("profile_setup_done")
    }
}
