package com.mid.varagh.server.sms;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

/**
 * Development only: writes the code to the server log instead of sending it. It is refused at
 * startup under the "prod" profile (see StartupGuard), because anyone who can read the log could sign in.
 */
public class LoggingSmsSender implements SmsSender {
    private static final Logger log = LoggerFactory.getLogger(LoggingSmsSender.class);

    @Override
    public void sendCode(String phone, String code) {
        log.warn("[DEV SMS] sign-in code for {} is {}", phone, code);
    }
}
