package com.mid.varagh.server.user;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.security.JwtService;
import com.mid.varagh.server.user.UserDtos.AuthResponse;
import com.mid.varagh.server.user.UserDtos.LoginRequest;
import com.mid.varagh.server.user.UserDtos.RegisterRequest;
import com.mid.varagh.server.user.UserDtos.TokenPair;
import org.springframework.dao.DataIntegrityViolationException;
import com.mid.varagh.server.security.PasswordService;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.security.SecureRandom;
import java.time.Clock;
import java.time.Instant;
import java.util.Base64;
import java.util.EnumSet;
import java.util.HexFormat;
import java.util.UUID;

@Service
public class AuthService {
    private static final SecureRandom RANDOM = new SecureRandom();

    private final UserRepository users;
    private final RefreshTokenRepository refreshTokens;
    private final PasswordService passwords;
    private final JwtService jwt;
    private final UserService userService;
    private final AuditService audit;
    private final VaraghProperties props;
    private final Clock clock;

    public AuthService(UserRepository users, RefreshTokenRepository refreshTokens, PasswordService passwords,
                       JwtService jwt, UserService userService, AuditService audit, VaraghProperties props,
                       Clock clock) {
        this.users = users;
        this.refreshTokens = refreshTokens;
        this.passwords = passwords;
        this.jwt = jwt;
        this.userService = userService;
        this.audit = audit;
        this.props = props;
        this.clock = clock;
    }

    @Transactional
    public AuthResponse register(RegisterRequest request, String userAgent) {
        requirePasswordLogin();
        String email = request.email().trim();
        if (users.existsByEmail(email)) {
            throw ApiException.conflict("EMAIL_TAKEN", "This e-mail is already registered");
        }
        if (users.existsByUsername(request.username())) {
            throw ApiException.conflict("USERNAME_TAKEN", "This username is taken");
        }
        Instant now = Instant.now(clock);
        User user = new User();
        user.setEmail(email);
        user.setUsername(request.username());
        user.setPasswordHash(passwords.hash(request.password()));
        user.setRoles(EnumSet.of(Role.USER));
        user.setCreatedAt(now);
        user.setUpdatedAt(now);
        try {
            users.saveAndFlush(user);
        } catch (DataIntegrityViolationException e) { // lost a race with a concurrent registration
            throw ApiException.conflict("USERNAME_TAKEN", "This username or e-mail is already registered");
        }
        audit.user(user.getId(), "USER_REGISTERED", "User", user.getId(), null);
        return issue(user, UUID.randomUUID(), userAgent);
    }

    @Transactional
    public AuthResponse login(LoginRequest request, String userAgent) {
        requirePasswordLogin();
        User user = users.findByEmail(request.email().trim()).orElse(null);
        boolean matches = passwords.matches(request.password(), user != null ? user.getPasswordHash() : null);
        if (user == null || !matches || !user.isEnabled()) {
            throw ApiException.unauthorized("INVALID_CREDENTIALS", "E-mail or password is incorrect");
        }
        audit.user(user.getId(), "USER_LOGIN", "User", user.getId(), null);
        return issue(user, UUID.randomUUID(), userAgent);
    }

    /**
     * Rotates a refresh token. A token that was already used is treated as stolen: its whole family
     * is revoked. The rollback exemption keeps that revocation even though we then fail the request.
     */
    @Transactional(noRollbackFor = ApiException.class)
    public TokenPair refresh(String token, String userAgent) {
        Instant now = Instant.now(clock);
        RefreshToken stored = refreshTokens.findByTokenHashForUpdate(sha256(token))
                .orElseThrow(() -> ApiException.unauthorized("INVALID_REFRESH_TOKEN", "Session expired"));
        if (stored.getRevokedAt() != null || !stored.getExpiresAt().isAfter(now)) {
            throw ApiException.unauthorized("INVALID_REFRESH_TOKEN", "Session expired");
        }
        if (stored.getUsedAt() != null) {
            refreshTokens.revokeFamily(stored.getFamilyId(), now);
            audit.user(stored.getUserId(), "REFRESH_TOKEN_REUSE", "User", stored.getUserId(), null);
            throw ApiException.unauthorized("INVALID_REFRESH_TOKEN", "Session expired");
        }
        User user = users.findById(stored.getUserId()).filter(User::isEnabled)
                .orElseThrow(() -> ApiException.unauthorized("INVALID_REFRESH_TOKEN", "Session expired"));
        stored.setUsedAt(now);
        refreshTokens.save(stored);
        AuthResponse issued = issue(user, stored.getFamilyId(), userAgent);
        return new TokenPair(issued.accessToken(), issued.refreshToken(), issued.expiresIn());
    }

    /** Revokes the session the token belongs to. Idempotent and silent for unknown tokens. */
    @Transactional
    public void logout(String token) {
        refreshTokens.findByTokenHashForUpdate(sha256(token)).ifPresent(t -> {
            refreshTokens.revokeFamily(t.getFamilyId(), Instant.now(clock));
            audit.user(t.getUserId(), "USER_LOGOUT", "User", t.getUserId(), null);
        });
    }

    @Transactional
    public void logoutEverywhere(UUID userId) {
        refreshTokens.revokeAllForUser(userId, Instant.now(clock));
        audit.user(userId, "USER_LOGOUT_ALL", "User", userId, null);
    }

    private void requirePasswordLogin() {
        if (!props.auth().passwordLoginEnabled()) {
            throw ApiException.notFound("LOGIN_METHOD_DISABLED", "Sign-in with a password is not available");
        }
    }

    /** A fresh session (new refresh-token family) for an account that was just authenticated by some method. */
    @Transactional
    public AuthResponse issueFor(User user, String userAgent) {
        return issue(user, UUID.randomUUID(), userAgent);
    }

    private AuthResponse issue(User user, UUID familyId, String userAgent) {
        Instant now = Instant.now(clock);
        byte[] raw = new byte[32];
        RANDOM.nextBytes(raw);
        String refreshValue = Base64.getUrlEncoder().withoutPadding().encodeToString(raw);
        RefreshToken refresh = new RefreshToken();
        refresh.setUserId(user.getId());
        refresh.setFamilyId(familyId);
        refresh.setTokenHash(sha256(refreshValue));
        refresh.setIssuedAt(now);
        refresh.setExpiresAt(now.plus(props.jwt().refreshTtl()));
        refresh.setUserAgent(userAgent == null ? null : userAgent.substring(0, Math.min(userAgent.length(), 200)));
        refreshTokens.save(refresh);
        return new AuthResponse(jwt.issueAccessToken(user.getId(), user.getRoles()), refreshValue,
                jwt.accessTtlSeconds(), userService.toProfile(user));
    }

    static String sha256(String value) {
        try {
            return HexFormat.of().formatHex(
                    MessageDigest.getInstance("SHA-256").digest(value.getBytes(StandardCharsets.UTF_8)));
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException(e);
        }
    }

    /** Expired sessions older than a day are purged nightly. */
    @org.springframework.scheduling.annotation.Scheduled(cron = "0 30 3 * * *")
    @Transactional
    public void purgeExpiredSessions() {
        refreshTokens.deleteExpiredBefore(Instant.now(clock).minus(java.time.Duration.ofDays(1)));
    }
}
