-- Read-only catalogue report for MySQL/MariaDB.
-- Match by Gutenberg ID, or by author ID and exact normalized title
-- (including titles recorded on editions). Review title-only matches.
WITH records AS (
    SELECT id, title, author, author_id, language, gutenberg_id,
           edition_number, created_at, status, has_pdf, audiobook_enabled,
           audio_track_count, studio_process_signatures
    FROM books
    WHERE origin = 'CATALOG' AND status IN ('DRAFT', 'PUBLISHED')
),
title_keys AS (
    SELECT id AS book_id, author_id, LOWER(TRIM(title)) AS title_key
    FROM records WHERE author_id IS NOT NULL AND TRIM(title) <> ''
    UNION
    SELECT e.book_id, r.author_id, LOWER(TRIM(e.title))
    FROM book_editions e JOIN records r ON r.id = e.book_id
    WHERE r.author_id IS NOT NULL AND TRIM(e.title) <> ''
),
pairs AS (
    SELECT old.id AS keep_id, newer.id AS candidate_id, 1 AS same_gutenberg
    FROM records newer
    JOIN records old ON old.gutenberg_id = newer.gutenberg_id AND old.created_at < newer.created_at
    WHERE newer.edition_number = 0 AND newer.gutenberg_id > 0
    UNION ALL
    SELECT old.id, newer.id, 0
    FROM title_keys a
    JOIN title_keys b ON b.author_id = a.author_id AND b.title_key = a.title_key AND b.book_id <> a.book_id
    JOIN records old ON old.id = a.book_id
    JOIN records newer ON newer.id = b.book_id AND old.created_at < newer.created_at
    WHERE newer.edition_number = 0
),
ranked AS (
    SELECT pairs.*,
           ROW_NUMBER() OVER (PARTITION BY candidate_id
               ORDER BY old.created_at, same_gutenberg DESC, keep_id) AS priority
    FROM pairs JOIN records old ON old.id = pairs.keep_id
),
report AS (
    SELECT old.id AS keep_id, old.title AS keep_title, old.author AS keep_author,
           old.created_at AS keep_created_at, old.edition_number AS keep_edition,
           old.gutenberg_id AS keep_gutenberg_id, old.status AS keep_status,
           newer.id AS candidate_id, newer.title AS candidate_title, newer.author AS candidate_author,
           newer.created_at AS candidate_created_at, newer.edition_number AS candidate_edition,
           newer.gutenberg_id AS candidate_gutenberg_id, newer.status AS candidate_status,
           p.same_gutenberg,
           newer.has_pdf OR (newer.audiobook_enabled AND newer.audio_track_count > 0)
               OR EXISTS (SELECT 1 FROM book_editions e
                          WHERE e.book_id = newer.id AND e.storage_key IS NOT NULL AND e.storage_key <> '')
               AS has_content,
           COALESCE(JSON_LENGTH(newer.studio_process_signatures), 0) > 0 AS has_signatures,
           EXISTS (SELECT 1 FROM library_entries l WHERE l.book_id = newer.id) AS in_library,
           EXISTS (SELECT 1 FROM book_preparation_requests q JOIN library_entries l ON l.id = q.entry_id
                   WHERE l.book_id = newer.id) AS has_preparation_requests,
           EXISTS (SELECT 1 FROM reading_sessions s WHERE s.book_id = newer.id) AS has_reading_history,
           EXISTS (SELECT 1 FROM entitlements e WHERE e.book_id = newer.id) AS has_entitlements,
           EXISTS (SELECT 1 FROM book_reviews r WHERE r.book_id = newer.id) AS has_reviews,
           EXISTS (SELECT 1 FROM studio_book_work w WHERE w.book_id = newer.id AND w.lease_until > CURRENT_TIMESTAMP)
               AS has_active_studio_lease
    FROM ranked p
    JOIN records old ON old.id = p.keep_id
    JOIN records newer ON newer.id = p.candidate_id
    WHERE p.priority = 1
)
SELECT report.*,
       CASE
           WHEN has_content OR has_signatures OR in_library OR has_preparation_requests
                OR has_reading_history OR has_entitlements OR has_reviews OR has_active_studio_lease
               THEN 'REVIEW_DEPENDENCIES'
           WHEN same_gutenberg THEN 'ARCHIVE_CANDIDATE'
           ELSE 'REVIEW_MATCH'
       END AS recommendation
FROM report
ORDER BY keep_created_at, candidate_created_at, candidate_id;
