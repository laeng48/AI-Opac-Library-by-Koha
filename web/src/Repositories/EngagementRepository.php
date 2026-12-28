<?php

declare(strict_types=1);

namespace App\Repositories;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Repository for Phase 3 UX & Engagement features:
 * - Discovery Hub (New Arrivals, Popular Books, Library News)
 * - Reader Reviews with Admin Moderation
 * - User Tags (Folksonomy)
 * - Shelf Map / Floor Guide
 *
 * 100% PDO prepared statements with distinct bound parameters; MySQL 8.0 + SQLite compatible.
 */
final class EngagementRepository
{
    /** @var list<string> */
    public const ALLOWED_NEWS_CATEGORIES = ['announcement', 'event', 'new_service', 'maintenance'];

    /** @var list<string> */
    public const ALLOWED_REVIEW_STATUSES = ['pending', 'approved', 'rejected'];

    public const MAX_TAG_LENGTH = 40;

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    // =========================================================================
    // 1. Discovery Hub: New Arrivals, Popular Books & Library News
    // =========================================================================

    /**
     * Fetch newest active books (excluding serials/journals) ordered by imported_at DESC, id DESC.
     *
     * @return list<array<string, mixed>>
     */
    public function getNewArrivals(int $limit = 8): array
    {
        $safeLimit = max(1, min(50, $limit));
        $sqlWithHoldings =
            'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                    b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                    b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                    b.imported_at,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND NOT (
                   UPPER(COALESCE(b.item_type, \'\')) IN (\'SERIAL\', \'SERIALS\', \'JOURNAL\', \'JOURNALS\', \'PERIODICAL\', \'PERIODICALS\', \'CR\', \'PER\', \'SER\', \'MAG\', \'MAGAZINE\', \'NEWSPAPER\', \'NP\', \'EJOURNAL\', \'E-JOURNAL\')
                   OR COALESCE(b.item_type, \'\') LIKE \'%วารสาร%\'
                   OR COALESCE(b.item_type, \'\') LIKE \'%นิตยสาร%\'
                   OR COALESCE(b.item_type, \'\') LIKE \'%สิ่งพิมพ์ต่อเนื่อง%\'
                   OR EXISTS (SELECT 1 FROM serial_holdings sh WHERE sh.biblio_id = b.id)
               )
             ORDER BY b.imported_at DESC, b.id DESC
             LIMIT :limit';

        try {
            $stmt = $this->pdo->prepare($sqlWithHoldings);
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (Throwable) {
            // Fallback when serial_holdings table has not yet been migrated
            $stmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                        b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                        b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                        b.imported_at,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1
                   AND NOT (
                       UPPER(COALESCE(b.item_type, \'\')) IN (\'SERIAL\', \'SERIALS\', \'JOURNAL\', \'JOURNALS\', \'PERIODICAL\', \'PERIODICALS\', \'CR\', \'PER\', \'SER\', \'MAG\', \'MAGAZINE\', \'NEWSPAPER\', \'NP\', \'EJOURNAL\', \'E-JOURNAL\')
                       OR COALESCE(b.item_type, \'\') LIKE \'%วารสาร%\'
                       OR COALESCE(b.item_type, \'\') LIKE \'%นิตยสาร%\'
                       OR COALESCE(b.item_type, \'\') LIKE \'%สิ่งพิมพ์ต่อเนื่อง%\'
                   )
                 ORDER BY b.imported_at DESC, b.id DESC
                 LIMIT :limit'
            );
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        }
    }

    /**
     * Fetch newest active journals / serials / periodicals ordered by imported_at DESC, id DESC.
     *
     * @return list<array<string, mixed>>
     */
    public function getNewJournals(int $limit = 8): array
    {
        $safeLimit = max(1, min(50, $limit));
        $sqlWithHoldings =
            'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                    b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                    b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                    b.imported_at,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies,
                    (SELECT sh2.volume_issue FROM serial_holdings sh2 WHERE sh2.biblio_id = b.id ORDER BY sh2.published_date DESC, sh2.id DESC LIMIT 1) AS latest_issue
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
               AND (
                   UPPER(COALESCE(b.item_type, \'\')) IN (\'SERIAL\', \'SERIALS\', \'JOURNAL\', \'JOURNALS\', \'PERIODICAL\', \'PERIODICALS\', \'CR\', \'PER\', \'SER\', \'MAG\', \'MAGAZINE\', \'NEWSPAPER\', \'NP\', \'EJOURNAL\', \'E-JOURNAL\')
                   OR COALESCE(b.item_type, \'\') LIKE \'%วารสาร%\'
                   OR COALESCE(b.item_type, \'\') LIKE \'%นิตยสาร%\'
                   OR COALESCE(b.item_type, \'\') LIKE \'%สิ่งพิมพ์ต่อเนื่อง%\'
                   OR EXISTS (SELECT 1 FROM serial_holdings sh WHERE sh.biblio_id = b.id)
               )
             ORDER BY b.imported_at DESC, b.id DESC
             LIMIT :limit';

        try {
            $stmt = $this->pdo->prepare($sqlWithHoldings);
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (Throwable) {
            $stmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                        b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                        b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                        b.imported_at,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1
                   AND (
                       UPPER(COALESCE(b.item_type, \'\')) IN (\'SERIAL\', \'SERIALS\', \'JOURNAL\', \'JOURNALS\', \'PERIODICAL\', \'PERIODICALS\', \'CR\', \'PER\', \'SER\', \'MAG\', \'MAGAZINE\', \'NEWSPAPER\', \'NP\', \'EJOURNAL\', \'E-JOURNAL\')
                       OR COALESCE(b.item_type, \'\') LIKE \'%วารสาร%\'
                       OR COALESCE(b.item_type, \'\') LIKE \'%นิตยสาร%\'
                       OR COALESCE(b.item_type, \'\') LIKE \'%สิ่งพิมพ์ต่อเนื่อง%\'
                   )
                 ORDER BY b.imported_at DESC, b.id DESC
                 LIMIT :limit'
            );
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        }
    }

    /**
     * Fetch most popular active biblios ordered by popularity_score DESC, avg_rating DESC, id DESC.
     *
     * @return list<array<string, mixed>>
     */
    public function getPopularBooks(int $limit = 8): array
    {
        $safeLimit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                    b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                    b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                    b.imported_at,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
             ORDER BY b.popularity_score DESC, b.avg_rating DESC, b.rating_count DESC, b.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Fetch recommended/featured active biblios for Discovery Hub.
     * Prioritizes well-described, recently published, highly rated books,
     * preferring items not already shown in excluded IDs when catalog size permits.
     *
     * @param list<int> $excludeIds
     * @return list<array<string, mixed>>
     */
    public function getRecommendedBooks(int $limit = 12, array $excludeIds = []): array
    {
        $safeLimit = max(1, min(50, $limit));
        $fetchLimit = min(100, $safeLimit + count($excludeIds));

        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number,
                    b.isbn, b.cover_url, b.language, b.item_type, b.branch_code,
                    b.shelving_location, b.popularity_score, b.avg_rating, b.rating_count,
                    b.imported_at,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.is_active = 1
             ORDER BY
                 CASE WHEN b.cover_url IS NOT NULL AND b.cover_url <> \'\' THEN 1 ELSE 0 END DESC,
                 CASE WHEN b.pub_year IS NOT NULL THEN b.pub_year ELSE 0 END DESC,
                 b.avg_rating DESC,
                 b.popularity_score DESC,
                 b.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $fetchLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($excludeIds === [] || count($rows) <= $safeLimit) {
            return array_slice($rows, 0, $safeLimit);
        }

        $excludeMap = array_fill_keys(array_map('intval', $excludeIds), true);
        $preferred = [];
        $fallback = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (!isset($excludeMap[$id])) {
                $preferred[] = $row;
            } else {
                $fallback[] = $row;
            }
        }

        return array_slice(array_merge($preferred, $fallback), 0, $safeLimit);
    }

    /**
     * List published library news ordered by pinned first, then newest published_at.
     *
     * @return list<array<string, mixed>>
     */
    public function listPublishedNews(int $limit = 6): array
    {
        $safeLimit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT id, title_th, title_en, body_th, body_en, category,
                    is_pinned, is_published, published_at, created_by, created_at, updated_at
             FROM library_news
             WHERE is_published = 1
             ORDER BY is_pinned DESC, published_at DESC, id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * List all library news (published & drafts) for admin management.
     *
     * @return list<array<string, mixed>>
     */
    public function listAllNews(int $limit = 50): array
    {
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.title_th, n.title_en, n.body_th, n.body_en, n.category,
                    n.is_pinned, n.is_published, n.published_at, n.created_by,
                    n.created_at, n.updated_at,
                    u.full_name AS author_name
             FROM library_news n
             LEFT JOIN users u ON u.id = n.created_by
             ORDER BY n.is_pinned DESC, n.published_at DESC, n.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Find a single news item by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findNewsById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.title_th, n.title_en, n.body_th, n.body_en, n.category,
                    n.is_pinned, n.is_published, n.published_at, n.created_by,
                    n.created_at, n.updated_at,
                    u.full_name AS author_name
             FROM library_news n
             LEFT JOIN users u ON u.id = n.created_by
             WHERE n.id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create a new library news record.
     *
     * @param array{
     *     title_th: string,
     *     title_en?: ?string,
     *     body_th: string,
     *     body_en?: ?string,
     *     category?: string,
     *     is_pinned?: bool|int,
     *     is_published?: bool|int,
     *     published_at?: ?string,
     *     created_by?: ?int
     * } $data
     * @return array<string, mixed>
     */
    public function createNews(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $titleTh = trim((string) $data['title_th']);
        $titleEn = isset($data['title_en']) && trim((string) $data['title_en']) !== ''
            ? trim((string) $data['title_en'])
            : null;
        $bodyTh = trim((string) $data['body_th']);
        $bodyEn = isset($data['body_en']) && trim((string) $data['body_en']) !== ''
            ? trim((string) $data['body_en'])
            : null;
        $category = isset($data['category']) && in_array((string) $data['category'], self::ALLOWED_NEWS_CATEGORIES, true)
            ? (string) $data['category']
            : 'announcement';
        $isPinned = !empty($data['is_pinned']) ? 1 : 0;
        $isPublished = !array_key_exists('is_published', $data) || !empty($data['is_published']) ? 1 : 0;
        $publishedAt = isset($data['published_at']) && trim((string) $data['published_at']) !== ''
            ? trim((string) $data['published_at'])
            : $now;
        $createdBy = isset($data['created_by']) && $data['created_by'] !== null ? (int) $data['created_by'] : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO library_news (
                title_th, title_en, body_th, body_en, category,
                is_pinned, is_published, published_at, created_by, created_at, updated_at
             ) VALUES (
                :title_th, :title_en, :body_th, :body_en, :category,
                :is_pinned, :is_published, :published_at, :created_by, :created_at, :updated_at
             )'
        );
        $stmt->bindValue(':title_th', $titleTh, PDO::PARAM_STR);
        $stmt->bindValue(':title_en', $titleEn, $titleEn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':body_th', $bodyTh, PDO::PARAM_STR);
        $stmt->bindValue(':body_en', $bodyEn, $bodyEn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':category', $category, PDO::PARAM_STR);
        $stmt->bindValue(':is_pinned', $isPinned, PDO::PARAM_INT);
        $stmt->bindValue(':is_published', $isPublished, PDO::PARAM_INT);
        $stmt->bindValue(':published_at', $publishedAt, PDO::PARAM_STR);
        $stmt->bindValue(':created_by', $createdBy, $createdBy === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->execute();

        $id = (int) $this->pdo->lastInsertId();
        return $this->findNewsById($id) ?? [
            'id' => $id,
            'title_th' => $titleTh,
            'title_en' => $titleEn,
            'body_th' => $bodyTh,
            'body_en' => $bodyEn,
            'category' => $category,
            'is_pinned' => $isPinned,
            'is_published' => $isPublished,
            'published_at' => $publishedAt,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Update an existing library news record. Returns updated row or null if not found.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function updateNews(int $id, array $data): ?array
    {
        $existing = $this->findNewsById($id);
        if ($existing === null) {
            return null;
        }

        $sets = [];
        $bindings = [];

        if (array_key_exists('title_th', $data)) {
            $sets[] = 'title_th = :title_th';
            $bindings[':title_th'] = [trim((string) $data['title_th']), PDO::PARAM_STR];
        }
        if (array_key_exists('title_en', $data)) {
            $val = $data['title_en'] !== null && trim((string) $data['title_en']) !== ''
                ? trim((string) $data['title_en'])
                : null;
            $sets[] = 'title_en = :title_en';
            $bindings[':title_en'] = [$val, $val === null ? PDO::PARAM_NULL : PDO::PARAM_STR];
        }
        if (array_key_exists('body_th', $data)) {
            $sets[] = 'body_th = :body_th';
            $bindings[':body_th'] = [trim((string) $data['body_th']), PDO::PARAM_STR];
        }
        if (array_key_exists('body_en', $data)) {
            $val = $data['body_en'] !== null && trim((string) $data['body_en']) !== ''
                ? trim((string) $data['body_en'])
                : null;
            $sets[] = 'body_en = :body_en';
            $bindings[':body_en'] = [$val, $val === null ? PDO::PARAM_NULL : PDO::PARAM_STR];
        }
        if (array_key_exists('category', $data)) {
            $cat = (string) $data['category'];
            if (in_array($cat, self::ALLOWED_NEWS_CATEGORIES, true)) {
                $sets[] = 'category = :category';
                $bindings[':category'] = [$cat, PDO::PARAM_STR];
            }
        }
        if (array_key_exists('is_pinned', $data)) {
            $sets[] = 'is_pinned = :is_pinned';
            $bindings[':is_pinned'] = [!empty($data['is_pinned']) ? 1 : 0, PDO::PARAM_INT];
        }
        if (array_key_exists('is_published', $data)) {
            $sets[] = 'is_published = :is_published';
            $bindings[':is_published'] = [!empty($data['is_published']) ? 1 : 0, PDO::PARAM_INT];
        }
        if (array_key_exists('published_at', $data) && is_string($data['published_at']) && trim($data['published_at']) !== '') {
            $sets[] = 'published_at = :published_at';
            $bindings[':published_at'] = [trim($data['published_at']), PDO::PARAM_STR];
        }

        if ($sets === []) {
            return $existing;
        }

        $sets[] = 'updated_at = :updated_at';
        $bindings[':updated_at'] = [date('Y-m-d H:i:s'), PDO::PARAM_STR];
        $bindings[':id'] = [$id, PDO::PARAM_INT];

        $sql = 'UPDATE library_news SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as $param => [$val, $type]) {
            $stmt->bindValue($param, $val, $type);
        }
        $stmt->execute();

        return $this->findNewsById($id);
    }

    /**
     * Delete a library news record by ID.
     */
    public function deleteNews(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM library_news WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // 2. Reader Reviews & Admin Moderation
    // =========================================================================

    /**
     * List ONLY approved reviews for a book. Pending & rejected reviews are NEVER returned here.
     *
     * @return list<array<string, mixed>>
     */
    public function listApprovedReviews(int $biblioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.biblio_id, r.user_id, r.rating, r.review_text, r.status,
                    r.created_at, r.updated_at,
                    u.full_name AS reviewer_name, u.faculty AS reviewer_faculty
             FROM book_reviews r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.biblio_id = :biblio_id AND r.status = \'approved\'
             ORDER BY r.created_at DESC, r.id DESC'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Compute approved review count and average rating for a book.
     *
     * @return array{count: int, avg_rating: float}
     */
    public function getReviewSummary(int $biblioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt, COALESCE(AVG(rating), 0) AS avg_rating
             FROM book_reviews
             WHERE biblio_id = :biblio_id AND status = \'approved\''
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $count = is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
        $avg = is_array($row) && $count > 0 ? round((float) ($row['avg_rating'] ?? 0.0), 2) : 0.0;

        return [
            'count' => $count,
            'avg_rating' => $avg,
        ];
    }

    /**
     * Fetch the current user's own review for a book (any status, so user sees pending/rejected state).
     *
     * @return array<string, mixed>|null
     */
    public function getUserReviewForBiblio(int $biblioId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.biblio_id, r.user_id, r.rating, r.review_text, r.status,
                    r.moderated_by, r.moderated_at, r.created_at, r.updated_at,
                    u.full_name AS reviewer_name
             FROM book_reviews r
             LEFT JOIN users u ON u.id = r.user_id
             WHERE r.biblio_id = :biblio_id AND r.user_id = :user_id
             LIMIT 1'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create or update a user's review for a book. Always sets status = 'pending' for admin moderation.
     *
     * @return array<string, mixed>
     */
    public function upsertReview(int $biblioId, int $userId, int $rating, string $reviewText): array
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $cleanText = trim($reviewText);
        if ($cleanText === '') {
            throw new InvalidArgumentException('Review text cannot be empty.');
        }

        $now = date('Y-m-d H:i:s');
        $existing = $this->getUserReviewForBiblio($biblioId, $userId);

        if ($existing !== null) {
            $reviewId = (int) $existing['id'];
            $stmt = $this->pdo->prepare(
                'UPDATE book_reviews
                 SET rating = :rating,
                     review_text = :review_text,
                     status = \'pending\',
                     moderated_by = NULL,
                     moderated_at = NULL,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $stmt->bindValue(':rating', $rating, PDO::PARAM_INT);
            $stmt->bindValue(':review_text', $cleanText, PDO::PARAM_STR);
            $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
            $stmt->bindValue(':id', $reviewId, PDO::PARAM_INT);
            $stmt->execute();

            $this->syncBiblioRatingStats($biblioId);
            return $this->getUserReviewForBiblio($biblioId, $userId) ?? [
                'id' => $reviewId,
                'biblio_id' => $biblioId,
                'user_id' => $userId,
                'rating' => $rating,
                'review_text' => $cleanText,
                'status' => 'pending',
                'updated_at' => $now,
            ];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO book_reviews (
                biblio_id, user_id, rating, review_text, status, created_at, updated_at
             ) VALUES (
                :biblio_id, :user_id, :rating, :review_text, \'pending\', :created_at, :updated_at
             )'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':rating', $rating, PDO::PARAM_INT);
        $stmt->bindValue(':review_text', $cleanText, PDO::PARAM_STR);
        $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->execute();

        $id = (int) $this->pdo->lastInsertId();
        return $this->getUserReviewForBiblio($biblioId, $userId) ?? [
            'id' => $id,
            'biblio_id' => $biblioId,
            'user_id' => $userId,
            'rating' => $rating,
            'review_text' => $cleanText,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * List reviews for admin moderation queue, optionally filtered by status ('pending'|'approved'|'rejected'|null/'all').
     *
     * @return list<array<string, mixed>>
     */
    public function listReviewsForModeration(?string $status = 'pending', int $limit = 50): array
    {
        $safeLimit = max(1, min(200, $limit));
        $filterStatus = $status !== null && in_array($status, self::ALLOWED_REVIEW_STATUSES, true)
            ? $status
            : null;

        if ($filterStatus !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT r.id, r.biblio_id, r.user_id, r.rating, r.review_text, r.status,
                        r.moderated_by, r.moderated_at, r.created_at, r.updated_at,
                        b.title AS book_title, b.call_number AS book_call_number,
                        u.full_name AS reviewer_name, u.username AS reviewer_username,
                        m.full_name AS moderator_name
                 FROM book_reviews r
                 INNER JOIN biblios b ON b.id = r.biblio_id
                 INNER JOIN users u ON u.id = r.user_id
                 LEFT JOIN users m ON m.id = r.moderated_by
                 WHERE r.status = :status
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT :limit'
            );
            $stmt->bindValue(':status', $filterStatus, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT r.id, r.biblio_id, r.user_id, r.rating, r.review_text, r.status,
                        r.moderated_by, r.moderated_at, r.created_at, r.updated_at,
                        b.title AS book_title, b.call_number AS book_call_number,
                        u.full_name AS reviewer_name, u.username AS reviewer_username,
                        m.full_name AS moderator_name
                 FROM book_reviews r
                 INNER JOIN biblios b ON b.id = r.biblio_id
                 INNER JOIN users u ON u.id = r.user_id
                 LEFT JOIN users m ON m.id = r.moderated_by
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT :limit'
            );
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        }

        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Approve or reject a review. Returns updated review row or null if review ID not found.
     *
     * @return array<string, mixed>|null
     */
    public function moderateReview(int $reviewId, string $status, int $adminId): ?array
    {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Moderation status must be approved or rejected.');
        }

        $findStmt = $this->pdo->prepare(
            'SELECT id, biblio_id FROM book_reviews WHERE id = :id LIMIT 1'
        );
        $findStmt->bindValue(':id', $reviewId, PDO::PARAM_INT);
        $findStmt->execute();
        $found = $findStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($found)) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE book_reviews
             SET status = :status,
                 moderated_by = :moderated_by,
                 moderated_at = :moderated_at,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':moderated_by', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':moderated_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':id', $reviewId, PDO::PARAM_INT);
        $stmt->execute();

        $this->syncBiblioRatingStats((int) $found['biblio_id']);

        $afterStmt = $this->pdo->prepare(
            'SELECT r.id, r.biblio_id, r.user_id, r.rating, r.review_text, r.status,
                    r.moderated_by, r.moderated_at, r.created_at, r.updated_at,
                    b.title AS book_title,
                    u.full_name AS reviewer_name,
                    m.full_name AS moderator_name
             FROM book_reviews r
             LEFT JOIN biblios b ON b.id = r.biblio_id
             LEFT JOIN users u ON u.id = r.user_id
             LEFT JOIN users m ON m.id = r.moderated_by
             WHERE r.id = :id
             LIMIT 1'
        );
        $afterStmt->bindValue(':id', $reviewId, PDO::PARAM_INT);
        $afterStmt->execute();
        $row = $afterStmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Synchronize biblios.avg_rating and biblios.rating_count from approved book_reviews.
     */
    private function syncBiblioRatingStats(int $biblioId): void
    {
        try {
            $summary = $this->getReviewSummary($biblioId);
            $stmt = $this->pdo->prepare(
                'UPDATE biblios
                 SET avg_rating = :avg_rating, rating_count = :rating_count
                 WHERE id = :id'
            );
            $stmt->bindValue(':avg_rating', $summary['avg_rating']);
            $stmt->bindValue(':rating_count', $summary['count'], PDO::PARAM_INT);
            $stmt->bindValue(':id', $biblioId, PDO::PARAM_INT);
            $stmt->execute();
        } catch (Throwable) {
            // Non-fatal in case biblios stats columns are unavailable in a minimal test schema
        }
    }

    // =========================================================================
    // 3. User Tags (Folksonomy)
    // =========================================================================

    /**
     * Normalize and validate a user tag. Returns null if empty, contains control chars, or exceeds 40 chars.
     */
    public static function normalizeTag(string $rawTag): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/u', $rawTag) === 1) {
            return null;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($rawTag));
        if (!is_string($collapsed) || $collapsed === '') {
            return null;
        }

        if (mb_strlen($collapsed, 'UTF-8') > self::MAX_TAG_LENGTH) {
            return null;
        }

        return $collapsed;
    }

    /**
     * List approved tags for a book, grouped by tag with count and whether currentUserId added it.
     *
     * @return list<array{tag: string, count: int, mine: bool}>
     */
    public function listTagsForBiblio(int $biblioId, ?int $currentUserId = null): array
    {
        if ($currentUserId !== null && $currentUserId > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT tag,
                        COUNT(*) AS tag_count,
                        MAX(CASE WHEN user_id = :uid THEN 1 ELSE 0 END) AS is_mine
                 FROM book_tags
                 WHERE biblio_id = :biblio_id AND status = \'approved\'
                 GROUP BY tag
                 ORDER BY tag_count DESC, tag ASC'
            );
            $stmt->bindValue(':uid', $currentUserId, PDO::PARAM_INT);
            $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT tag,
                        COUNT(*) AS tag_count,
                        0 AS is_mine
                 FROM book_tags
                 WHERE biblio_id = :biblio_id AND status = \'approved\'
                 GROUP BY tag
                 ORDER BY tag_count DESC, tag ASC'
            );
            $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        }

        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'tag' => (string) $row['tag'],
                'count' => (int) ($row['tag_count'] ?? 0),
                'mine' => !empty($row['is_mine']),
            ];
        }
        return $result;
    }

    /**
     * Add a tag for a book by a user (idempotent if user already added the same tag).
     *
     * @return array{tag: string, created: bool}
     */
    public function addTag(int $biblioId, int $userId, string $tag): array
    {
        $normalized = self::normalizeTag($tag);
        if ($normalized === null) {
            throw new InvalidArgumentException('Tag must be 1 to 40 characters without control characters.');
        }

        $checkStmt = $this->pdo->prepare(
            'SELECT id FROM book_tags
             WHERE biblio_id = :biblio_id AND user_id = :user_id AND tag = :tag
             LIMIT 1'
        );
        $checkStmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $checkStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $checkStmt->bindValue(':tag', $normalized, PDO::PARAM_STR);
        $checkStmt->execute();

        if ($checkStmt->fetch(PDO::FETCH_ASSOC) !== false) {
            return ['tag' => $normalized, 'created' => false];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO book_tags (biblio_id, user_id, tag, status, created_at)
             VALUES (:biblio_id, :user_id, :tag, \'approved\', :created_at)'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':tag', $normalized, PDO::PARAM_STR);
        $stmt->bindValue(':created_at', date('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->execute();

        return ['tag' => $normalized, 'created' => true];
    }

    /**
     * Remove a tag added by the specified user on the specified book.
     */
    public function deleteTag(int $biblioId, int $userId, string $tag): bool
    {
        $normalized = self::normalizeTag($tag);
        if ($normalized === null) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM book_tags
             WHERE biblio_id = :biblio_id AND user_id = :user_id AND tag = :tag'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':tag', $normalized, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // 4. Shelf Map / Floor Guide
    // =========================================================================

    /**
     * List all active shelf map zones, falling back to built-in default zones if the DB table is empty.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveShelfZones(): array
    {
        $rows = [];
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, branch_code, floor_number, zone_code, zone_name_th, zone_name_en,
                        call_prefix_start, call_prefix_end, location_keyword,
                        map_x, map_y, description_th, description_en, is_active
                 FROM shelf_map_zones
                 WHERE is_active = 1
                 ORDER BY floor_number ASC, map_x ASC, zone_code ASC'
            );
            $stmt->execute();
            /** @var list<array<string, mixed>> $fetched */
            $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rows = $fetched;
        } catch (Throwable) {
            $rows = [];
        }

        if ($rows === []) {
            return self::defaultShelfZones();
        }

        return array_map(static fn (array $z): array => self::formatZoneRow($z), $rows);
    }

    /**
     * Resolve a book's shelf zone from its call_number, shelving_location, and branch_code.
     *
     * @return array{matched_zone: ?array<string, mixed>, all_zones: list<array<string, mixed>>}
     */
    public function resolveShelfLocation(
        ?string $callNumber,
        ?string $shelvingLocation,
        ?string $branchCode
    ): array {
        $allZones = $this->listActiveShelfZones();
        $cn = strtoupper(trim((string) ($callNumber ?? '')));
        $loc = strtoupper(trim((string) ($shelvingLocation ?? '')));
        $branch = strtoupper(trim((string) ($branchCode ?? '')));

        // Order candidates so branch-matching zones are checked before generic (branch_code === null) zones
        $orderedZones = $allZones;
        usort($orderedZones, static function (array $a, array $b) use ($branch): int {
            $aBranch = strtoupper(trim((string) ($a['branch_code'] ?? '')));
            $bBranch = strtoupper(trim((string) ($b['branch_code'] ?? '')));
            $aScore = ($branch !== '' && $aBranch === $branch) ? 0 : ($aBranch === '' ? 1 : 2);
            $bScore = ($branch !== '' && $bBranch === $branch) ? 0 : ($bBranch === '' ? 1 : 2);
            if ($aScore !== $bScore) {
                return $aScore <=> $bScore;
            }
            return ((int) $a['floor_number']) <=> ((int) $b['floor_number']);
        });

        $matchedZone = null;

        // Pass 1: Special Reference / Thesis keywords in shelving_location or call_number
        if ($loc !== '' || $cn !== '') {
            foreach ($orderedZones as $zone) {
                $start = strtoupper(trim((string) ($zone['call_prefix_start'] ?? '')));
                $end = strtoupper(trim((string) ($zone['call_prefix_end'] ?? '')));
                $isSpecialZone = !ctype_digit($start) && strlen($start) > 2;
                if (!$isSpecialZone) {
                    continue;
                }
                if ($this->matchesZoneKeywords($zone, $loc, $cn)) {
                    $matchedZone = $zone;
                    break;
                }
            }
        }

        // Pass 2: Call Number range match (Dewey 000-999 or LC A-Z)
        if ($matchedZone === null && $cn !== '') {
            if (preg_match('/^(\d{1,3})/', $cn, $deweyMatch) === 1) {
                $deweyNum = (int) $deweyMatch[1];
                foreach ($orderedZones as $zone) {
                    $start = trim((string) ($zone['call_prefix_start'] ?? ''));
                    $end = trim((string) ($zone['call_prefix_end'] ?? ''));
                    if (ctype_digit($start) && ctype_digit($end)) {
                        if ($deweyNum >= (int) $start && $deweyNum <= (int) $end) {
                            $matchedZone = $zone;
                            break;
                        }
                    }
                }
            } elseif (preg_match('/^([A-Z])/', $cn, $lcMatch) === 1) {
                $firstLetter = $lcMatch[1];
                foreach ($orderedZones as $zone) {
                    $start = strtoupper(trim((string) ($zone['call_prefix_start'] ?? '')));
                    $end = strtoupper(trim((string) ($zone['call_prefix_end'] ?? '')));
                    if (preg_match('/^[A-Z]{1,2}$/', $start) === 1 && preg_match('/^[A-Z]{1,2}$/', $end) === 1) {
                        if ($firstLetter >= $start[0] && $firstLetter <= $end[0]) {
                            $matchedZone = $zone;
                            break;
                        }
                    }
                }
            }
        }

        // Pass 3: Fallback match by shelving_location keyword
        if ($matchedZone === null && $loc !== '') {
            foreach ($orderedZones as $zone) {
                if ($this->matchesZoneKeywords($zone, $loc, '')) {
                    $matchedZone = $zone;
                    break;
                }
            }
        }

        return [
            'matched_zone' => $matchedZone,
            'all_zones' => $allZones,
        ];
    }

    /**
     * @param array<string, mixed> $zone
     */
    private function matchesZoneKeywords(array $zone, string $upperLoc, string $upperCn): bool
    {
        $rawKeywords = trim((string) ($zone['location_keyword'] ?? ''));
        if ($rawKeywords === '') {
            return false;
        }

        $keywords = array_filter(array_map('trim', explode(',', $rawKeywords)), static fn (string $k): bool => $k !== '');
        foreach ($keywords as $kw) {
            $upperKw = mb_strtoupper($kw, 'UTF-8');
            if ($upperLoc !== '' && str_contains(mb_strtoupper($upperLoc, 'UTF-8'), $upperKw)) {
                return true;
            }
            if ($upperCn !== '' && (str_starts_with(mb_strtoupper($upperCn, 'UTF-8'), $upperKw) || str_contains(mb_strtoupper($upperCn, 'UTF-8'), $upperKw))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalize a shelf_map_zones row and defend against Windows PowerShell pipe
     * UTF-8 corruption (3+ consecutive '?' characters) by substituting the clean
     * built-in UTF-8 default for that zone_code.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatZoneRow(array $row): array
    {
        $zoneCode = (string) ($row['zone_code'] ?? '');
        $default = self::defaultShelfZonesByCode()[$zoneCode] ?? null;

        $zoneNameTh = (string) ($row['zone_name_th'] ?? '');
        $zoneNameEn = $row['zone_name_en'] ?? null;
        $locationKeyword = $row['location_keyword'] ?? null;
        $descriptionTh = $row['description_th'] ?? null;
        $descriptionEn = $row['description_en'] ?? null;

        if ($default !== null) {
            if (self::hasCorruptedEncoding($zoneNameTh)) {
                $zoneNameTh = (string) $default['zone_name_th'];
            }
            if (is_string($zoneNameEn) && self::hasCorruptedEncoding($zoneNameEn)) {
                $zoneNameEn = $default['zone_name_en'];
            }
            if (is_string($locationKeyword) && self::hasCorruptedEncoding($locationKeyword)) {
                $locationKeyword = $default['location_keyword'];
            }
            if (is_string($descriptionTh) && self::hasCorruptedEncoding($descriptionTh)) {
                $descriptionTh = $default['description_th'];
            }
            if (is_string($descriptionEn) && self::hasCorruptedEncoding($descriptionEn)) {
                $descriptionEn = $default['description_en'];
            }
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'branch_code' => $row['branch_code'] ?? null,
            'floor_number' => (int) ($row['floor_number'] ?? 1),
            'zone_code' => $zoneCode,
            'zone_name_th' => $zoneNameTh,
            'zone_name_en' => $zoneNameEn,
            'call_prefix_start' => (string) ($row['call_prefix_start'] ?? ''),
            'call_prefix_end' => (string) ($row['call_prefix_end'] ?? ''),
            'location_keyword' => $locationKeyword,
            'map_x' => (int) ($row['map_x'] ?? 50),
            'map_y' => (int) ($row['map_y'] ?? 50),
            'description_th' => $descriptionTh,
            'description_en' => $descriptionEn,
            'is_active' => !array_key_exists('is_active', $row) || !empty($row['is_active']),
        ];
    }

    /**
     * Detect 3+ consecutive question marks indicating UTF-8 corruption (e.g. PowerShell pipe mangling).
     */
    private static function hasCorruptedEncoding(string $value): bool
    {
        return str_contains($value, '???');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function defaultShelfZonesByCode(): array
    {
        $indexed = [];
        foreach (self::defaultShelfZones() as $zone) {
            $indexed[(string) $zone['zone_code']] = $zone;
        }
        return $indexed;
    }

    /**
     * Built-in default floor guide zones used when shelf_map_zones table is empty.
     *
     * @return list<array<string, mixed>>
     */
    public static function defaultShelfZones(): array
    {
        return [
            [
                'id' => 1,
                'branch_code' => null,
                'floor_number' => 1,
                'zone_code' => 'FL1-LC-AH',
                'zone_name_th' => 'โซนหนังสือหมวด A–H (มนุษยศาสตร์และสังคมศาสตร์)',
                'zone_name_en' => 'LC Zone A–H (General Works, History & Social Sciences)',
                'call_prefix_start' => 'A',
                'call_prefix_end' => 'H',
                'location_keyword' => 'FL1,FLOOR1,GENERAL,SOCIAL',
                'map_x' => 25,
                'map_y' => 42,
                'description_th' => 'ชั้น 1 ฝั่งตะวันตก: หมวด A–H ครอบคลุมความรู้ทั่วไป ปรัชญา ศาสนา ประวัติศาสตร์ และสังคมศาสตร์',
                'description_en' => 'Floor 1 West Wing: LC Classes A–H covering General Works, Philosophy, History, and Social Sciences.',
                'is_active' => true,
            ],
            [
                'id' => 2,
                'branch_code' => null,
                'floor_number' => 1,
                'zone_code' => 'FL1-REF-THESIS',
                'zone_name_th' => 'โซนหนังสืออ้างอิงและวิทยานิพนธ์',
                'zone_name_en' => 'Reference & Thesis Zone',
                'call_prefix_start' => 'REF',
                'call_prefix_end' => 'THESIS',
                'location_keyword' => 'REF,REFERENCE,THESIS,DISSERTATION,อ้างอิง,วิทยานิพนธ์',
                'map_x' => 75,
                'map_y' => 42,
                'description_th' => 'ชั้น 1 ฝั่งตะวันออก: หนังสืออ้างอิง พจนานุกรม สารานุกรม วิทยานิพนธ์ และงานวิจัย (ใช้ภายในห้องสมุด)',
                'description_en' => 'Floor 1 East Wing: Reference materials, encyclopedias, theses, and dissertations (in-library use).',
                'is_active' => true,
            ],
            [
                'id' => 3,
                'branch_code' => null,
                'floor_number' => 2,
                'zone_code' => 'FL2-LC-JQ',
                'zone_name_th' => 'โซนหนังสือหมวด J–Q (รัฐศาสตร์ กฎหมาย ภาษา และวิทยาศาสตร์)',
                'zone_name_en' => 'LC Zone J–Q (Political Science, Law, Literature & Science)',
                'call_prefix_start' => 'J',
                'call_prefix_end' => 'Q',
                'location_keyword' => 'FL2,FLOOR2,SCIENCE,LAW',
                'map_x' => 28,
                'map_y' => 48,
                'description_th' => 'ชั้น 2 ฝั่งตะวันตก: หมวด J–Q ครอบคลุมรัฐศาสตร์ กฎหมาย การศึกษา ดนตรี ศิลปกรรม ภาษา และวิทยาศาสตร์',
                'description_en' => 'Floor 2 West Wing: LC Classes J–Q covering Political Science, Law, Education, Arts, Literature, and Science.',
                'is_active' => true,
            ],
            [
                'id' => 4,
                'branch_code' => null,
                'floor_number' => 2,
                'zone_code' => 'FL2-DDC-04',
                'zone_name_th' => 'โซนระบบดิวอี้ 000–499 (วิทยาการคอมพิวเตอร์ ปรัชญา และสังคมศาสตร์)',
                'zone_name_en' => 'Dewey Zone 000–499 (CS, Philosophy, Social Sciences & Language)',
                'call_prefix_start' => '000',
                'call_prefix_end' => '499',
                'location_keyword' => 'DDC1,DEWEY000',
                'map_x' => 72,
                'map_y' => 48,
                'description_th' => 'ชั้น 2 ฝั่งตะวันออก: หมวดทศนิยมดิวอี้ 000–499 วิทยาการคอมพิวเตอร์ สารสนเทศ ปรัชญา ศาสนา และภาษาศาสตร์',
                'description_en' => 'Floor 2 East Wing: Dewey Decimal 000–499 covering Computer Science, Philosophy, Religion, Social Sciences, and Language.',
                'is_active' => true,
            ],
            [
                'id' => 5,
                'branch_code' => null,
                'floor_number' => 3,
                'zone_code' => 'FL3-LC-RZ',
                'zone_name_th' => 'โซนหนังสือหมวด R–Z (แพทยศาสตร์ เกษตรศาสตร์ วิศวกรรมศาสตร์ และเทคโนโลยี)',
                'zone_name_en' => 'LC Zone R–Z (Medicine, Agriculture, Engineering & Technology)',
                'call_prefix_start' => 'R',
                'call_prefix_end' => 'Z',
                'location_keyword' => 'FL3,FLOOR3,TECH,ENGINEERING,MED',
                'map_x' => 28,
                'map_y' => 52,
                'description_th' => 'ชั้น 3 ฝั่งตะวันตก: หมวด R–Z ครอบคลุมแพทยศาสตร์ เกษตรศาสตร์ วิศวกรรมศาสตร์ เทคโนโลยี และบรรณารักษศาสตร์',
                'description_en' => 'Floor 3 West Wing: LC Classes R–Z covering Medicine, Agriculture, Engineering, Technology, and Bibliography.',
                'is_active' => true,
            ],
            [
                'id' => 6,
                'branch_code' => null,
                'floor_number' => 3,
                'zone_code' => 'FL3-DDC-59',
                'zone_name_th' => 'โซนระบบดิวอี้ 500–999 (วิทยาศาสตร์ เทคโนโลยี ศิลปะ วรรณคดี และประวัติศาสตร์)',
                'zone_name_en' => 'Dewey Zone 500–999 (Science, Technology, Arts & History)',
                'call_prefix_start' => '500',
                'call_prefix_end' => '999',
                'location_keyword' => 'DDC2,DEWEY500',
                'map_x' => 72,
                'map_y' => 52,
                'description_th' => 'ชั้น 3 ฝั่งตะวันออก: หมวดทศนิยมดิวอี้ 500–999 วิทยาศาสตร์บริสุทธิ์ เทคโนโลยี แพทยศาสตร์ ศิลปะ และประวัติศาสตร์',
                'description_en' => 'Floor 3 East Wing: Dewey Decimal 500–999 covering Pure Science, Technology, Arts, Literature, and History.',
                'is_active' => true,
            ],
        ];
    }
}
