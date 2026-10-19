package com.mid.varagh.server.activity;

import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Modifying;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.time.Instant;
import java.util.List;
import java.util.UUID;

public interface ReadingSessionRepository extends JpaRepository<ReadingSession, UUID> {

    /** Idempotent on (user, book, startedAt): duplicates are ignored. Returns 1 if inserted. */
    @Modifying
    @Query(value = "insert into reading_sessions (id, user_id, book_id, started_at, ended_at, pages_read) "
            + "values (:id, :user, :book, :start, :end, :pages) on conflict (user_id, book_id, started_at) do nothing",
            nativeQuery = true)
    int insertIgnoringDuplicate(@Param("id") UUID id, @Param("user") UUID userId, @Param("book") UUID bookId,
                                @Param("start") Instant startedAt, @Param("end") Instant endedAt,
                                @Param("pages") int pagesRead);

    @Query("select coalesce(sum(s.pagesRead), 0) from ReadingSession s where s.userId = :user")
    long totalPages(@Param("user") UUID userId);

    @Query(value = "select coalesce(sum(extract(epoch from (ended_at - started_at))), 0) from reading_sessions where user_id = :user",
            nativeQuery = true)
    double totalSeconds(@Param("user") UUID userId);

    /** Distinct UTC days with at least one session, newest first. */
    @Query(value = "select distinct cast(started_at at time zone 'UTC' as date) as d from reading_sessions "
            + "where user_id = :user order by d desc limit 400", nativeQuery = true)
    List<java.sql.Date> activeDays(@Param("user") UUID userId);
}
