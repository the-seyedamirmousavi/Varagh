package com.mid.varagh.server.config;

import org.springframework.stereotype.Component;

import java.util.UUID;

/** Absolute URLs of public resources, built from {@code varagh.public-base-url}. */
@Component
public class PublicUrls {
    private final String base;

    public PublicUrls(VaraghProperties properties) {
        String url = properties.publicBaseUrl();
        this.base = url.endsWith("/") ? url.substring(0, url.length() - 1) : url;
    }

    public String api(String path) {
        return base + "/v1" + path;
    }

    public String cover(UUID bookId, int version) {
        return api("/books/" + bookId + "/cover?v=" + version);
    }

    public String avatar(UUID userId) {
        return api("/users/" + userId + "/avatar");
    }
}
