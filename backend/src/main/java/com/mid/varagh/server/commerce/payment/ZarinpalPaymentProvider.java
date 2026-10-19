package com.mid.varagh.server.commerce.payment;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.http.MediaType;
import org.springframework.stereotype.Component;
import org.springframework.web.client.RestClient;

import java.util.LinkedHashMap;
import java.util.Map;
import java.util.Optional;
import java.util.TreeMap;

/**
 * Zarinpal (zarinpal.com), the most widely used Iranian web gateway: a redirect flow with server-side
 * verification. API v4: POST request.json -> authority; the user pays at StartPay/{authority};
 * the gateway redirects the browser to our callback with ?Authority=..&Status=OK|NOK; we then call
 * verify.json with the expected amount. Code 100 = verified, 101 = already verified.
 *
 * The browser's Status is only used to detect cancellation; success is decided by verify.json.
 * Endpoint URLs are configuration (varagh.payment.zarinpal.*) so the sandbox host can be used for testing.
 */
@Component
public class ZarinpalPaymentProvider implements PaymentProvider {
    public static final String ID = "ZARINPAL";
    private static final Logger log = LoggerFactory.getLogger(ZarinpalPaymentProvider.class);

    private final VaraghProperties.Payment.Zarinpal config;
    private final RestClient http;

    public ZarinpalPaymentProvider(VaraghProperties properties, RestClient.Builder builder) {
        this.config = properties.payment().zarinpal();
        this.http = builder.build();
    }

    @Override
    public String id() {
        return ID;
    }

    @Override
    public boolean isEnabled() {
        return config.enabled() && !config.merchantId().isBlank();
    }

    @Override
    public boolean supportsCurrency(String currency) {
        return config.currency().equalsIgnoreCase(currency);
    }

    @Override
    public Initiated initiate(InitiateRequest request) throws ProviderException {
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("merchant_id", config.merchantId());
        body.put("amount", request.amount());
        body.put("currency", config.currency());
        body.put("callback_url", request.callbackUrl());
        body.put("description", truncate(request.description(), 250));
        JsonNode response;
        try {
            response = post(config.requestUrl(), body);
        } catch (RuntimeException e) {
            throw new ProviderException("Zarinpal request failed", e);
        }
        JsonNode data = response.path("data");
        String authority = data.path("authority").asText("");
        if (data.path("code").asInt() != 100 || authority.isBlank()) {
            log.warn("Zarinpal rejected payment request: code={}", response.path("errors").path("code").asText("?"));
            throw new ProviderException("Zarinpal rejected the payment request");
        }
        return new Initiated(authority, paymentUrl(authority));
    }

    @Override
    public String paymentUrl(String reference) {
        return config.startPayUrl() + reference;
    }

    @Override
    public Optional<String> extractReference(Map<String, String> params) {
        return Optional.ofNullable(caseInsensitive(params).get("authority")).filter(s -> !s.isBlank());
    }

    @Override
    public boolean isCancelled(Map<String, String> params) {
        String status = caseInsensitive(params).get("status");
        return status != null && !"OK".equalsIgnoreCase(status);
    }

    @Override
    public Verification verify(VerifyRequest request) {
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("merchant_id", config.merchantId());
        body.put("amount", request.amount());
        body.put("authority", request.reference());
        JsonNode response;
        try {
            response = post(config.verifyUrl(), body);
        } catch (RuntimeException e) {
            // Network trouble is not a verdict: keep the transaction open so it can be reconciled later.
            log.warn("Zarinpal verify unreachable: {}", e.getClass().getSimpleName());
            return Verification.pending("Gateway unreachable");
        }
        JsonNode data = response.path("data");
        int code = data.path("code").asInt(0);
        if (code == 100 || code == 101) {
            JsonNode ref = data.path("ref_id");
            if (ref.isMissingNode() || ref.isNull() || ref.asText().isBlank()) {
                return Verification.failed("Gateway returned no payment id");
            }
            return Verification.succeeded(ref.asText());
        }
        int errorCode = response.path("errors").path("code").asInt(code);
        // -50 amount mismatch, -51 payment failed or not completed, -53 authority does not belong to the merchant...
        return Verification.failed("Zarinpal code " + errorCode);
    }

    private JsonNode post(String url, Map<String, Object> body) {
        JsonNode node = http.post().uri(url)
                .contentType(MediaType.APPLICATION_JSON)
                .accept(MediaType.APPLICATION_JSON)
                .body(body)
                .retrieve()
                .body(JsonNode.class);
        if (node == null) {
            throw new IllegalStateException("Empty response from gateway");
        }
        return node;
    }

    private static Map<String, String> caseInsensitive(Map<String, String> params) {
        Map<String, String> lower = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
        lower.putAll(params);
        return lower;
    }

    private static String truncate(String s, int max) {
        return s == null ? "" : s.length() <= max ? s : s.substring(0, max);
    }
}
