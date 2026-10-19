package com.mid.varagh.server.commerce;

import com.mid.varagh.server.catalog.CatalogDtos.PageResponse;
import com.mid.varagh.server.commerce.CommerceDtos.AccessInfo;
import com.mid.varagh.server.commerce.CommerceDtos.PurchasedBook;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.tags.Tag;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

import java.util.UUID;

@RestController
@RequestMapping("/v1")
@Tag(name = "purchases")
public class LibraryAccessController {
    private final LibraryAccessService service;

    public LibraryAccessController(LibraryAccessService service) {
        this.service = service;
    }

    @Operation(summary = "Books the reader owns (their server-side library of purchases)")
    @GetMapping("/me/purchases")
    public PageResponse<PurchasedBook> purchases(@RequestParam(defaultValue = "0") int page,
                                                 @RequestParam(defaultValue = "50") int size) {
        return service.purchases(CurrentUser.requireId(), page, size);
    }

    @Operation(summary = "Does the reader own this book, can they buy it, and which formats exist")
    @GetMapping("/books/{id}/access")
    public AccessInfo access(@PathVariable UUID id) {
        return service.access(CurrentUser.requireId(), id);
    }
}
