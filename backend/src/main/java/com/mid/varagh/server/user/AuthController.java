package com.mid.varagh.server.user;

import com.mid.varagh.server.security.CurrentUser;
import com.mid.varagh.server.user.UserDtos.AuthResponse;
import com.mid.varagh.server.user.UserDtos.LoginRequest;
import com.mid.varagh.server.user.UserDtos.OidcRequest;
import com.mid.varagh.server.user.UserDtos.PhoneRequest;
import com.mid.varagh.server.user.UserDtos.PhoneVerifyRequest;
import com.mid.varagh.server.user.UserDtos.RefreshRequest;
import com.mid.varagh.server.user.UserDtos.RegisterRequest;
import com.mid.varagh.server.user.UserDtos.TokenPair;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.validation.Valid;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestHeader;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.ResponseStatus;
import org.springframework.web.bind.annotation.RestController;

@RestController
@RequestMapping("/v1/auth")
@Tag(name = "auth")
public class AuthController {
    private final AuthService auth;
    private final PhoneAuthService phone;
    private final OidcAuthService oidc;

    public AuthController(AuthService auth, PhoneAuthService phone, OidcAuthService oidc) {
        this.auth = auth;
        this.phone = phone;
        this.oidc = oidc;
    }

    @Operation(summary = "Create an account and sign in")
    @SecurityRequirements
    @PostMapping("/register")
    public AuthResponse register(@Valid @RequestBody RegisterRequest request,
                                 @RequestHeader(value = "User-Agent", required = false) String userAgent) {
        return auth.register(request, userAgent);
    }

    @Operation(summary = "Sign in with e-mail and password")
    @SecurityRequirements
    @PostMapping("/login")
    public AuthResponse login(@Valid @RequestBody LoginRequest request,
                              @RequestHeader(value = "User-Agent", required = false) String userAgent) {
        return auth.login(request, userAgent);
    }

    @Operation(summary = "Send a sign-in code by SMS to a mobile number",
            description = "Always 204 for a valid number, whether or not it has an account. 429 OTP_TOO_SOON / OTP_DAILY_LIMIT when asked too often.")
    @SecurityRequirements
    @PostMapping("/phone/request")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void phoneRequest(@Valid @RequestBody PhoneRequest request, HttpServletRequest http) {
        phone.requestCode(request.phone(), http.getRemoteAddr());
    }

    @Operation(summary = "Sign in (and create the account on first use) with the SMS code")
    @SecurityRequirements
    @PostMapping("/phone/verify")
    public AuthResponse phoneVerify(@Valid @RequestBody PhoneVerifyRequest request,
                                    @RequestHeader(value = "User-Agent", required = false) String userAgent) {
        return phone.verify(request.phone(), PhoneNumbers.asciiDigits(request.code()), userAgent);
    }

    @Operation(summary = "Sign in with an OpenID Connect ID token (Google, Microsoft, Apple, ...)")
    @SecurityRequirements
    @PostMapping("/oidc")
    public AuthResponse oidcSignIn(@Valid @RequestBody OidcRequest request,
                                   @RequestHeader(value = "User-Agent", required = false) String userAgent) {
        return oidc.signIn(request.provider(), request.idToken(), request.nonce(), userAgent);
    }

    @Operation(summary = "Exchange a refresh token for a new token pair (refresh tokens rotate)")
    @SecurityRequirements
    @PostMapping("/refresh")
    public TokenPair refresh(@Valid @RequestBody RefreshRequest request,
                             @RequestHeader(value = "User-Agent", required = false) String userAgent) {
        return auth.refresh(request.refreshToken(), userAgent);
    }

    @Operation(summary = "Sign out: revokes the session of the given refresh token")
    @SecurityRequirements
    @PostMapping("/logout")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void logout(@Valid @RequestBody RefreshRequest request) {
        auth.logout(request.refreshToken());
    }

    @Operation(summary = "Sign out of every device")
    @PostMapping("/logout-all")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void logoutAll() {
        auth.logoutEverywhere(CurrentUser.requireId());
    }
}
