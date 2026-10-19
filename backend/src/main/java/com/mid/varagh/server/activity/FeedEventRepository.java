package com.mid.varagh.server.activity;

import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.time.Instant;
import java.util.Collection;
import java.util.List;
import java.util.UUID;

public interface FeedEventRepository extends JpaRepository<FeedEvent, UUID> {

    /** Newest first from the cursor on, only events of readers who are currently public. */
    @Query("select e from FeedEvent e join User u on u.id = e.userId "
            + "where e.userId in :followees and u.publicProfile = true and u.enabled = true "
            + "and (e.createdAt < :ts or (e.createdAt = :ts and e.id < :id)) "
            + "order by e.createdAt desc, e.id desc")
    List<FeedEvent> page(@Param("followees") Collection<UUID> followees, @Param("ts") Instant before,
                         @Param("id") UUID beforeId, Pageable pageable);
}
