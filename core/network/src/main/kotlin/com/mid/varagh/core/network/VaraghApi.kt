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
import com.mid.varagh.core.network.model.CreateOrderRequest
import com.mid.varagh.core.network.model.FeedPageDto
import com.mid.varagh.core.network.model.LibraryEntryDto
import com.mid.varagh.core.network.model.LibraryEntryRequest
import com.mid.varagh.core.network.model.LibraryPatchDto
import com.mid.varagh.core.network.model.ListeningProgressDto
import com.mid.varagh.core.network.model.LoginRequest
import com.mid.varagh.core.network.model.OidcSignInRequestDto
import com.mid.varagh.core.network.model.OrderDto
import com.mid.varagh.core.network.model.PageDto
import com.mid.varagh.core.network.model.PaymentInitiationDto
import com.mid.varagh.core.network.model.PhoneRequestDto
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

    // Public configuration and usage analytics
    @GET("config")
    suspend fun appConfig(): AppConfigDto

    @POST("analytics/events")
    suspend fun sendAnalytics(@Body body: AnalyticsBatchDto): AnalyticsResultDto

    @DELETE("analytics/installs/{id}")
    suspend fun eraseAnalytics(@Path("id") installId: String)

    // Me
    @GET("me")
    suspend fun me(): UserProfileDto

    @PATCH("me")
    suspend fun updateMe(@Body body: UserProfilePatchDto): UserProfileDto

    @Multipart
    @POST("me/avatar")
    suspend fun uploadAvatar(@Part avatar: MultipartBody.Part): AvatarResponseDto

    @GET("me/stats")
    suspend fun myStats(): ReadingStatsDto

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

    // ---- Store: catalog, orders, purchases and audiobooks (see backend/ and docs/api.md) ----

    @GET("books")
    suspend fun storeBooks(
        @Query("q") query: String?,
        @Query("format") format: String?,
        @Query("page") page: Int,
        @Query("size") size: Int = STORE_PAGE_SIZE,
        @Query("category") category: String? = null,
        @Query("author") author: String? = null,
    ): PageDto<StoreBookDto>

    @GET("books/featured")
    suspend fun featuredBooks(@Query("limit") limit: Int = 10): List<StoreBookDto>

    @GET("books/authors")
    suspend fun storeAuthors(): List<AuthorDto>

    @GET("categories")
    suspend fun storeCategories(): List<CategoryDto>

    @GET("books/{id}")
    suspend fun storeBook(@Path("id") id: String): StoreBookDetailDto

    @GET("books/{id}/access")
    suspend fun bookAccess(@Path("id") id: String): AccessInfoDto

    @POST("orders")
    suspend fun createOrder(@Body body: CreateOrderRequest): OrderDto

    @GET("orders/{id}")
    suspend fun order(@Path("id") id: String): OrderDto

    @POST("orders/{id}/payments")
    suspend fun startPayment(@Path("id") id: String): PaymentInitiationDto

    @POST("orders/{id}/cancel")
    suspend fun cancelOrder(@Path("id") id: String): OrderDto

    @GET("me/purchases")
    suspend fun purchases(@Query("size") size: Int = 100): PageDto<PurchasedBookDto>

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
