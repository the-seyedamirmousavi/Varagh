package com.mid.varagh.server.unit;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.commerce.payment.PaymentProvider;
import com.mid.varagh.server.commerce.payment.PaymentProvider.Outcome;
import com.mid.varagh.server.commerce.payment.PaymentProvider.Verification;
import com.mid.varagh.server.commerce.payment.PaymentProvider.VerifyRequest;
import com.mid.varagh.server.commerce.payment.SandboxPaymentProvider;
import com.mid.varagh.server.commerce.payment.ZarinpalPaymentProvider;
import com.mid.varagh.server.config.PublicUrls;
import com.mid.varagh.server.config.VaraghProperties;
import org.junit.jupiter.api.Test;
import org.springframework.boot.context.properties.bind.Binder;
import org.springframework.boot.context.properties.source.MapConfigurationPropertySource;
import org.springframework.http.HttpMethod;
import org.springframework.http.MediaType;
import org.springframework.test.web.client.MockRestServiceServer;
import org.springframework.web.client.RestClient;

import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.UUID;

import static org.assertj.core.api.Assertions.assertThat;
import static org.assertj.core.api.Assertions.assertThatThrownBy;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.content;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.jsonPath;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.method;
import static org.springframework.test.web.client.match.MockRestRequestMatchers.requestTo;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withServerError;
import static org.springframework.test.web.client.response.MockRestResponseCreators.withSuccess;

class PaymentProvidersTest {

    private static VaraghProperties props(Map<String, String> m) {
        return new Binder(new MapConfigurationPropertySource(m)).bind("varagh", VaraghProperties.class).get();
    }

    // ---------------------------------------------------------------- Zarinpal

    private static final Map<String, String> ZARINPAL = Map.of(
            "varagh.public-base-url", "https://api.example.com",
            "varagh.payment.zarinpal.enabled", "true",
            "varagh.payment.zarinpal.merchant-id", "00000000-1111-2222-3333-444444444444",
            "varagh.payment.zarinpal.currency", "IRR");

    private record Fixture(ZarinpalPaymentProvider provider, MockRestServiceServer server) {
    }

    private Fixture zarinpal() {
        RestClient.Builder builder = RestClient.builder();
        MockRestServiceServer server = MockRestServiceServer.bindTo(builder).build();
        return new Fixture(new ZarinpalPaymentProvider(props(ZARINPAL), builder), server);
    }

    @Test
    void zarinpalStartsAPaymentWithTheServerSideAmount() throws Exception {
        Fixture f = zarinpal();
        f.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/request.json"))
                .andExpect(method(HttpMethod.POST))
                .andExpect(content().contentTypeCompatibleWith(MediaType.APPLICATION_JSON))
                .andExpect(jsonPath("$.merchant_id").value("00000000-1111-2222-3333-444444444444"))
                .andExpect(jsonPath("$.amount").value(75000))
                .andExpect(jsonPath("$.currency").value("IRR"))
                .andExpect(jsonPath("$.callback_url").value("https://api.example.com/v1/payments/callback/zarinpal"))
                .andRespond(withSuccess("{\"data\":{\"code\":100,\"message\":\"Success\",\"authority\":\"A00000000000000000000000000012345678\",\"fee\":10},\"errors\":[]}",
                        MediaType.APPLICATION_JSON));

        PaymentProvider.Initiated initiated = f.provider().initiate(new PaymentProvider.InitiateRequest(UUID.randomUUID(),
                UUID.randomUUID(), 75_000, "IRR", "کتاب", "https://api.example.com/v1/payments/callback/zarinpal"));
        assertThat(initiated.reference()).isEqualTo("A00000000000000000000000000012345678");
        assertThat(initiated.paymentUrl()).isEqualTo("https://payment.zarinpal.com/pg/StartPay/A00000000000000000000000000012345678");
        f.server().verify();
    }

    @Test
    void zarinpalRejectionsAndOutagesSurfaceAsProviderErrors() {
        Fixture rejected = zarinpal();
        rejected.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/request.json"))
                .andRespond(withSuccess("{\"data\":[],\"errors\":{\"code\":-9,\"message\":\"validation error\"}}", MediaType.APPLICATION_JSON));
        assertThatThrownBy(() -> rejected.provider().initiate(new PaymentProvider.InitiateRequest(UUID.randomUUID(),
                UUID.randomUUID(), 1, "IRR", "x", "https://cb"))).isInstanceOf(PaymentProvider.ProviderException.class);

        Fixture down = zarinpal();
        down.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/request.json")).andRespond(withServerError());
        assertThatThrownBy(() -> down.provider().initiate(new PaymentProvider.InitiateRequest(UUID.randomUUID(),
                UUID.randomUUID(), 1, "IRR", "x", "https://cb"))).isInstanceOf(PaymentProvider.ProviderException.class);
    }

    @Test
    void zarinpalVerifyIsTheOnlySourceOfTruthAndChecksTheExpectedAmount() {
        Fixture ok = zarinpal();
        ok.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json"))
                .andExpect(jsonPath("$.amount").value(75000))
                .andExpect(jsonPath("$.authority").value("A123"))
                .andRespond(withSuccess("{\"data\":{\"code\":100,\"message\":\"Verified\",\"card_pan\":\"502229******5995\",\"ref_id\":201},\"errors\":[]}", MediaType.APPLICATION_JSON));
        Verification v = ok.provider().verify(new VerifyRequest("A123", 75_000, "IRR"));
        assertThat(v.outcome()).isEqualTo(Outcome.SUCCEEDED);
        assertThat(v.providerPaymentId()).isEqualTo("201");
        assertThat(v.toString()).as("card data is never carried around").doesNotContain("5022");

        Fixture already = zarinpal(); // code 101: verified before, still a success (idempotent gateway)
        already.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json"))
                .andRespond(withSuccess("{\"data\":{\"code\":101,\"message\":\"Verified\",\"ref_id\":201},\"errors\":[]}", MediaType.APPLICATION_JSON));
        assertThat(already.provider().verify(new VerifyRequest("A123", 75_000, "IRR")).outcome()).isEqualTo(Outcome.SUCCEEDED);

        Fixture wrongAmount = zarinpal(); // the gateway refuses a mismatching amount (-50)
        wrongAmount.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json"))
                .andRespond(withSuccess("{\"data\":[],\"errors\":{\"code\":-50,\"message\":\"amount mismatch\"}}", MediaType.APPLICATION_JSON));
        Verification mismatch = wrongAmount.provider().verify(new VerifyRequest("A123", 1, "IRR"));
        assertThat(mismatch.outcome()).isEqualTo(Outcome.FAILED);
        assertThat(mismatch.providerPaymentId()).isNull();

        Fixture notPaid = zarinpal();
        notPaid.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json"))
                .andRespond(withSuccess("{\"data\":[],\"errors\":{\"code\":-51,\"message\":\"payment failed\"}}", MediaType.APPLICATION_JSON));
        assertThat(notPaid.provider().verify(new VerifyRequest("A123", 75_000, "IRR")).outcome()).isEqualTo(Outcome.FAILED);

        Fixture noRef = zarinpal();
        noRef.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json"))
                .andRespond(withSuccess("{\"data\":{\"code\":100},\"errors\":[]}", MediaType.APPLICATION_JSON));
        assertThat(noRef.provider().verify(new VerifyRequest("A123", 75_000, "IRR")).outcome()).isEqualTo(Outcome.FAILED);

        Fixture outage = zarinpal(); // no verdict: stays pending so reconciliation can retry
        outage.server().expect(requestTo("https://payment.zarinpal.com/pg/v4/payment/verify.json")).andRespond(withServerError());
        assertThat(outage.provider().verify(new VerifyRequest("A123", 75_000, "IRR")).outcome()).isEqualTo(Outcome.PENDING);
    }

    @Test
    void zarinpalCallbackParametersAreOnlyHints() {
        ZarinpalPaymentProvider provider = zarinpal().provider();
        assertThat(provider.extractReference(Map.of("Authority", "A1", "Status", "OK"))).contains("A1");
        assertThat(provider.extractReference(Map.of("authority", "A1"))).contains("A1");
        assertThat(provider.extractReference(Map.of("Status", "OK"))).isEmpty();
        assertThat(provider.isCancelled(Map.of("Status", "NOK"))).isTrue();
        assertThat(provider.isCancelled(Map.of("Status", "OK"))).isFalse();
        assertThat(provider.supportsCurrency("IRR")).isTrue();
        assertThat(provider.supportsCurrency("USD")).isFalse();
        assertThat(provider.isEnabled()).isTrue();
        assertThat(new ZarinpalPaymentProvider(props(Map.of("varagh.payment.zarinpal.enabled", "true")), RestClient.builder()).isEnabled())
                .as("enabled without a merchant id is still off").isFalse();
        assertThat(new ZarinpalPaymentProvider(props(Map.of("varagh.public-base-url", "https://x")), RestClient.builder()).isEnabled())
                .as("off by default").isFalse();
    }

    // ---------------------------------------------------------------- sandbox

    private SandboxPaymentProvider sandbox() {
        VaraghProperties p = props(Map.of("varagh.public-base-url", "http://localhost",
                "varagh.payment.sandbox.enabled", "true", "varagh.payment.sandbox.webhook-secret", "s3cret"));
        return new SandboxPaymentProvider(p, new PublicUrls(p), new ObjectMapper());
    }

    @Test
    void sandboxVerifiesAgainstItsOwnStateNotTheCallback() {
        SandboxPaymentProvider sandbox = sandbox();
        PaymentProvider.Initiated initiated = sandbox.initiate(new PaymentProvider.InitiateRequest(UUID.randomUUID(),
                UUID.randomUUID(), 5000, "IRR", "x", "http://localhost/cb"));
        VerifyRequest request = new VerifyRequest(initiated.reference(), 5000, "IRR");

        assertThat(sandbox.verify(request).outcome()).as("not paid yet").isEqualTo(Outcome.PENDING);
        assertThat(sandbox.verify(new VerifyRequest("SBX-unknown", 5000, "IRR")).outcome()).isEqualTo(Outcome.FAILED);

        sandbox.complete(initiated.reference(), true);
        assertThat(sandbox.verify(request).outcome()).isEqualTo(Outcome.SUCCEEDED);
        assertThat(sandbox.verify(new VerifyRequest(initiated.reference(), 4999, "IRR")).outcome()).as("amount mismatch").isEqualTo(Outcome.FAILED);
        assertThat(sandbox.verify(new VerifyRequest(initiated.reference(), 5000, "USD")).outcome()).as("currency mismatch").isEqualTo(Outcome.FAILED);

        PaymentProvider.Initiated cancelled = sandbox.initiate(new PaymentProvider.InitiateRequest(UUID.randomUUID(),
                UUID.randomUUID(), 5000, "IRR", "x", "http://localhost/cb"));
        sandbox.complete(cancelled.reference(), false);
        assertThat(sandbox.verify(new VerifyRequest(cancelled.reference(), 5000, "IRR")).outcome()).isEqualTo(Outcome.FAILED);
    }

    @Test
    void sandboxWebhooksNeedAValidSignature() {
        SandboxPaymentProvider sandbox = sandbox();
        byte[] body = "{\"eventId\":\"e1\",\"reference\":\"SBX-1\",\"type\":\"refunded\"}".getBytes(StandardCharsets.UTF_8);
        var event = sandbox.parseWebhook(Map.of("X-Sandbox-Signature", sandbox.sign(body)), body).orElseThrow();
        assertThat(event.type()).isEqualTo(PaymentProvider.EventType.REFUNDED);
        assertThat(event.reference()).isEqualTo("SBX-1");
        assertThatThrownBy(() -> sandbox.parseWebhook(Map.of("X-Sandbox-Signature", "00"), body))
                .isInstanceOf(PaymentProvider.InvalidWebhookException.class);
        assertThatThrownBy(() -> sandbox.parseWebhook(Map.of(), body)).isInstanceOf(PaymentProvider.InvalidWebhookException.class);
        byte[] tampered = "{\"eventId\":\"e1\",\"reference\":\"SBX-2\",\"type\":\"refunded\"}".getBytes(StandardCharsets.UTF_8);
        assertThatThrownBy(() -> sandbox.parseWebhook(Map.of("X-Sandbox-Signature", sandbox.sign(body)), tampered))
                .isInstanceOf(PaymentProvider.InvalidWebhookException.class);
    }
}
