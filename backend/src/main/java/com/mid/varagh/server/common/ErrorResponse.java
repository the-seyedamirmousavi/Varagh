package com.mid.varagh.server.common;

import com.fasterxml.jackson.annotation.JsonInclude;

import java.util.List;

/** The error body of docs/api-contract.yaml: a human-readable message and a stable code. */
@JsonInclude(JsonInclude.Include.NON_NULL)
public record ErrorResponse(String message, String code, List<FieldIssue> fields) {

    public record FieldIssue(String field, String message) {
    }

    public static ErrorResponse of(String code, String message) {
        return new ErrorResponse(message, code, null);
    }
}
