package com.mid.varagh.server.activity;

import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Modifying;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.time.Instant;
import java.util.Collection;
import java.util.List;
import java.util.Set;
import java.util.UUID;

public interface FollowRepository extends JpaRepository<Follow, Follow.Key> {

    @Modifying
    @Query(value = "insert into follows (follower_id, followee_id, created_at) values (:follower, :followee, :now) "
            + "on conflict do nothing", nativeQuery = true)
    int insertIgnoringDuplicate(@Param("follower") UUID followerId, @Param("followee") UUID followeeId,
                                @Param("now") Instant now);

    @Modifying
    @Query("delete from Follow f where f.id.followerId = :follower and f.id.followeeId = :followee")
    int remove(@Param("follower") UUID followerId, @Param("followee") UUID followeeId);

    @Query("select f.id.followeeId from Follow f where f.id.followerId = :follower and f.id.followeeId in :ids")
    Set<UUID> followedAmong(@Param("follower") UUID followerId, @Param("ids") Collection<UUID> ids);

    @Query("select f.id.followeeId from Follow f where f.id.followerId = :follower")
    List<UUID> followeeIds(@Param("follower") UUID followerId);
}
