package com.example.temporal.models;

import java.util.List;

public record TaskResponse(
        List<Task> tasks
) {
}