package com.mid.varagh.server.commerce;

/** Namespace for the small enums of the commerce domain. */
public final class CommerceEnums {
    private CommerceEnums() {
    }

    public enum OrderStatus {
        /** Created with the server-side price; waiting for a verified payment. */
        PENDING,
        /** Payment verified server-side; entitlement granted. */
        PAID,
        /** The payment attempt failed and the order cannot be completed. */
        FAILED,
        CANCELLED,
        /** Unpaid past its deadline. */
        EXPIRED,
        /** Money returned; entitlement revoked. */
        REFUNDED,
        /** Charge-back opened; entitlement revoked until resolved. */
        DISPUTED;

        public boolean isTerminalUnpaid() {
            return this == FAILED || this == CANCELLED || this == EXPIRED;
        }
    }

    public enum PaymentStatus {
        INITIATED,
        SUCCEEDED,
        FAILED,
        CANCELLED,
        REFUNDED,
        DISPUTED
    }

    public enum EntitlementStatus {
        ACTIVE,
        REVOKED
    }

    public enum EntitlementSource {
        PURCHASE,
        /** Price was zero. */
        FREE,
        ADMIN_GRANT
    }
}
