package com.mid.varagh.core.network

import com.mid.varagh.core.network.model.BusinessDto
import com.mid.varagh.core.network.model.BusinessPatchDto
import com.mid.varagh.core.network.model.ChapterOrderRequest
import com.mid.varagh.core.network.model.ChapterTitleRequest
import com.mid.varagh.core.network.model.CommentRequest
import com.mid.varagh.core.network.model.CreatedDto
import com.mid.varagh.core.network.model.CreatorProfileDto
import com.mid.varagh.core.network.model.DashboardLinkDto
import com.mid.varagh.core.network.model.EnabledRequest
import com.mid.varagh.core.network.model.ExploreDto
import com.mid.varagh.core.network.model.ListenRequest
import com.mid.varagh.core.network.model.PublishRequest
import com.mid.varagh.core.network.model.RedeemRequest
import com.mid.varagh.core.network.model.ReferralDto
import com.mid.varagh.core.network.model.ReportRequest
import com.mid.varagh.core.network.model.VoiceCategoryDto
import com.mid.varagh.core.network.model.VoiceCommentDto
import com.mid.varagh.core.network.model.VoiceDraftDto
import com.mid.varagh.core.network.model.VoiceDto
import com.mid.varagh.core.network.model.WorkOrderRequest
import com.mid.varagh.core.network.model.VoiceSearchDto
import okhttp3.MultipartBody
import okhttp3.RequestBody
import retrofit2.http.Body
import retrofit2.http.DELETE
import retrofit2.http.GET
import retrofit2.http.Multipart
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.PUT
import retrofit2.http.Part
import retrofit2.http.Path
import retrofit2.http.Query

/** «صداها» (readers' recordings), invitations and creators' pages. */
interface VoicesApi {
    // ---- browse
    @GET("voices/categories")
    suspend fun categories(): List<VoiceCategoryDto>

    @GET("explore")
    suspend fun explore(): ExploreDto

    @GET("explore/categories/{slug}")
    suspend fun category(@Path("slug") slug: String): List<VoiceDto>

    @GET("voices/search")
    suspend fun search(@Query("q") q: String): VoiceSearchDto

    @GET("creators/{username}")
    suspend fun creator(@Path("username") username: String): CreatorProfileDto

    @GET("voices/{id}")
    suspend fun voice(@Path("id") id: String): VoiceDto

    @GET("voices/{id}/comments")
    suspend fun comments(@Path("id") id: String): List<VoiceCommentDto>

    // ---- the creator
    @GET("me/voices")
    suspend fun mine(): List<VoiceDto>

    /** The order of the creator's recordings on their page. */
    @PUT("me/voices/order")
    suspend fun reorderMine(@Body body: WorkOrderRequest): List<VoiceDto>

    @POST("voices")
    suspend fun create(@Body body: VoiceDraftDto): VoiceDto

    @PATCH("voices/{id}")
    suspend fun update(@Path("id") id: String, @Body body: VoiceDraftDto): VoiceDto

    @DELETE("voices/{id}")
    suspend fun delete(@Path("id") id: String)

    @Multipart
    @POST("voices/{id}/cover")
    suspend fun uploadCover(@Path("id") id: String, @Part file: MultipartBody.Part): VoiceDto

    @Multipart
    @POST("voices/{id}/chapters")
    suspend fun addChapter(
        @Path("id") id: String,
        @Part file: MultipartBody.Part,
        @Part("title") title: RequestBody,
        @Part("durationMs") durationMs: RequestBody,
    ): VoiceDto

    /** One piece of a big file (see PieceUploader); the body is the raw bytes. */
    @POST("uploads/chunk")
    suspend fun uploadChunk(
        @Query("upload") upload: String,
        @Query("index") index: Int,
        @Query("total") total: Int,
        @Query("name") name: String,
        @Body piece: RequestBody,
    ): com.mid.varagh.core.network.model.UploadPieceDto

    /** A chapter whose recording already arrived in pieces ([token] from the last piece). */
    @Multipart
    @POST("voices/{id}/chapters")
    suspend fun addUploadedChapter(
        @Path("id") id: String,
        @Part("file__upload") token: RequestBody,
        @Part("title") title: RequestBody,
        @Part("durationMs") durationMs: RequestBody,
    ): VoiceDto

    @PATCH("voices/{id}/chapters/{chapterId}")
    suspend fun renameChapter(@Path("id") id: String, @Path("chapterId") chapterId: String, @Body body: ChapterTitleRequest): VoiceDto

    @PUT("voices/{id}/chapters/order")
    suspend fun reorder(@Path("id") id: String, @Body body: ChapterOrderRequest): VoiceDto

    @DELETE("voices/{id}/chapters/{chapterId}")
    suspend fun deleteChapter(@Path("id") id: String, @Path("chapterId") chapterId: String): VoiceDto

    @POST("voices/{id}/publish")
    suspend fun publish(@Path("id") id: String, @Body body: PublishRequest): VoiceDto

    @POST("voices/{id}/unpublish")
    suspend fun unpublish(@Path("id") id: String): VoiceDto

    // ---- the listener
    @POST("voices/{id}/listen")
    suspend fun listen(@Path("id") id: String, @Body body: ListenRequest)

    @POST("voices/{id}/like")
    suspend fun like(@Path("id") id: String): com.mid.varagh.core.network.model.VoiceLikeDto

    @DELETE("voices/{id}/like")
    suspend fun unlike(@Path("id") id: String): com.mid.varagh.core.network.model.VoiceLikeDto

    @GET("me/voice-activity")
    suspend fun activity(): com.mid.varagh.core.network.model.CreatorActivityPageDto

    @POST("me/voice-activity/read")
    suspend fun activityRead(@Query("id") id: Long?)

    @GET("me/creator-stats")
    suspend fun creatorStats(): com.mid.varagh.core.network.model.CreatorStatsDto

    @POST("voices/{id}/comments")
    suspend fun comment(@Path("id") id: String, @Body body: CommentRequest): CreatedDto

    @DELETE("voices/{id}/comments/{commentId}")
    suspend fun deleteComment(@Path("id") id: String, @Path("commentId") commentId: String)

    @POST("reports")
    suspend fun report(@Body body: ReportRequest)

    // ---- invitations
    @GET("me/referral")
    suspend fun referral(): ReferralDto

    @POST("me/referral/redeem")
    suspend fun redeemReferral(@Body body: RedeemRequest): ReferralDto

    // ---- business mode
    @GET("me/business")
    suspend fun business(): BusinessDto

    @PATCH("me/business")
    suspend fun updateBusiness(@Body body: BusinessPatchDto): BusinessDto

    @PUT("me/business/enabled")
    suspend fun setBusinessEnabled(@Body body: EnabledRequest): BusinessDto

    @POST("me/dashboard-link")
    suspend fun dashboardLink(): DashboardLinkDto
}
