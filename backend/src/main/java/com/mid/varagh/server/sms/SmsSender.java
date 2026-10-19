package com.mid.varagh.server.sms;

/**
 * Sends the one-time sign-in code by SMS. Implementations are chosen by {@code varagh.auth.sms.provider};
 * adding another Iranian or international gateway means implementing this one method.
 */
public interface SmsSender {

    /**
     * @param phone the receiver in E.164 form (+989123456789)
     * @param code  the digits to deliver
     * @throws SmsException if the gateway did not accept the message
     */
    void sendCode(String phone, String code) throws SmsException;

    class SmsException extends Exception {
        public SmsException(String message) {
            super(message);
        }

        public SmsException(String message, Throwable cause) {
            super(message, cause);
        }
    }
}
