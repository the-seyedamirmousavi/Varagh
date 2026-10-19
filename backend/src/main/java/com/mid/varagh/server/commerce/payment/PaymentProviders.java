package com.mid.varagh.server.commerce.payment;

import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import org.springframework.stereotype.Component;

import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.function.Function;
import java.util.stream.Collectors;

/** Lookup of the configured gateways. */
@Component
public class PaymentProviders {
    private final Map<String, PaymentProvider> byId;
    private final String defaultId;

    public PaymentProviders(List<PaymentProvider> providers, VaraghProperties properties) {
        this.byId = providers.stream().collect(Collectors.toMap(p -> p.id().toUpperCase(Locale.ROOT), Function.identity()));
        this.defaultId = properties.payment().defaultProvider().toUpperCase(Locale.ROOT);
    }

    /** The requested provider, or the configured default. Throws if it is unknown or switched off. */
    public PaymentProvider require(String requested) {
        String id = requested == null || requested.isBlank() ? defaultId : requested.trim().toUpperCase(Locale.ROOT);
        PaymentProvider provider = byId.get(id);
        if (provider == null || !provider.isEnabled()) {
            throw ApiException.invalid("PAYMENT_PROVIDER_UNAVAILABLE", "This payment method is not available");
        }
        return provider;
    }

    /** For callbacks: unknown or disabled providers are simply 404. */
    public PaymentProvider forCallback(String id) {
        PaymentProvider provider = byId.get(id.toUpperCase(Locale.ROOT));
        if (provider == null || !provider.isEnabled()) {
            throw ApiException.notFound("NOT_FOUND", "Not found");
        }
        return provider;
    }

    public List<String> enabledIds() {
        return byId.values().stream().filter(PaymentProvider::isEnabled).map(PaymentProvider::id).sorted().toList();
    }
}
