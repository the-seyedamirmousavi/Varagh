package com.mid.varagh.server.user;

import java.util.regex.Pattern;

/**
 * Turns whatever a reader typed into one canonical form, E.164 ("+989123456789"), so the same
 * person cannot own two accounts by writing their number differently. Persian and Arabic digits are
 * accepted. Iranian numbers are recognised in the forms people really write
 * (0912..., 912..., 98912..., +98912..., 0098912...).
 */
public final class PhoneNumbers {
    private PhoneNumbers() {
    }

    private static final Pattern IRAN_MOBILE = Pattern.compile("^\\+989\\d{9}$");
    private static final Pattern E164 = Pattern.compile("^\\+[1-9]\\d{7,14}$");

    /** @return the E.164 number, or null if the input is not a plausible mobile number */
    public static String normalize(String raw) {
        if (raw == null) {
            return null;
        }
        StringBuilder digits = new StringBuilder();
        boolean plus = false;
        for (char c : raw.trim().toCharArray()) {
            if (c >= '0' && c <= '9') {
                digits.append(c);
            } else if (c >= '۰' && c <= '۹') { // Persian digits
                digits.append((char) ('0' + (c - '۰')));
            } else if (c >= '٠' && c <= '٩') { // Arabic-Indic digits
                digits.append((char) ('0' + (c - '٠')));
            } else if (c == '+' && digits.length() == 0 && !plus) {
                plus = true;
            } else if (c == ' ' || c == '-' || c == '(' || c == ')' || c == '‌' || c == '‏' || c == '‎') {
                // formatting characters are ignored
            } else {
                return null;
            }
        }
        String d = digits.toString();
        if (d.startsWith("00")) { // international prefix written as 00
            d = d.substring(2);
            plus = true;
        }
        String candidate;
        if (plus) {
            candidate = "+" + d;
        } else if (d.matches("^09\\d{9}$")) {
            candidate = "+98" + d.substring(1);
        } else if (d.matches("^9\\d{9}$")) {
            candidate = "+98" + d;
        } else if (d.matches("^989\\d{9}$")) {
            candidate = "+" + d;
        } else {
            return null;
        }
        if (candidate.startsWith("+98")) {
            return IRAN_MOBILE.matcher(candidate).matches() ? candidate : null;
        }
        return E164.matcher(candidate).matches() ? candidate : null;
    }

    /** Persian and Arabic-Indic digits to ASCII; everything else unchanged. */
    public static String asciiDigits(String value) {
        if (value == null) {
            return null;
        }
        StringBuilder out = new StringBuilder();
        for (char c : value.toCharArray()) {
            if (c >= '\u06F0' && c <= '\u06F9') out.append((char) ('0' + (c - '\u06F0')));
            else if (c >= '\u0660' && c <= '\u0669') out.append((char) ('0' + (c - '\u0660')));
            else out.append(c);
        }
        return out.toString();
    }

    /** The last four digits, for logs that must not contain the full number. */
    public static String masked(String e164) {
        return e164 == null || e164.length() < 5 ? "****" : "****" + e164.substring(e164.length() - 4);
    }
}
