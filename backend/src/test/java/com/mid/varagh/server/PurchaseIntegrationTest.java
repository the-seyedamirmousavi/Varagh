package com.mid.varagh.server;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.commerce.payment.SandboxPaymentProvider;
import org.junit.jupiter.api.Test;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.http.MediaType;

import java.nio.charset.StandardCharsets;
import java.util.List;
import java.util.concurrent.Callable;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;

import static org.assertj.core.api.Assertions.assertThat;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.delete;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

/** Acceptance 3 to 7 and the refund / dispute policy. */
class PurchaseIntegrationTest extends IntegrationTest {

    @Autowired
    SandboxPaymentProvider sandbox;

    private long count(String sql, Object... args) {
        return jdbc.queryForObject(sql, Long.class, args);
    }

    @Test
    void orderUsesTheServerSidePriceAndIgnoresClientSuppliedFields() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        JsonNode book = publishedBook(admin, unique("Price"), 75_000, samplePdf(1024), 0);
        String bookId = book.get("id").asText();

        // The client tries to set its own price, status and owner: all ignored.
        JsonNode order = read(mvc.perform(authed(post("/v1/orders"), reader).contentType(MediaType.APPLICATION_JSON)
                        .content("{\"bookId\":\"" + bookId + "\",\"amount\":1,\"price\":1,\"status\":\"PAID\",\"userId\":\""
                                + admin.userId() + "\"}"))
                .andExpect(status().isCreated()).andReturn());
        assertThat(order.get("price").get("amount").asLong()).isEqualTo(75_000);
        assertThat(order.get("status").asText()).isEqualTo("PENDING");
        assertThat(order.get("granted").asBoolean()).isFalse();
        assertThat(count("select count(*) from orders where id = ?::uuid and user_id = ?", order.get("id").asText(),
                reader.userId())).isEqualTo(1);

        // Repeating the request returns the same open order instead of creating another.
        JsonNode again = createOrder(reader, bookId);
        assertThat(again.get("id").asText()).isEqualTo(order.get("id").asText());

        // After the admin changes the price, the stale order is replaced by one at the new price.
        mvc.perform(authed(org.springframework.test.web.servlet.request.MockMvcRequestBuilders.put("/v1/admin/books/" + bookId), admin)
                .contentType(MediaType.APPLICATION_JSON)
                .content("{\"title\":\"" + book.get("title").asText() + "\",\"priceAmount\":99000}")).andExpect(status().isOk());
        JsonNode repriced = createOrder(reader, bookId);
        assertThat(repriced.get("id").asText()).isNotEqualTo(order.get("id").asText());
        assertThat(repriced.get("price").get("amount").asLong()).isEqualTo(99_000);
        assertThat(orderStatus(reader, order.get("id").asText())).isEqualTo("CANCELLED");
    }

    @Test
    void aForgedPaymentSuccessCannotGrantAccess() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Forge"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = startPayment(reader, orderId);

        // 1. The browser callback claims success, but the user never paid at the gateway.
        mvc.perform(get("/v1/payments/callback/sandbox").param("ref", reference).param("status", "ok"))
                .andExpect(status().isOk());
        assertThat(orderStatus(reader, orderId)).isEqualTo("PENDING");
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isForbidden());

        // 2. Unknown references and made-up statuses change nothing.
        mvc.perform(get("/v1/payments/callback/sandbox").param("ref", "SBX-does-not-exist").param("status", "ok"))
                .andExpect(status().isOk());
        mvc.perform(get("/v1/payments/callback/sandbox").param("status", "OK")).andExpect(status().isOk());

        // 3. There is simply no endpoint through which the app can declare an order paid.
        mvc.perform(authed(post("/v1/orders/" + orderId + "/paid"), reader)).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/orders/" + orderId + "/confirm"), reader)).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/orders/" + orderId), reader)).andExpect(status().isMethodNotAllowed());

        // 4. A webhook without the gateway's signature is rejected.
        String forged = "{\"eventId\":\"e1\",\"reference\":\"" + reference + "\",\"type\":\"REFUNDED\"}";
        mvc.perform(post("/v1/payments/webhooks/sandbox").contentType(MediaType.APPLICATION_JSON).content(forged)
                .header("X-Sandbox-Signature", "deadbeef")).andExpect(status().isUnauthorized());

        assertThat(orderStatus(reader, orderId)).isEqualTo("PENDING");
        assertThat(count("select count(*) from entitlements where user_id = ?", reader.userId())).isZero();
    }

    @Test
    void aVerifiedPaymentGrantsTheEntitlementAndTheContent() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        JsonNode book = publishedBook(admin, unique("Paid"), 40_000, samplePdf(3000), 2);
        String bookId = book.get("id").asText();

        String orderId = buyThroughSandbox(reader, bookId);

        JsonNode order = read(mvc.perform(authed(get("/v1/orders/" + orderId), reader)).andReturn());
        assertThat(order.get("status").asText()).isEqualTo("PAID");
        assertThat(order.get("granted").asBoolean()).isTrue();
        assertThat(order.get("payment").get("status").asText()).isEqualTo("SUCCEEDED");

        JsonNode purchases = read(mvc.perform(authed(get("/v1/me/purchases"), reader)).andExpect(status().isOk()).andReturn());
        assertThat(purchases.get("items")).hasSize(1);
        assertThat(purchases.get("items").get(0).get("book").get("id").asText()).isEqualTo(bookId);
        assertThat(purchases.get("items").get(0).get("pdfSizeBytes").asLong()).isEqualTo(3000);
        assertThat(purchases.get("items").get(0).get("book").get("hasAudiobook").asBoolean()).isTrue();

        JsonNode access = read(mvc.perform(authed(get("/v1/books/" + bookId + "/access"), reader)).andReturn());
        assertThat(access.get("owned").asBoolean()).isTrue();
        assertThat(access.get("canPurchase").asBoolean()).isFalse();
        assertThat(access.get("pdf").get("sha256").asText()).hasSize(64);
        assertThat(access.get("audio").get("trackCount").asInt()).isEqualTo(2);

        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isOk());
        // They can't buy it twice.
        mvc.perform(authed(post("/v1/orders"), reader).contentType(MediaType.APPLICATION_JSON)
                .content("{\"bookId\":\"" + bookId + "\"}")).andExpect(status().isConflict())
                .andExpect(jsonPath("$.code").value("ALREADY_OWNED"));
        // The audit trail recorded who did what.
        JsonNode audit = read(mvc.perform(authed(get("/v1/admin/audit").param("entityType", "Order").param("entityId", orderId), admin))
                .andExpect(status().isOk()).andReturn());
        List<String> actions = audit.findValuesAsText("action");
        assertThat(actions).contains("ORDER_CREATED", "ORDER_PAID");
    }

    @Test
    void duplicateCallbacksNeverCreateDuplicatePurchases() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Dup"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = startPayment(reader, orderId);
        String callback = payAtGateway(reference);

        for (int i = 0; i < 4; i++) { // the gateway or the browser retries the callback
            mvc.perform(get(callback)).andExpect(status().isOk());
        }
        assertThat(orderStatus(reader, orderId)).isEqualTo("PAID");
        assertThat(count("select count(*) from entitlements where user_id = ? and book_id = ?::uuid", reader.userId(), bookId))
                .isEqualTo(1);
        assertThat(count("select count(*) from payment_transactions where order_id = ?::uuid and status = 'SUCCEEDED'", orderId))
                .isEqualTo(1);
        assertThat(count("select count(*) from audit_log where action = 'ORDER_PAID' and entity_id = ?", orderId)).isEqualTo(1);
    }

    @Test
    void concurrentCallbacksSettleExactlyOnce() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Race"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String callback = payAtGateway(startPayment(reader, orderId));

        ExecutorService pool = Executors.newFixedThreadPool(8);
        try {
            List<Callable<Integer>> tasks = java.util.stream.IntStream.range(0, 8)
                    .<Callable<Integer>>mapToObj(i -> () -> mvc.perform(get(callback)).andReturn().getResponse().getStatus())
                    .toList();
            for (Future<Integer> f : pool.invokeAll(tasks)) {
                assertThat(f.get()).isEqualTo(200);
            }
        } finally {
            pool.shutdownNow();
        }
        assertThat(count("select count(*) from entitlements where user_id = ? and book_id = ?::uuid", reader.userId(), bookId))
                .isEqualTo(1);
        assertThat(count("select count(*) from payment_transactions where order_id = ?::uuid and status = 'SUCCEEDED'", orderId))
                .isEqualTo(1);
        assertThat(orderStatus(reader, orderId)).isEqualTo("PAID");
    }

    @Test
    void usersCannotSeeOrActOnEachOthersOrdersOrContent() throws Exception {
        Session admin = registerAdmin();
        Session alice = register();
        Session mallory = register();
        String bookId = publishedBook(admin, unique("Idor"), 40_000, samplePdf(1024), 1).get("id").asText();
        String aliceOrder = buyThroughSandbox(alice, bookId);

        // Mallory cannot read Alice's order, pay it, cancel it or see it in a list.
        mvc.perform(authed(get("/v1/orders/" + aliceOrder), mallory)).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/orders/" + aliceOrder + "/payments"), mallory).contentType(MediaType.APPLICATION_JSON)
                .content("{}")).andExpect(status().isNotFound());
        mvc.perform(authed(post("/v1/orders/" + aliceOrder + "/cancel"), mallory)).andExpect(status().isNotFound());
        JsonNode malloryOrders = read(mvc.perform(authed(get("/v1/me/orders"), mallory)).andReturn());
        assertThat(malloryOrders.get("items")).isEmpty();
        assertThat(read(mvc.perform(authed(get("/v1/me/purchases"), mallory)).andReturn()).get("items")).isEmpty();

        // Nor can she read or hear what Alice bought.
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), mallory)).andExpect(status().isForbidden())
                .andExpect(jsonPath("$.code").value("NOT_ENTITLED"));
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), mallory)).andExpect(status().isForbidden());
        // Anonymous callers get a 401, not a hint.
        mvc.perform(get("/v1/books/" + bookId + "/content")).andExpect(status().isUnauthorized());
        // A user id in the query string or a header changes nothing: the token decides.
        mvc.perform(authed(get("/v1/me/purchases").param("userId", alice.userId().toString())
                .header("X-User-Id", alice.userId().toString()), mallory)).andExpect(status().isOk())
                .andExpect(jsonPath("$.items").isEmpty());
        // Alice's entitlement is untouched.
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), alice)).andExpect(status().isOk());
    }

    @Test
    void idempotencyKeyMakesOrderCreationRepeatable() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookA = publishedBook(admin, unique("IdemA"), 1000, samplePdf(512), 0).get("id").asText();
        String bookB = publishedBook(admin, unique("IdemB"), 1000, samplePdf(512), 0).get("id").asText();
        String body = "{\"bookId\":\"" + bookA + "\"}";
        String first = read(mvc.perform(authed(post("/v1/orders"), reader).header("Idempotency-Key", "k-1")
                .contentType(MediaType.APPLICATION_JSON).content(body)).andExpect(status().isCreated()).andReturn()).get("id").asText();
        String second = read(mvc.perform(authed(post("/v1/orders"), reader).header("Idempotency-Key", "k-1")
                .contentType(MediaType.APPLICATION_JSON).content(body)).andReturn()).get("id").asText();
        assertThat(second).isEqualTo(first);
        mvc.perform(authed(post("/v1/orders"), reader).header("Idempotency-Key", "k-1")
                .contentType(MediaType.APPLICATION_JSON).content("{\"bookId\":\"" + bookB + "\"}"))
                .andExpect(status().isConflict()).andExpect(jsonPath("$.code").value("IDEMPOTENCY_KEY_REUSED"));
    }

    @Test
    void cancelledAndAbandonedPaymentsGrantNothingAndCanBeRetried() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Cancel"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = startPayment(reader, orderId);

        // Opening the payment again reuses the same gateway session.
        assertThat(startPayment(reader, orderId)).isEqualTo(reference);

        // The user presses Cancel on the gateway page.
        String location = mvc.perform(post("/v1/payments/sandbox/pay/" + reference + "/complete").param("result", "cancel"))
                .andExpect(status().isSeeOther()).andReturn().getResponse().getHeader("Location");
        String html = mvc.perform(get(java.net.URI.create(location).getPath() + "?" + java.net.URI.create(location).getRawQuery()))
                .andExpect(status().isOk()).andReturn().getResponse().getContentAsString(StandardCharsets.UTF_8);
        assertThat(html).contains("varagh://payment/result?status=cancelled");
        assertThat(orderStatus(reader, orderId)).isEqualTo("PENDING");
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isForbidden());

        // They can try again on the same order and succeed.
        payOrder(reader, orderId);
        assertThat(orderStatus(reader, orderId)).isEqualTo("PAID");

        // A paid order cannot be cancelled afterwards.
        mvc.perform(authed(post("/v1/orders/" + orderId + "/cancel"), reader)).andExpect(status().isConflict());
    }

    @Test
    void aLostCallbackIsRecoveredByReconciliation() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Lost"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = startPayment(reader, orderId);
        payAtGateway(reference); // the user paid, but the browser never returned to our callback
        assertThat(orderStatus(reader, orderId)).isEqualTo("PENDING");

        jdbc.update("update payment_transactions set created_at = created_at - interval '10 minutes' where order_id = ?::uuid", orderId);
        reconciler.reconcileOnce();

        assertThat(orderStatus(reader, orderId)).isEqualTo("PAID");
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
    }

    @Autowired
    com.mid.varagh.server.commerce.payment.PaymentService reconciler;

    @Test
    void signedRefundWebhookRevokesAccessAndIsIdempotent() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Refund"), 40_000, samplePdf(1024), 1).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = payOrder(reader, orderId);
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());

        byte[] event = ("{\"eventId\":\"evt-1\",\"reference\":\"" + reference + "\",\"type\":\"REFUNDED\"}")
                .getBytes(StandardCharsets.UTF_8);
        for (int i = 0; i < 2; i++) { // delivered twice
            mvc.perform(post("/v1/payments/webhooks/sandbox").contentType(MediaType.APPLICATION_JSON).content(event)
                    .header("X-Sandbox-Signature", sandbox.sign(event))).andExpect(status().isNoContent());
        }
        assertThat(orderStatus(reader, orderId)).isEqualTo("REFUNDED");
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isForbidden());
        mvc.perform(authed(get("/v1/books/" + bookId + "/audio"), reader)).andExpect(status().isForbidden());
        assertThat(read(mvc.perform(authed(get("/v1/me/purchases"), reader)).andReturn()).get("items")).isEmpty();
        assertThat(count("select count(*) from audit_log where action = 'ORDER_REFUNDED' and entity_id = ?", orderId)).isEqualTo(1);

        // Buying again re-activates the same entitlement row.
        buyThroughSandbox(reader, bookId);
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
        assertThat(count("select count(*) from entitlements where user_id = ? and book_id = ?::uuid", reader.userId(), bookId))
                .isEqualTo(1);
    }

    @Test
    void disputesRevokeAccessAndAdminCanRefundAndGrant() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Disp"), 40_000, samplePdf(1024), 0).get("id").asText();
        String orderId = createOrder(reader, bookId).get("id").asText();
        String reference = payOrder(reader, orderId);

        byte[] dispute = ("{\"eventId\":\"evt-9\",\"reference\":\"" + reference + "\",\"type\":\"DISPUTED\"}")
                .getBytes(StandardCharsets.UTF_8);
        mvc.perform(post("/v1/payments/webhooks/sandbox").contentType(MediaType.APPLICATION_JSON).content(dispute)
                .header("X-Sandbox-Signature", sandbox.sign(dispute))).andExpect(status().isNoContent());
        assertThat(orderStatus(reader, orderId)).isEqualTo("DISPUTED");
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isForbidden());

        // Ordinary users cannot refund; the admin can, and the order ends REFUNDED.
        mvc.perform(authed(post("/v1/admin/orders/" + orderId + "/refund"), reader)).andExpect(status().isForbidden());
        mvc.perform(authed(post("/v1/admin/orders/" + orderId + "/refund"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"reason\":\"charge-back lost\"}")).andExpect(status().isNoContent());
        assertThat(orderStatus(reader, orderId)).isEqualTo("REFUNDED");

        // An admin can grant access manually (support case) and revoke it again.
        mvc.perform(authed(post("/v1/admin/entitlements"), admin).contentType(MediaType.APPLICATION_JSON)
                .content("{\"email\":\"" + reader.email() + "\",\"bookId\":\"" + bookId + "\"}")).andExpect(status().isNoContent());
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
        mvc.perform(authed(delete("/v1/admin/users/" + reader.userId() + "/entitlements/" + bookId), admin))
                .andExpect(status().isNoContent());
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isForbidden());
    }

    @Test
    void freeBooksAreGrantedWithoutAGateway() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Free"), 0, samplePdf(1024), 0).get("id").asText();
        JsonNode order = createOrder(reader, bookId);
        assertThat(order.get("status").asText()).isEqualTo("PAID");
        assertThat(order.get("granted").asBoolean()).isTrue();
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
        assertThat(count("select count(*) from entitlements where user_id = ? and source = 'FREE'", reader.userId())).isEqualTo(1);
    }

    @Test
    void booksWithPurchasesCannotBeDeletedButCanBeArchivedAndStayAccessible() throws Exception {
        Session admin = registerAdmin();
        Session reader = register();
        String bookId = publishedBook(admin, unique("Keep"), 40_000, samplePdf(1024), 0).get("id").asText();
        buyThroughSandbox(reader, bookId);
        mvc.perform(authed(delete("/v1/admin/books/" + bookId), admin)).andExpect(status().isConflict())
                .andExpect(jsonPath("$.code").value("BOOK_HAS_PURCHASES"));
        mvc.perform(authed(post("/v1/admin/books/" + bookId + "/archive"), admin)).andExpect(status().isOk());
        mvc.perform(get("/v1/books/" + bookId)).andExpect(status().isNotFound());
        // The buyer keeps what they bought even though the book left the store.
        mvc.perform(authed(get("/v1/books/" + bookId + "/content"), reader)).andExpect(status().isOk());
    }
}
