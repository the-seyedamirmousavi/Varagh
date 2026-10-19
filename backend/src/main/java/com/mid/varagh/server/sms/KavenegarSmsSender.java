package com.mid.varagh.server.sms;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.config.VaraghProperties;
import com.mid.varagh.server.user.PhoneNumbers;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.web.client.RestClient;
import org.springframework.web.util.UriComponentsBuilder;

/**
 * Kavenegar (kavenegar.com) "verify lookup": the code is the {@code token} of an approved template.
 * GET {base}{apiKey}/verify/lookup.json?receptor=...&token=...&template=...; the answer carries
 * {@code return.status} = 200 on success.
 *
 * Written from the provider's public documentation and covered by tests against a mocked gateway,
 * but NOT yet exercised with a live account: check the template name and the response handling
 * with a real key before launch. The API key is part of the URL, so exception messages (which
 * contain the URL) are never logged or propagated.
 */
public class KavenegarSmsSender implements SmsSender {
    private static final Logger log = LoggerFactory.getLogger(KavenegarSmsSender.class);

    private final VaraghProperties.Auth.Sms.Kavenegar config;
    private final RestClient http;

    public KavenegarSmsSender(VaraghProperties.Auth.Sms.Kavenegar config, RestClient.Builder builder) {
        this.config = config;
        this.http = builder.build();
    }

    @Override
    public void sendCode(String phone, String code) throws SmsException {
        if (config.apiKey().isBlank() || config.template().isBlank()) {
            throw new SmsException("Kavenegar is not configured");
        }
        String base = config.baseUrl().endsWith("/") ? config.baseUrl() : config.baseUrl() + "/";
        String url = UriComponentsBuilder.fromUriString(base + config.apiKey() + "/verify/lookup.json")
                .queryParam("receptor", receptor(phone))
                .queryParam("token", code)
                .queryParam("template", config.template())
                .build().encode().toUriString();
        JsonNode response;
        try {
            response = http.get().uri(java.net.URI.create(url)).retrieve().body(JsonNode.class);
        } catch (RuntimeException e) {
            log.warn("Kavenegar request failed ({}) for {}", e.getClass().getSimpleName(), PhoneNumbers.masked(phone));
            throw new SmsException("The SMS gateway is unavailable");
        }
        int status = response == null ? -1 : response.path("return").path("status").asInt(-1);
        if (status != 200) {
            log.warn("Kavenegar rejected the message for {} (status {})", PhoneNumbers.masked(phone), status);
            throw new SmsException("The SMS gateway rejected the message");
        }
    }

    /** Kavenegar takes Iranian numbers in local form (0912...); other countries as digits with the country code. */
    private static String receptor(String e164) {
        return e164.startsWith("+98") ? "0" + e164.substring(3) : e164.substring(1);
    }
}
