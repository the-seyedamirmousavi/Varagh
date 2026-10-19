package com.mid.varagh.server.user;

import jakarta.persistence.LockModeType;
import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Lock;
import org.springframework.data.jpa.repository.Modifying;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.time.Instant;
import java.util.List;
import java.util.Optional;
import java.util.UUID;

public interface OtpChallengeRepository extends JpaRepository<OtpChallenge, UUID> {

    Optional<OtpChallenge> findFirstByPhoneOrderByCreatedAtDesc(String phone);

    @Query("select count(c) from OtpChallenge c where c.phone = :phone and c.createdAt > :since")
    long countSince(@Param("phone") String phone, @Param("since") Instant since);

    /** Locked so two simultaneous guesses cannot both be counted as "attempt 1". */
    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select c from OtpChallenge c where c.phone = :phone and c.consumedAt is null and c.expiresAt > :now "
            + "order by c.createdAt desc")
    List<OtpChallenge> findOpenForUpdate(@Param("phone") String phone, @Param("now") Instant now, Pageable pageable);

    @Modifying
    @Query("delete from OtpChallenge c where c.createdAt < :before")
    int deleteOlderThan(@Param("before") Instant before);
}
