package com.mid.varagh.server.user;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.config.VaraghProperties.Auth.OidcProvider;
import com.mid.varagh.server.user.UserDtos.AuthResponse;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.security.oauth2.jwt.Jwt;
import org.springframework.security.oauth2.jwt.JwtDecoder;
import org.springframework.security.oauth2.jwt.JwtDecoders;
import org.springframework.security.oauth2.jwt.JwtException;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Instant;
import java.util.List;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.function.Function;

/**
 * Sign-in with an OpenID Connect provider (Google, Microsoft, Apple, Keycloak, ...). The mobile app
 * signs the reader in at the provider (authorization code + PKCE) and sends the resulting ID token
 * here; the server never trusts it blindly: signature (provider keys discovered from the issuer),
 * issuer, expiry, audience (must be one of the configured client ids), a verified e-mail address and,
 * when the app sent one, the nonce are all checked before any account is touched.
 *
 * Accounts: the pair (provider, sub) identifies a reader. A first-time sign-in with an e-mail address
 * the provider has verified joins an existing account that already has that address (so someone who
 * registered with a password can add Google later); otherwise a new account is created.
 */
@Service
public class OidcAuthService {
    private static final Logger log = LoggerFactory.getLogger(OidcAuthService.class);

    /** Builds the token verifier for a provider; replaced in tests so no network is needed. */
    public interface DecoderFactory extends Function<OidcProvider, JwtDecoder> {
    }

    private final VaraghProperties.Auth auth;
    private final UserRepository users;
    private final AuthIdentityRepository identities;
    private final AccountFactory accounts;
    private final AuthService authService;
    private final AuditService audit;
    private final Clock clock;
    private final DecoderFactory decoderFactory;
    private final Map<String, JwtDecoder> decoders = new ConcurrentHashMap<>();

    public OidcAuthService(VaraghProperties properties, UserRepository users, AuthIdentityRepository identities,
                           AccountFactory accounts, AuthService authService, AuditService audit, Clock clock,
                           DecoderFactory decoderFactory) {
        this.auth = properties.auth();
        this.users = users;
        this.identities = identities;
        this.accounts = accounts;
        this.authService = authService;
        this.audit = audit;
        this.clock = clock;
        this.decoderFactory = decoderFactory;
    }

    /** Production verifier: provider discovery document and signing keys over HTTPS, cached by Spring Security. */
    public static DecoderFactory discovering() {
        return provider -> JwtDecoders.fromIssuerLocation(provider.issuer());
    }

    @Transactional
    public AuthResponse signIn(String providerId, String idToken, String nonce, String userAgent) {
        if (!auth.oidcLoginEnabled()) {
            throw ApiException.notFound("LOGIN_METHOD_DISABLED", "Sign-in with an identity provider is not available");
        }
        OidcProvider provider = auth.oidcProviders().stream().filter(p -> p.id().equalsIgnoreCase(providerId)).findFirst()
                .orElseThrow(() -> ApiException.notFound("UNKNOWN_PROVIDER", "Unknown identity provider"));
        Jwt jwt = verify(provider, idToken);

        if (nonce != null && !nonce.isBlank() && !nonce.equals(jwt.getClaimAsString("nonce"))) {
            throw rejected();
        }
        String subject = jwt.getSubject();
        String email = verifiedEmail(jwt);
        if (subject == null || subject.isBlank()) {
            throw rejected();
        }

        AuthIdentity identity = identities.findByProviderAndSubject(provider.id(), subject).orElse(null);
        User user;
        if (identity != null) {
            user = users.findById(identity.getUserId()).orElseThrow(OidcAuthService::rejected);
        } else {
            user = email == null ? null : users.findByEmail(email).orElse(null);
            if (user == null) {
                user = accounts.create(null, email, jwt.getClaimAsString("name"));
                audit.user(user.getId(), "USER_REGISTERED_OIDC", "User", user.getId(), "provider=" + provider.id());
            }
            AuthIdentity link = new AuthIdentity();
            link.setUserId(user.getId());
            link.setProvider(provider.id());
            link.setSubject(subject);
            link.setEmail(email);
            link.setCreatedAt(Instant.now(clock));
            identities.save(link);
        }
        if (!user.isEnabled()) {
            throw rejected();
        }
        audit.user(user.getId(), "USER_LOGIN_OIDC", "User", user.getId(), "provider=" + provider.id());
        return authService.issueFor(user, userAgent);
    }

    private Jwt verify(OidcProvider provider, String idToken) {
        try {
            Jwt jwt = decoders.computeIfAbsent(provider.id(), id -> decoderFactory.apply(provider)).decode(idToken);
            List<String> audience = jwt.getAudience();
            if (audience == null || audience.stream().noneMatch(provider.clientIds()::contains)) {
                log.warn("ID token for provider {} has an unexpected audience", provider.id());
                throw rejected();
            }
            return jwt;
        } catch (JwtException e) {
            log.warn("ID token for provider {} was rejected: {}", provider.id(), e.getClass().getSimpleName());
            throw rejected();
        } catch (IllegalArgumentException | IllegalStateException e) { // discovery document unreachable
            log.warn("Identity provider {} could not be reached: {}", provider.id(), e.getMessage());
            throw new ApiException(org.springframework.http.HttpStatus.BAD_GATEWAY, "OIDC_UNAVAILABLE", "The identity provider is not reachable, try again shortly");
        }
    }

    /** The e-mail claim, only if the provider says it verified it (Apple sends the boolean as a string). */
    private static String verifiedEmail(Jwt jwt) {
        Object verified = jwt.getClaim("email_verified");
        boolean ok = Boolean.TRUE.equals(verified) || "true".equalsIgnoreCase(String.valueOf(verified));
        String email = jwt.getClaimAsString("email");
        return ok && email != null && !email.isBlank() ? email.trim().toLowerCase() : null;
    }

    private static ApiException rejected() {
        return ApiException.unauthorized("INVALID_ID_TOKEN", "The sign-in could not be verified");
    }
}
