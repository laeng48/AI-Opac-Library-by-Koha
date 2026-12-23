<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class BiblioRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, control_number, isbn, title, subtitle, author, additional_authors,
                    publisher, pub_year, edition, call_number, subjects, abstract, language,
                    cover_url, ils_biblio_id, raw_marc_json, qdrant_point_id, popularity_score,
                    avg_rating, rating_count, is_active, imported_at, updated_at
             FROM biblios
             WHERE id = :id AND is_active = 1
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Fetch multiple active biblios by ID, returning an associative map keyed by biblio id.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function findByIds(array $ids): array
    {
        $cleanIds = [];
        foreach ($ids as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        $uniqueIds = array_values($cleanIds);
        if ($uniqueIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
        $sql = 'SELECT b.id, b.control_number, b.isbn, b.title, b.subtitle, b.author, b.additional_authors,
                       b.publisher, b.pub_year, b.edition, b.call_number, b.subjects, b.abstract, b.language,
                       b.cover_url, b.ils_biblio_id, b.raw_marc_json, b.popularity_score, b.avg_rating, b.rating_count,
                       COALESCE(c.available_copies, 0) AS available_copies,
                       COALESCE(c.total_copies, 0) AS total_copies
                FROM biblios b
                LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                WHERE b.is_active = 1 AND b.id IN (' . $placeholders . ')';

        $stmt = $this->pdo->prepare($sql);
        foreach ($uniqueIds as $idx => $intId) {
            $stmt->bindValue($idx + 1, $intId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $mapped = [];
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $mapped[(int) $row['id']] = $row;
        }

        return $mapped;
    }

    /**
     * Find active biblios keyed by their Koha/ILS biblio ID (`ils_biblio_id`).
     *
     * @param list<string> $ilsIds
     * @return array<string, array<string, mixed>>
     */
    public function findByIlsBiblioIds(array $ilsIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('trim', $ilsIds), static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($clean), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT id, control_number, ils_biblio_id, title, subtitle, author, call_number, pub_year
             FROM biblios
             WHERE is_active = 1 AND ils_biblio_id IN (' . $placeholders . ')'
        );
        foreach ($clean as $idx => $ilsId) {
            $stmt->bindValue($idx + 1, $ilsId, PDO::PARAM_STR);
        }
        $stmt->execute();

        $mapped = [];
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $key = trim((string) ($row['ils_biblio_id'] ?? ''));
            if ($key !== '') {
                $mapped[$key] = $row;
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByControlNumber(string $controlNumber): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, control_number, isbn, title, subtitle, author, pub_year, call_number, is_active
             FROM biblios
             WHERE control_number = :control_number
             LIMIT 1'
        );
        $stmt->bindValue(':control_number', $controlNumber, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Fulltext search with faceted filtering and automatic LIKE fallback for short/partial queries.
     *
     * @param array{
     *     year_from?: ?int,
     *     year_to?: ?int,
     *     lang?: ?string,
     *     subject?: ?string,
     *     available_only?: bool
     * } $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     facets: array{languages: list<array<string, mixed>>, years: list<array<string, mixed>>},
     *     used_like_fallback: bool
     * }
     */
    public function searchFulltext(string $query, array $filters = [], int $page = 1, int $limit = 20): array
    {
        $cleanQuery = trim($query);
        $safePage = max(1, $page);
        $safeLimit = max(1, min(100, $limit));
        $offset = ($safePage - 1) * $safeLimit;

        $yearFrom = isset($filters['year_from']) && $filters['year_from'] !== null ? (int) $filters['year_from'] : null;
        $yearTo = isset($filters['year_to']) && $filters['year_to'] !== null ? (int) $filters['year_to'] : null;
        $lang = isset($filters['lang']) && trim((string) $filters['lang']) !== '' ? trim((string) $filters['lang']) : null;
        $subject = isset($filters['subject']) && trim((string) $filters['subject']) !== '' ? trim((string) $filters['subject']) : null;
        $availableOnly = !empty($filters['available_only']) ? 1 : 0;

        $usedLikeFallback = false;

        if ($cleanQuery === '') {
            $result = $this->executeBrowseQuery($yearFrom, $yearTo, $lang, $subject, $availableOnly, $safeLimit, $offset);
        } else {
            $result = $this->executePrecisionSearchQuery($cleanQuery, $yearFrom, $yearTo, $lang, $subject, $availableOnly, $safeLimit, $offset);
            $usedLikeFallback = mb_strlen($cleanQuery) < 3;
        }

        return [
            'items' => $result['items'],
            'total' => $result['total'],
            'facets' => $this->buildFacetsSummary(),
            'used_like_fallback' => $usedLikeFallback,
        ];
    }

    /**
     * Instant autocomplete suggestions from titles, authors, and call numbers.
     *
     * @return list<array<string, mixed>>
     */
    public function suggest(string $query, int $limit = 8): array
    {
        $clean = trim($query);
        if ($clean === '') {
            return [];
        }

        $safeLimit = max(1, min(20, $limit));
        $prefix = $clean . '%';
        $contains = '%' . $clean . '%';

        $stmt = $this->pdo->prepare(
            'SELECT id, title, author, pub_year, call_number, isbn
             FROM biblios
             WHERE is_active = 1
               AND (
                   title LIKE :contains_title
                   OR subtitle LIKE :contains_subtitle
                   OR author LIKE :contains_author
                   OR CAST(subjects AS CHAR) LIKE :contains_subjects
                   OR isbn LIKE :prefix_isbn
                   OR call_number LIKE :contains_call
               )
             ORDER BY
               CASE
                   WHEN title LIKE :prefix_title THEN 0
                   WHEN call_number LIKE :prefix_call THEN 1
                   WHEN author LIKE :prefix_author THEN 2
                   ELSE 3
               END,
               popularity_score DESC,
               id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':contains_title', $contains, PDO::PARAM_STR);
        $stmt->bindValue(':contains_subtitle', $contains, PDO::PARAM_STR);
        $stmt->bindValue(':contains_author', $contains, PDO::PARAM_STR);
        $stmt->bindValue(':contains_subjects', $contains, PDO::PARAM_STR);
        $stmt->bindValue(':prefix_isbn', $prefix, PDO::PARAM_STR);
        $stmt->bindValue(':contains_call', $contains, PDO::PARAM_STR);
        $stmt->bindValue(':prefix_title', $prefix, PDO::PARAM_STR);
        $stmt->bindValue(':prefix_call', $prefix, PDO::PARAM_STR);
        $stmt->bindValue(':prefix_author', $prefix, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Find similar active books using subject/author/language overlap.
     *
     * @return list<array<string, mixed>>
     */
    public function findSimilarBySubjects(int $id, int $limit = 6): array
    {
        $source = $this->findById($id);
        if ($source === null) {
            return [];
        }

        $safeLimit = max(1, min(20, $limit));
        $subjects = is_string($source['subjects'] ?? null)
            ? json_decode($source['subjects'], true)
            : ($source['subjects'] ?? []);
        $primarySubject = (is_array($subjects) && isset($subjects[0]) && is_string($subjects[0]))
            ? trim($subjects[0])
            : '';
        $author = is_string($source['author'] ?? null) ? trim($source['author']) : '';
        $language = is_string($source['language'] ?? null) ? trim($source['language']) : '';

        $stmt = $this->pdo->prepare(
            'SELECT id, control_number, isbn, title, subtitle, author, pub_year, call_number,
                    language, cover_url, avg_rating, rating_count, popularity_score
             FROM biblios
             WHERE is_active = 1
               AND id <> :exclude_id
               AND (
                   (:subject_check <> \'\' AND (CAST(subjects AS CHAR) LIKE :subject_like OR title LIKE :subject_title_like))
                   OR (:author_check <> \'\' AND author = :author_val)
                   OR (:lang_check <> \'\' AND language = :lang_val)
               )
             ORDER BY
               CASE WHEN :subject_rank <> \'\' AND CAST(subjects AS CHAR) LIKE :subject_rank_like THEN 3 ELSE 0 END
               + CASE WHEN :author_rank <> \'\' AND author = :author_rank_val THEN 2 ELSE 0 END DESC,
               popularity_score DESC,
               avg_rating DESC
             LIMIT :limit'
        );

        $subjectLike = '%' . $primarySubject . '%';
        $stmt->bindValue(':exclude_id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':subject_check', $primarySubject, PDO::PARAM_STR);
        $stmt->bindValue(':subject_like', $subjectLike, PDO::PARAM_STR);
        $stmt->bindValue(':subject_title_like', $subjectLike, PDO::PARAM_STR);
        $stmt->bindValue(':author_check', $author, PDO::PARAM_STR);
        $stmt->bindValue(':author_val', $author, PDO::PARAM_STR);
        $stmt->bindValue(':lang_check', $language, PDO::PARAM_STR);
        $stmt->bindValue(':lang_val', $language, PDO::PARAM_STR);
        $stmt->bindValue(':subject_rank', $primarySubject, PDO::PARAM_STR);
        $stmt->bindValue(':subject_rank_like', $subjectLike, PDO::PARAM_STR);
        $stmt->bindValue(':author_rank', $author, PDO::PARAM_STR);
        $stmt->bindValue(':author_rank_val', $author, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Log a search or RAG chat query into search_logs.
     *
     * @param array{
     *     user_id?: ?int,
     *     session_hash: string,
     *     query_text: string,
     *     normalized_query?: ?string,
     *     search_mode: string,
     *     filters?: array<string, mixed>|null,
     *     result_count: int,
     *     top_biblio_ids?: list<int>|null,
     *     ai_response_text?: ?string,
     *     response_time_ms?: ?int
     * } $data
     */
    public function logSearch(array $data): int
    {
        $allowedModes = ['hybrid', 'keyword_fallback', 'rag_chat'];
        $mode = in_array($data['search_mode'], $allowedModes, true) ? $data['search_mode'] : 'keyword_fallback';

        $filtersJson = isset($data['filters']) && $data['filters'] !== null
            ? json_encode($data['filters'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $topIdsJson = isset($data['top_biblio_ids']) && $data['top_biblio_ids'] !== null
            ? json_encode(array_values($data['top_biblio_ids']))
            : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO search_logs (
                user_id, session_hash, query_text, normalized_query, search_mode,
                filters_json, result_count, top_biblio_ids, ai_response_text, response_time_ms
             ) VALUES (
                :user_id, :session_hash, :query_text, :normalized_query, :search_mode,
                :filters_json, :result_count, :top_biblio_ids, :ai_response_text, :response_time_ms
             )'
        );

        $userId = $data['user_id'] ?? null;
        $normalizedQuery = $data['normalized_query'] ?? null;
        $aiResponse = $data['ai_response_text'] ?? null;
        $responseTimeMs = $data['response_time_ms'] ?? null;

        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':session_hash', $data['session_hash'], PDO::PARAM_STR);
        $stmt->bindValue(':query_text', $data['query_text'], PDO::PARAM_STR);
        $stmt->bindValue(':normalized_query', $normalizedQuery, $normalizedQuery === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':search_mode', $mode, PDO::PARAM_STR);
        $stmt->bindValue(':filters_json', is_string($filtersJson) ? $filtersJson : null, is_string($filtersJson) ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':result_count', max(0, (int) $data['result_count']), PDO::PARAM_INT);
        $stmt->bindValue(':top_biblio_ids', is_string($topIdsJson) ? $topIdsJson : null, is_string($topIdsJson) ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':ai_response_text', $aiResponse, $aiResponse === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':response_time_ms', $responseTimeMs, $responseTimeMs === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Record an implicit feedback interaction event and update biblio popularity_score.
     *
     * @param array{
     *     user_id?: ?int,
     *     session_hash: string,
     *     search_log_id?: ?int,
     *     biblio_id: int,
     *     event_type: string,
     *     dwell_seconds?: int,
     *     rank_position?: ?int,
     *     metadata?: array<string, mixed>|null
     * } $event
     */
    public function recordInteractionEvent(array $event): int
    {
        $metaJson = isset($event['metadata']) && $event['metadata'] !== null
            ? json_encode($event['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO interaction_events (
                user_id, session_hash, search_log_id, biblio_id, event_type,
                dwell_seconds, rank_position, metadata_json
             ) VALUES (
                :user_id, :session_hash, :search_log_id, :biblio_id, :event_type,
                :dwell_seconds, :rank_position, :metadata_json
             )'
        );

        $userId = $event['user_id'] ?? null;
        $searchLogId = $event['search_log_id'] ?? null;
        $rankPosition = $event['rank_position'] ?? null;
        $dwellSeconds = max(0, (int) ($event['dwell_seconds'] ?? 0));

        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':session_hash', $event['session_hash'], PDO::PARAM_STR);
        $stmt->bindValue(':search_log_id', $searchLogId, $searchLogId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', (int) $event['biblio_id'], PDO::PARAM_INT);
        $stmt->bindValue(':event_type', $event['event_type'], PDO::PARAM_STR);
        $stmt->bindValue(':dwell_seconds', $dwellSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':rank_position', $rankPosition, $rankPosition === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':metadata_json', is_string($metaJson) ? $metaJson : null, is_string($metaJson) ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->execute();

        $eventId = (int) $this->pdo->lastInsertId();

        $delta = match ($event['event_type']) {
            'bookmark' => 2.0,
            'borrow_click' => 1.5,
            'dwell' => min(1.5, 0.2 + ($dwellSeconds / 60.0)),
            'check_availability' => 0.8,
            'rec_click' => 0.6,
            'click' => 0.5,
            'unbookmark' => -1.0,
            default => 0.2,
        };

        $popStmt = $this->pdo->prepare(
            'UPDATE biblios
             SET popularity_score = GREATEST(0.0, popularity_score + :delta)
             WHERE id = :biblio_id'
        );
        $popStmt->bindValue(':delta', $delta, PDO::PARAM_STR);
        $popStmt->bindValue(':biblio_id', (int) $event['biblio_id'], PDO::PARAM_INT);
        $popStmt->execute();

        return $eventId;
    }

    /**
     * Record an explicit 1-5 star rating and refresh biblios.avg_rating / rating_count if biblio_id is set.
     *
     * @param array{
     *     user_id?: ?int,
     *     session_hash?: ?string,
     *     search_log_id?: ?int,
     *     biblio_id?: ?int,
     *     feedback_target: string,
     *     rating: int,
     *     comment?: ?string
     * } $data
     * @return array{rating_id: int, avg_rating: ?float, rating_count: ?int}
     */
    public function recordRating(array $data): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_ratings (
                user_id, session_hash, search_log_id, biblio_id, feedback_target, rating, comment
             ) VALUES (
                :user_id, :session_hash, :search_log_id, :biblio_id, :feedback_target, :rating, :comment
             )'
        );

        $userId = $data['user_id'] ?? null;
        $sessionHash = $data['session_hash'] ?? null;
        $searchLogId = $data['search_log_id'] ?? null;
        $biblioId = $data['biblio_id'] ?? null;
        $comment = $data['comment'] ?? null;

        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':session_hash', $sessionHash, $sessionHash === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':search_log_id', $searchLogId, $searchLogId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', $biblioId, $biblioId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':feedback_target', $data['feedback_target'], PDO::PARAM_STR);
        $stmt->bindValue(':rating', (int) $data['rating'], PDO::PARAM_INT);
        $stmt->bindValue(':comment', $comment, $comment === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        $ratingId = (int) $this->pdo->lastInsertId();
        $avgRating = null;
        $ratingCount = null;

        if ($biblioId !== null && $biblioId > 0) {
            $aggStmt = $this->pdo->prepare(
                'SELECT ROUND(AVG(rating), 2) AS avg_rating, COUNT(*) AS rating_count
                 FROM ai_ratings
                 WHERE biblio_id = :biblio_id'
            );
            $aggStmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
            $aggStmt->execute();
            $agg = $aggStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($agg)) {
                $avgRating = (float) ($agg['avg_rating'] ?? 0.0);
                $ratingCount = (int) ($agg['rating_count'] ?? 0);

                $updStmt = $this->pdo->prepare(
                    'UPDATE biblios
                     SET avg_rating = :avg_rating, rating_count = :rating_count
                     WHERE id = :biblio_id'
                );
                $updStmt->bindValue(':avg_rating', $avgRating, PDO::PARAM_STR);
                $updStmt->bindValue(':rating_count', $ratingCount, PDO::PARAM_INT);
                $updStmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
                $updStmt->execute();
            }
        }

        return [
            'rating_id' => $ratingId,
            'avg_rating' => $avgRating,
            'rating_count' => $ratingCount,
        ];
    }

    /**
     * Cold-start / MySQL fallback recommendations when Python AI recommendation service is unavailable.
     *
     * @param list<string> $keywords
     * @return list<array<string, mixed>>
     */
    public function findColdStartRecommendations(array $keywords, ?string $faculty = null, int $limit = 12): array
    {
        $safeLimit = max(1, min(30, $limit));
        $cleanKeywords = [];
        foreach ($keywords as $kw) {
            $trimmed = trim($kw);
            if ($trimmed !== '' && !in_array($trimmed, $cleanKeywords, true)) {
                $cleanKeywords[] = $trimmed;
                if (count($cleanKeywords) >= 5) {
                    break;
                }
            }
        }
        $cleanFaculty = $faculty !== null ? trim($faculty) : '';
        $facLike = $cleanFaculty !== '' ? ('%' . $cleanFaculty . '%') : null;

        $kwScoreParts = [];
        foreach ($cleanKeywords as $idx => $_kw) {
            $kwScoreParts[] = sprintf(
                'CASE WHEN (b.title LIKE :kw_t_%d OR CAST(b.subjects AS CHAR) LIKE :kw_s_%d OR b.abstract LIKE :kw_a_%d) THEN 4 ELSE 0 END',
                $idx,
                $idx,
                $idx
            );
        }
        $kwScoreExpr = $kwScoreParts !== [] ? implode(' + ', $kwScoreParts) : '0';

        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.control_number, b.isbn, b.title, b.subtitle, b.author, b.additional_authors,
                    b.publisher, b.pub_year, b.edition, b.call_number, b.subjects, b.abstract, b.language,
                    b.cover_url, b.popularity_score, b.avg_rating, b.rating_count,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
             ORDER BY
               (' . $kwScoreExpr . '
               + CASE WHEN :fac_chk IS NOT NULL AND (b.title LIKE :fac_title OR CAST(b.subjects AS CHAR) LIKE :fac_subj) THEN 1 ELSE 0 END) DESC,
               b.imported_at DESC,
               b.popularity_score DESC,
               b.avg_rating DESC
             LIMIT :limit'
        );
        foreach ($cleanKeywords as $idx => $kw) {
            $kwLike = '%' . $kw . '%';
            $stmt->bindValue(':kw_t_' . $idx, $kwLike, PDO::PARAM_STR);
            $stmt->bindValue(':kw_s_' . $idx, $kwLike, PDO::PARAM_STR);
            $stmt->bindValue(':kw_a_' . $idx, $kwLike, PDO::PARAM_STR);
        }
        $stmt->bindValue(':fac_chk', $facLike, $facLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':fac_title', $facLike, $facLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':fac_subj', $facLike, $facLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function countActive(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM biblios WHERE is_active = 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }

    public function createMarcImportJob(string $filename, string $storedPath, ?int $uploadedBy): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO marc_import_jobs (filename, stored_path, uploaded_by, status)
             VALUES (:filename, :stored_path, :uploaded_by, :status)'
        );
        $stmt->bindValue(':filename', $filename, PDO::PARAM_STR);
        $stmt->bindValue(':stored_path', $storedPath, PDO::PARAM_STR);
        $stmt->bindValue(
            ':uploaded_by',
            $uploadedBy,
            $uploadedBy === null ? PDO::PARAM_NULL : PDO::PARAM_INT
        );
        $stmt->bindValue(':status', 'pending', PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findMarcImportJobById(int $jobId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT j.id, j.filename, j.stored_path, j.uploaded_by, u.username AS uploaded_by_username,
                    j.status, j.total_records, j.inserted_count, j.updated_count, j.failed_count,
                    j.error_details, j.started_at, j.finished_at, j.created_at
             FROM marc_import_jobs j
             LEFT JOIN users u ON u.id = j.uploaded_by
             WHERE j.id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $jobId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMarcImportJobs(int $limit = 50, int $offset = 0): array
    {
        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);

        $stmt = $this->pdo->prepare(
            'SELECT j.id, j.filename, j.stored_path, j.uploaded_by, u.username AS uploaded_by_username,
                    j.status, j.total_records, j.inserted_count, j.updated_count, j.failed_count,
                    j.error_details, j.started_at, j.finished_at, j.created_at
             FROM marc_import_jobs j
             LEFT JOIN users u ON u.id = j.uploaded_by
             ORDER BY j.created_at DESC, j.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function countMarcImportJobs(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM marc_import_jobs');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }

    public function markMarcImportJobFailed(int $jobId, string $errorMessage): void
    {
        $errorJson = json_encode(['error' => $errorMessage], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stmt = $this->pdo->prepare(
            'UPDATE marc_import_jobs
             SET status = :status,
                 error_details = :error_details,
                 finished_at = NOW()
             WHERE id = :id'
        );
        $stmt->bindValue(':status', 'failed', PDO::PARAM_STR);
        $stmt->bindValue(':error_details', $errorJson === false ? '{}' : $errorJson, PDO::PARAM_STR);
        $stmt->bindValue(':id', $jobId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Unified precision multi-field search combining:
     * - Exact ISBN / Call Number / Title / Title Prefix boosts
     * - Full phrase matching across title, subtitle, author, call_number, subjects, abstract, tokenized text
     * - Multi-term AND matching for multi-word Thai/English queries
     * - MySQL FULLTEXT MATCH ... AGAINST on PyThaiNLP-tokenized text
     *
     * Uses 100% PDO prepared statements with distinct bound parameters (ATTR_EMULATE_PREPARES => false safe).
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function executePrecisionSearchQuery(
        string $query,
        ?int $yearFrom,
        ?int $yearTo,
        ?string $lang,
        ?string $subject,
        int $availableOnly,
        int $limit,
        int $offset
    ): array {
        $subjectLike = $subject !== null ? ('%' . $subject . '%') : null;
        $exact = $query;
        $prefix = $query . '%';
        $like = '%' . $query . '%';
        $useFulltext = mb_strlen($query) >= 3;

        $rawTerms = preg_split('/\s+/u', $query) ?: [];
        $terms = [];
        foreach ($rawTerms as $t) {
            $t = trim($t);
            if ($t !== '' && !in_array($t, $terms, true)) {
                $terms[] = $t;
                if (count($terms) >= 6) {
                    break;
                }
            }
        }

        // Build WHERE match clause (phrase match OR all-terms-AND match OR MySQL FULLTEXT)
        $matchParts = [
            'b.title LIKE :lk_title',
            'b.subtitle LIKE :lk_subtitle',
            'b.author LIKE :lk_author',
            'b.call_number LIKE :lk_call',
            'b.isbn LIKE :lk_isbn',
            'CAST(b.subjects AS CHAR) LIKE :lk_subj_q',
            'b.abstract LIKE :lk_abs',
            'b.searchable_tokenized_text LIKE :lk_tok',
        ];
        if ($useFulltext) {
            $matchParts[] = 'MATCH(b.title, b.author, b.searchable_tokenized_text) AGAINST(:q_match IN NATURAL LANGUAGE MODE)';
        }

        $termAndParts = [];
        if (count($terms) > 1) {
            foreach ($terms as $idx => $_term) {
                $termAndParts[] = sprintf(
                    '(b.title LIKE :tw_t_%d OR b.subtitle LIKE :tw_st_%d OR b.author LIKE :tw_a_%d OR b.call_number LIKE :tw_c_%d OR CAST(b.subjects AS CHAR) LIKE :tw_s_%d OR b.abstract LIKE :tw_ab_%d OR b.searchable_tokenized_text LIKE :tw_tk_%d)',
                    $idx,
                    $idx,
                    $idx,
                    $idx,
                    $idx,
                    $idx,
                    $idx
                );
            }
            $matchParts[] = '(' . implode(' AND ', $termAndParts) . ')';
        }

        $whereMatchSql = '(' . implode(' OR ', $matchParts) . ')';

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND ' . $whereMatchSql . '
               AND (:yf_chk IS NULL OR b.pub_year >= :yf_val)
               AND (:yt_chk IS NULL OR b.pub_year <= :yt_val)
               AND (:lang_chk IS NULL OR b.language = :lang_val)
               AND (:subj_chk IS NULL OR CAST(b.subjects AS CHAR) LIKE :subj_like)
               AND (:avail_only = 0 OR COALESCE(c.available_copies, 0) > 0)'
        );
        $this->bindPrecisionWhereParams($countStmt, $query, $like, $terms, $useFulltext);
        $this->bindFacetFilters($countStmt, $yearFrom, $yearTo, $lang, $subject, $subjectLike, $availableOnly);
        $countStmt->execute();
        $totalRow = $countStmt->fetch(PDO::FETCH_ASSOC);
        $total = is_array($totalRow) ? (int) ($totalRow['cnt'] ?? 0) : 0;

        if ($total === 0) {
            return ['items' => [], 'total' => 0];
        }

        // Field-weighted precision relevance score
        $scoreParts = [
            'CASE WHEN b.isbn = :sc_isbn_eq OR b.call_number = :sc_call_eq THEN 120.0 ELSE 0.0 END',
            'CASE WHEN b.title = :sc_title_eq THEN 100.0 ELSE 0.0 END',
            'CASE WHEN b.title LIKE :sc_title_pre THEN 70.0 ELSE 0.0 END',
            'CASE WHEN b.title LIKE :sc_title_lk THEN 50.0 ELSE 0.0 END',
            'CASE WHEN b.author LIKE :sc_author_lk THEN 40.0 ELSE 0.0 END',
            'CASE WHEN b.call_number LIKE :sc_call_lk THEN 35.0 ELSE 0.0 END',
            'CASE WHEN b.subtitle LIKE :sc_subtitle_lk THEN 30.0 ELSE 0.0 END',
            'CASE WHEN CAST(b.subjects AS CHAR) LIKE :sc_subj_lk THEN 30.0 ELSE 0.0 END',
            'CASE WHEN b.abstract LIKE :sc_abs_lk THEN 15.0 ELSE 0.0 END',
        ];
        if ($useFulltext) {
            $scoreParts[] = '(MATCH(b.title, b.author, b.searchable_tokenized_text) AGAINST(:q_score IN NATURAL LANGUAGE MODE) * 8.0)';
        }
        if (count($terms) > 1) {
            foreach ($terms as $idx => $_term) {
                $scoreParts[] = sprintf('CASE WHEN b.title LIKE :ts_t_%d THEN 18.0 ELSE 0.0 END', $idx);
                $scoreParts[] = sprintf('CASE WHEN b.author LIKE :ts_a_%d THEN 12.0 ELSE 0.0 END', $idx);
                $scoreParts[] = sprintf('CASE WHEN CAST(b.subjects AS CHAR) LIKE :ts_s_%d THEN 10.0 ELSE 0.0 END', $idx);
                $scoreParts[] = sprintf('CASE WHEN b.searchable_tokenized_text LIKE :ts_tk_%d THEN 5.0 ELSE 0.0 END', $idx);
            }
        }
        $scoreExpr = '(' . implode(' + ', $scoreParts) . ')';

        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.control_number, b.isbn, b.title, b.subtitle, b.author, b.additional_authors,
                    b.publisher, b.pub_year, b.edition, b.call_number, b.subjects, b.abstract, b.language,
                    b.cover_url, b.ils_biblio_id, b.raw_marc_json, b.popularity_score, b.avg_rating, b.rating_count,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies,
                    ' . $scoreExpr . ' AS relevance_score
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND ' . $whereMatchSql . '
               AND (:yf_chk IS NULL OR b.pub_year >= :yf_val)
               AND (:yt_chk IS NULL OR b.pub_year <= :yt_val)
               AND (:lang_chk IS NULL OR b.language = :lang_val)
               AND (:subj_chk IS NULL OR CAST(b.subjects AS CHAR) LIKE :subj_like)
               AND (:avail_only = 0 OR COALESCE(c.available_copies, 0) > 0)
             ORDER BY relevance_score DESC, b.popularity_score DESC, b.id DESC
             LIMIT :limit OFFSET :offset'
        );

        $stmt->bindValue(':sc_isbn_eq', $exact, PDO::PARAM_STR);
        $stmt->bindValue(':sc_call_eq', $exact, PDO::PARAM_STR);
        $stmt->bindValue(':sc_title_eq', $exact, PDO::PARAM_STR);
        $stmt->bindValue(':sc_title_pre', $prefix, PDO::PARAM_STR);
        $stmt->bindValue(':sc_title_lk', $like, PDO::PARAM_STR);
        $stmt->bindValue(':sc_author_lk', $like, PDO::PARAM_STR);
        $stmt->bindValue(':sc_call_lk', $like, PDO::PARAM_STR);
        $stmt->bindValue(':sc_subtitle_lk', $like, PDO::PARAM_STR);
        $stmt->bindValue(':sc_subj_lk', $like, PDO::PARAM_STR);
        $stmt->bindValue(':sc_abs_lk', $like, PDO::PARAM_STR);
        if ($useFulltext) {
            $stmt->bindValue(':q_score', $query, PDO::PARAM_STR);
        }
        if (count($terms) > 1) {
            foreach ($terms as $idx => $term) {
                $tLike = '%' . $term . '%';
                $stmt->bindValue(':ts_t_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':ts_a_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':ts_s_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':ts_tk_' . $idx, $tLike, PDO::PARAM_STR);
            }
        }

        $this->bindPrecisionWhereParams($stmt, $query, $like, $terms, $useFulltext);
        $this->bindFacetFilters($stmt, $yearFrom, $yearTo, $lang, $subject, $subjectLike, $availableOnly);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param list<string> $terms
     */
    private function bindPrecisionWhereParams(
        \PDOStatement $stmt,
        string $query,
        string $like,
        array $terms,
        bool $useFulltext
    ): void {
        $stmt->bindValue(':lk_title', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_subtitle', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_author', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_call', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_isbn', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_subj_q', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_abs', $like, PDO::PARAM_STR);
        $stmt->bindValue(':lk_tok', $like, PDO::PARAM_STR);
        if ($useFulltext) {
            $stmt->bindValue(':q_match', $query, PDO::PARAM_STR);
        }
        if (count($terms) > 1) {
            foreach ($terms as $idx => $term) {
                $tLike = '%' . $term . '%';
                $stmt->bindValue(':tw_t_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_st_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_a_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_c_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_s_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_ab_' . $idx, $tLike, PDO::PARAM_STR);
                $stmt->bindValue(':tw_tk_' . $idx, $tLike, PDO::PARAM_STR);
            }
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function executeBrowseQuery(
        ?int $yearFrom,
        ?int $yearTo,
        ?string $lang,
        ?string $subject,
        int $availableOnly,
        int $limit,
        int $offset
    ): array {
        $subjectLike = $subject !== null ? ('%' . $subject . '%') : null;

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND (:yf_chk IS NULL OR b.pub_year >= :yf_val)
               AND (:yt_chk IS NULL OR b.pub_year <= :yt_val)
               AND (:lang_chk IS NULL OR b.language = :lang_val)
               AND (:subj_chk IS NULL OR CAST(b.subjects AS CHAR) LIKE :subj_like)
               AND (:avail_only = 0 OR COALESCE(c.available_copies, 0) > 0)'
        );
        $this->bindFacetFilters($countStmt, $yearFrom, $yearTo, $lang, $subject, $subjectLike, $availableOnly);
        $countStmt->execute();
        $totalRow = $countStmt->fetch(PDO::FETCH_ASSOC);
        $total = is_array($totalRow) ? (int) ($totalRow['cnt'] ?? 0) : 0;

        if ($total === 0) {
            return ['items' => [], 'total' => 0];
        }

        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.control_number, b.isbn, b.title, b.subtitle, b.author, b.additional_authors,
                    b.publisher, b.pub_year, b.edition, b.call_number, b.subjects, b.abstract, b.language,
                    b.cover_url, b.ils_biblio_id, b.raw_marc_json, b.popularity_score, b.avg_rating, b.rating_count,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies,
                    b.popularity_score AS relevance_score
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND (:yf_chk IS NULL OR b.pub_year >= :yf_val)
               AND (:yt_chk IS NULL OR b.pub_year <= :yt_val)
               AND (:lang_chk IS NULL OR b.language = :lang_val)
               AND (:subj_chk IS NULL OR CAST(b.subjects AS CHAR) LIKE :subj_like)
               AND (:avail_only = 0 OR COALESCE(c.available_copies, 0) > 0)
             ORDER BY b.popularity_score DESC, b.imported_at DESC, b.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $this->bindFacetFilters($stmt, $yearFrom, $yearTo, $lang, $subject, $subjectLike, $availableOnly);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $items, 'total' => $total];
    }

    private function bindFacetFilters(
        \PDOStatement $stmt,
        ?int $yearFrom,
        ?int $yearTo,
        ?string $lang,
        ?string $subject,
        ?string $subjectLike,
        int $availableOnly
    ): void {
        $stmt->bindValue(':yf_chk', $yearFrom, $yearFrom === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':yf_val', $yearFrom, $yearFrom === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':yt_chk', $yearTo, $yearTo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':yt_val', $yearTo, $yearTo === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':lang_chk', $lang, $lang === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':lang_val', $lang, $lang === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':subj_chk', $subject, $subject === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':subj_like', $subjectLike, $subjectLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':avail_only', $availableOnly, PDO::PARAM_INT);
    }

    /**
     * @return array{languages: list<array<string, mixed>>, years: list<array<string, mixed>>}
     */
    private function buildFacetsSummary(): array
    {
        $langStmt = $this->pdo->prepare(
            'SELECT language AS value, COUNT(*) AS count
             FROM biblios
             WHERE is_active = 1 AND language IS NOT NULL AND language <> \'\'
             GROUP BY language
             ORDER BY count DESC
             LIMIT 10'
        );
        $langStmt->execute();
        /** @var list<array<string, mixed>> $languages */
        $languages = $langStmt->fetchAll(PDO::FETCH_ASSOC);

        $yearStmt = $this->pdo->prepare(
            'SELECT pub_year AS value, COUNT(*) AS count
             FROM biblios
             WHERE is_active = 1 AND pub_year IS NOT NULL
             GROUP BY pub_year
             ORDER BY pub_year DESC
             LIMIT 10'
        );
        $yearStmt->execute();
        /** @var list<array<string, mixed>> $years */
        $years = $yearStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'languages' => $languages,
            'years' => $years,
        ];
    }
}
