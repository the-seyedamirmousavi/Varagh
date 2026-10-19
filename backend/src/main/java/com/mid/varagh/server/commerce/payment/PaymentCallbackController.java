package com.mid.varagh.server.commerce.payment;

import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import io.swagger.v3.oas.annotations.Hidden;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.servlet.http.HttpServletRequest;
import org.springframework.http.CacheControl;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;
import org.springframework.web.util.HtmlUtils;

import java.nio.charset.StandardCharsets;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.Map;
import java.util.UUID;

/**
 * Public endpoints the gateway talks to. They need no bearer token because they authenticate by
 * verification: the callback only names an attempt, and the server asks the gateway whether it was
 * paid; webhooks must carry a valid signature.
 */
@RestController
@RequestMapping("/v1/payments")
@Tag(name = "payments")
@SecurityRequirements
public class PaymentCallbackController {
    private final PaymentService payments;
    private final VaraghProperties props;

    public PaymentCallbackController(PaymentService payments, VaraghProperties props) {
        this.payments = payments;
        this.props = props;
    }

    @Operation(summary = "Gateway return URL. Verifies the payment server-side, then shows a result page that opens the app.")
    @GetMapping(value = "/callback/{provider}", produces = MediaType.TEXT_HTML_VALUE)
    public ResponseEntity<String> callback(@PathVariable String provider, HttpServletRequest request) {
        Map<String, String> params = new LinkedHashMap<>();
        Collections.list(request.getParameterNames()).forEach(n -> params.put(n, request.getParameter(n)));
        PaymentService.CallbackResult result = payments.handleCallback(provider, params);
        String status = result.status().name().toLowerCase();
        String deepLink = props.payment().appReturnUrl()
                + "?status=" + status + (result.orderId() == null ? "" : "&order=" + result.orderId());
        return ResponseEntity.ok()
                .cacheControl(CacheControl.noStore())
                .header("Referrer-Policy", "no-referrer")
                .contentType(new MediaType("text", "html", StandardCharsets.UTF_8))
                .body(resultPage(result.status(), deepLink));
    }

    @Operation(summary = "Signed gateway notification (refund / dispute)")
    @PostMapping("/webhooks/{provider}")
    public ResponseEntity<Void> webhook(@PathVariable String provider, @RequestBody byte[] body,
                                        HttpServletRequest request) {
        Map<String, String> headers = new LinkedHashMap<>();
        Collections.list(request.getHeaderNames()).forEach(n -> headers.put(n, request.getHeader(n)));
        payments.handleWebhook(provider, headers, body);
        return ResponseEntity.noContent().build();
    }

    private static String resultPage(PaymentService.CallbackStatus status, String deepLink) {
        String fa;
        String en;
        switch (status) {
            case PAID -> {
                fa = "پرداخت با موفقیت انجام شد";
                en = "Payment successful";
            }
            case CANCELLED -> {
                fa = "پرداخت لغو شد";
                en = "Payment cancelled";
            }
            case PENDING -> {
                fa = "پرداخت در حال بررسی است";
                en = "Payment is being confirmed";
            }
            default -> {
                fa = "پرداخت ناموفق بود";
                en = "Payment failed";
            }
        }
        String link = HtmlUtils.htmlEscape(deepLink);
        return "<!doctype html><html lang=\"fa\" dir=\"rtl\"><head><meta charset=\"utf-8\">"
                + "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
                + "<meta http-equiv=\"refresh\" content=\"1;url=" + link + "\"><title>ورق</title>"
                + "<style>body{font-family:system-ui,sans-serif;background:#f7f7f7;color:#111;display:flex;"
                + "min-height:100vh;align-items:center;justify-content:center;margin:0}"
                + ".c{background:#fff;border-radius:16px;padding:32px;max-width:340px;text-align:center}"
                + "a{display:inline-block;margin-top:16px;background:#2b2b2b;color:#fff;border-radius:12px;"
                + "padding:12px 24px;text-decoration:none}</style></head><body><div class=\"c\"><h2>" + fa + "</h2>"
                + "<p dir=\"ltr\">" + en + "</p><a href=\"" + link + "\">بازگشت به ورق · Back to Varagh</a></div></body></html>";
    }

    // ---------------------------------------------------------------- sandbox gateway (dev/test only)

    /** Hidden helper controller section; routes exist only when the sandbox provider is enabled. */
    @Hidden
    @RestController
    @RequestMapping("/v1/payments/sandbox")
    public static class SandboxGateway {
        private final SandboxPaymentProvider sandbox;

        public SandboxGateway(SandboxPaymentProvider sandbox) {
            this.sandbox = sandbox;
        }

        @GetMapping(value = "/pay/{reference}", produces = MediaType.TEXT_HTML_VALUE)
        public ResponseEntity<String> page(@PathVariable String reference) {
            requireEnabled();
            SandboxPaymentProvider.Session s = sandbox.session(reference)
                    .orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
            String ref = HtmlUtils.htmlEscape(s.reference());
            String html = "<!doctype html><html><head><meta charset=\"utf-8\"><title>Sandbox gateway</title></head><body>"
                    + "<h2>Sandbox payment (not real money)</h2><p>Amount: " + s.amount() + " " + HtmlUtils.htmlEscape(s.currency())
                    + "</p><form method=\"post\" action=\"/v1/payments/sandbox/pay/" + ref + "/complete\">"
                    + "<button name=\"result\" value=\"pay\">Pay</button> "
                    + "<button name=\"result\" value=\"cancel\">Cancel</button></form></body></html>";
            return ResponseEntity.ok().cacheControl(CacheControl.noStore()).contentType(MediaType.TEXT_HTML).body(html);
        }

        @PostMapping("/pay/{reference}/complete")
        public ResponseEntity<Void> complete(@PathVariable String reference, @RequestParam String result) {
            requireEnabled();
            String redirect = sandbox.complete(reference, "pay".equals(result))
                    .orElseThrow(() -> ApiException.notFound("NOT_FOUND", "Not found"));
            return ResponseEntity.status(HttpStatus.SEE_OTHER).header(HttpHeaders.LOCATION, redirect).build();
        }

        private void requireEnabled() {
            if (!sandbox.isEnabled()) {
                throw ApiException.notFound("NOT_FOUND", "Not found");
            }
        }
    }
}
