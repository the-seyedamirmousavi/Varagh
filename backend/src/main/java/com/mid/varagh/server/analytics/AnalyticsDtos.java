package com.mid.varagh.server.analytics;

import jakarta.validation.Valid;
import jakarta.validation.constraints.NotEmpty;
import jakarta.validation.constraints.NotNull;
import jakarta.validation.constraints.Pattern;
import jakarta.validation.constraints.Size;

import java.util.List;
import java.util.Map;
import java.util.UUID;

public final class AnalyticsDtos {
    private AnalyticsDtos() {
    }

    /**
     * One thing the reader did. [eventId] makes retries harmless, [openIndex] is the app's own count of
     * launches (1 = first ever), [clientTime] is epoch milliseconds on the phone.
     */
    public record EventDto(
            @NotNull UUID eventId,
            @NotNull @Pattern(regexp = "^[a-z0-9_.]{2,48}$", message = "lower-case letters, digits, _ and .") String name,
            @Size(max = 48) String screen,
            Integer openIndex,
            @NotNull Long clientTime,
            Map<String, Object> props) {
    }

    public record BatchRequest(
            @NotNull UUID installId,
            UUID sessionId,
            @Size(max = 32) String appVersion,
            @Size(max = 16) String platform,
            @Size(max = 32) String osVersion,
            @Size(max = 64) String deviceModel,
            @Size(max = 16) String locale,
            @NotEmpty @Size(max = 100) List<@Valid EventDto> events) {
    }

    public record BatchResult(int accepted, int duplicates) {
    }

    // ---- admin views ----

    public record Row(String name, String detail, long count, long installs) {
    }

    public record DayRow(String day, long activeInstalls, long opens, long newInstalls) {
    }

    public record Bucket(String label, long installs) {
    }

    public record Summary(
            int days,
            long installsTotal,
            long installsNew,
            long active1d,
            long active7d,
            long active30d,
            long opensTotal,
            double opensPerInstall,
            long returningInstalls,
            List<Bucket> openCountBuckets,
            long newInstallsInRange,
            List<Row> firstSessionActions,
            List<Row> topEvents,
            List<Row> topScreens,
            List<Row> topSearches,
            List<Row> topBooks,
            List<Row> topGenres,
            List<DayRow> daily) {
    }

    public record InstallView(String installId, long firstSeenAt, long lastSeenAt, int openCount, long eventCount,
                              String platform, String osVersion, String appVersion, String deviceModel, String locale,
                              String userId) {
    }

    public record EventView(long id, String installId, String sessionId, String userId, String name, String screen,
                            Integer openIndex, long clientTime, long receivedAt, Object props) {
    }
}
