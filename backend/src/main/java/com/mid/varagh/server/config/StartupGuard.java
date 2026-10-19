package com.mid.varagh.server.config;

import jakarta.annotation.PostConstruct;
import org.springframework.core.env.Environment;
import org.springframework.core.env.Profiles;
import org.springframework.stereotype.Component;

/** Refuses to boot in production with settings that would be unsafe there. */
@Component
public class StartupGuard {
    private final VaraghProperties props;
    private final Environment env;

    public StartupGuard(VaraghProperties props, Environment env) {
        this.props = props;
        this.env = env;
    }

    @PostConstruct
    public void check() {
        if (!env.acceptsProfiles(Profiles.of("prod"))) {
            return;
        }
        if (props.payment().sandbox().enabled()) {
            throw new IllegalStateException("The sandbox payment provider must be disabled in production");
        }
        if (!props.publicBaseUrl().startsWith("https://")) {
            throw new IllegalStateException("varagh.public-base-url must be an https:// URL in production");
        }
        if (props.payment().zarinpal().enabled() && props.payment().zarinpal().merchantId().isBlank()) {
            throw new IllegalStateException("Zarinpal is enabled but VARAGH_ZARINPAL_MERCHANT_ID is empty");
        }
        VaraghProperties.Auth auth = props.auth();
        if (auth.phoneLoginEnabled()) {
            if (!"KAVENEGAR".equalsIgnoreCase(auth.sms().provider())) {
                throw new IllegalStateException("Phone sign-in is enabled but VARAGH_SMS_PROVIDER is not a real gateway "
                        + "(the LOG provider prints codes in the server log); set KAVENEGAR or disable phone sign-in");
            }
            if (auth.sms().pepper().length() < 16) {
                throw new IllegalStateException("VARAGH_SMS_PEPPER must be a secret of at least 16 characters");
            }
            if (auth.sms().kavenegar().apiKey().isBlank() || auth.sms().kavenegar().template().isBlank()) {
                throw new IllegalStateException("Kavenegar needs VARAGH_KAVENEGAR_API_KEY and VARAGH_KAVENEGAR_TEMPLATE");
            }
        }
        for (VaraghProperties.Auth.OidcProvider p : auth.oidcProviders()) {
            if (auth.oidcLoginEnabled() && (!p.issuer().startsWith("https://") || p.clientIds().isEmpty())) {
                throw new IllegalStateException("OIDC provider '" + p.id() + "' needs an https issuer and at least one client id");
            }
        }
        if (props.admin().bootstrapPassword() != null && !props.admin().bootstrapPassword().isEmpty()
                && props.admin().bootstrapPassword().length() < 12) {
            throw new IllegalStateException("VARAGH_ADMIN_PASSWORD must be at least 12 characters");
        }
    }
}
