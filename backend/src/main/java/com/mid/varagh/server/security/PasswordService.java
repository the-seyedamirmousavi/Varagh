package com.mid.varagh.server.security;

import org.springframework.security.crypto.password.PasswordEncoder;
import org.springframework.stereotype.Component;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.Base64;

/**
 * Password hashing. BCrypt silently ignores bytes past 72, which would truncate long or non-Latin
 * passwords, so the password is first reduced with SHA-256 (base64, hence no NUL bytes): full
 * entropy is kept and the BCrypt input has a fixed length.
 */
@Component
public class PasswordService {
    private final PasswordEncoder encoder;
    /** Verified against when the account is unknown so response time does not reveal which e-mails exist. */
    private final String dummyHash;

    public PasswordService(PasswordEncoder encoder) {
        this.encoder = encoder;
        this.dummyHash = encoder.encode(prehash("not-a-real-password"));
    }

    public String hash(String password) {
        return encoder.encode(prehash(password));
    }

    public boolean matches(String password, String storedHash) {
        return encoder.matches(prehash(password), storedHash != null ? storedHash : dummyHash);
    }

    private static String prehash(String password) {
        try {
            return Base64.getEncoder().encodeToString(
                    MessageDigest.getInstance("SHA-256").digest(password.getBytes(StandardCharsets.UTF_8)));
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException(e);
        }
    }
}
