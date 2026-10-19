package com.mid.varagh.server.analytics;

import com.mid.varagh.server.analytics.AnalyticsDtos.BatchRequest;
import com.mid.varagh.server.analytics.AnalyticsDtos.BatchResult;
import com.mid.varagh.server.analytics.AnalyticsDtos.EventView;
import com.mid.varagh.server.analytics.AnalyticsDtos.InstallView;
import com.mid.varagh.server.analytics.AnalyticsDtos.Summary;
import com.mid.varagh.server.analytics.AnalyticsService.EventFilter;
import com.mid.varagh.server.security.CurrentUser;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import jakarta.servlet.http.HttpServletResponse;
import jakarta.validation.Valid;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.DeleteMapping;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.ResponseStatus;
import org.springframework.web.bind.annotation.RestController;

import java.io.IOException;
import java.io.PrintWriter;
import java.nio.charset.StandardCharsets;
import java.time.Instant;
import java.util.List;
import java.util.UUID;

/**
 * The app reports what readers do (no sign-in needed: the first launch is exactly what is interesting)
 * and the admin analyses it. The reporting endpoints are public and rate limited; the install id is a
 * random value only the phone knows, which is also what authorises erasing its data.
 */
@RestController
@RequestMapping("/v1")
@Tag(name = "analytics")
public class AnalyticsController {
    private final AnalyticsService analytics;

    public AnalyticsController(AnalyticsService analytics) {
        this.analytics = analytics;
    }

    @Operation(summary = "Report a batch of usage events (up to 100). Safe to retry: events carry ids.")
    @SecurityRequirements
    @PostMapping("/analytics/events")
    public BatchResult ingest(@Valid @RequestBody BatchRequest request) {
        return analytics.ingest(request, CurrentUser.id().orElse(null));
    }

    @Operation(summary = "Erase everything stored about one installation")
    @SecurityRequirements
    @DeleteMapping("/analytics/installs/{installId}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    public void erase(@PathVariable UUID installId) {
        analytics.deleteInstall(installId);
    }

    // ---------------------------------------------------------------- admin

    @Operation(summary = "Admin: overview of usage: installs, how often the app is opened, first-launch behaviour, "
            + "top screens/searches/books, daily activity")
    @GetMapping("/admin/analytics/summary")
    public Summary summary(@RequestParam(defaultValue = "30") int days) {
        return analytics.summary(days);
    }

    @Operation(summary = "Admin: every installation with how many times it opened the app")
    @GetMapping("/admin/analytics/installs")
    public List<InstallView> installs(@RequestParam(defaultValue = "0") int page, @RequestParam(defaultValue = "50") int size) {
        return analytics.installs(page, size);
    }

    @Operation(summary = "Admin: the raw event log, newest first. Filter by install, event name, time range, first launch only.")
    @GetMapping("/admin/analytics/events")
    public List<EventView> events(@RequestParam(required = false) UUID installId, @RequestParam(required = false) String name,
                                  @RequestParam(required = false) Instant from, @RequestParam(required = false) Instant to,
                                  @RequestParam(defaultValue = "false") boolean firstLaunchOnly,
                                  @RequestParam(defaultValue = "0") int page, @RequestParam(defaultValue = "100") int size) {
        return analytics.events(new EventFilter(installId, name, from, to, firstLaunchOnly), page, size);
    }

    @Operation(summary = "Admin: the full log as CSV (for a spreadsheet or pandas). Same filters; at most 500000 rows.")
    @GetMapping("/admin/analytics/export.csv")
    public void export(HttpServletResponse response, @RequestParam(required = false) UUID installId,
                       @RequestParam(required = false) String name, @RequestParam(required = false) Instant from,
                       @RequestParam(required = false) Instant to, @RequestParam(defaultValue = "false") boolean firstLaunchOnly,
                       @RequestParam(defaultValue = "100000") int limit) throws IOException {
        response.setContentType("text/csv");
        response.setCharacterEncoding(StandardCharsets.UTF_8.name());
        response.setHeader("Content-Disposition", "attachment; filename=\"varagh-analytics.csv\"");
        PrintWriter out = response.getWriter();
        out.write('﻿'); // lets Excel read Persian text correctly
        out.print("id,time,install_id,session_id,user_id,open_index,install_open_count,name,screen,props,app_version,platform,os_version,device_model,locale\r\n");
        analytics.export(new EventFilter(installId, name, from, to, firstLaunchOnly), limit, rs -> {
            try {
                String[] cells = {
                        rs.getString("id"), AnalyticsService.ISO.format(rs.getTimestamp("client_time").toInstant()),
                        rs.getString("install_id"), rs.getString("session_id"), rs.getString("user_id"),
                        rs.getString("open_index"), rs.getString("install_open_count"), rs.getString("name"),
                        rs.getString("screen"), rs.getString("props"), rs.getString("app_version"), rs.getString("platform"),
                        rs.getString("os_version"), rs.getString("device_model"), rs.getString("locale")};
                for (int i = 0; i < cells.length; i++) {
                    if (i > 0) {
                        out.print(',');
                    }
                    out.print(csv(cells[i]));
                }
                out.print("\r\n");
            } catch (java.sql.SQLException e) {
                throw new IllegalStateException(e);
            }
        });
        out.flush();
    }

    /** Quotes a cell, and defuses spreadsheet formulas: book titles come from files readers chose. */
    static String csv(String value) {
        if (value == null) {
            return "";
        }
        String v = value;
        if (!v.isEmpty() && "=+-@\t\r".indexOf(v.charAt(0)) >= 0) {
            v = "'" + v;
        }
        return "\"" + v.replace("\"", "\"\"") + "\"";
    }
}
