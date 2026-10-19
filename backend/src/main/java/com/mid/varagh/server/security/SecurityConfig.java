package com.mid.varagh.server.security;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.common.ErrorResponse;
import com.mid.varagh.server.config.VaraghProperties;
import org.springframework.boot.web.servlet.FilterRegistrationBean;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.core.env.Environment;
import org.springframework.core.env.Profiles;
import org.springframework.http.HttpMethod;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.security.config.Customizer;
import org.springframework.security.config.annotation.method.configuration.EnableMethodSecurity;
import org.springframework.security.config.annotation.web.builders.HttpSecurity;
import org.springframework.security.config.annotation.web.configurers.AbstractHttpConfigurer;
import org.springframework.security.config.http.SessionCreationPolicy;
import org.springframework.security.core.GrantedAuthority;
import org.springframework.security.core.authority.SimpleGrantedAuthority;
import org.springframework.security.crypto.bcrypt.BCryptPasswordEncoder;
import org.springframework.security.crypto.password.PasswordEncoder;
import org.springframework.security.oauth2.jwt.Jwt;
import org.springframework.security.oauth2.server.resource.authentication.JwtAuthenticationConverter;
import org.springframework.security.oauth2.server.resource.web.authentication.BearerTokenAuthenticationFilter;
import org.springframework.security.web.AuthenticationEntryPoint;
import org.springframework.security.web.SecurityFilterChain;
import org.springframework.security.web.access.AccessDeniedHandler;
import org.springframework.web.cors.CorsConfiguration;
import org.springframework.web.cors.CorsConfigurationSource;
import org.springframework.web.cors.UrlBasedCorsConfigurationSource;

import java.nio.charset.StandardCharsets;
import java.time.Clock;
import java.util.Collection;
import java.util.List;

@Configuration
@EnableMethodSecurity
public class SecurityConfig {

    @Bean
    PasswordEncoder passwordEncoder(VaraghProperties properties, Environment env) {
        int strength = properties.security().bcryptStrength();
        if (env.acceptsProfiles(Profiles.of("prod")) && strength < 10) {
            throw new IllegalStateException("varagh.security.bcrypt-strength must be >= 10 in production");
        }
        return new BCryptPasswordEncoder(strength);
    }

    @Bean
    RateLimitFilter rateLimitFilter(VaraghProperties properties, Clock clock, ObjectMapper mapper) {
        return new RateLimitFilter(properties, clock, mapper);
    }

    /** The limiter lives only inside the security chain; keep the servlet container from adding it twice. */
    @Bean
    FilterRegistrationBean<RateLimitFilter> rateLimitFilterRegistration(RateLimitFilter filter) {
        FilterRegistrationBean<RateLimitFilter> registration = new FilterRegistrationBean<>(filter);
        registration.setEnabled(false);
        return registration;
    }

    @Bean
    AuthenticationEntryPoint jsonEntryPoint(ObjectMapper mapper) {
        return (request, response, ex) -> writeError(mapper, response, HttpStatus.UNAUTHORIZED,
                ErrorResponse.of("UNAUTHORIZED", "Missing, invalid or expired credentials"));
    }

    @Bean
    AccessDeniedHandler jsonAccessDeniedHandler(ObjectMapper mapper) {
        return (request, response, ex) -> writeError(mapper, response, HttpStatus.FORBIDDEN,
                ErrorResponse.of("FORBIDDEN", "Access denied"));
    }

    private static void writeError(ObjectMapper mapper, jakarta.servlet.http.HttpServletResponse response,
                                   HttpStatus status, ErrorResponse body) throws java.io.IOException {
        response.setStatus(status.value());
        response.setContentType(MediaType.APPLICATION_JSON_VALUE);
        response.setCharacterEncoding(StandardCharsets.UTF_8.name());
        mapper.writeValue(response.getWriter(), body);
    }

    @Bean
    SecurityFilterChain filterChain(HttpSecurity http, JwtService jwtService, RateLimitFilter rateLimit,
                                    AuthenticationEntryPoint entryPoint, AccessDeniedHandler deniedHandler)
            throws Exception {
        http
                .csrf(AbstractHttpConfigurer::disable) // stateless bearer API, no cookie sessions
                .cors(Customizer.withDefaults())
                .sessionManagement(s -> s.sessionCreationPolicy(SessionCreationPolicy.STATELESS))
                .headers(h -> h
                        .referrerPolicy(r -> r.policy(
                                org.springframework.security.web.header.writers.ReferrerPolicyHeaderWriter.ReferrerPolicy.NO_REFERRER))
                        .contentTypeOptions(Customizer.withDefaults())
                        .frameOptions(f -> f.deny()))
                .exceptionHandling(e -> e.authenticationEntryPoint(entryPoint).accessDeniedHandler(deniedHandler))
                .authorizeHttpRequests(a -> a
                        .requestMatchers("/error").permitAll()
                        .requestMatchers("/actuator/health", "/actuator/health/**", "/actuator/info").permitAll()
                        .requestMatchers("/v3/api-docs", "/v3/api-docs/**", "/swagger-ui.html", "/swagger-ui/**")
                        .permitAll()
                        .requestMatchers(HttpMethod.POST, "/v1/auth/register", "/v1/auth/login",
                                "/v1/auth/refresh", "/v1/auth/logout", "/v1/auth/phone/request",
                                "/v1/auth/phone/verify", "/v1/auth/oidc").permitAll()
                        // What the app needs to know before anyone is signed in.
                        .requestMatchers(HttpMethod.GET, "/v1/config").permitAll()
                        // Usage reports come from installs that may not have an account (yet).
                        .requestMatchers(HttpMethod.POST, "/v1/analytics/events").permitAll()
                        .requestMatchers(HttpMethod.DELETE, "/v1/analytics/installs/*").permitAll()
                        // Free books can be read without an account (when loginRequired is off); the
                        // controllers decide per book and answer 401 for everything else.
                        .requestMatchers(HttpMethod.GET, "/v1/books/*/content", "/v1/books/*/audio",
                                "/v1/books/*/audio/tracks/*/stream").permitAll()
                        // Public catalog: metadata and covers only, never content.
                        .requestMatchers(HttpMethod.GET, "/v1/books", "/v1/books/search", "/v1/books/featured",
                                "/v1/books/recent", "/v1/categories", "/v1/books/*", "/v1/books/*/cover",
                                "/v1/users/*/avatar").permitAll()
                        // Gateway browser callback and signed webhooks: authenticated by verification, not by token.
                        .requestMatchers("/v1/payments/callback/**", "/v1/payments/webhooks/**",
                                "/v1/payments/sandbox/**").permitAll()
                        .requestMatchers("/v1/admin/**").hasRole("ADMIN")
                        .anyRequest().authenticated())
                .oauth2ResourceServer(o -> o
                        .authenticationEntryPoint(entryPoint)
                        .accessDeniedHandler(deniedHandler)
                        .jwt(j -> j.decoder(jwtService.decoder()).jwtAuthenticationConverter(jwtConverter())))
                .addFilterBefore(rateLimit, BearerTokenAuthenticationFilter.class);
        return http.build();
    }

    private static JwtAuthenticationConverter jwtConverter() {
        JwtAuthenticationConverter converter = new JwtAuthenticationConverter();
        converter.setJwtGrantedAuthoritiesConverter((Jwt jwt) -> {
            List<String> roles = jwt.getClaimAsStringList("roles");
            Collection<GrantedAuthority> authorities = new java.util.ArrayList<>();
            if (roles != null) {
                roles.forEach(r -> authorities.add(new SimpleGrantedAuthority("ROLE_" + r)));
            }
            return authorities;
        });
        return converter;
    }

    @Bean
    CorsConfigurationSource corsConfigurationSource(VaraghProperties properties) {
        UrlBasedCorsConfigurationSource source = new UrlBasedCorsConfigurationSource();
        List<String> origins = properties.security().corsAllowedOrigins();
        if (!origins.isEmpty()) {
            CorsConfiguration cors = new CorsConfiguration();
            cors.setAllowedOrigins(origins);
            cors.setAllowedMethods(List.of("GET", "POST", "PUT", "PATCH", "DELETE", "HEAD"));
            cors.setAllowedHeaders(List.of("Authorization", "Content-Type", "Range", "Idempotency-Key"));
            cors.setExposedHeaders(List.of("Content-Range", "Accept-Ranges", "Content-Length", "ETag"));
            cors.setMaxAge(3600L);
            source.registerCorsConfiguration("/v1/**", cors);
        }
        return source;
    }
}
