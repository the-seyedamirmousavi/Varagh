package com.mid.varagh.server.sms;

import com.mid.varagh.server.config.VaraghProperties;
import org.springframework.context.annotation.Bean;
import org.springframework.context.annotation.Configuration;
import org.springframework.web.client.RestClient;

@Configuration
public class SmsConfig {

    /** Tests register their own @Primary SmsSender, which takes precedence over this one. */
    @Bean
    SmsSender smsSender(VaraghProperties properties, RestClient.Builder builder) {
        VaraghProperties.Auth.Sms sms = properties.auth().sms();
        return "KAVENEGAR".equalsIgnoreCase(sms.provider())
                ? new KavenegarSmsSender(sms.kavenegar(), builder)
                : new LoggingSmsSender();
    }
}
