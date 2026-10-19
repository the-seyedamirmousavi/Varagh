package com.mid.varagh.server.security;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.common.ErrorResponse;
import com.mid.varagh.server.config.VaraghProperties;
import jakarta.servlet.FilterChain;
import jakarta.servlet.ServletException;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.web.filter.OncePerRequestFilter;

import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.time.Clock;
import java.util.HexFormat;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;

/**
 * Fixed-window abuse control for the sensitive endpoints (credentials, purchases, gateway callbacks).
 * In-memory, so limits are per instance: put a shared limiter (gateway/Redis) in front when scaling out.
 *
 * Keys: client IP for auth and callbacks; a hash of the bearer token for purchase calls, so one
 * reader cannot lock others out behind a shared IP. Not a registered bean: SecurityConfig adds it.
 */
public class RateLimitFilter extends OncePerRequestFilter {
    private static final long WINDOW_MS = 60_000;

    private record Window(long start, int count) {
    }

    private final Map<String, Window> windows = new ConcurrentHashMap<>();
    private final VaraghProperties.Security.RateLimit limits;
    private final Clock clock;
    private final ObjectMapper mapper;

    public RateLimitFilter(VaraghProperties properties, Clock clock, ObjectMapper mapper) {
        this.limits = properties.security().rateLimit();
        this.clock = clock;
        this.mapper = mapper;
    }

    @Override
    protected void doFilterInternal(HttpServletRequest request, HttpServletResponse response, FilterChain chain)
            throws ServletException, IOException {
        if (limits.enabled() && !"OPTIONS".equals(request.getMethod())) {
            String path = request.getRequestURI();
            String bucket = null;
            int limit = 0;
            if (path.startsWith("/v1/auth/") && "POST".equals(request.getMethod())) {
                bucket = "auth:" + request.getRemoteAddr();
                limit = limits.authPerMinute();
            } else if (path.startsWith("/v1/analytics/") && !"GET".equals(request.getMethod())) {
                bucket = "an:" + request.getRemoteAddr();
                limit = limits.analyticsPerMinute();
            } else if (path.startsWith("/v1/payments/callback/") || path.startsWith("/v1/payments/webhooks/")) {
                bucket = "cb:" + request.getRemoteAddr();
                limit = limits.callbackPerMinute();
            } else if (!"GET".equals(request.getMethod())
                    && (path.startsWith("/v1/orders") || path.startsWith("/v1/payments/"))) {
                String authorization = request.getHeader("Authorization");
                bucket = "buy:" + (authorization != null ? sha(authorization) : request.getRemoteAddr());
                limit = limits.purchasePerMinute();
            }
            if (bucket != null && !allow(bucket, limit)) {
                response.setStatus(HttpStatus.TOO_MANY_REQUESTS.value());
                response.setHeader("Retry-After", "60");
                response.setContentType(MediaType.APPLICATION_JSON_VALUE);
                response.setCharacterEncoding(StandardCharsets.UTF_8.name());
                mapper.writeValue(response.getWriter(),
                        ErrorResponse.of("RATE_LIMITED", "Too many requests, try again later"));
                return;
            }
        }
        chain.doFilter(request, response);
    }

    private boolean allow(String key, int limit) {
        long now = clock.millis();
        Window updated = windows.compute(key, (k, w) ->
                (w == null || now - w.start() >= WINDOW_MS) ? new Window(now, 1) : new Window(w.start(), w.count() + 1));
        return updated.count() <= limit;
    }

    @Scheduled(fixedDelay = 60_000)
    void evictExpired() {
        long now = clock.millis();
        windows.entrySet().removeIf(e -> now - e.getValue().start() >= WINDOW_MS);
    }

    private static String sha(String value) {
        try {
            return HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256")
                    .digest(value.getBytes(StandardCharsets.UTF_8)));
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException(e);
        }
    }
}
