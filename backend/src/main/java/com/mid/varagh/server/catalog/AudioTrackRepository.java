package com.mid.varagh.server.catalog;

import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.JpaSpecificationExecutor;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;
import java.util.Collection;
import java.util.List;
import java.util.Optional;
import java.util.Set;
import java.util.UUID;

public interface AudioTrackRepository extends JpaRepository<AudioTrack, UUID> {
    List<AudioTrack> findByBookIdOrderByPositionAsc(UUID bookId);

    Optional<AudioTrack> findByIdAndBookId(UUID id, UUID bookId);

    long countByBookId(UUID bookId);

    @Query("select t.bookId from AudioTrack t where t.bookId in :ids group by t.bookId")
    Set<UUID> findBookIdsWithTracks(@Param("ids") Collection<UUID> ids);
}
