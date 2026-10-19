package com.mid.varagh.server.user;

import com.mid.varagh.server.audit.AuditService;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.sms.SmsSender;
import com.mid.varagh.server.user.UserDtos.AuthResponse;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.data.domain.PageRequest;
import org.springframework.http.HttpStatus;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;
import java.security.MessageDigest;
import java.security.SecureRandom;
import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.util.HexFormat;
import java.util.List;

/**
 * Sign-in by mobile number: a short code is sent by SMS and exchanged for a session. The same
 * number always maps to the same account, which is created on first use.
 *
 * Abuse controls: a resend cooldown, a daily cap per number, a few attempts per code, short
 * code lifetime, codes stored only as HMACs, constant-time comparison, and the per-client rate
 * limit that already guards every /auth endpoint. Failed attempts are counted even though the
 * request fails ({@code noRollbackFor}), which is what makes guessing infeasible.
 */
@Service
public class PhoneAuthService {
    private static final Logger log = LoggerFactory.getLogger(PhoneAuthService.class);
    private static final SecureRandom RANDOM = new SecureRandom();

    private final VaraghProperties.Auth auth;
    private final OtpChallengeRepository challenges;
    private final UserRepository users;
    private final AccountFactory accounts;
    private final AuthService authService;
    private final SmsSender sms;
    private final AuditService audit;
    private final Clock clock;
    private final byte[] pepper;

    public PhoneAuthService(VaraghProperties properties, OtpChallengeRepository challenges, UserRepository users,
                            AccountFactory accounts, AuthService authService, SmsSender sms, AuditService audit, Clock clock) {
        this.auth = properties.auth();
        this.challenges = challenges;
        this.users = users;
        this.accounts = accounts;
        this.authService = authService;
        this.sms = sms;
        this.audit = audit;
        this.clock = clock;
        String configured = auth.sms().pepper();
        if (configured.isBlank()) { // development: a random pepper per start (open codes die on restart)
            byte[] random = new byte[32];
            RANDOM.nextBytes(random);
            this.pepper = random;
        } else {
            this.pepper = configured.getBytes(StandardCharsets.UTF_8);
        }
    }

    @Transactional(noRollbackFor = ApiException.class)
    public void requestCode(String rawPhone, String clientIp) {
        requireEnabled();
        String phone = requirePhone(rawPhone);
        Instant now = Instant.now(clock);
        VaraghProperties.Auth.Sms config = auth.sms();

        OtpChallenge last = challenges.findFirstByPhoneOrderByCreatedAtDesc(phone).orElse(null);
        if (last != null && last.getCreatedAt().plus(config.resendCooldown()).isAfter(now)) {
            long wait = Duration.between(now, last.getCreatedAt().plus(config.resendCooldown())).toSeconds() + 1;
            throw new ApiException(HttpStatus.TOO_MANY_REQUESTS, "OTP_TOO_SOON", "Wait " + wait + " seconds before asking for another code");
        }
        if (challenges.countSince(phone, now.minus(Duration.ofHours(24))) >= config.dailyLimitPerPhone()) {
            throw new ApiException(HttpStatus.TOO_MANY_REQUESTS, "OTP_DAILY_LIMIT", "Too many codes were requested for this number today");
        }

        String code = generateCode(config.codeLength());
        OtpChallenge challenge = new OtpChallenge();
        challenge.setPhone(phone);
        challenge.setCodeHash(hash(phone, code));
        challenge.setCreatedAt(now);
        challenge.setExpiresAt(now.plus(config.codeTtl()));
        challenge.setClientIp(clientIp == null ? null : clientIp.substring(0, Math.min(clientIp.length(), 64)));
        challenges.saveAndFlush(challenge);
        try {
            sms.sendCode(phone, code);
        } catch (SmsSender.SmsException e) {
            challenges.delete(challenge); // an undelivered code must not start the cooldown
            log.warn("Could not deliver a sign-in code to {}: {}", PhoneNumbers.masked(phone), e.getMessage());
            throw new ApiException(HttpStatus.BAD_GATEWAY, "SMS_UNAVAILABLE", "The code could not be sent, try again shortly");
        }
    }

    @Transactional(noRollbackFor = ApiException.class)
    public AuthResponse verify(String rawPhone, String code, String userAgent) {
        requireEnabled();
        String phone = requirePhone(rawPhone);
        Instant now = Instant.now(clock);
        VaraghProperties.Auth.Sms config = auth.sms();

        List<OtpChallenge> open = challenges.findOpenForUpdate(phone, now, PageRequest.of(0, 1));
        if (open.isEmpty()) {
            throw invalidCode();
        }
        OtpChallenge challenge = open.get(0);
        challenge.setAttempts(challenge.getAttempts() + 1);
        if (challenge.getAttempts() > config.maxAttempts()) {
            challenge.setConsumedAt(now); // this code is burned; a new one must be requested
            challenges.save(challenge);
            throw new ApiException(HttpStatus.TOO_MANY_REQUESTS, "OTP_TOO_MANY_ATTEMPTS", "Too many wrong codes, request a new one");
        }
        boolean matches = MessageDigest.isEqual(hash(phone, code).getBytes(StandardCharsets.UTF_8),
                challenge.getCodeHash().getBytes(StandardCharsets.UTF_8));
        if (!matches) {
            challenges.save(challenge);
            throw invalidCode();
        }
        challenge.setConsumedAt(now);
        challenges.save(challenge);

        User user = users.findByPhone(phone).orElse(null);
        if (user == null) {
            user = accounts.create(phone, null, null);
            audit.user(user.getId(), "USER_REGISTERED_PHONE", "User", user.getId(), PhoneNumbers.masked(phone));
        } else if (!user.isEnabled()) {
            throw invalidCode();
        }
        audit.user(user.getId(), "USER_LOGIN_PHONE", "User", user.getId(), null);
        return authService.issueFor(user, userAgent);
    }

    /** Spent and expired challenges are only useful for the rate limits, which look back one day. */
    @Scheduled(cron = "0 15 4 * * *")
    @Transactional
    public void purge() {
        challenges.deleteOlderThan(Instant.now(clock).minus(Duration.ofDays(2)));
    }

    private void requireEnabled() {
        if (!auth.phoneLoginEnabled()) {
            throw ApiException.notFound("LOGIN_METHOD_DISABLED", "Sign-in with a phone number is not available");
        }
    }

    private static String requirePhone(String raw) {
        String phone = PhoneNumbers.normalize(raw);
        if (phone == null) {
            throw ApiException.invalid("INVALID_PHONE", "Enter a valid mobile number");
        }
        return phone;
    }

    private static ApiException invalidCode() {
        return ApiException.unauthorized("INVALID_CODE", "The code is wrong or has expired");
    }

    private static String generateCode(int length) {
        int digits = Math.min(Math.max(length, 4), 8);
        int bound = (int) Math.pow(10, digits);
        return String.format("%0" + digits + "d", RANDOM.nextInt(bound));
    }

    private String hash(String phone, String code) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(pepper, "HmacSHA256"));
            return HexFormat.of().formatHex(mac.doFinal((phone + ":" + code).getBytes(StandardCharsets.UTF_8)));
        } catch (GeneralSecurityException e) {
            throw new IllegalStateException(e);
        }
    }
}
