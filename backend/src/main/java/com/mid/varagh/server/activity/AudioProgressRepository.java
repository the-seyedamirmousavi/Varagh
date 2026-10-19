package com.mid.varagh.server.activity;

import jakarta.persistence.LockModeType;
import org.springframework.data.domain.Page;
import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Lock;
import org.springframework.data.jpa.repository.Modifying;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.time.Instant;
import java.util.Optional;
import java.util.UUID;

public interface AudioProgressRepository extends JpaRepository<AudioProgress, AudioProgress.Key> {

    @Query("select p from AudioProgress p where p.id.userId = :user and p.id.bookId = :book")
    Optional<AudioProgress> find(@Param("user") UUID userId, @Param("book") UUID bookId);

    /** Locked so two devices syncing at once resolve the conflict one after the other. */
    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select p from AudioProgress p where p.id.userId = :user and p.id.bookId = :book")
    Optional<AudioProgress> findForUpdate(@Param("user") UUID userId, @Param("book") UUID bookId);

    /**
     * Creates the (user, book) row if it does not exist yet, race-free. The placeholder carries the
     * epoch as its client timestamp, so the first real save always wins over it.
     */
    @Modifying
    @Query(value = "insert into audio_progress (user_id, book_id, track_id, position_ms, completed, client_updated_at, updated_at) "
            + "values (:user, :book, null, 0, false, :epoch, :now) on conflict do nothing", nativeQuery = true)
    int insertPlaceholder(@Param("user") UUID userId, @Param("book") UUID bookId, @Param("epoch") Instant epoch,
                          @Param("now") Instant now);

    @Query(value = "select p from AudioProgress p where p.id.userId = :user and p.clientUpdatedAt > :epoch order by p.updatedAt desc",
            countQuery = "select count(p) from AudioProgress p where p.id.userId = :user and p.clientUpdatedAt > :epoch")
    Page<AudioProgress> findByUser(@Param("user") UUID userId, @Param("epoch") Instant epoch, Pageable pageable);
}
