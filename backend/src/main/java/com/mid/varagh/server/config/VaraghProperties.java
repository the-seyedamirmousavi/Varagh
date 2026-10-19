package com.mid.varagh.server.config;

import org.springframework.boot.context.properties.ConfigurationProperties;
import org.springframework.boot.context.properties.bind.DefaultValue;

import java.nio.file.Path;
import java.time.Duration;
import java.util.List;

/**
 * Every tunable of the server. Secrets come from environment variables (see application.yml and
 * .env.example); nothing here has a production-usable secret as default.
 */
@ConfigurationProperties(prefix = "varagh")
public record VaraghProperties(
        @DefaultValue Jwt jwt,
        @DefaultValue Security security,
        @DefaultValue Storage storage,
        @DefaultValue Store store,
        @DefaultValue Payment payment,
        @DefaultValue Auth auth,
        @DefaultValue Analytics analytics,
        @DefaultValue Admin admin,
        @DefaultValue("http://localhost:8080") String publicBaseUrl
) {

    public record Jwt(
            /** HMAC-SHA256 key, at least 32 bytes. Empty = random per start (dev/test only). */
            @DefaultValue("") String secret,
            @DefaultValue("varagh-server") String issuer,
            @DefaultValue("15m") Duration accessTtl,
            @DefaultValue("30d") Duration refreshTtl
    ) {
    }

    public record Security(
            @DefaultValue("12") int bcryptStrength,
            /** Browser origins allowed by CORS. The Android app needs none; empty = CORS disabled. */
            @DefaultValue List<String> corsAllowedOrigins,
            @DefaultValue RateLimit rateLimit
    ) {
        public record RateLimit(
                @DefaultValue("true") boolean enabled,
                /** Login/register/refresh attempts per client IP per minute. */
                @DefaultValue("20") int authPerMinute,
                /** Order/payment mutations per authenticated user per minute. */
                @DefaultValue("30") int purchasePerMinute,
                /** Public payment callback hits per client IP per minute. */
                @DefaultValue("60") int callbackPerMinute,
                /** Analytics batches per client IP per minute. */
                @DefaultValue("60") int analyticsPerMinute
        ) {
        }
    }

    public record Storage(
            @DefaultValue("./storage") Path root,
            @DefaultValue("536870912") long maxPdfBytes,
            @DefaultValue("1073741824") long maxAudioBytes,
            @DefaultValue("5242880") long maxCoverBytes,
            @DefaultValue("2097152") long maxAvatarBytes
    ) {
    }

    public record Store(
            @DefaultValue("IRR") String defaultCurrency,
            /** How long an unpaid order stays open before it expires. */
            @DefaultValue("30m") Duration orderTtl
    ) {
    }

    public record Payment(
            /** Provider used when the client does not choose one: ZARINPAL or SANDBOX. */
            @DefaultValue("ZARINPAL") String defaultProvider,
            /** Where the browser is sent after the gateway callback (the app registers this scheme). */
            @DefaultValue("varagh://payment/result") String appReturnUrl,
            @DefaultValue Zarinpal zarinpal,
            @DefaultValue Sandbox sandbox
    ) {
        public record Zarinpal(
                @DefaultValue("false") boolean enabled,
                @DefaultValue("") String merchantId,
                @DefaultValue("https://payment.zarinpal.com/pg/v4/payment/request.json") String requestUrl,
                @DefaultValue("https://payment.zarinpal.com/pg/v4/payment/verify.json") String verifyUrl,
                @DefaultValue("https://payment.zarinpal.com/pg/StartPay/") String startPayUrl,
                /** IRR (rial) or IRT (toman): must match the currency the catalog prices are in. */
                @DefaultValue("IRR") String currency,
                @DefaultValue("10s") Duration timeout
        ) {
        }

        /** Local simulated gateway. Refused at startup under the "prod" profile. */
        public record Sandbox(
                @DefaultValue("false") boolean enabled,
                @DefaultValue("") String webhookSecret
        ) {
        }
    }


    /**
     * How readers sign in. [loginRequired] is the switch for the first release: false (the default) lets
     * anyone browse and download FREE books without an account; paid books always need one. The
     * individual methods can be switched off separately.
     */
    public record Auth(
            @DefaultValue("false") boolean loginRequired,
            @DefaultValue("true") boolean passwordLoginEnabled,
            @DefaultValue("true") boolean phoneLoginEnabled,
            @DefaultValue("true") boolean oidcLoginEnabled,
            @DefaultValue Sms sms,
            @DefaultValue List<OidcProvider> oidcProviders
    ) {
        public record Sms(
                /** KAVENEGAR sends real messages; LOG only writes the code to the server log (development). */
                @DefaultValue("LOG") String provider,
                /** Secret mixed into stored code hashes. Required in production. */
                @DefaultValue("") String pepper,
                @DefaultValue("6") int codeLength,
                @DefaultValue("2m") Duration codeTtl,
                @DefaultValue("5") int maxAttempts,
                @DefaultValue("60s") Duration resendCooldown,
                @DefaultValue("10") int dailyLimitPerPhone,
                @DefaultValue Kavenegar kavenegar
        ) {
            public record Kavenegar(
                    @DefaultValue("") String apiKey,
                    /** Name of the approved "verify lookup" template whose %token is replaced by the code. */
                    @DefaultValue("") String template,
                    @DefaultValue("https://api.kavenegar.com/v1/") String baseUrl
            ) {
            }
        }

        /** An OpenID Connect identity provider (Google, Microsoft, Apple, Keycloak, ...). */
        public record OidcProvider(
                /** Short stable id used by the app and stored with the account, e.g. "google". */
                String id,
                String name,
                /** Issuer URL; its /.well-known/openid-configuration gives the signing keys. */
                String issuer,
                /** ID tokens are accepted only if their audience is one of these client ids. */
                @DefaultValue List<String> clientIds,
                /** The public client id the mobile app uses (defaults to the first of [clientIds]). */
                @DefaultValue("") String appClientId,
                @DefaultValue List<String> scopes
        ) {
            public String effectiveAppClientId() {
                return !appClientId.isBlank() ? appClientId : clientIds.isEmpty() ? "" : clientIds.get(0);
            }
        }
    }

    /** Usage analytics (see AnalyticsService). Off switch, retention and the per-client request cap. */
    public record Analytics(
            @DefaultValue("true") boolean enabled,
            /** Events and installs older than this are deleted every night. */
            @DefaultValue("365") int retentionDays
    ) {
    }

    public record Admin(
            /** If set and no such user exists, an ADMIN account is created at startup. */
            @DefaultValue("") String bootstrapEmail,
            @DefaultValue("") String bootstrapPassword,
            @DefaultValue("admin") String bootstrapUsername
    ) {
    }
}
