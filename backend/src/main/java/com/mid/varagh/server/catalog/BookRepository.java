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

public interface BookRepository extends JpaRepository<Book, UUID>, JpaSpecificationExecutor<Book> {

    @Query("select b from Book b where b.normalizedKey = :key order by b.createdAt asc")
    List<Book> findByNormalizedKey(@Param("key") String key);

    /** Authors of published store books with how many books each has, for the store's author filter. */
    @Query("select b.author, count(b) from Book b where b.origin = 'CATALOG' and b.status = 'PUBLISHED' "
            + "and b.author is not null group by b.author order by b.author")
    List<Object[]> authorCounts();
}
