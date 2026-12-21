package com.example.temporal.models;

import com.fasterxml.jackson.databind.JsonNode;
import java.util.List;

public record Task(

        String id,
        String type,

        String commandId,
        String coverRevision,
        boolean customCommand,

        List<String> stages,
        int targetEdition,
        String expiresAt,

        String sourceLanguage,
        String targetLanguage,
        String originalLanguage,

        boolean stageSignatures,
        List<String> publishLanguages,

        JsonNode processDefinitions,
        JsonNode metadataContext,

        Book book

) {
}