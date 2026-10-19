package com.mid.varagh.server.config;

import com.mid.varagh.server.user.OidcAuthService;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.http.CacheControl;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RestController;

import java.time.Duration;
import java.util.List;

/**
 * What the app has to know before anybody is signed in: whether sign-in is required, which sign-in
 * methods exist and how to reach the OpenID Connect providers. Nothing here is secret (client ids
 * of public mobile clients are not secrets).
 */
@RestController
@RequestMapping("/v1")
@Tag(name = "config")
public class AppConfigController {

    public record LoginMethods(boolean password, boolean phone, boolean oidc) {
    }

    public record OidcProviderInfo(String id, String name, String issuer, String clientId, List<String> scopes) {
    }

    /**
     * [loginRequired] false: readers can browse and download free books without an account.
     * Paid books, purchases, library sync and social features always need one.
     */
    public record AppConfig(boolean loginRequired, LoginMethods loginMethods, List<OidcProviderInfo> oidcProviders,
                            boolean analyticsEnabled) {
    }

    private final VaraghProperties properties;

    public AppConfigController(VaraghProperties properties) {
        this.properties = properties;
    }

    @Operation(summary = "Public app configuration: is sign-in required and which methods are on")
    @SecurityRequirements
    @GetMapping("/config")
    public ResponseEntity<AppConfig> config() {
        VaraghProperties.Auth auth = properties.auth();
        List<OidcProviderInfo> providers = !auth.oidcLoginEnabled() ? List.of() : auth.oidcProviders().stream()
                .map(p -> new OidcProviderInfo(p.id(), p.name(), p.issuer(), p.effectiveAppClientId(),
                        p.scopes().isEmpty() ? List.of("openid", "email", "profile") : p.scopes()))
                .toList();
        AppConfig body = new AppConfig(auth.loginRequired(),
                new LoginMethods(auth.passwordLoginEnabled(), auth.phoneLoginEnabled(), auth.oidcLoginEnabled() && !providers.isEmpty()),
                providers, properties.analytics().enabled());
        return ResponseEntity.ok().cacheControl(CacheControl.maxAge(Duration.ofMinutes(5)).cachePublic()).body(body);
    }

    @Configuration
    static class OidcDecoding {
        @Bean
        OidcAuthService.DecoderFactory oidcDecoderFactory() {
            return OidcAuthService.discovering();
        }
    }
}
