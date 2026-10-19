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

public interface BookAssetRepository extends JpaRepository<BookAsset, UUID> {
    Optional<BookAsset> findByBookIdAndKindAndActiveTrue(UUID bookId, AssetKind kind);

    List<BookAsset> findByBookIdAndKind(UUID bookId, AssetKind kind);

    List<BookAsset> findByBookIdAndActiveTrueAndKindIn(UUID bookId, Collection<AssetKind> kinds);

    /** Books (of the given ids) that currently have an active asset of this kind. */
    @Query("select a.bookId from BookAsset a where a.active = true and a.kind = :kind and a.bookId in :ids")
    Set<UUID> findBookIdsWithActive(@Param("kind") AssetKind kind, @Param("ids") Collection<UUID> ids);

    List<BookAsset> findByBookId(UUID bookId);
}
