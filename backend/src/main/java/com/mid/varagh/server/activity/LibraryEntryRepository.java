package com.mid.varagh.server.activity;

import org.springframework.data.domain.Pageable;
import org.springframework.data.jpa.repository.JpaRepository;
import org.springframework.data.jpa.repository.Query;
import org.springframework.data.repository.query.Param;

import java.util.Collection;
import java.util.List;
import java.util.Optional;
import java.util.UUID;

public interface LibraryEntryRepository extends JpaRepository<LibraryEntry, UUID> {

    List<LibraryEntry> findByUserIdOrderByUpdatedAtDesc(UUID userId);

    Optional<LibraryEntry> findByIdAndUserId(UUID id, UUID userId);

    Optional<LibraryEntry> findByUserIdAndBookId(UUID userId, UUID bookId);

    @Query("select count(l) from LibraryEntry l where l.userId = :user and l.status = 'FINISHED'")
    long countFinished(@Param("user") UUID userId);

    @Query("select l.userId, count(l) from LibraryEntry l where l.userId in :ids and l.status = 'FINISHED' group by l.userId")
    List<Object[]> countFinishedByUser(@Param("ids") Collection<UUID> userIds);

    /** Public readers who shelved the book, newest activity first. */
    @Query("select l.userId from LibraryEntry l join User u on u.id = l.userId "
            + "where l.bookId = :book and u.publicProfile = true and u.enabled = true order by l.updatedAt desc")
    List<UUID> publicReadersOf(@Param("book") UUID bookId, Pageable pageable);
}
