package com.mid.varagh.server.commerce;

import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.commerce.CommerceDtos.CreateOrderRequest;
import com.mid.varagh.server.commerce.CommerceDtos.OrderView;
import com.mid.varagh.server.commerce.CommerceDtos.PayRequest;
import com.mid.varagh.server.commerce.CommerceDtos.PaymentInitiation;
import com.mid.varagh.server.commerce.payment.PaymentService;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.validation.Valid;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestHeader;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.ResponseStatus;
import org.springframework.web.bind.annotation.RestController;

import java.util.List;
import java.util.UUID;

/**
 * Purchase flow: create an order (server-side price) -> start a payment -> the user pays in the
 * browser -> poll the order. The order only becomes PAID through gateway verification on the server.
 */
@RestController
@RequestMapping("/v1")
@Tag(name = "orders")
public class OrderController {
    private final OrderService orders;
    private final PaymentService payments;

    public OrderController(OrderService orders, PaymentService payments) {
        this.orders = orders;
        this.payments = payments;
    }

    @Operation(summary = "Create an order for a book at the current server-side price",
            description = "Only the book id is read from the body. Send an Idempotency-Key header to make retries safe. "
                    + "Returns the existing open order if there is one. 409 ALREADY_OWNED if the reader owns the book.")
    @PostMapping("/orders")
    @ResponseStatus(HttpStatus.CREATED)
    public OrderView create(@Valid @RequestBody CreateOrderRequest request,
                            @RequestHeader(value = "Idempotency-Key", required = false) String idempotencyKey) {
        return orders.create(CurrentUser.requireId(), request.bookId(), idempotencyKey);
    }

    @Operation(summary = "Order status (poll this after the payment page closes)")
    @GetMapping("/orders/{id}")
    public OrderView get(@PathVariable UUID id) {
        return orders.get(CurrentUser.requireId(), id);
    }

    @Operation(summary = "Start a payment for an open order; open paymentUrl in a browser")
    @PostMapping("/orders/{id}/payments")
    public PaymentInitiation pay(@PathVariable UUID id, @RequestBody(required = false) @Valid PayRequest request) {
        return payments.initiate(CurrentUser.requireId(), id, request == null ? null : request.provider());
    }

    @Operation(summary = "Cancel an unpaid order")
    @PostMapping("/orders/{id}/cancel")
    public OrderView cancel(@PathVariable UUID id) {
        return orders.cancel(CurrentUser.requireId(), id);
    }

    @Operation(summary = "The reader's order history")
    @GetMapping("/me/orders")
    public PageResponse<OrderView> myOrders(@RequestParam(defaultValue = "0") int page,
                                            @RequestParam(defaultValue = "20") int size) {
        return orders.list(CurrentUser.requireId(), page, size);
    }

    @Operation(summary = "Payment methods currently enabled on this server")
    @GetMapping("/payments/providers")
    public List<String> providers() {
        return payments.enabledProviders();
    }
}
