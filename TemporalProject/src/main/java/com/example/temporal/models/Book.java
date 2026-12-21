package com.example.temporal.models;

import java.util.List;
import java.util.Map;

public record Book(
        String id,
        String title,
        String author,
        Map<String, String> titles,
        List<String> languages,
        int edition,
        int gutenbergId
) {
}