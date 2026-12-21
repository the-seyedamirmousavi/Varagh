package com.mid.varagh.core.data.di

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.preferencesDataStoreFile
import com.mid.varagh.core.data.BuildConfig
import com.mid.varagh.core.data.SystemTimeProvider
import com.mid.varagh.core.data.analytics.QueuedAnalytics
import com.mid.varagh.core.data.annotation.PdfBoxAnnotationWriter
import com.mid.varagh.core.data.config.OfflineAppConfigRepository
import com.mid.varagh.core.data.config.RemoteAppConfigRepository
import com.mid.varagh.core.data.annotation.SidecarAnnotationRepository
import com.mid.varagh.core.data.backup.LocalBackupRepository
import com.mid.varagh.core.data.file.AndroidAvatarStore
import com.mid.varagh.core.data.oidc.OidcAuthFlow
import com.mid.varagh.core.data.file.AndroidBookFileRepository
import com.mid.varagh.core.data.remote.EncryptedTokenStore
import com.mid.varagh.core.data.repository.DataStoreUserPreferencesRepository
import com.mid.varagh.core.data.repository.local.LocalAuthRepository
import com.mid.varagh.core.data.repository.local.LocalBookRepository
import com.mid.varagh.core.data.repository.local.LocalBookmarkRepository
import com.mid.varagh.core.data.repository.local.LocalReadingSessionRepository
import com.mid.varagh.core.data.repository.local.LocalSocialRepository
import com.mid.varagh.core.data.repository.local.LocalUserProfileRepository
import com.mid.varagh.core.data.repository.remote.RemoteAuthRepository
import com.mid.varagh.core.data.repository.remote.RemoteBookRepository
import com.mid.varagh.core.data.repository.remote.RemoteBookmarkRepository
import com.mid.varagh.core.data.repository.remote.RemoteReadingSessionRepository
import com.mid.varagh.core.data.repository.remote.RemoteSocialRepository
import com.mid.varagh.core.data.repository.remote.RemoteStoreRepository
import com.mid.varagh.core.data.store.OfflinePremiumRepository
import com.mid.varagh.core.data.voices.DataStoreProfileSetupRepository
import com.mid.varagh.core.data.voices.RemoteBusinessRepository
import com.mid.varagh.core.data.voices.RemoteReferralRepository
import com.mid.varagh.core.data.voices.RemoteVoiceRepository
import com.mid.varagh.core.data.voices.RoutingAudiobookRepository
import com.mid.varagh.core.domain.repository.BusinessRepository
import com.mid.varagh.core.domain.repository.ProfileSetupRepository
import com.mid.varagh.core.domain.repository.ReferralRepository
import com.mid.varagh.core.domain.repository.VoiceRepository
import com.mid.varagh.core.data.store.RemotePremiumRepository
import com.mid.varagh.core.data.store.PurchasedContentRepositoryImpl
import com.mid.varagh.core.data.repository.remote.RemoteUserProfileRepository
import com.mid.varagh.core.data.sync.SyncScheduler
import com.mid.varagh.core.data.sync.WorkManagerSyncScheduler
import com.mid.varagh.core.domain.Analytics
import com.mid.varagh.core.domain.NoAnalytics
import com.mid.varagh.core.data.nudge.DataStoreNudgeRepository
import com.mid.varagh.core.data.nudge.IcuSolarCalendar
import com.mid.varagh.core.data.nudge.PackageManagerPdfHandlerSource
import com.mid.varagh.core.data.nudge.SharedReadingEvents
import com.mid.varagh.core.domain.nudge.DefaultPdfAppChecker
import com.mid.varagh.core.domain.nudge.DefaultPdfStatusSource
import com.mid.varagh.core.domain.nudge.NudgeRepository
import com.mid.varagh.core.domain.nudge.PdfHandlerSource
import com.mid.varagh.core.domain.nudge.ReadingEvents
import com.mid.varagh.core.domain.nudge.SolarCalendar
import com.mid.varagh.core.domain.TimeProvider
import com.mid.varagh.core.domain.repository.AnnotationRepository
import com.mid.varagh.core.domain.repository.AppConfigRepository
import com.mid.varagh.core.domain.repository.AuthRepository
import com.mid.varagh.core.domain.repository.AvatarStore
import com.mid.varagh.core.domain.repository.BackupRepository
import com.mid.varagh.core.domain.repository.BookFileRepository
import com.mid.varagh.core.domain.repository.BookRepository
import com.mid.varagh.core.domain.repository.BookmarkRepository
import com.mid.varagh.core.domain.repository.OidcSignInClient
import com.mid.varagh.core.domain.repository.PdfAnnotationWriter
import com.mid.varagh.core.domain.repository.PurchasedContentRepository
import com.mid.varagh.core.domain.repository.ReadingSessionRepository
import com.mid.varagh.core.domain.repository.SocialRepository
import com.mid.varagh.core.domain.repository.AudiobookRepository
import com.mid.varagh.core.domain.repository.PremiumRepository
import com.mid.varagh.core.domain.repository.StoreRepository
import com.mid.varagh.core.domain.repository.UserPreferencesRepository
import com.mid.varagh.core.domain.repository.UserProfileRepository
import com.mid.varagh.core.network.DeviceCountrySource
import com.mid.varagh.core.network.InstallIdSource
import com.mid.varagh.core.data.region.OfflineRegionRepository
import com.mid.varagh.core.data.region.RemoteRegionRepository
import com.mid.varagh.core.data.region.TelephonyDeviceCountry
import com.mid.varagh.core.domain.repository.RegionRepository
import com.mid.varagh.core.network.auth.TokenStore
import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import java.io.File
import javax.inject.Provider
import javax.inject.Singleton

/**
 * THE BACKEND SWITCH. Every repository is chosen here, once, from BuildConfig.USE_REMOTE_BACKEND.
 * Providers make sure only the chosen implementation (and, for remote, Retrofit/OkHttp/Tink) is
 * ever constructed. Flipping the flag needs no code change, only a rebuild.
 */
@Module
@InstallIn(SingletonComponent::class)
internal object RepositoryModule {

    private val useRemote: Boolean get() = BuildConfig.USE_REMOTE_BACKEND

    @Provides
    @Singleton
    fun provideBookRepository(
        local: Provider<LocalBookRepository>,
        remote: Provider<RemoteBookRepository>,
    ): BookRepository = if (useRemote) remote.get() else local.get()

    @Provides
    @Singleton
    fun provideReadingSessionRepository(
        local: Provider<LocalReadingSessionRepository>,
        remote: Provider<RemoteReadingSessionRepository>,
    ): ReadingSessionRepository = if (useRemote) remote.get() else local.get()

    @Provides
    @Singleton
    fun provideBookmarkRepository(
        local: Provider<LocalBookmarkRepository>,
        remote: Provider<RemoteBookmarkRepository>,
    ): BookmarkRepository = if (useRemote) remote.get() else local.get()

    @Provides
    @Singleton
    fun provideUserProfileRepository(
        local: Provider<LocalUserProfileRepository>,
        remote: Provider<RemoteUserProfileRepository>,
    ): UserProfileRepository = if (useRemote) remote.get() else local.get()

    @Provides
    @Singleton
    fun provideAuthRepository(
        local: Provider<LocalAuthRepository>,
        remote: Provider<RemoteAuthRepository>,
    ): AuthRepository = if (useRemote) remote.get() else local.get()

    /** Usage analytics exist only in the remote build; the offline build reports nothing. */
    @Provides
    @Singleton
    fun provideAnalytics(remote: Provider<QueuedAnalytics>): Analytics =
        if (useRemote) remote.get() else NoAnalytics

    /** The X-Device-Country header (language and currency): the SIM's country; nothing in the offline build. */
    @Provides
    @Singleton
    fun provideDeviceCountrySource(phone: Provider<TelephonyDeviceCountry>): DeviceCountrySource =
        if (useRemote) phone.get() else DeviceCountrySource { null }

    @Provides
    @Singleton
    fun provideRegionRepository(
        remote: Provider<RemoteRegionRepository>,
        offline: Provider<OfflineRegionRepository>,
    ): RegionRepository = if (useRemote) remote.get() else offline.get()

    /** The X-Install-Id header (discounts for the first installs/people): the analytics install id. */
    @Provides
    @Singleton
    fun provideInstallIdSource(remote: Provider<QueuedAnalytics>): InstallIdSource =
        if (useRemote) remote.get() else InstallIdSource { null }

    @Provides
    @Singleton
    fun provideAppConfigRepository(
        remote: Provider<RemoteAppConfigRepository>,
        offline: Provider<OfflineAppConfigRepository>,
    ): AppConfigRepository = if (useRemote) remote.get() else offline.get()

    /** Annotations of store downloads live in app-private storage; one instance so observers see every change. */
    @Provides
    @Singleton
    fun provideAnnotationRepository(@ApplicationContext context: Context): AnnotationRepository =
        SidecarAnnotationRepository(File(context.filesDir, "annotations"))

    /** The premium membership; the offline build is never a member. */
    @Provides
    @Singleton
    fun providePremiumRepository(
        remote: Provider<RemotePremiumRepository>,
        offline: Provider<OfflinePremiumRepository>,
    ): PremiumRepository = if (useRemote) remote.get() else offline.get()

    @Provides
    @Singleton
    fun provideSocialRepository(
        local: Provider<LocalSocialRepository>,
        remote: Provider<RemoteSocialRepository>,
    ): SocialRepository = if (useRemote) remote.get() else local.get()

    @Provides
    @Singleton
    fun provideLeaderboardRepository(
        offline: Provider<com.mid.varagh.core.data.repository.remote.OfflineLeaderboardRepository>,
        remote: Provider<com.mid.varagh.core.data.repository.remote.RemoteLeaderboardRepository>,
    ): com.mid.varagh.core.domain.repository.LeaderboardRepository = if (useRemote) remote.get() else offline.get()

    @Provides
    @Singleton
    fun provideFeedbackRepository(
        offline: Provider<com.mid.varagh.core.data.repository.remote.OfflineFeedbackRepository>,
        remote: Provider<com.mid.varagh.core.data.repository.remote.RemoteFeedbackRepository>,
    ): com.mid.varagh.core.domain.repository.FeedbackRepository = if (useRemote) remote.get() else offline.get()

    @Provides
    @Singleton
    fun provideInboxRepository(
        offline: Provider<com.mid.varagh.core.data.repository.remote.OfflineInboxRepository>,
        remote: Provider<com.mid.varagh.core.data.repository.remote.RemoteInboxRepository>,
    ): com.mid.varagh.core.domain.repository.InboxRepository = if (useRemote) remote.get() else offline.get()
}

@Module
@InstallIn(SingletonComponent::class)
internal abstract class DataBindingsModule {

    @Binds
    abstract fun bindTimeProvider(impl: SystemTimeProvider): TimeProvider

    // ---- suggestions (default PDF app), celebrations and the Solar Hijri year in review
    @Binds
    abstract fun bindSolarCalendar(impl: IcuSolarCalendar): SolarCalendar

    @Binds
    abstract fun bindNudgeRepository(impl: DataStoreNudgeRepository): NudgeRepository

    @Binds
    abstract fun bindReadingEvents(impl: SharedReadingEvents): ReadingEvents

    @Binds
    abstract fun bindPdfHandlerSource(impl: PackageManagerPdfHandlerSource): PdfHandlerSource

    /** PDFs, covers and avatars stay on the device in both builds. */
    @Binds
    abstract fun bindBookFileRepository(impl: AndroidBookFileRepository): BookFileRepository

    @Binds
    abstract fun bindAvatarStore(impl: AndroidAvatarStore): AvatarStore

    @Binds
    abstract fun bindPdfAnnotationWriter(impl: PdfBoxAnnotationWriter): PdfAnnotationWriter

    @Binds
    abstract fun bindBackupRepository(impl: LocalBackupRepository): BackupRepository

    /** Device settings are local in both builds (see [UserPreferencesRepository]). */
    @Binds
    @Singleton
    abstract fun bindUserPreferencesRepository(impl: DataStoreUserPreferencesRepository): UserPreferencesRepository

    /**
     * The store has no offline implementation: these are only ever instantiated by store screens,
     * which are not registered unless FeatureFlags.isStoreEnabled.
     */
    @Binds
    abstract fun bindStoreRepository(impl: RemoteStoreRepository): StoreRepository

    /** Store audiobooks and readers' recordings ("voice:" ids) share the player. */
    @Binds
    @Singleton
    abstract fun bindAudiobookRepository(impl: RoutingAudiobookRepository): AudiobookRepository

    // «صداها» and invitations: remote-only, used only by screens that exist in the remote build
    @Binds
    abstract fun bindVoiceRepository(impl: RemoteVoiceRepository): VoiceRepository

    @Binds
    abstract fun bindReferralRepository(impl: RemoteReferralRepository): ReferralRepository

    @Binds
    @Singleton
    abstract fun bindBusinessRepository(impl: RemoteBusinessRepository): BusinessRepository

    @Binds
    @Singleton
    abstract fun bindProfileSetupRepository(impl: DataStoreProfileSetupRepository): ProfileSetupRepository

    @Binds
    @Singleton
    abstract fun bindVoiceScriptRepository(impl: com.mid.varagh.core.data.voices.DataStoreVoiceScriptRepository): com.mid.varagh.core.domain.repository.VoiceScriptRepository

    @Binds
    @Singleton
    abstract fun bindPurchasedContentRepository(impl: PurchasedContentRepositoryImpl): PurchasedContentRepository

    @Binds
    abstract fun bindTokenStore(impl: EncryptedTokenStore): TokenStore

    /** Browser-based OpenID Connect sign-in; only used by the (remote-only) sign-in screen. */
    @Binds
    abstract fun bindOidcSignInClient(impl: OidcAuthFlow): OidcSignInClient

    @Binds
    abstract fun bindSyncScheduler(impl: WorkManagerSyncScheduler): SyncScheduler
}

@Module
@InstallIn(SingletonComponent::class)
internal object DataStoreModule {

    /** Which app opens PDFs: the checker knows this app by its real package name (".debug" builds included). */
    @Provides
    fun provideDefaultPdfStatusSource(@ApplicationContext context: Context, source: PdfHandlerSource): DefaultPdfStatusSource =
        DefaultPdfAppChecker(context.packageName, source)

    @Provides
    @Singleton
    fun providePreferencesDataStore(@ApplicationContext context: Context): DataStore<Preferences> =
        PreferenceDataStoreFactory.create(produceFile = { context.preferencesDataStoreFile("user_preferences") })
}
