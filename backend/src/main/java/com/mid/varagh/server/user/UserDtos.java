package com.mid.varagh.server.user;

import com.fasterxml.jackson.annotation.JsonProperty;
import io.swagger.v3.oas.annotations.media.Schema;
import jakarta.validation.constraints.Email;
import jakarta.validation.constraints.NotBlank;
import jakarta.validation.constraints.Pattern;
import jakarta.validation.constraints.Size;

import java.util.UUID;

/** Request/response bodies of the auth and profile endpoints (docs/api-contract.yaml). */
public final class UserDtos {
    private UserDtos() {
    }

    public record RegisterRequest(
            @NotBlank @Pattern(regexp = "^[a-z0-9_.]{3,20}$", message = "3-20 characters: a-z, 0-9, _ or .") String username,
            @NotBlank @Email @Size(max = 254) String email,
            @NotBlank @Size(min = 8, max = 128) String password) {
    }

    public record LoginRequest(
            @NotBlank @Size(max = 254) String email,
            @NotBlank @Size(max = 128) String password) {
    }

    public record PhoneRequest(@NotBlank @Size(max = 32) String phone) {
    }

    public record PhoneVerifyRequest(
            @NotBlank @Size(max = 32) String phone,
            @NotBlank @Pattern(regexp = "^[0-9\u06F0-\u06F9\u0660-\u0669]{4,8}$", message = "4 to 8 digits") String code) {
    }

    /** [nonce] is optional: when the app sent one to the provider it must come back inside the token. */
    public record OidcRequest(
            @NotBlank @Size(max = 40) String provider,
            @NotBlank @Size(max = 8192) String idToken,
            @Size(max = 200) String nonce) {
    }

    public record RefreshRequest(@NotBlank @Size(max = 200) String refreshToken) {
    }

    public record TokenPair(String accessToken, String refreshToken, long expiresIn) {
    }

    public record AuthResponse(String accessToken, String refreshToken, long expiresIn, UserProfile user) {
    }

    @Schema(name = "UserProfile")
    public record UserProfile(
            UUID id,
            String username,
            String displayName,
            String bio,
            String avatarUrl,
            @JsonProperty("isPublic") boolean isPublic,
            UUID currentlyReadingBookId) {
    }
}
