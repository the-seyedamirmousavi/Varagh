package com.mid.varagh.server.analytics;

import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.mid.varagh.server.analytics.AnalyticsDtos.BatchRequest;
import com.mid.varagh.server.analytics.AnalyticsDtos.BatchResult;
import com.mid.varagh.server.analytics.AnalyticsDtos.Bucket;
import com.mid.varagh.server.analytics.AnalyticsDtos.DayRow;
import com.mid.varagh.server.analytics.AnalyticsDtos.EventDto;
import com.mid.varagh.server.analytics.AnalyticsDtos.EventView;
import com.mid.varagh.server.analytics.AnalyticsDtos.InstallView;
import com.mid.varagh.server.analytics.AnalyticsDtos.Row;
import com.mid.varagh.server.analytics.AnalyticsDtos.Summary;
import com.mid.varagh.server.common.ApiException;
import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.jdbc.core.RowCallbackHandler;
import org.springframework.scheduling.annotation.Scheduled;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

import java.sql.Timestamp;
import java.time.Clock;
import java.time.Duration;
import java.time.Instant;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.UUID;
import java.util.regex.Pattern;

/**
 * Usage analytics: what readers do in the app, so the product can follow real needs. The app sends
 * small batches of events tagged with an anonymous install id; this class stores them, keeps one row
 * per install (with how many times it was opened) and answers the admin's questions.
 *
 * The data is whatever the app chooses to report (screens, searches, titles of books added) and is
 * personal data under most laws: it is switchable ({@code varagh.analytics.enabled}), the app asks
 * for consent and can delete everything of one install ({@link #deleteInstall}), and old events are
 * purged after {@code retention-days}.
 */
@Service
public class AnalyticsService {
    private static final Logger log = LoggerFactory.getLogger(AnalyticsService.class);
    private static final Pattern PROP_KEY = Pattern.compile("^[a-z0-9_]{1,32}$");
    private static final int MAX_PROPS = 12;
    private static final int MAX_VALUE = 200;
    private static final Duration MAX_PAST = Duration.ofDays(30);
    private static final Duration MAX_FUTURE = Duration.ofMinutes(5);

    private final JdbcTemplate jdbc;
    private final ObjectMapper mapper;
    private final VaraghProperties.Analytics config;
    private final Clock clock;

    public AnalyticsService(JdbcTemplate jdbc, ObjectMapper mapper, VaraghProperties properties, Clock clock) {
        this.jdbc = jdbc;
        this.mapper = mapper;
        this.config = properties.analytics();
        this.clock = clock;
    }

    public boolean enabled() {
        return config.enabled();
    }

    // ------------------------------------------------------------------ ingestion

    @Transactional
    public BatchResult ingest(BatchRequest request, UUID userId) {
        if (!config.enabled()) {
            throw ApiException.notFound("ANALYTICS_DISABLED", "Analytics are switched off");
        }
        Instant now = Instant.now(clock);
        Timestamp nowTs = Timestamp.from(now);
        jdbc.update("insert into analytics_installs (install_id, first_seen_at, last_seen_at, open_count, platform, os_version, "
                        + "app_version, device_model, locale, user_id) values (?, ?, ?, 0, ?, ?, ?, ?, ?, ?) "
                        + "on conflict (install_id) do update set last_seen_at = excluded.last_seen_at, "
                        + "platform = coalesce(excluded.platform, analytics_installs.platform), "
                        + "os_version = coalesce(excluded.os_version, analytics_installs.os_version), "
                        + "app_version = coalesce(excluded.app_version, analytics_installs.app_version), "
                        + "device_model = coalesce(excluded.device_model, analytics_installs.device_model), "
                        + "locale = coalesce(excluded.locale, analytics_installs.locale), "
                        + "user_id = coalesce(excluded.user_id, analytics_installs.user_id)",
                request.installId(), nowTs, nowTs, clip(request.platform(), 16), clip(request.osVersion(), 32),
                clip(request.appVersion(), 32), clip(request.deviceModel(), 64), clip(request.locale(), 16), userId);

        int accepted = 0;
        int maxOpenIndex = 0;
        Instant earliest = now;
        for (EventDto e : request.events()) {
            Instant clientTime = clamp(Instant.ofEpochMilli(e.clientTime()), now);
            Integer openIndex = e.openIndex() == null || e.openIndex() < 1 || e.openIndex() > 1_000_000 ? null : e.openIndex();
            int inserted = jdbc.update("insert into analytics_events (event_id, install_id, session_id, user_id, name, screen, props, "
                            + "open_index, client_time, received_at) values (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?) "
                            + "on conflict (install_id, event_id) do nothing",
                    e.eventId(), request.installId(), request.sessionId(), userId, e.name(), clip(e.screen(), 48),
                    propsJson(e.props()), openIndex, Timestamp.from(clientTime), nowTs);
            if (inserted == 1) {
                accepted++;
                if (openIndex != null) {
                    maxOpenIndex = Math.max(maxOpenIndex, openIndex);
                }
                if (clientTime.isBefore(earliest)) {
                    earliest = clientTime;
                }
            }
        }
        jdbc.update("update analytics_installs set open_count = greatest(open_count, ?), "
                + "first_seen_at = least(first_seen_at, ?) where install_id = ?", maxOpenIndex, Timestamp.from(earliest), request.installId());
        return new BatchResult(accepted, request.events().size() - accepted);
    }

    /** Deletes everything stored about one install (the reader switched analytics off and asked for erasure). */
    @Transactional
    public void deleteInstall(UUID installId) {
        jdbc.update("delete from analytics_events where install_id = ?", installId);
        jdbc.update("delete from analytics_installs where install_id = ?", installId);
    }

    @Scheduled(cron = "0 30 3 * * *")
    @Transactional
    public void purge() {
        Timestamp cutoff = Timestamp.from(Instant.now(clock).minus(Duration.ofDays(Math.max(config.retentionDays(), 1))));
        int events = jdbc.update("delete from analytics_events where received_at < ?", cutoff);
        int installs = jdbc.update("delete from analytics_installs where last_seen_at < ?", cutoff);
        if (events > 0 || installs > 0) {
            log.info("Analytics retention removed {} events and {} installs", events, installs);
        }
    }

    private static Instant clamp(Instant t, Instant now) {
        if (t.isBefore(now.minus(MAX_PAST))) {
            return now.minus(MAX_PAST);
        }
        return t.isAfter(now.plus(MAX_FUTURE)) ? now : t;
    }

    private static String clip(String v, int max) {
        if (v == null) {
            return null;
        }
        String t = v.strip();
        return t.isEmpty() ? null : t.substring(0, Math.min(t.length(), max));
    }

    /** Only flat scalar values under tidy keys are kept; anything else is dropped rather than rejected. */
    private String propsJson(Map<String, Object> props) {
        if (props == null || props.isEmpty()) {
            return null;
        }
        Map<String, Object> clean = new LinkedHashMap<>();
        for (Map.Entry<String, Object> p : props.entrySet()) {
            if (clean.size() >= MAX_PROPS) {
                break;
            }
            Object value = p.getValue();
            if (p.getKey() == null || !PROP_KEY.matcher(p.getKey()).matches() || value == null) {
                continue;
            }
            if (value instanceof String s) {
                clean.put(p.getKey(), s.substring(0, Math.min(s.length(), MAX_VALUE)));
            } else if (value instanceof Number || value instanceof Boolean) {
                clean.put(p.getKey(), value);
            }
        }
        if (clean.isEmpty()) {
            return null;
        }
        try {
            return mapper.writeValueAsString(clean);
        } catch (JsonProcessingException e) {
            return null;
        }
    }

    // ------------------------------------------------------------------ admin queries

    @Transactional(readOnly = true)
    public Summary summary(int days) {
        int range = Math.min(Math.max(days, 1), 365);
        Timestamp since = Timestamp.from(Instant.now(clock).minus(Duration.ofDays(range)));
        Instant now = Instant.now(clock);

        long installs = count("select count(*) from analytics_installs");
        long fresh = count("select count(*) from analytics_installs where first_seen_at >= ?", since);
        long opens = count("select coalesce(sum(open_count), 0) from analytics_installs");
        long returning = count("select count(*) from analytics_installs where open_count >= 2");

        List<Bucket> buckets = jdbc.query("select case when open_count <= 1 then '1' when open_count <= 3 then '2-3' "
                        + "when open_count <= 10 then '4-10' when open_count <= 30 then '11-30' else '31+' end as label, count(*) as n, "
                        + "min(open_count) as lo from analytics_installs group by 1 order by lo",
                (rs, i) -> new Bucket(rs.getString("label"), rs.getLong("n")));

        // What brand-new readers did during their very first launch.
        List<Row> firstSession = jdbc.query("select e.name, count(*) as n, count(distinct e.install_id) as u from analytics_events e "
                        + "join analytics_installs i on i.install_id = e.install_id where e.open_index = 1 and i.first_seen_at >= ? "
                        + "group by e.name order by u desc, n desc limit 40", rows(), since);

        List<Row> topEvents = jdbc.query("select name, count(*) as n, count(distinct install_id) as u from analytics_events "
                + "where received_at >= ? group by name order by n desc limit 50", rows(), since);
        List<Row> topScreens = jdbc.query("select screen as name, count(*) as n, count(distinct install_id) as u from analytics_events "
                + "where received_at >= ? and screen is not null group by screen order by n desc limit 30", rows(), since);
        List<Row> topSearches = jdbc.query("select 'store_search' as name, lower(props->>'query') as detail, count(*) as n, "
                + "count(distinct install_id) as u from analytics_events where received_at >= ? and name = 'store_search' "
                + "and props->>'query' is not null group by 2 order by n desc limit 50", rowsWithDetail(), since);
        List<Row> topBooks = jdbc.query("select name, props->>'title' as detail, count(*) as n, count(distinct install_id) as u "
                + "from analytics_events where received_at >= ? and name in ('book_added', 'book_opened', 'store_download') "
                + "and props->>'title' is not null group by name, 2 order by n desc limit 60", rowsWithDetail(), since);
        List<Row> topGenres = jdbc.query("select name, props->>'genre' as detail, count(*) as n, count(distinct install_id) as u "
                + "from analytics_events where received_at >= ? and props->>'genre' is not null "
                + "group by name, 2 order by n desc limit 30", rowsWithDetail(), since);

        List<DayRow> daily = jdbc.query("select to_char(d.day, 'YYYY-MM-DD') as day, "
                        + "(select count(distinct e.install_id) from analytics_events e where e.received_at >= d.day and e.received_at < d.day + interval '1 day') as active, "
                        + "(select count(*) from analytics_events e where e.name = 'app_open' and e.received_at >= d.day and e.received_at < d.day + interval '1 day') as opens, "
                        + "(select count(*) from analytics_installs i where i.first_seen_at >= d.day and i.first_seen_at < d.day + interval '1 day') as fresh "
                        + "from generate_series(date_trunc('day', ?::timestamptz), date_trunc('day', ?::timestamptz), interval '1 day') as d(day) order by d.day",
                (rs, i) -> new DayRow(rs.getString("day"), rs.getLong("active"), rs.getLong("opens"), rs.getLong("fresh")),
                since, Timestamp.from(now));

        return new Summary(range, installs, fresh,
                count("select count(*) from analytics_installs where last_seen_at >= ?", Timestamp.from(now.minus(Duration.ofDays(1)))),
                count("select count(*) from analytics_installs where last_seen_at >= ?", Timestamp.from(now.minus(Duration.ofDays(7)))),
                count("select count(*) from analytics_installs where last_seen_at >= ?", Timestamp.from(now.minus(Duration.ofDays(30)))),
                opens, installs == 0 ? 0 : Math.round(opens * 100.0 / installs) / 100.0, returning, buckets, fresh,
                firstSession, topEvents, topScreens, topSearches, topBooks, topGenres, daily);
    }

    @Transactional(readOnly = true)
    public List<InstallView> installs(int page, int size) {
        int limit = Math.min(Math.max(size, 1), 200);
        return jdbc.query("select i.*, (select count(*) from analytics_events e where e.install_id = i.install_id) as events "
                        + "from analytics_installs i order by i.last_seen_at desc limit ? offset ?",
                (rs, n) -> new InstallView(rs.getString("install_id"), rs.getTimestamp("first_seen_at").getTime(),
                        rs.getTimestamp("last_seen_at").getTime(), rs.getInt("open_count"), rs.getLong("events"),
                        rs.getString("platform"), rs.getString("os_version"), rs.getString("app_version"),
                        rs.getString("device_model"), rs.getString("locale"), rs.getString("user_id")),
                limit, Math.max(page, 0) * (long) limit);
    }

    /** Filter for the raw log; every field is optional. */
    public record EventFilter(UUID installId, String name, Instant from, Instant to, boolean firstLaunchOnly) {
    }

    @Transactional(readOnly = true)
    public List<EventView> events(EventFilter filter, int page, int size) {
        int limit = Math.min(Math.max(size, 1), 500);
        List<Object> args = new ArrayList<>();
        String where = where(filter, args);
        args.add(limit);
        args.add(Math.max(page, 0) * (long) limit);
        return jdbc.query("select * from analytics_events e" + where + " order by e.client_time desc, e.id desc limit ? offset ?",
                (rs, n) -> toView(rs), args.toArray());
    }

    /** Streams the raw log, oldest first, to [sink]; capped so an export cannot exhaust the server. */
    @Transactional(readOnly = true)
    public void export(EventFilter filter, int maxRows, RowCallbackHandler sink) {
        List<Object> args = new ArrayList<>();
        String where = where(filter, args);
        args.add(Math.min(Math.max(maxRows, 1), 500_000));
        JdbcTemplate streaming = new JdbcTemplate(jdbc.getDataSource()); // own fetch size, shared template untouched
        streaming.setFetchSize(1000);
        streaming.query("select e.*, i.platform, i.os_version, i.app_version, i.device_model, i.locale, i.open_count as install_open_count "
                + "from analytics_events e left join analytics_installs i on i.install_id = e.install_id" + where
                + " order by e.client_time, e.id limit ?", sink, args.toArray());
    }

    private static String where(EventFilter f, List<Object> args) {
        StringBuilder sql = new StringBuilder(" where 1 = 1");
        if (f.installId() != null) {
            sql.append(" and e.install_id = ?");
            args.add(f.installId());
        }
        if (f.name() != null && !f.name().isBlank()) {
            sql.append(" and e.name = ?");
            args.add(f.name());
        }
        if (f.from() != null) {
            sql.append(" and e.client_time >= ?");
            args.add(Timestamp.from(f.from()));
        }
        if (f.to() != null) {
            sql.append(" and e.client_time < ?");
            args.add(Timestamp.from(f.to()));
        }
        if (f.firstLaunchOnly()) {
            sql.append(" and e.open_index = 1");
        }
        return sql.toString();
    }

    private EventView toView(java.sql.ResultSet rs) throws java.sql.SQLException {
        String propsText = rs.getString("props");
        JsonNode props = null;
        if (propsText != null) {
            try {
                props = mapper.readTree(propsText);
            } catch (JsonProcessingException e) {
                props = null;
            }
        }
        return new EventView(rs.getLong("id"), rs.getString("install_id"), rs.getString("session_id"), rs.getString("user_id"),
                rs.getString("name"), rs.getString("screen"), (Integer) rs.getObject("open_index"),
                rs.getTimestamp("client_time").getTime(), rs.getTimestamp("received_at").getTime(), props);
    }

    private long count(String sql, Object... args) {
        Long n = jdbc.queryForObject(sql, Long.class, args);
        return n == null ? 0 : n;
    }

    private static org.springframework.jdbc.core.RowMapper<Row> rows() {
        return (rs, i) -> new Row(rs.getString("name"), null, rs.getLong("n"), rs.getLong("u"));
    }

    private static org.springframework.jdbc.core.RowMapper<Row> rowsWithDetail() {
        return (rs, i) -> new Row(rs.getString("name"), rs.getString("detail"), rs.getLong("n"), rs.getLong("u"));
    }

    static final DateTimeFormatter ISO = DateTimeFormatter.ISO_INSTANT.withZone(ZoneOffset.UTC);
}
