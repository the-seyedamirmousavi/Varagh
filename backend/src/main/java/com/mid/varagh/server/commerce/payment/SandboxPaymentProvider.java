package com.mid.varagh.server.commerce.payment;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.config.VaraghProperties;
import org.springframework.stereotype.Component;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;
import java.security.MessageDigest;
import java.util.HexFormat;
import java.util.Map;
import java.util.Optional;
import java.util.TreeMap;
import java.util.UUID;
import java.util.concurrent.ConcurrentHashMap;

/**
 * A local, simulated gateway for development and automated tests: the "pay" page is served by this
 * server (see SandboxGatewayController). It is refused at startup under the prod profile and is
 * disabled by default. It behaves like a real gateway in the ways that matter for safety: success
 * is only known to the gateway side (this class), and {@link #verify} consults that private state,
 * never the callback parameters.
 *
 * Webhooks are authenticated with HMAC-SHA256 over the raw body in the X-Sandbox-Signature header.
 */
@Component
public class SandboxPaymentProvider implements PaymentProvider {
    public static final String ID = "SANDBOX";

    public enum State {OPEN, PAID, CANCELLED}

    public record Session(String reference, long amount, String currency, String callbackUrl, State state,
                          String paymentId) {
        Session with(State newState, String newPaymentId) {
            return new Session(reference, amount, currency, callbackUrl, newState, newPaymentId);
        }
    }

    private final VaraghProperties.Payment.Sandbox config;
    private final PublicUrls urls;
    private final ObjectMapper mapper;
    private final Map<String, Session> sessions = new ConcurrentHashMap<>();

    public SandboxPaymentProvider(VaraghProperties properties, PublicUrls urls, ObjectMapper mapper) {
        this.config = properties.payment().sandbox();
        this.urls = urls;
        this.mapper = mapper;
    }

    @Override
    public String id() {
        return ID;
    }

    @Override
    public boolean isEnabled() {
        return config.enabled();
    }

    @Override
    public boolean supportsCurrency(String currency) {
        return true;
    }

    @Override
    public Initiated initiate(InitiateRequest request) {
        String reference = "SBX-" + UUID.randomUUID();
        sessions.put(reference, new Session(reference, request.amount(), request.currency(), request.callbackUrl(),
                State.OPEN, null));
        return new Initiated(reference, paymentUrl(reference));
    }

    @Override
    public String paymentUrl(String reference) {
        return urls.api("/payments/sandbox/pay/" + reference);
    }

    @Override
    public Optional<String> extractReference(Map<String, String> params) {
        Map<String, String> lower = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
        lower.putAll(params);
        return Optional.ofNullable(lower.get("ref")).filter(s -> !s.isBlank());
    }

    @Override
    public boolean isCancelled(Map<String, String> params) {
        Map<String, String> lower = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
        lower.putAll(params);
        return "cancelled".equalsIgnoreCase(lower.get("status"));
    }

    @Override
    public Verification verify(VerifyRequest request) {
        Session s = sessions.get(request.reference());
        if (s == null) {
            return Verification.failed("Unknown payment");
        }
        if (s.state() == State.PAID) {
            if (s.amount() != request.amount() || !s.currency().equals(request.currency())) {
                return Verification.failed("Amount mismatch");
            }
            return Verification.succeeded(s.paymentId());
        }
        return s.state() == State.CANCELLED ? Verification.failed("Cancelled") : Verification.pending("Not paid yet");
    }

    // ---- the simulated gateway side ----

    public Optional<Session> session(String reference) {
        return Optional.ofNullable(sessions.get(reference));
    }

    /** What the user does on the fake gateway page. Returns the callback URL to send the browser to. */
    public Optional<String> complete(String reference, boolean pay) {
        Session updated = sessions.computeIfPresent(reference, (k, s) -> s.state() != State.OPEN ? s
                : pay ? s.with(State.PAID, "SBXPAY-" + UUID.randomUUID()) : s.with(State.CANCELLED, null));
        return Optional.ofNullable(updated).map(s -> s.callbackUrl()
                + (s.callbackUrl().contains("?") ? "&" : "?") + "ref=" + s.reference()
                + "&status=" + (s.state() == State.PAID ? "ok" : "cancelled"));
    }

    // ---- webhooks ----

    @Override
    public Optional<WebhookEvent> parseWebhook(Map<String, String> headers, byte[] body) {
        if (config.webhookSecret().isBlank()) {
            throw new InvalidWebhookException("Webhooks are not configured");
        }
        Map<String, String> lower = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
        lower.putAll(headers);
        String signature = lower.get("x-sandbox-signature");
        if (signature == null || !MessageDigest.isEqual(
                signature.getBytes(StandardCharsets.UTF_8), sign(body).getBytes(StandardCharsets.UTF_8))) {
            throw new InvalidWebhookException("Bad signature");
        }
        try {
            JsonNode json = mapper.readTree(body);
            return Optional.of(new WebhookEvent(json.path("eventId").asText(), json.path("reference").asText(),
                    EventType.valueOf(json.path("type").asText().toUpperCase())));
        } catch (IOException | IllegalArgumentException e) {
            throw new InvalidWebhookException("Malformed event");
        }
    }

    /** Hex HMAC-SHA256 of [body] with the webhook secret (also used by tests to sign events). */
    public String sign(byte[] body) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(config.webhookSecret().getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
            return HexFormat.of().formatHex(mac.doFinal(body));
        } catch (GeneralSecurityException e) {
            throw new IllegalStateException(e);
        }
    }
}
