package com.mid.varagh.server.unit;

import com.mid.varagh.server.config.StartupGuard;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.media.LocalFileStorage;
import com.mid.varagh.server.media.StorageService;
import com.mid.varagh.server.security.JwtService;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;
import org.springframework.boot.context.properties.bind.Binder;
import org.springframework.boot.context.properties.source.MapConfigurationPropertySource;
import org.springframework.mock.env.MockEnvironment;

import java.io.ByteArrayInputStream;
import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.time.Clock;
import java.util.Map;

import static org.assertj.core.api.Assertions.assertThat;
import static org.assertj.core.api.Assertions.assertThatThrownBy;

class StorageAndSecurityConfigTest {

    private static VaraghProperties props(Map<String, String> overrides) {
        return new Binder(new MapConfigurationPropertySource(overrides)).bind("varagh", VaraghProperties.class)
                .orElseGet(() -> new Binder(new MapConfigurationPropertySource(Map.of("varagh.public-base-url", "http://x")))
                        .bind("varagh", VaraghProperties.class).get());
    }

    @Test
    void storageNeverResolvesKeysOutsideItsRoot(@TempDir Path root) throws IOException {
        LocalFileStorage storage = new LocalFileStorage(props(Map.of("varagh.storage.root", root.toString(),
                "varagh.public-base-url", "http://x")));
        for (String evil : new String[]{"../secret", "pdf/../../secret", "/etc/passwd", "pdf/..%2f..%2fsecret", "C:\\Windows\\win.ini",
                "pdf/not-a-uuid", "", "audio/00000000-0000-0000-0000-000000000000/../x"}) {
            assertThatThrownBy(() -> storage.load(evil)).as(evil).isInstanceOf(IllegalArgumentException.class);
            assertThatThrownBy(() -> storage.delete(evil)).as(evil).isInstanceOf(IllegalArgumentException.class);
        }
    }

    @Test
    void stageCommitLoadDeleteAndSizeLimit(@TempDir Path root) throws IOException {
        LocalFileStorage storage = new LocalFileStorage(props(Map.of("varagh.storage.root", root.toString(),
                "varagh.public-base-url", "http://x")));
        byte[] data = new byte[5000];
        java.util.Arrays.fill(data, (byte) 7);
        StorageService.Staged staged = storage.stage(new ByteArrayInputStream(data), 10_000);
        assertThat(staged.sizeBytes()).isEqualTo(5000);
        assertThat(staged.sha256()).isEqualTo(com.mid.varagh.server.unit.Hashes.sha256(data));
        assertThat(staged.head()).hasSize(1024);
        String key = storage.commit(staged, "audio");
        assertThat(key).startsWith("audio/");
        assertThat(storage.load(key).contentLength()).isEqualTo(5000);
        storage.delete(key);
        assertThatThrownBy(() -> storage.load(key)).isInstanceOf(IllegalStateException.class);

        assertThatThrownBy(() -> storage.stage(new ByteArrayInputStream(data), 4999)).isInstanceOf(StorageService.TooLargeException.class);
        try (var tmp = Files.list(root.resolve(".tmp"))) {
            assertThat(tmp.toList()).as("oversized upload leaves no partial file").isEmpty();
        }
        assertThatThrownBy(() -> storage.commit(storage.stage(new ByteArrayInputStream(data), 10_000), "../etc"))
                .isInstanceOf(IllegalArgumentException.class);
    }

    @Test
    void productionRefusesUnsafeConfiguration() {
        MockEnvironment prod = new MockEnvironment();
        prod.setActiveProfiles("prod");
        // No JWT secret in production: refuse to start instead of inventing a key.
        assertThatThrownBy(() -> new JwtService(props(Map.of("varagh.public-base-url", "https://x")), Clock.systemUTC(), prod))
                .isInstanceOf(IllegalStateException.class).hasMessageContaining("VARAGH_JWT_SECRET");
        // A short secret is refused everywhere.
        assertThatThrownBy(() -> new JwtService(props(Map.of("varagh.jwt.secret", "too-short")), Clock.systemUTC(), new MockEnvironment()))
                .isInstanceOf(IllegalStateException.class);
        // In dev an empty secret falls back to a random key.
        new JwtService(props(Map.of()), Clock.systemUTC(), new MockEnvironment());

        // The sandbox gateway and plain http are refused in production.
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.payment.sandbox.enabled", "true",
                "varagh.public-base-url", "https://x")), prod).check()).hasMessageContaining("sandbox");
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.public-base-url", "http://x")), prod).check())
                .hasMessageContaining("https");
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.public-base-url", "https://x",
                "varagh.payment.zarinpal.enabled", "true")), prod).check()).hasMessageContaining("MERCHANT");
        // Phone sign-in on without a real SMS gateway would print codes in the log: refused.
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.public-base-url", "https://x")), prod).check())
                .hasMessageContaining("VARAGH_SMS_PROVIDER");
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.public-base-url", "https://x",
                "varagh.auth.sms.provider", "KAVENEGAR", "varagh.auth.sms.pepper", "short")), prod).check())
                .hasMessageContaining("PEPPER");
        assertThatThrownBy(() -> new StartupGuard(props(Map.of("varagh.public-base-url", "https://x",
                "varagh.auth.sms.provider", "KAVENEGAR", "varagh.auth.sms.pepper", "a-long-enough-secret-value")), prod).check())
                .hasMessageContaining("KAVENEGAR_API_KEY");
        new StartupGuard(props(Map.of("varagh.public-base-url", "https://x", "varagh.auth.phone-login-enabled", "false")), prod).check();
        new StartupGuard(props(Map.of("varagh.public-base-url", "https://x", "varagh.auth.sms.provider", "KAVENEGAR",
                "varagh.auth.sms.pepper", "a-long-enough-secret-value", "varagh.auth.sms.kavenegar.api-key", "k",
                "varagh.auth.sms.kavenegar.template", "verify")), prod).check(); // a safe config boots
    }
}
