package com.mid.varagh.core.network

import com.mid.varagh.core.network.model.AccessInfoDto
import com.mid.varagh.core.network.model.AnalyticsBatchDto
import com.mid.varagh.core.network.model.AnalyticsResultDto
import com.mid.varagh.core.network.model.AppConfigDto
import com.mid.varagh.core.network.model.AudioManifestDto
import com.mid.varagh.core.network.model.AuthResponseDto
import com.mid.varagh.core.network.model.AuthorDto
import com.mid.varagh.core.network.model.AvatarResponseDto
import com.mid.varagh.core.network.model.BookMetaDto
import com.mid.varagh.core.network.model.CategoryDto
import com.mid.varagh.core.network.model.FeedPageDto
import com.mid.varagh.core.network.model.LibraryEntryDto
import com.mid.varagh.core.network.model.LibraryEntryRequest
import com.mid.varagh.core.network.model.LibraryPatchDto
import com.mid.varagh.core.network.model.ListeningProgressDto
import com.mid.varagh.core.network.model.LoginRequest
import com.mid.varagh.core.network.model.OidcSignInRequestDto
import com.mid.varagh.core.network.model.PageDto
import com.mid.varagh.core.network.model.PhoneRequestDto
import com.mid.varagh.core.network.model.PremiumOfferDto
import com.mid.varagh.core.network.model.PremiumPurchaseDto
import com.mid.varagh.core.network.model.PremiumPurchaseRequest
import com.mid.varagh.core.network.model.RegionDto
import com.mid.varagh.core.network.model.PhoneVerifyRequestDto
import com.mid.varagh.core.network.model.ProgressRequest
import com.mid.varagh.core.network.model.ProgressResultDto
import com.mid.varagh.core.network.model.PublicReaderDto
import com.mid.varagh.core.network.model.PurchasedBookDto
import com.mid.varagh.core.network.model.ReadingSessionDto
import com.mid.varagh.core.network.model.ReadingStatsDto
import com.mid.varagh.core.network.model.RefreshRequest
import com.mid.varagh.core.network.model.RegisterRequest
import com.mid.varagh.core.network.model.StoreBookDetailDto
import com.mid.varagh.core.network.model.StoreBookDto
import com.mid.varagh.core.network.model.TokenPairDto
import com.mid.varagh.core.network.model.UserProfileDto
import com.mid.varagh.core.network.model.UserProfilePatchDto
import okhttp3.MultipartBody
import retrofit2.http.Body
import retrofit2.http.DELETE
import retrofit2.http.GET
import retrofit2.http.Multipart
import retrofit2.Response
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.Part
import retrofit2.http.PUT
import retrofit2.http.Path
import retrofit2.http.Query

/**
 * The Varagh REST API, exactly as specified in docs/api-contract.yaml. Only used when
 * USE_REMOTE_BACKEND is true. PDF files are never uploaded: only metadata, progress and stats.
 */
interface VaraghApi {
    // Auth (no bearer token)
    @POST("auth/register")
    suspend fun register(@Body body: RegisterRequest): AuthResponseDto

    @POST("auth/login")
    suspend fun login(@Body body: LoginRequest): AuthResponseDto

    @POST("auth/refresh")
    suspend fun refresh(@Body body: RefreshRequest): TokenPairDto

    // Sign in by SMS code and by OpenID Connect ID token (no bearer token; see backend-laravel README)
    @POST("auth/phone/request")
    suspend fun requestPhoneCode(@Body body: PhoneRequestDto)

    @POST("auth/phone/verify")
    suspend fun verifyPhoneCode(@Body body: PhoneVerifyRequestDto): AuthResponseDto

    @POST("auth/oidc")
    suspend fun oidcSignIn(@Body body: OidcSignInRequestDto): AuthResponseDto

    /** Development servers only: a session for a sample account. */
    @POST("auth/demo")
    suspend fun demoSignIn(@Body body: com.mid.varagh.core.network.model.DemoLoginRequest): AuthResponseDto

    // Public configuration and usage analytics
    @GET("config")
    suspend fun appConfig(): AppConfigDto

    @POST("analytics/events")
    suspend fun sendAnalytics(@Body body: AnalyticsBatchDto): AnalyticsResultDto

    @DELETE("analytics/installs/{id}")
    suspend fun eraseAnalytics(@Path("id") installId: String)

    // Notifications from the panel (the daily check-in) and «پرمطالعه‌ترین‌ها»

    @GET("inbox")
    suspend fun inbox(@Query("deliver") deliver: Int? = null): com.mid.varagh.core.network.model.InboxDto

    @POST("inbox/{id}/opened")
    suspend fun inboxOpened(@Path("id") id: String)

    @POST("feedback")
    suspend fun sendFeedback(@Body body: com.mid.varagh.core.network.model.FeedbackRequestDto)

    @GET("leaderboard")
    suspend fun leaderboard(@Query("period") period: String): com.mid.varagh.core.network.model.LeaderboardDto

    // Me
    @GET("me")
    suspend fun me(): UserProfileDto

    @PATCH("me")
    suspend fun updateMe(@Body body: UserProfilePatchDto): UserProfileDto

    @GET("me/published-books/capabilities")
    suspend fun readerBookCapabilities(): Map<String, Boolean>

    @Multipart
    @POST("me/published-books")
    suspend fun publishReaderBook(
        @Part("title") title: okhttp3.RequestBody,
        @Part("author") author: okhttp3.RequestBody?,
        @Part("rights") rights: okhttp3.RequestBody,
        @Part("description") description: okhttp3.RequestBody,
        @Part("priceToman") price: okhttp3.RequestBody,
        @Part("genre") genre: okhttp3.RequestBody,
        @Part file: MultipartBody.Part,
        @Part cover: MultipartBody.Part,
    ): retrofit2.Response<Unit>

    @Multipart
    @POST("me/avatar")
    suspend fun uploadAvatar(@Part avatar: MultipartBody.Part): AvatarResponseDto

    @GET("me/stats")
    suspend fun myStats(): ReadingStatsDto

    @retrofit2.http.Streaming
    @GET("books/{id}/cover?preview=1")
    suspend fun preparationCover(@Path("id") id: String, @Query("v") revision: String?): okhttp3.ResponseBody

    @PUT("books/{id}/preparations/{language}")
    suspend fun requestPreparation(@Path("id") id: String, @Path("language") language: String): Map<String, String>

    @GET("books/preparations")
    suspend fun publicPreparations(@Query("bookId") bookId: String?): PageDto<com.mid.varagh.core.network.model.BookPreparationDto>

    // Catalog & library
    @GET("books/search")
    suspend fun searchBooks(@Query("q") query: String): List<BookMetaDto>

    @POST("library")
    suspend fun addToLibrary(@Body body: LibraryEntryRequest): LibraryEntryDto

    @GET("library")
    suspend fun library(): List<LibraryEntryDto>

    @PATCH("library/{id}")
    suspend fun updateLibraryEntry(@Path("id") id: String, @Body body: LibraryPatchDto): LibraryEntryDto

    @DELETE("library/{id}")
    suspend fun deleteLibraryEntry(@Path("id") id: String)

    // Sessions (batch sync)
    @POST("sessions")
    suspend fun uploadSessions(@Body sessions: List<ReadingSessionDto>)

    // Social
    @GET("me/received-activity")
    suspend fun receivedActivity(@Query("offset") offset: Int): com.mid.varagh.core.network.model.ReceivedActivityPageDto

    @POST("highlights/{id}/like")
    suspend fun likeHighlight(@Path("id") id: String, @Body liked: Map<String, Boolean>): com.mid.varagh.core.network.model.HighlightLikeDto

    @GET("users/{username}")
    suspend fun user(@Path("username") username: String): PublicReaderDto

    @POST("users/{id}/follow")
    suspend fun follow(@Path("id") id: String)

    @DELETE("users/{id}/follow")
    suspend fun unfollow(@Path("id") id: String)

    @GET("feed")
    suspend fun feed(@Query("cursor") cursor: String?): FeedPageDto

    @GET("books/{remoteId}/readers")
    suspend fun readersOfBook(@Path("remoteId") remoteId: String): List<PublicReaderDto>

    @GET("books/{id}/highlights")
    suspend fun highlights(@Path("id") id: String, @Query("page") page: Int,
        @Query("edition") edition: String): List<com.mid.varagh.core.network.model.PublicHighlightDto>

    @POST("books/{id}/highlights")
    suspend fun postHighlight(@Path("id") id: String, @Body body: com.mid.varagh.core.network.model.HighlightPostDto):
        List<com.mid.varagh.core.network.model.PublicHighlightDto>

    @GET("me/coreading/invitations")
    suspend fun coreadingInvitations(): List<com.mid.varagh.core.network.model.CoreadingInvitationDto>

    @GET("me/coreading/books")
    suspend fun myCoreadingBooks(): List<String>

    @GET("coreading/{group}/messages")
    suspend fun coreadingMessages(@Path("group") group: String, @Query("before") before: Long?): com.mid.varagh.core.network.model.CoreadingMessagesDto

    @POST("coreading/{group}/messages")
    suspend fun sendCoreadingMessage(@Path("group") group: String, @Body body: com.mid.varagh.core.network.model.SendCoreadingMessageDto): com.mid.varagh.core.network.model.CoreadingMessagesDto

    @GET("books/{id}/coreading")
    suspend fun coreading(@Path("id") id: String): com.mid.varagh.core.network.model.CoreadingDto

    @POST("books/{id}/coreading")
    suspend fun changeCoreading(@Path("id") id: String, @Body action: com.mid.varagh.core.network.model.CoreadingActionDto): com.mid.varagh.core.network.model.CoreadingDto

    // ---- Store: catalog, the reader's books and audiobooks (see backend/ and docs/api.md) ----

    @POST("orders")
    suspend fun createBookOrder(@Body request: Map<String, String>): com.mid.varagh.core.network.model.BookOrderDto

    @POST("orders/{id}/pay")
    suspend fun startBookPayment(@Path("id") id: String): com.mid.varagh.core.network.model.BookPaymentDto

    @GET("orders/{id}")
    suspend fun bookOrder(@Path("id") id: String): com.mid.varagh.core.network.model.BookOrderDto

    @GET("books")
    suspend fun storeBooks(
        @Query("q") query: String?,
        @Query("format") format: String?,
        @Query("page") page: Int,
        @Query("size") size: Int = STORE_PAGE_SIZE,
        @Query("category") category: String? = null,
        @Query("author") author: String? = null,
        @Query("sort") sort: String? = null,
        @Query("authorId") authorId: String? = null,
    ): PageDto<StoreBookDto>

    /** Where the reader is taken to be: language and currency (not cached). */
    @GET("region")
    suspend fun region(): RegionDto

    // ---- premium membership (this installation, X-Install-Id)

    @GET("premium")
    suspend fun premium(): PremiumOfferDto

    @POST("premium/purchase")
    suspend fun purchasePremium(@Body body: PremiumPurchaseRequest): PremiumPurchaseDto

    /** Books with a banner poster, featured first; each poster is in the language of the caller's country. */
    @GET("books/banners")
    suspend fun bannerBooks(@Query("limit") limit: Int = 8): List<StoreBookDto>

    @GET("books/featured")
    suspend fun featuredBooks(@Query("limit") limit: Int = 10): List<StoreBookDto>

    @GET("books/authors")
    suspend fun storeAuthors(): List<AuthorDto>

    @GET("categories")
    suspend fun storeCategories(): List<CategoryDto>

    @GET("books/{id}")
    suspend fun storeBook(@Path("id") id: String): StoreBookDetailDto

    // «نظر خواننده‌ها»

    @GET("books/{id}/reviews")
    suspend fun bookReviews(@Path("id") id: String): com.mid.varagh.core.network.model.BookReviewsDto

    @PUT("books/{id}/reviews/mine")
    suspend fun saveBookReview(@Path("id") id: String, @Body body: com.mid.varagh.core.network.model.BookReviewRequest): com.mid.varagh.core.network.model.BookReviewsDto

    @DELETE("books/{id}/reviews/mine")
    suspend fun deleteBookReview(@Path("id") id: String): com.mid.varagh.core.network.model.BookReviewsDto

    @POST("book-reviews/{id}/report")
    suspend fun reportBookReview(@Path("id") id: String, @Body body: com.mid.varagh.core.network.model.ReviewReportRequest)

    @GET("books/{id}/access")
    suspend fun bookAccess(@Path("id") id: String): AccessInfoDto

    @GET("me/purchases")
    suspend fun purchases(@Query("size") size: Int = 100, @Query("page") page: Int = 0): PageDto<PurchasedBookDto>

    @GET("books/{id}/audio")
    suspend fun audioManifest(@Path("id") id: String): AudioManifestDto

    /** 204 (null body) when the reader never listened to this book. */
    @GET("books/{id}/audio/progress")
    suspend fun audioProgress(@Path("id") id: String): Response<ListeningProgressDto>

    @PUT("books/{id}/audio/progress")
    suspend fun saveAudioProgress(@Path("id") id: String, @Body body: ProgressRequest): ProgressResultDto

    companion object {
        const val STORE_PAGE_SIZE = 20
    }
}
