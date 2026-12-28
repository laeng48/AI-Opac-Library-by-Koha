<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOStatement;

/**
 * Lightweight in-memory PDO test double for unit tests when live MySQL is unavailable.
 * Used strictly in tests/ — NEVER in production src/.
 */
final class InMemoryOpacPdo extends PDO
{
    /** @var array<int, array<string, mixed>> */
    public array $users = [];

    /** @var array<int, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<int, array<string, mixed>> */
    public array $interests = [];

    /** @var array<int, array<string, mixed>> */
    public array $marcJobs = [];

    /** @var array<int, array<string, mixed>> */
    public array $biblios = [];

    /** @var array<int, array<string, mixed>> */
    public array $ilsCache = [];

    /** @var array<int, array<string, mixed>> */
    public array $searchLogs = [];

    /** @var array<int, array<string, mixed>> */
    public array $interactions = [];

    /** @var array<int, array<string, mixed>> */
    public array $ratings = [];

    /** @var array<int, array<string, mixed>> */
    public array $bookmarks = [];

    /** @var array<int, array<string, mixed>> */
    public array $notifications = [];

    /** @var array<int, array<string, mixed>> */
    public array $trainingRuns = [];

    /** @var array<int, array<string, mixed>> */
    public array $readingLists = [];

    /** @var array<int, array<string, mixed>> */
    public array $readingListItems = [];

    /** @var array<int, array<string, mixed>> */
    public array $courseReserves = [];

    /** @var array<int, array<string, mixed>> */
    public array $serialHoldings = [];

    /** @var array<string, string> */
    public array $kohaSyncSettings = [];

    /** @var array<int, array<string, mixed>> */
    public array $kohaSyncRuns = [];

    /** @var array<int, array<string, mixed>> */
    public array $libraryNews = [];

    /** @var array<int, array<string, mixed>> */
    public array $bookReviews = [];

    /** @var array<int, array<string, mixed>> */
    public array $bookTags = [];

    /** @var array<int, array<string, mixed>> */
    public array $shelfMapZones = [];

    /** @var list<string> */
    public array $executedSqlLog = [];

    private int $nextUserId = 1;
    private int $nextSessionId = 1;
    private int $nextInterestId = 1;
    private int $nextJobId = 1;
    private int $nextSearchLogId = 1;
    private int $nextInteractionId = 1;
    private int $nextRatingId = 1;
    private int $nextBookmarkId = 1;
    private int $nextNotificationId = 1;
    private int $nextReadingListId = 1;
    private int $nextReadingListItemId = 1;
    private int $nextCourseReserveId = 1;
    private int $nextSerialHoldingId = 1;
    private int $nextKohaSyncRunId = 1;
    private int $nextNewsId = 1;
    private int $nextReviewId = 1;
    private int $nextTagId = 1;
    private int $nextBiblioAutoId = 1000;
    private int $lastInsertIdValue = 0;
    private bool $txActive = false;

    public function __construct()
    {
        // Intentionally skip parent::__construct() to avoid network/driver dependency in offline unit tests
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new InMemoryOpacStatement($this, $query);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->lastInsertIdValue;
    }

    public function setLastInsertId(int $id): void
    {
        $this->lastInsertIdValue = $id;
    }

    public function beginTransaction(): bool
    {
        $this->txActive = true;
        return true;
    }

    public function commit(): bool
    {
        $this->txActive = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->txActive = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->txActive;
    }

    public function allocateUserId(): int
    {
        return $this->nextUserId++;
    }

    public function allocateSessionId(): int
    {
        return $this->nextSessionId++;
    }

    public function allocateInterestId(): int
    {
        return $this->nextInterestId++;
    }

    public function allocateJobId(): int
    {
        return $this->nextJobId++;
    }

    public function allocateSearchLogId(): int
    {
        return $this->nextSearchLogId++;
    }

    public function allocateInteractionId(): int
    {
        return $this->nextInteractionId++;
    }

    public function allocateRatingId(): int
    {
        return $this->nextRatingId++;
    }

    public function allocateBookmarkId(): int
    {
        return $this->nextBookmarkId++;
    }

    public function allocateNotificationId(): int
    {
        return $this->nextNotificationId++;
    }

    public function allocateReadingListId(): int
    {
        return $this->nextReadingListId++;
    }

    public function allocateReadingListItemId(): int
    {
        return $this->nextReadingListItemId++;
    }

    public function allocateCourseReserveId(): int
    {
        return $this->nextCourseReserveId++;
    }

    public function allocateSerialHoldingId(): int
    {
        return $this->nextSerialHoldingId++;
    }

    public function allocateKohaSyncRunId(): int
    {
        return $this->nextKohaSyncRunId++;
    }

    public function allocateBiblioId(): int
    {
        while (isset($this->biblios[$this->nextBiblioAutoId])) {
            $this->nextBiblioAutoId++;
        }
        return $this->nextBiblioAutoId++;
    }

    public function allocateNewsId(): int
    {
        return $this->nextNewsId++;
    }

    public function allocateReviewId(): int
    {
        return $this->nextReviewId++;
    }

    public function allocateTagId(): int
    {
        return $this->nextTagId++;
    }

    /**
     * Helper for tests to seed a biblio record.
     *
     * @param array<string, mixed> $overrides
     */
    public function seedBiblio(int $id, array $overrides = []): void
    {
        $this->biblios[$id] = array_merge([
            'id' => $id,
            'control_number' => 'CTRL-' . $id,
            'isbn' => '97861600000' . $id,
            'title' => 'Sample Book ' . $id,
            'subtitle' => null,
            'author' => 'Author ' . $id,
            'additional_authors' => '[]',
            'publisher' => 'University Press',
            'pub_year' => 2024,
            'edition' => '1st ed.',
            'call_number' => 'QA76.' . $id,
            'subjects' => '["Artificial Intelligence"]',
            'abstract' => 'Abstract for sample book ' . $id,
            'language' => 'th',
            'item_type' => 'BOOK',
            'branch_code' => 'MAIN',
            'shelving_location' => 'FL2',
            'cover_url' => null,
            'ils_biblio_id' => (string) $id,
            'raw_marc_json' => '{"leader":"00100nam a2200049 a 4500","fields":[]}',
            'searchable_tokenized_text' => 'Sample Book ' . $id,
            'qdrant_point_id' => null,
            'popularity_score' => 1.0,
            'avg_rating' => 4.5,
            'rating_count' => 10,
            'is_active' => 1,
            'imported_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], $overrides);
    }
}

final class InMemoryOpacStatement extends PDOStatement
{
    /** @var array<string|int, mixed> */
    private array $bindings = [];

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    private int $cursor = 0;
    private int $affectedRows = 0;

    public function __construct(
        private readonly InMemoryOpacPdo $db,
        private readonly string $sql
    ) {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        if (is_array($params)) {
            foreach ($params as $k => $v) {
                $this->bindings[$k] = $v;
            }
        }

        $this->rows = [];
        $this->cursor = 0;
        $this->affectedRows = 0;
        $normalized = preg_replace('/\s+/', ' ', trim($this->sql)) ?? '';
        $this->db->executedSqlLog[] = $normalized;

        if ($normalized === 'SELECT 1 AS ok') {
            $this->rows = [['ok' => 1]];
            return true;
        }

        // Users & Auth
        if (str_starts_with($normalized, 'INSERT INTO users')) {
            $ldapUid = (string) $this->bindings[':ldap_uid'];
            $existingId = null;
            foreach ($this->db->users as $id => $u) {
                if ($u['ldap_uid'] === $ldapUid) {
                    $existingId = $id;
                    break;
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            if ($existingId !== null) {
                $existing = $this->db->users[$existingId];
                $this->db->users[$existingId] = array_merge($existing, [
                    'username' => (string) $this->bindings[':username'],
                    'full_name' => (string) $this->bindings[':full_name'],
                    'email' => $this->bindings[':email'],
                    'faculty' => $this->bindings[':faculty'],
                    'department' => $this->bindings[':department'],
                    'user_type' => (string) $this->bindings[':user_type'],
                    'role' => $existing['role'] === 'admin' ? 'admin' : (string) $this->bindings[':role'],
                    'last_login_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->db->setLastInsertId($existingId);
            } else {
                $id = $this->db->allocateUserId();
                $this->db->users[$id] = [
                    'id' => $id,
                    'ldap_uid' => $ldapUid,
                    'username' => (string) $this->bindings[':username'],
                    'full_name' => (string) $this->bindings[':full_name'],
                    'email' => $this->bindings[':email'],
                    'faculty' => $this->bindings[':faculty'],
                    'department' => $this->bindings[':department'],
                    'user_type' => (string) $this->bindings[':user_type'],
                    'role' => (string) $this->bindings[':role'],
                    'koha_patron_id' => null,
                    'koha_cardnumber' => null,
                    'koha_linked_at' => null,
                    'qdrant_user_point_id' => null,
                    'onboarding_completed' => 0,
                    'pdpa_consent_at' => null,
                    'is_active' => 1,
                    'last_login_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->db->setLastInsertId($id);
            }
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM users WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                $this->rows = [$this->db->users[$id]];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM users WHERE ldap_uid = :ldap_uid')) {
            $ldapUid = (string) $this->bindings[':ldap_uid'];
            foreach ($this->db->users as $u) {
                if ($u['ldap_uid'] === $ldapUid) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'FROM users WHERE username = :username')) {
            $username = (string) $this->bindings[':username'];
            foreach ($this->db->users as $u) {
                if ($u['username'] === $username) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'FROM users WHERE koha_patron_id = :koha_patron_id')) {
            $kohaPatronId = (int) $this->bindings[':koha_patron_id'];
            foreach ($this->db->users as $u) {
                if (isset($u['koha_patron_id']) && (int) $u['koha_patron_id'] === $kohaPatronId) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE users SET koha_patron_id = :koha_patron_id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                $this->db->users[$id]['koha_patron_id'] = (int) $this->bindings[':koha_patron_id'];
                $this->db->users[$id]['koha_cardnumber'] = (string) $this->bindings[':koha_cardnumber'];
                $this->db->users[$id]['koha_linked_at'] = gmdate('Y-m-d H:i:s');
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE users SET last_login_at = NOW() WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                $this->db->users[$id]['last_login_at'] = gmdate('Y-m-d H:i:s');
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE users SET koha_patron_id = NULL')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                $this->db->users[$id]['koha_patron_id'] = null;
                $this->db->users[$id]['koha_cardnumber'] = null;
                $this->db->users[$id]['koha_linked_at'] = null;
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE users SET pdpa_consent_at')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                if ($this->db->users[$id]['pdpa_consent_at'] === null) {
                    $this->db->users[$id]['pdpa_consent_at'] = gmdate('Y-m-d H:i:s');
                }
                $this->db->users[$id]['onboarding_completed'] = 1;
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT IGNORE INTO user_interests')) {
            $userId = (int) $this->bindings[':user_id'];
            $keyword = (string) $this->bindings[':keyword'];
            foreach ($this->db->interests as $row) {
                if ($row['user_id'] === $userId && $row['keyword'] === $keyword) {
                    return true;
                }
            }
            $id = $this->db->allocateInterestId();
            $this->db->interests[$id] = [
                'id' => $id,
                'user_id' => $userId,
                'keyword' => $keyword,
                'qdrant_interest_point_id' => null,
                'notify_new_arrivals' => 1,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'SELECT ') && str_contains($normalized, 'FROM user_interests WHERE user_id = :user_id')) {
            $userId = (int) $this->bindings[':user_id'];
            $kw = $this->bindings[':keyword'] ?? null;
            foreach ($this->db->interests as $row) {
                if ($row['user_id'] === $userId && ($kw === null || $row['keyword'] === (string) $kw)) {
                    $this->rows[] = $row;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO user_interests')) {
            $userId = (int) $this->bindings[':user_id'];
            $keyword = (string) $this->bindings[':keyword'];
            $notify = (int) ($this->bindings[':notify'] ?? 1);
            foreach ($this->db->interests as $id => $row) {
                if ($row['user_id'] === $userId && $row['keyword'] === $keyword) {
                    $this->db->interests[$id]['notify_new_arrivals'] = $notify;
                    $this->affectedRows = 1;
                    return true;
                }
            }
            $id = $this->db->allocateInterestId();
            $this->db->interests[$id] = [
                'id' => $id,
                'user_id' => $userId,
                'keyword' => $keyword,
                'qdrant_interest_point_id' => null,
                'notify_new_arrivals' => $notify,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_interests WHERE id = :id AND user_id = :user_id')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->interests[$id]) && $this->db->interests[$id]['user_id'] === $userId) {
                unset($this->db->interests[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_interests WHERE user_id = :user_id AND keyword = :keyword')) {
            $userId = (int) $this->bindings[':user_id'];
            $keyword = (string) $this->bindings[':keyword'];
            foreach ($this->db->interests as $id => $row) {
                if ($row['user_id'] === $userId && $row['keyword'] === $keyword) {
                    unset($this->db->interests[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Bookmarks
        if (str_starts_with($normalized, 'INSERT INTO bookmarks')) {
            $userId = (int) $this->bindings[':user_id'];
            $biblioId = (int) $this->bindings[':biblio_id'];
            $note = $this->bindings[':note'] ?? null;
            foreach ($this->db->bookmarks as $id => $bm) {
                if ($bm['user_id'] === $userId && $bm['biblio_id'] === $biblioId) {
                    $this->db->bookmarks[$id]['note'] = $note;
                    $this->affectedRows = 1;
                    return true;
                }
            }
            $id = $this->db->allocateBookmarkId();
            $this->db->bookmarks[$id] = [
                'id' => $id,
                'user_id' => $userId,
                'biblio_id' => $biblioId,
                'note' => $note,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'SELECT ') && str_contains($normalized, 'FROM bookmarks WHERE user_id = :user_id AND biblio_id = :biblio_id')) {
            $userId = (int) $this->bindings[':user_id'];
            $biblioId = (int) $this->bindings[':biblio_id'];
            foreach ($this->db->bookmarks as $bm) {
                if ($bm['user_id'] === $userId && $bm['biblio_id'] === $biblioId) {
                    $this->rows = [$bm];
                    break;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'FROM bookmarks bm INNER JOIN biblios b')) {
            $userId = (int) $this->bindings[':user_id'];
            $limit = (int) ($this->bindings[':limit'] ?? 50);
            $offset = (int) ($this->bindings[':offset'] ?? 0);
            $matched = [];
            foreach (array_reverse(array_values($this->db->bookmarks)) as $bm) {
                if ($bm['user_id'] === $userId && isset($this->db->biblios[$bm['biblio_id']])) {
                    $b = $this->db->biblios[$bm['biblio_id']];
                    $matched[] = array_merge($bm, [
                        'title' => $b['title'],
                        'subtitle' => $b['subtitle'],
                        'author' => $b['author'],
                        'pub_year' => $b['pub_year'],
                        'call_number' => $b['call_number'],
                        'isbn' => $b['isbn'],
                        'language' => $b['language'],
                        'cover_url' => $b['cover_url'],
                        'avg_rating' => $b['avg_rating'],
                        'rating_count' => $b['rating_count'],
                    ]);
                }
            }
            $this->rows = array_slice($matched, $offset, $limit);
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) AS cnt FROM bookmarks WHERE user_id = :user_id') {
            $userId = (int) $this->bindings[':user_id'];
            $cnt = 0;
            foreach ($this->db->bookmarks as $bm) {
                if ($bm['user_id'] === $userId) {
                    $cnt++;
                }
            }
            $this->rows = [['cnt' => $cnt]];
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM bookmarks WHERE user_id = :user_id AND biblio_id = :biblio_id')) {
            $userId = (int) $this->bindings[':user_id'];
            $biblioId = (int) $this->bindings[':biblio_id'];
            foreach ($this->db->bookmarks as $id => $bm) {
                if ($bm['user_id'] === $userId && $bm['biblio_id'] === $biblioId) {
                    unset($this->db->bookmarks[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Notifications
        if (str_contains($normalized, 'FROM notifications n LEFT JOIN biblios b')) {
            $userId = (int) $this->bindings[':user_id'];
            $limit = (int) ($this->bindings[':limit'] ?? 30);
            $matched = [];
            foreach (array_reverse(array_values($this->db->notifications)) as $n) {
                if ($n['user_id'] === $userId) {
                    $bid = $n['biblio_id'] ?? null;
                    $b = ($bid !== null && isset($this->db->biblios[(int) $bid])) ? $this->db->biblios[(int) $bid] : null;
                    $n['book_title'] = $b['title'] ?? null;
                    $n['book_call_number'] = $b['call_number'] ?? null;
                    $matched[] = $n;
                }
            }
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) AS cnt FROM notifications WHERE user_id = :user_id AND is_read = 0') {
            $userId = (int) $this->bindings[':user_id'];
            $cnt = 0;
            foreach ($this->db->notifications as $n) {
                if ($n['user_id'] === $userId && (int) $n['is_read'] === 0) {
                    $cnt++;
                }
            }
            $this->rows = [['cnt' => $cnt]];
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :user_id')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->notifications[$id]) && $this->db->notifications[$id]['user_id'] === $userId) {
                $this->db->notifications[$id]['is_read'] = 1;
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND is_read = 0')) {
            $userId = (int) $this->bindings[':user_id'];
            foreach ($this->db->notifications as $id => $n) {
                if ($n['user_id'] === $userId && (int) $n['is_read'] === 0) {
                    $this->db->notifications[$id]['is_read'] = 1;
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Interaction Events & Ratings
        if (str_starts_with($normalized, 'INSERT INTO interaction_events')) {
            $id = $this->db->allocateInteractionId();
            $this->db->interactions[$id] = [
                'id' => $id,
                'user_id' => $this->bindings[':user_id'] ?? null,
                'session_hash' => (string) $this->bindings[':session_hash'],
                'search_log_id' => $this->bindings[':search_log_id'] ?? null,
                'biblio_id' => (int) $this->bindings[':biblio_id'],
                'event_type' => (string) $this->bindings[':event_type'],
                'dwell_seconds' => (int) ($this->bindings[':dwell_seconds'] ?? 0),
                'rank_position' => $this->bindings[':rank_position'] ?? null,
                'metadata_json' => $this->bindings[':metadata_json'] ?? null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE biblios SET popularity_score')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $delta = (float) $this->bindings[':delta'];
            if (isset($this->db->biblios[$bid])) {
                $this->db->biblios[$bid]['popularity_score'] = max(0.0, (float) $this->db->biblios[$bid]['popularity_score'] + $delta);
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO ai_ratings')) {
            $id = $this->db->allocateRatingId();
            $this->db->ratings[$id] = [
                'id' => $id,
                'user_id' => $this->bindings[':user_id'] ?? null,
                'session_hash' => $this->bindings[':session_hash'] ?? null,
                'search_log_id' => $this->bindings[':search_log_id'] ?? null,
                'biblio_id' => $this->bindings[':biblio_id'] ?? null,
                'feedback_target' => (string) $this->bindings[':feedback_target'],
                'rating' => (int) $this->bindings[':rating'],
                'comment' => $this->bindings[':comment'] ?? null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM ai_ratings WHERE biblio_id = :biblio_id')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $sum = 0;
            $cnt = 0;
            foreach ($this->db->ratings as $r) {
                if ((int) ($r['biblio_id'] ?? 0) === $bid) {
                    $sum += (int) $r['rating'];
                    $cnt++;
                }
            }
            $this->rows = [['avg_rating' => $cnt > 0 ? round($sum / $cnt, 2) : 0.0, 'rating_count' => $cnt]];
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE biblios SET avg_rating = :avg_rating')) {
            $bid = (int) ($this->bindings[':biblio_id'] ?? $this->bindings[':id'] ?? 0);
            if (isset($this->db->biblios[$bid])) {
                $this->db->biblios[$bid]['avg_rating'] = (float) $this->bindings[':avg_rating'];
                $this->db->biblios[$bid]['rating_count'] = (int) $this->bindings[':rating_count'];
                $this->affectedRows = 1;
            }
            return true;
        }

        // User Search History (list & PDPA delete)
        if ($normalized === 'SELECT COUNT(*) AS cnt FROM search_logs WHERE user_id = :user_id') {
            $userId = (int) $this->bindings[':user_id'];
            $cnt = 0;
            foreach ($this->db->searchLogs as $log) {
                if ((int) ($log['user_id'] ?? 0) === $userId) {
                    $cnt++;
                }
            }
            $this->rows = [['cnt' => $cnt]];
            return true;
        }

        if (str_contains($normalized, 'FROM search_logs WHERE user_id = :user_id AND (:filter_chk IS NULL')) {
            $userId = (int) $this->bindings[':user_id'];
            $like = $this->bindings[':filter_like'] ?? null;
            $needle = is_string($like) ? trim($like, '%') : '';
            $matched = [];
            foreach (array_reverse(array_values($this->db->searchLogs)) as $log) {
                if ((int) ($log['user_id'] ?? 0) !== $userId) {
                    continue;
                }
                if ($needle !== '' && stripos((string) $log['query_text'], $needle) === false) {
                    continue;
                }
                $matched[] = $log;
            }
            if (str_starts_with($normalized, 'SELECT COUNT(*) AS cnt')) {
                $this->rows = [['cnt' => count($matched)]];
            } else {
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM search_logs WHERE id = :id AND user_id = :user_id')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->searchLogs[$id]) && (int) ($this->db->searchLogs[$id]['user_id'] ?? 0) === $userId) {
                unset($this->db->searchLogs[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM search_logs WHERE user_id = :user_id')) {
            $userId = (int) $this->bindings[':user_id'];
            foreach ($this->db->searchLogs as $id => $log) {
                if ((int) ($log['user_id'] ?? 0) === $userId) {
                    unset($this->db->searchLogs[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Sessions
        if (str_starts_with($normalized, 'INSERT INTO user_sessions')) {
            $id = $this->db->allocateSessionId();
            $this->db->sessions[$id] = [
                'id' => $id,
                'user_id' => (int) $this->bindings[':user_id'],
                'token_hash' => (string) $this->bindings[':token_hash'],
                'ip_address' => (string) $this->bindings[':ip_address'],
                'user_agent' => (string) $this->bindings[':user_agent'],
                'expires_at' => (string) $this->bindings[':expires_at'],
                'last_activity_at' => (string) $this->bindings[':last_activity_at'],
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM user_sessions s INNER JOIN users u')) {
            $tokenHash = (string) $this->bindings[':token_hash'];
            foreach ($this->db->sessions as $s) {
                if ($s['token_hash'] === $tokenHash && isset($this->db->users[$s['user_id']])) {
                    $u = $this->db->users[$s['user_id']];
                    $this->rows = [array_merge($u, [
                        'session_id' => $s['id'],
                        'user_id' => $s['user_id'],
                        'token_hash' => $s['token_hash'],
                        'expires_at' => $s['expires_at'],
                        'last_activity_at' => $s['last_activity_at'],
                    ])];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE user_sessions SET')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->sessions[$id])) {
                $this->db->sessions[$id]['token_hash'] = (string) $this->bindings[':new_token_hash'];
                $this->db->sessions[$id]['ip_address'] = (string) $this->bindings[':ip_address'];
                $this->db->sessions[$id]['user_agent'] = (string) $this->bindings[':user_agent'];
                $this->db->sessions[$id]['expires_at'] = (string) $this->bindings[':expires_at'];
                $this->db->sessions[$id]['last_activity_at'] = (string) $this->bindings[':last_activity_at'];
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_sessions WHERE token_hash = :token_hash')) {
            $hash = (string) $this->bindings[':token_hash'];
            foreach ($this->db->sessions as $id => $s) {
                if ($s['token_hash'] === $hash) {
                    unset($this->db->sessions[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_sessions WHERE user_id = :user_id')) {
            $userId = (int) $this->bindings[':user_id'];
            foreach ($this->db->sessions as $id => $s) {
                if ($s['user_id'] === $userId) {
                    unset($this->db->sessions[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_sessions WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->sessions[$id])) {
                unset($this->db->sessions[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM user_sessions WHERE expires_at <= :now')) {
            $now = (string) $this->bindings[':now'];
            foreach ($this->db->sessions as $id => $s) {
                if ($s['expires_at'] <= $now) {
                    unset($this->db->sessions[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // MARC Import Jobs
        if (str_starts_with($normalized, 'INSERT INTO marc_import_jobs')) {
            $id = $this->db->allocateJobId();
            $this->db->marcJobs[$id] = [
                'id' => $id,
                'filename' => (string) $this->bindings[':filename'],
                'stored_path' => (string) $this->bindings[':stored_path'],
                'uploaded_by' => $this->bindings[':uploaded_by'],
                'status' => (string) $this->bindings[':status'],
                'total_records' => 0,
                'inserted_count' => 0,
                'updated_count' => 0,
                'failed_count' => 0,
                'error_details' => null,
                'started_at' => null,
                'finished_at' => null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM marc_import_jobs j LEFT JOIN users u') && str_contains($normalized, 'WHERE j.id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->marcJobs[$id])) {
                $job = $this->db->marcJobs[$id];
                $uid = $job['uploaded_by'];
                $job['uploaded_by_username'] = ($uid !== null && isset($this->db->users[(int) $uid]))
                    ? $this->db->users[(int) $uid]['username']
                    : null;
                $this->rows = [$job];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM marc_import_jobs j LEFT JOIN users u') && str_contains($normalized, 'LIMIT :limit OFFSET :offset')) {
            $limit = (int) $this->bindings[':limit'];
            $offset = (int) $this->bindings[':offset'];
            $all = array_reverse(array_values($this->db->marcJobs));
            foreach (array_slice($all, $offset, $limit) as $job) {
                $uid = $job['uploaded_by'];
                $job['uploaded_by_username'] = ($uid !== null && isset($this->db->users[(int) $uid]))
                    ? $this->db->users[(int) $uid]['username']
                    : null;
                $this->rows[] = $job;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE marc_import_jobs SET status = :status')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->marcJobs[$id])) {
                $this->db->marcJobs[$id]['status'] = (string) $this->bindings[':status'];
                $this->db->marcJobs[$id]['error_details'] = (string) $this->bindings[':error_details'];
                $this->db->marcJobs[$id]['finished_at'] = gmdate('Y-m-d H:i:s');
                $this->affectedRows = 1;
            }
            return true;
        }

        // ILS Availability Cache
        if (str_contains($normalized, 'FROM ils_availability_cache WHERE biblio_id = :biblio_id')) {
            $bid = (int) $this->bindings[':biblio_id'];
            if (isset($this->db->ilsCache[$bid])) {
                $this->rows = [$this->db->ilsCache[$bid]];
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO ils_availability_cache')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $this->db->ilsCache[$bid] = [
                'biblio_id' => $bid,
                'status_json' => (string) $this->bindings[':status_json'],
                'available_copies' => (int) $this->bindings[':available_copies'],
                'total_copies' => (int) $this->bindings[':total_copies'],
                'cached_at' => (string) $this->bindings[':cached_at'],
            ];
            $this->affectedRows = 1;
            return true;
        }

        // Search Logs
        if (str_starts_with($normalized, 'INSERT INTO search_logs')) {
            $id = $this->db->allocateSearchLogId();
            $this->db->searchLogs[$id] = [
                'id' => $id,
                'user_id' => $this->bindings[':user_id'] ?? null,
                'session_hash' => (string) $this->bindings[':session_hash'],
                'query_text' => (string) $this->bindings[':query_text'],
                'normalized_query' => $this->bindings[':normalized_query'] ?? null,
                'search_mode' => (string) $this->bindings[':search_mode'],
                'filters_json' => $this->bindings[':filters_json'] ?? null,
                'result_count' => (int) $this->bindings[':result_count'],
                'top_biblio_ids' => $this->bindings[':top_biblio_ids'] ?? null,
                'ai_response_text' => $this->bindings[':ai_response_text'] ?? null,
                'response_time_ms' => $this->bindings[':response_time_ms'] ?? null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        // Biblios Queries
        if (str_contains($normalized, 'FROM biblios WHERE id = :id AND is_active = 1')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->biblios[$id]) && (int) $this->db->biblios[$id]['is_active'] === 1) {
                $this->rows = [$this->db->biblios[$id]];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1 AND b.id IN (')) {
            foreach ($this->bindings as $bid) {
                $id = (int) $bid;
                if (isset($this->db->biblios[$id]) && (int) $this->db->biblios[$id]['is_active'] === 1) {
                    $this->rows[] = $this->enrichBiblioWithCache($this->db->biblios[$id]);
                }
            }
            return true;
        }

        if (str_contains($normalized, 'FROM biblios WHERE is_active = 1 AND id <> :exclude_id')) {
            $excludeId = (int) $this->bindings[':exclude_id'];
            $limit = (int) ($this->bindings[':limit'] ?? 6);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['id'] === $excludeId || (int) $b['is_active'] !== 1) {
                    continue;
                }
                $matched[] = $b;
            }
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        if (str_contains($normalized, 'FROM biblios WHERE is_active = 1 AND (') && str_contains($normalized, 'title LIKE :contains_title')) {
            $needle = trim((string) $this->bindings[':contains_title'], '%');
            $limit = (int) ($this->bindings[':limit'] ?? 8);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                if (stripos((string) $b['title'], $needle) !== false || stripos((string) ($b['author'] ?? ''), $needle) !== false) {
                    $matched[] = $b;
                }
            }
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        // Virtual Shelf Browser: single target biblio with cache
        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.id = :id AND b.is_active = 1')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->biblios[$id]) && (int) $this->db->biblios[$id]['is_active'] === 1) {
                $this->rows = [$this->enrichBiblioWithCache($this->db->biblios[$id])];
            }
            return true;
        }

        // Virtual Shelf Browser: previous by call_number
        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1')
            && str_contains($normalized, 'b.call_number < :cn_lt')) {
            $cnLt = (string) $this->bindings[':cn_lt'];
            $cnEq = (string) $this->bindings[':cn_eq'];
            $idLt = (int) $this->bindings[':id_lt'];
            $limit = (int) ($this->bindings[':limit'] ?? 5);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                $cn = trim((string) ($b['call_number'] ?? ''));
                if ($cn === '') {
                    continue;
                }
                if (strcmp($cn, $cnLt) < 0 || ($cn === $cnEq && (int) $b['id'] < $idLt)) {
                    $matched[] = $this->enrichBiblioWithCache($b);
                }
            }
            usort($matched, static fn (array $a, array $b): int => strcmp((string) $b['call_number'], (string) $a['call_number']) ?: ((int) $b['id'] <=> (int) $a['id']));
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        // Virtual Shelf Browser: next by call_number
        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1')
            && str_contains($normalized, 'b.call_number > :cn_gt')) {
            $cnGt = (string) $this->bindings[':cn_gt'];
            $cnEq = (string) $this->bindings[':cn_eq'];
            $idGt = (int) $this->bindings[':id_gt'];
            $limit = (int) ($this->bindings[':limit'] ?? 5);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                $cn = trim((string) ($b['call_number'] ?? ''));
                if ($cn === '') {
                    continue;
                }
                if (strcmp($cn, $cnGt) > 0 || ($cn === $cnEq && (int) $b['id'] > $idGt)) {
                    $matched[] = $this->enrichBiblioWithCache($b);
                }
            }
            usort($matched, static fn (array $a, array $b): int => strcmp((string) $a['call_number'], (string) $b['call_number']) ?: ((int) $a['id'] <=> (int) $b['id']));
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        // Virtual Shelf Browser: fallback prev/next by id
        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1 AND b.id < :id_lt')) {
            $idLt = (int) $this->bindings[':id_lt'];
            $limit = (int) ($this->bindings[':limit'] ?? 5);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] === 1 && (int) $b['id'] < $idLt) {
                    $matched[] = $this->enrichBiblioWithCache($b);
                }
            }
            usort($matched, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1 AND b.id > :id_gt')) {
            $idGt = (int) $this->bindings[':id_gt'];
            $limit = (int) ($this->bindings[':limit'] ?? 5);
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] === 1 && (int) $b['id'] > $idGt) {
                    $matched[] = $this->enrichBiblioWithCache($b);
                }
            }
            usort($matched, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        // Discovery Hub: New Books (excluding serials) vs New Journals (serials only)
        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1')
            && (str_contains($normalized, 'AND NOT (UPPER(COALESCE(b.item_type') || str_contains($normalized, 'AND (UPPER(COALESCE(b.item_type')
                || str_contains($normalized, 'AND NOT ( UPPER(COALESCE(b.item_type') || str_contains($normalized, 'AND ( UPPER(COALESCE(b.item_type'))) {
            $journalsOnly = str_contains($normalized, 'AND (UPPER(COALESCE(b.item_type') || str_contains($normalized, 'AND ( UPPER(COALESCE(b.item_type');
            $limit = (int) ($this->bindings[':limit'] ?? 14);
            $serialTypes = ['SERIAL', 'SERIALS', 'JOURNAL', 'JOURNALS', 'PERIODICAL', 'PERIODICALS', 'CR', 'PER', 'SER', 'MAG', 'MAGAZINE', 'NEWSPAPER', 'NP', 'EJOURNAL', 'E-JOURNAL'];
            $serialBiblioIds = [];
            foreach ($this->db->serialHoldings as $sh) {
                $serialBiblioIds[(int) ($sh['biblio_id'] ?? 0)] = (string) ($sh['volume_issue'] ?? '');
            }
            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) ($b['is_active'] ?? 1) !== 1) {
                    continue;
                }
                $it = strtoupper(trim((string) ($b['item_type'] ?? '')));
                $rawIt = (string) ($b['item_type'] ?? '');
                $rawMarc = (string) ($b['raw_marc_json'] ?? '');
                $marcIsSerial = false;
                if ($rawMarc !== '') {
                    if (str_contains($rawMarc, '"022"')) {
                        $marcIsSerial = true;
                    } else {
                        $decodedMarc = json_decode($rawMarc, true);
                        $ldr = is_array($decodedMarc) ? (string) ($decodedMarc['leader'] ?? '') : '';
                        if (strlen($ldr) >= 8 && strtolower($ldr[7]) === 's') {
                            $marcIsSerial = true;
                        }
                    }
                }
                $isSerial = in_array($it, $serialTypes, true)
                    || str_contains($rawIt, 'วารสาร')
                    || str_contains($rawIt, 'นิตยสาร')
                    || str_contains($rawIt, 'สิ่งพิมพ์ต่อเนื่อง')
                    || $marcIsSerial
                    || isset($serialBiblioIds[(int) $b['id']]);
                if ($journalsOnly && !$isSerial) {
                    continue;
                }
                if (!$journalsOnly && $isSerial) {
                    continue;
                }
                $row = $this->enrichBiblioWithCache($b);
                if ($journalsOnly && isset($serialBiblioIds[(int) $b['id']])) {
                    $row['latest_issue'] = $serialBiblioIds[(int) $b['id']];
                }
                $matched[] = $row;
            }
            usort($matched, static fn (array $a, array $b): int => strcmp((string) ($b['imported_at'] ?? ''), (string) ($a['imported_at'] ?? '')) ?: ((int) $b['id'] <=> (int) $a['id']));
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1')) {
            $isCount = str_starts_with($normalized, 'SELECT COUNT(*) AS cnt');
            $q = (string) ($this->bindings[':q_match'] ?? trim((string) ($this->bindings[':lk_title'] ?? ''), '%'));
            $yf = $this->bindings[':yf_val'] ?? null;
            $yt = $this->bindings[':yt_val'] ?? null;
            $lang = $this->bindings[':lang_val'] ?? null;
            $subj = $this->bindings[':subj_chk'] ?? null;
            $availOnly = (int) ($this->bindings[':avail_only'] ?? 0);
            $itemType = $this->bindings[':item_type_val'] ?? null;
            $branchVal = $this->bindings[':branch_val'] ?? null;
            $locVal = $this->bindings[':loc_val'] ?? null;

            $matchAdvClause = function (array $b, string $prefix): ?bool {
                $t = $this->bindings[':' . $prefix . '_t'] ?? null;
                if ($t !== null) {
                    $needle = trim((string) $t, '%');
                    return stripos((string) $b['title'], $needle) !== false || stripos((string) ($b['subtitle'] ?? ''), $needle) !== false;
                }
                $a = $this->bindings[':' . $prefix . '_a'] ?? null;
                if ($a !== null) {
                    $needle = trim((string) $a, '%');
                    return stripos((string) ($b['author'] ?? ''), $needle) !== false || stripos((string) ($b['additional_authors'] ?? ''), $needle) !== false;
                }
                $s = $this->bindings[':' . $prefix . '_s'] ?? null;
                if ($s !== null) {
                    $needle = trim((string) $s, '%');
                    return stripos((string) ($b['subjects'] ?? ''), $needle) !== false;
                }
                $i = $this->bindings[':' . $prefix . '_i'] ?? null;
                if ($i !== null) {
                    $needle = trim((string) $i, '%');
                    return stripos((string) ($b['isbn'] ?? ''), $needle) !== false;
                }
                $c = $this->bindings[':' . $prefix . '_c'] ?? null;
                if ($c !== null) {
                    $needle = trim((string) $c, '%');
                    return stripos((string) ($b['call_number'] ?? ''), $needle) !== false;
                }
                $allT = $this->bindings[':' . $prefix . '_all_t'] ?? null;
                if ($allT !== null) {
                    $needle = trim((string) $allT, '%');
                    $hay = (string) $b['title'] . ' ' . (string) ($b['subtitle'] ?? '') . ' ' . (string) ($b['author'] ?? '')
                        . ' ' . (string) ($b['call_number'] ?? '') . ' ' . (string) ($b['isbn'] ?? '')
                        . ' ' . (string) ($b['subjects'] ?? '') . ' ' . (string) ($b['abstract'] ?? '')
                        . ' ' . (string) ($b['searchable_tokenized_text'] ?? '');
                    return stripos($hay, $needle) !== false;
                }
                return null;
            };

            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                $adv1 = $matchAdvClause($b, 'adv1');
                $adv2 = $matchAdvClause($b, 'adv2');
                if ($adv1 !== null || $adv2 !== null) {
                    if ($adv1 !== null && $adv2 !== null) {
                        if (str_contains($normalized, ') OR (')) {
                            if (!($adv1 || $adv2)) {
                                continue;
                            }
                        } elseif (str_contains($normalized, ') AND NOT (')) {
                            if (!($adv1 && !$adv2)) {
                                continue;
                            }
                        } else {
                            if (!($adv1 && $adv2)) {
                                continue;
                            }
                        }
                    } elseif ($adv1 !== null && !$adv1) {
                        continue;
                    } elseif ($adv2 !== null) {
                        if (str_contains($normalized, 'AND (NOT (')) {
                            if ($adv2) {
                                continue;
                            }
                        } elseif (!$adv2) {
                            continue;
                        }
                    }
                } elseif ($q !== '') {
                    $haystack = strtolower(
                        (string) $b['title'] . ' '
                        . (string) ($b['subtitle'] ?? '') . ' '
                        . (string) ($b['author'] ?? '') . ' '
                        . (string) ($b['call_number'] ?? '') . ' '
                        . (string) ($b['isbn'] ?? '') . ' '
                        . (string) ($b['subjects'] ?? '') . ' '
                        . (string) ($b['abstract'] ?? '') . ' '
                        . (string) ($b['searchable_tokenized_text'] ?? '')
                    );
                    $qLower = strtolower($q);
                    if (!str_contains($haystack, $qLower)) {
                        $terms = array_values(array_filter(preg_split('/\s+/u', $qLower) ?: []));
                        $allMatched = $terms !== [];
                        foreach ($terms as $t) {
                            if (!str_contains($haystack, $t)) {
                                $allMatched = false;
                                break;
                            }
                        }
                        if (!$allMatched) {
                            continue;
                        }
                    }
                }
                if ($yf !== null && (int) ($b['pub_year'] ?? 0) < (int) $yf) {
                    continue;
                }
                if ($yt !== null && (int) ($b['pub_year'] ?? 0) > (int) $yt) {
                    continue;
                }
                if ($lang !== null && (string) ($b['language'] ?? '') !== (string) $lang) {
                    continue;
                }
                if ($subj !== null && stripos((string) ($b['subjects'] ?? ''), (string) $subj) === false) {
                    continue;
                }
                if ($itemType !== null && (string) ($b['item_type'] ?? '') !== (string) $itemType) {
                    continue;
                }
                if ($branchVal !== null && (string) ($b['branch_code'] ?? '') !== (string) $branchVal) {
                    continue;
                }
                if ($locVal !== null && (string) ($b['shelving_location'] ?? '') !== (string) $locVal) {
                    continue;
                }
                $enriched = $this->enrichBiblioWithCache($b);
                if ($availOnly === 1 && (int) $enriched['available_copies'] <= 0) {
                    continue;
                }
                $enriched['relevance_score'] = 1.5;
                $matched[] = $enriched;
            }

            if ($isCount) {
                $this->rows = [['cnt' => count($matched)]];
            } else {
                if (str_contains($normalized, 'ORDER BY b.pub_year DESC')) {
                    usort($matched, static fn (array $a, array $b): int => ((int) ($b['pub_year'] ?? 0) <=> (int) ($a['pub_year'] ?? 0)) ?: ((int) $b['id'] <=> (int) $a['id']));
                } elseif (str_contains($normalized, 'ORDER BY CASE WHEN b.pub_year IS NULL')) {
                    usort($matched, static fn (array $a, array $b): int => ((int) ($a['pub_year'] ?? 9999) <=> (int) ($b['pub_year'] ?? 9999)) ?: ((int) $a['id'] <=> (int) $b['id']));
                } elseif (str_contains($normalized, 'ORDER BY b.title ASC')) {
                    usort($matched, static fn (array $a, array $b): int => strcasecmp((string) $a['title'], (string) $b['title']) ?: ((int) $a['id'] <=> (int) $b['id']));
                } elseif (str_contains($normalized, 'ORDER BY b.avg_rating DESC')) {
                    usort($matched, static fn (array $a, array $b): int => ((float) ($b['avg_rating'] ?? 0) <=> (float) ($a['avg_rating'] ?? 0)) ?: ((int) $b['id'] <=> (int) $a['id']));
                } elseif (str_contains($normalized, 'ORDER BY b.imported_at DESC')) {
                    usort($matched, static fn (array $a, array $b): int => strcmp((string) $b['imported_at'], (string) $a['imported_at']) ?: ((int) $b['id'] <=> (int) $a['id']));
                }
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
            }
            return true;
        }

        if (str_contains($normalized, 'GROUP BY item_type')) {
            $counts = [];
            foreach ($this->db->biblios as $b) {
                $v = (string) ($b['item_type'] ?? '');
                if ($v !== '') {
                    $counts[$v] = ($counts[$v] ?? 0) + 1;
                }
            }
            foreach ($counts as $val => $cnt) {
                $this->rows[] = ['value' => $val, 'count' => $cnt];
            }
            return true;
        }

        if (str_contains($normalized, 'GROUP BY branch_code')) {
            $counts = [];
            foreach ($this->db->biblios as $b) {
                $v = (string) ($b['branch_code'] ?? '');
                if ($v !== '') {
                    $counts[$v] = ($counts[$v] ?? 0) + 1;
                }
            }
            foreach ($counts as $val => $cnt) {
                $this->rows[] = ['value' => $val, 'count' => $cnt];
            }
            return true;
        }

        if (str_contains($normalized, 'GROUP BY shelving_location')) {
            $counts = [];
            foreach ($this->db->biblios as $b) {
                $v = (string) ($b['shelving_location'] ?? '');
                if ($v !== '') {
                    $counts[$v] = ($counts[$v] ?? 0) + 1;
                }
            }
            foreach ($counts as $val => $cnt) {
                $this->rows[] = ['value' => $val, 'count' => $cnt];
            }
            return true;
        }

        // Reading Lists & Items
        if (str_starts_with($normalized, 'INSERT INTO reading_lists')) {
            $id = $this->db->allocateReadingListId();
            $now = gmdate('Y-m-d H:i:s');
            $this->db->readingLists[$id] = [
                'id' => $id,
                'user_id' => (int) $this->bindings[':user_id'],
                'name' => (string) $this->bindings[':name'],
                'description' => $this->bindings[':description'] ?? null,
                'is_public' => (int) ($this->bindings[':is_public'] ?? 0),
                'share_token' => (string) $this->bindings[':share_token'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM reading_lists rl LEFT JOIN reading_list_items rli')) {
            $userId = (int) $this->bindings[':user_id'];
            foreach (array_reverse(array_values($this->db->readingLists)) as $rl) {
                if ((int) $rl['user_id'] !== $userId) {
                    continue;
                }
                $cnt = 0;
                foreach ($this->db->readingListItems as $item) {
                    if ((int) $item['list_id'] === (int) $rl['id']) {
                        $cnt++;
                    }
                }
                $rl['item_count'] = $cnt;
                $this->rows[] = $rl;
            }
            return true;
        }

        if (str_starts_with($normalized, 'SELECT ') && str_contains($normalized, 'FROM reading_lists WHERE id = :id AND user_id = :user_id')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->readingLists[$id]) && (int) $this->db->readingLists[$id]['user_id'] === $userId) {
                $this->rows = [$this->db->readingLists[$id]];
            }
            return true;
        }

        if (str_starts_with($normalized, 'SELECT ') && str_contains($normalized, 'FROM reading_lists WHERE id = :id LIMIT 1')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->readingLists[$id])) {
                $this->rows = [$this->db->readingLists[$id]];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM reading_lists rl LEFT JOIN users u ON u.id = rl.user_id WHERE rl.share_token = :share_token AND rl.is_public = 1')) {
            $token = (string) $this->bindings[':share_token'];
            foreach ($this->db->readingLists as $rl) {
                if ((string) $rl['share_token'] === $token && (int) $rl['is_public'] === 1) {
                    $uid = (int) $rl['user_id'];
                    $rl['owner_name'] = isset($this->db->users[$uid]) ? $this->db->users[$uid]['full_name'] : null;
                    $this->rows = [$rl];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE reading_lists SET name = :name')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->readingLists[$id]) && (int) $this->db->readingLists[$id]['user_id'] === $userId) {
                $this->db->readingLists[$id]['name'] = (string) $this->bindings[':name'];
                $this->db->readingLists[$id]['description'] = $this->bindings[':description'] ?? null;
                $this->db->readingLists[$id]['is_public'] = (int) $this->bindings[':is_public'];
                $this->db->readingLists[$id]['updated_at'] = gmdate('Y-m-d H:i:s');
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE reading_lists SET updated_at = NOW() WHERE id = :list_id')) {
            $id = (int) $this->bindings[':list_id'];
            if (isset($this->db->readingLists[$id])) {
                $this->db->readingLists[$id]['updated_at'] = gmdate('Y-m-d H:i:s');
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM reading_lists WHERE id = :id AND user_id = :user_id')) {
            $id = (int) $this->bindings[':id'];
            $userId = (int) $this->bindings[':user_id'];
            if (isset($this->db->readingLists[$id]) && (int) $this->db->readingLists[$id]['user_id'] === $userId) {
                unset($this->db->readingLists[$id]);
                foreach ($this->db->readingListItems as $iid => $it) {
                    if ((int) $it['list_id'] === $id) {
                        unset($this->db->readingListItems[$iid]);
                    }
                }
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO reading_list_items')) {
            $listId = (int) $this->bindings[':list_id'];
            $biblioId = (int) $this->bindings[':biblio_id'];
            $note = $this->bindings[':note'] ?? null;
            $sortOrder = (int) ($this->bindings[':sort_order'] ?? 0);
            foreach ($this->db->readingListItems as $iid => $it) {
                if ((int) $it['list_id'] === $listId && (int) $it['biblio_id'] === $biblioId) {
                    $this->db->readingListItems[$iid]['note'] = $note;
                    $this->db->readingListItems[$iid]['sort_order'] = $sortOrder;
                    $this->affectedRows = 1;
                    return true;
                }
            }
            $id = $this->db->allocateReadingListItemId();
            $this->db->readingListItems[$id] = [
                'id' => $id,
                'list_id' => $listId,
                'biblio_id' => $biblioId,
                'note' => $note,
                'sort_order' => $sortOrder,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM reading_list_items rli INNER JOIN biblios b')) {
            $listId = (int) $this->bindings[':list_id'];
            foreach ($this->db->readingListItems as $it) {
                if ((int) $it['list_id'] !== $listId) {
                    continue;
                }
                $bid = (int) $it['biblio_id'];
                if (!isset($this->db->biblios[$bid]) || (int) $this->db->biblios[$bid]['is_active'] !== 1) {
                    continue;
                }
                $b = $this->enrichBiblioWithCache($this->db->biblios[$bid]);
                $this->rows[] = array_merge($b, [
                    'item_id' => $it['id'],
                    'list_id' => $it['list_id'],
                    'biblio_id' => $bid,
                    'note' => $it['note'],
                    'sort_order' => $it['sort_order'],
                    'added_at' => $it['created_at'],
                ]);
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM reading_list_items WHERE list_id = :list_id AND biblio_id = :biblio_id')) {
            $listId = (int) $this->bindings[':list_id'];
            $biblioId = (int) $this->bindings[':biblio_id'];
            foreach ($this->db->readingListItems as $iid => $it) {
                if ((int) $it['list_id'] === $listId && (int) $it['biblio_id'] === $biblioId) {
                    unset($this->db->readingListItems[$iid]);
                    $this->affectedRows = 1;
                }
            }
            return true;
        }

        // Course Reserves
        if (str_starts_with($normalized, 'INSERT INTO course_reserves')) {
            $id = $this->db->allocateCourseReserveId();
            $this->db->courseReserves[$id] = [
                'id' => $id,
                'course_code' => (string) $this->bindings[':course_code'],
                'course_name' => (string) $this->bindings[':course_name'],
                'instructor_name' => (string) $this->bindings[':instructor_name'],
                'department' => $this->bindings[':department'] ?? null,
                'semester' => (string) $this->bindings[':semester'],
                'biblio_id' => (int) $this->bindings[':biblio_id'],
                'note' => $this->bindings[':note'] ?? null,
                'is_active' => (int) ($this->bindings[':is_active'] ?? 1),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM course_reserves cr LEFT JOIN biblios b ON b.id = cr.biblio_id WHERE cr.id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->courseReserves[$id])) {
                $cr = $this->db->courseReserves[$id];
                $b = $this->db->biblios[(int) $cr['biblio_id']] ?? null;
                $cr['book_title'] = $b['title'] ?? null;
                $cr['book_author'] = $b['author'] ?? null;
                $cr['book_call_number'] = $b['call_number'] ?? null;
                $cr['book_pub_year'] = $b['pub_year'] ?? null;
                $this->rows = [$cr];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM course_reserves cr INNER JOIN biblios b')) {
            $isCount = str_starts_with($normalized, 'SELECT COUNT(*) AS cnt');
            $activeOnly = (int) ($this->bindings[':active_only'] ?? 1);
            $qChk = $this->bindings[':q_chk'] ?? null;
            $ccChk = $this->bindings[':cc_chk'] ?? null;
            $inChk = $this->bindings[':in_chk'] ?? null;
            $dpChk = $this->bindings[':dp_chk'] ?? null;
            $semChk = $this->bindings[':sem_chk'] ?? null;
            $matched = [];
            foreach ($this->db->courseReserves as $cr) {
                $b = $this->db->biblios[(int) $cr['biblio_id']] ?? null;
                if ($b === null || (int) $b['is_active'] !== 1) {
                    continue;
                }
                if ($activeOnly === 1 && (int) $cr['is_active'] !== 1) {
                    continue;
                }
                if ($qChk !== null) {
                    $hay = (string) $cr['course_code'] . ' ' . (string) $cr['course_name'] . ' ' . (string) $cr['instructor_name']
                        . ' ' . (string) ($cr['department'] ?? '') . ' ' . (string) $b['title'] . ' ' . (string) ($b['author'] ?? '');
                    if (stripos($hay, (string) $qChk) === false) {
                        continue;
                    }
                }
                if ($ccChk !== null && stripos((string) $cr['course_code'], (string) $ccChk) === false) {
                    continue;
                }
                if ($inChk !== null && stripos((string) $cr['instructor_name'], (string) $inChk) === false) {
                    continue;
                }
                if ($dpChk !== null && stripos((string) ($cr['department'] ?? ''), (string) $dpChk) === false) {
                    continue;
                }
                if ($semChk !== null && (string) $cr['semester'] !== (string) $semChk) {
                    continue;
                }
                $enrichedB = $this->enrichBiblioWithCache($b);
                $matched[] = array_merge($cr, [
                    'book_title' => $b['title'],
                    'book_subtitle' => $b['subtitle'],
                    'book_author' => $b['author'],
                    'book_pub_year' => $b['pub_year'],
                    'book_call_number' => $b['call_number'],
                    'book_isbn' => $b['isbn'],
                    'book_cover_url' => $b['cover_url'],
                    'available_copies' => $enrichedB['available_copies'],
                    'total_copies' => $enrichedB['total_copies'],
                ]);
            }
            if ($isCount) {
                $this->rows = [['cnt' => count($matched)]];
            } else {
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
            }
            return true;
        }

        if (str_starts_with($normalized, 'SELECT DISTINCT semester FROM course_reserves')) {
            $sems = [];
            foreach ($this->db->courseReserves as $cr) {
                if ((int) $cr['is_active'] === 1 && $cr['semester'] !== '') {
                    $sems[$cr['semester']] = true;
                }
            }
            foreach (array_keys($sems) as $s) {
                $this->rows[] = ['semester' => $s];
            }
            return true;
        }

        if (str_starts_with($normalized, 'SELECT DISTINCT department FROM course_reserves')) {
            $depts = [];
            foreach ($this->db->courseReserves as $cr) {
                if ((int) $cr['is_active'] === 1 && !empty($cr['department'])) {
                    $depts[(string) $cr['department']] = true;
                }
            }
            foreach (array_keys($depts) as $d) {
                $this->rows[] = ['department' => $d];
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM course_reserves WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->courseReserves[$id])) {
                unset($this->db->courseReserves[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        // Serial Holdings
        if (str_starts_with($normalized, 'INSERT INTO serial_holdings')) {
            $id = $this->db->allocateSerialHoldingId();
            $this->db->serialHoldings[$id] = [
                'id' => $id,
                'biblio_id' => (int) $this->bindings[':biblio_id'],
                'branch_code' => $this->bindings[':branch_code'] ?? null,
                'issn' => $this->bindings[':issn'] ?? null,
                'volume' => $this->bindings[':volume'] ?? null,
                'issue' => $this->bindings[':issue'] ?? null,
                'pub_date' => $this->bindings[':pub_date'] ?? null,
                'status' => (string) ($this->bindings[':status'] ?? 'received'),
                'call_number' => $this->bindings[':call_number'] ?? null,
                'note' => $this->bindings[':note'] ?? null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM serial_holdings sh LEFT JOIN biblios b ON b.id = sh.biblio_id WHERE sh.id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->serialHoldings[$id])) {
                $sh = $this->db->serialHoldings[$id];
                $b = $this->db->biblios[(int) $sh['biblio_id']] ?? null;
                $sh['book_title'] = $b['title'] ?? null;
                $this->rows = [$sh];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM serial_holdings sh WHERE sh.biblio_id = :biblio_id')) {
            $bid = (int) $this->bindings[':biblio_id'];
            foreach ($this->db->serialHoldings as $sh) {
                if ((int) $sh['biblio_id'] === $bid) {
                    $this->rows[] = $sh;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'FROM serial_holdings sh INNER JOIN biblios b')) {
            $isCount = str_starts_with($normalized, 'SELECT COUNT(*) AS cnt');
            $qChk = $this->bindings[':q_chk'] ?? null;
            $issnChk = $this->bindings[':issn_chk'] ?? null;
            $branchChk = $this->bindings[':branch_chk'] ?? null;
            $statusChk = $this->bindings[':status_chk'] ?? null;
            $bibChk = $this->bindings[':bib_chk'] ?? null;
            $matched = [];
            foreach ($this->db->serialHoldings as $sh) {
                $b = $this->db->biblios[(int) $sh['biblio_id']] ?? null;
                if ($b === null || (int) $b['is_active'] !== 1) {
                    continue;
                }
                if ($qChk !== null) {
                    $hay = (string) $b['title'] . ' ' . (string) ($sh['issn'] ?? '') . ' ' . (string) ($sh['call_number'] ?? '')
                        . ' ' . (string) ($sh['volume'] ?? '') . ' ' . (string) ($sh['issue'] ?? '') . ' ' . (string) ($sh['note'] ?? '');
                    if (stripos($hay, (string) $qChk) === false) {
                        continue;
                    }
                }
                if ($issnChk !== null && stripos((string) ($sh['issn'] ?? ''), (string) $issnChk) === false) {
                    continue;
                }
                if ($branchChk !== null && (string) ($sh['branch_code'] ?? '') !== (string) $branchChk) {
                    continue;
                }
                if ($statusChk !== null && (string) $sh['status'] !== (string) $statusChk) {
                    continue;
                }
                if ($bibChk !== null && (int) $sh['biblio_id'] !== (int) $bibChk) {
                    continue;
                }
                $matched[] = array_merge($sh, [
                    'book_title' => $b['title'],
                    'book_publisher' => $b['publisher'],
                    'book_cover_url' => $b['cover_url'],
                ]);
            }
            if ($isCount) {
                $this->rows = [['cnt' => count($matched)]];
            } else {
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM serial_holdings WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->serialHoldings[$id])) {
                unset($this->db->serialHoldings[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        // Koha Auto-Sync Settings
        if ($normalized === 'SELECT setting_key, setting_value FROM koha_sync_settings') {
            foreach ($this->db->kohaSyncSettings as $k => $v) {
                $this->rows[] = ['setting_key' => $k, 'setting_value' => $v];
            }
            return true;
        }

        if ($normalized === 'SELECT 1 FROM koha_sync_settings WHERE setting_key = :check_key LIMIT 1') {
            $k = (string) $this->bindings[':check_key'];
            if (array_key_exists($k, $this->db->kohaSyncSettings)) {
                $this->rows = [['1' => 1]];
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE koha_sync_settings SET setting_value = :update_val')) {
            $k = (string) $this->bindings[':update_key'];
            $this->db->kohaSyncSettings[$k] = (string) $this->bindings[':update_val'];
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO koha_sync_settings')) {
            $k = (string) $this->bindings[':insert_key'];
            $this->db->kohaSyncSettings[$k] = (string) $this->bindings[':insert_val'];
            $this->affectedRows = 1;
            return true;
        }

        // Koha Auto-Sync Runs
        if (str_starts_with($normalized, 'INSERT INTO koha_sync_runs')) {
            $id = $this->db->allocateKohaSyncRunId();
            $this->db->kohaSyncRuns[$id] = [
                'id' => $id,
                'sync_mode' => (string) $this->bindings[':sync_mode'],
                'trigger_type' => (string) $this->bindings[':trigger_type'],
                'triggered_by' => $this->bindings[':triggered_by'] ?? null,
                'since_timestamp' => $this->bindings[':since_timestamp'] ?? null,
                'status' => (string) $this->bindings[':status'],
                'fetched_count' => 0,
                'inserted_count' => 0,
                'updated_count' => 0,
                'suppressed_count' => 0,
                'failed_count' => 0,
                'error_message' => null,
                'summary_json' => null,
                'started_at' => (string) $this->bindings[':started_at'],
                'finished_at' => null,
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE koha_sync_runs SET status = :status')) {
            $id = (int) $this->bindings[':run_id'];
            if (isset($this->db->kohaSyncRuns[$id])) {
                $this->db->kohaSyncRuns[$id] = array_merge($this->db->kohaSyncRuns[$id], [
                    'status' => (string) $this->bindings[':status'],
                    'fetched_count' => (int) $this->bindings[':fetched_count'],
                    'inserted_count' => (int) $this->bindings[':inserted_count'],
                    'updated_count' => (int) $this->bindings[':updated_count'],
                    'suppressed_count' => (int) $this->bindings[':suppressed_count'],
                    'failed_count' => (int) $this->bindings[':failed_count'],
                    'error_message' => $this->bindings[':error_message'] ?? null,
                    'summary_json' => $this->bindings[':summary_json'] ?? null,
                    'finished_at' => (string) $this->bindings[':finished_at'],
                ]);
                $this->affectedRows = 1;
            }
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) FROM koha_sync_runs') {
            $this->rows = [['cnt' => count($this->db->kohaSyncRuns)]];
            return true;
        }

        if (str_contains($normalized, 'FROM koha_sync_runs r LEFT JOIN users u ON u.id = r.triggered_by WHERE r.id = :run_id')) {
            $id = (int) $this->bindings[':run_id'];
            if (isset($this->db->kohaSyncRuns[$id])) {
                $run = $this->db->kohaSyncRuns[$id];
                $uid = $run['triggered_by'];
                $run['triggered_by_username'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['username'] : null;
                $run['triggered_by_name'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['full_name'] : null;
                $this->rows = [$run];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM koha_sync_runs r LEFT JOIN users u ON u.id = r.triggered_by ORDER BY r.id DESC')) {
            $all = array_reverse(array_values($this->db->kohaSyncRuns));
            $limit = isset($this->bindings[':limit_rows']) ? (int) $this->bindings[':limit_rows'] : 1;
            $offset = isset($this->bindings[':offset_rows']) ? (int) $this->bindings[':offset_rows'] : 0;
            foreach (array_slice($all, $offset, $limit) as $run) {
                $uid = $run['triggered_by'];
                $run['triggered_by_username'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['username'] : null;
                $run['triggered_by_name'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['full_name'] : null;
                $this->rows[] = $run;
            }
            return true;
        }

        // Koha Auto-Sync Biblio lookup / upsert / suppress
        if ($normalized === 'SELECT id FROM biblios WHERE ils_biblio_id = :ils_id LIMIT 1') {
            $ilsId = (string) $this->bindings[':ils_id'];
            foreach ($this->db->biblios as $b) {
                if ((string) ($b['ils_biblio_id'] ?? '') === $ilsId) {
                    $this->rows = [['id' => $b['id']]];
                    break;
                }
            }
            return true;
        }

        if ($normalized === 'SELECT id FROM biblios WHERE control_number = :ctrl_num LIMIT 1') {
            $cn = (string) $this->bindings[':ctrl_num'];
            foreach ($this->db->biblios as $b) {
                if ((string) ($b['control_number'] ?? '') === $cn) {
                    $this->rows = [['id' => $b['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO biblios ( control_number, isbn, title,')) {
            $id = $this->db->allocateBiblioId();
            $this->db->biblios[$id] = [
                'id' => $id,
                'control_number' => (string) $this->bindings[':control_number'],
                'isbn' => $this->bindings[':isbn'] ?? null,
                'title' => (string) $this->bindings[':title'],
                'subtitle' => $this->bindings[':subtitle'] ?? null,
                'author' => $this->bindings[':author'] ?? null,
                'additional_authors' => $this->bindings[':additional_authors'] ?? null,
                'publisher' => $this->bindings[':publisher'] ?? null,
                'pub_year' => $this->bindings[':pub_year'] ?? null,
                'edition' => $this->bindings[':edition'] ?? null,
                'call_number' => $this->bindings[':call_number'] ?? null,
                'subjects' => $this->bindings[':subjects'] ?? null,
                'abstract' => $this->bindings[':abstract'] ?? null,
                'language' => $this->bindings[':language'] ?? null,
                'item_type' => (string) ($this->bindings[':item_type'] ?? 'BOOK'),
                'branch_code' => $this->bindings[':branch_code'] ?? null,
                'shelving_location' => $this->bindings[':shelving_location'] ?? null,
                'cover_url' => $this->bindings[':cover_url'] ?? null,
                'ils_biblio_id' => $this->bindings[':ils_biblio_id'] ?? null,
                'koha_synced_at' => (string) $this->bindings[':koha_synced_at'],
                'raw_marc_json' => (string) $this->bindings[':raw_marc_json'],
                'searchable_tokenized_text' => (string) $this->bindings[':searchable_text'],
                'popularity_score' => 0.0,
                'avg_rating' => 0.0,
                'rating_count' => 0,
                'is_active' => 1,
                'imported_at' => (string) $this->bindings[':imported_at'],
                'updated_at' => (string) $this->bindings[':updated_at'],
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE biblios SET isbn = :isbn, title = :title')) {
            $id = (int) $this->bindings[':biblio_id'];
            if (isset($this->db->biblios[$id])) {
                $this->db->biblios[$id] = array_merge($this->db->biblios[$id], [
                    'isbn' => $this->bindings[':isbn'] ?? null,
                    'title' => (string) $this->bindings[':title'],
                    'subtitle' => $this->bindings[':subtitle'] ?? null,
                    'author' => $this->bindings[':author'] ?? null,
                    'additional_authors' => $this->bindings[':additional_authors'] ?? null,
                    'publisher' => $this->bindings[':publisher'] ?? null,
                    'pub_year' => $this->bindings[':pub_year'] ?? null,
                    'edition' => $this->bindings[':edition'] ?? null,
                    'call_number' => $this->bindings[':call_number'] ?? null,
                    'subjects' => $this->bindings[':subjects'] ?? null,
                    'abstract' => $this->bindings[':abstract'] ?? null,
                    'language' => $this->bindings[':language'] ?? null,
                    'item_type' => (string) ($this->bindings[':item_type'] ?? 'BOOK'),
                    'branch_code' => $this->bindings[':branch_code'] ?? null,
                    'shelving_location' => $this->bindings[':shelving_location'] ?? null,
                    'cover_url' => $this->bindings[':cover_url'] ?? $this->db->biblios[$id]['cover_url'],
                    'ils_biblio_id' => $this->bindings[':ils_biblio_id'] ?? $this->db->biblios[$id]['ils_biblio_id'],
                    'raw_marc_json' => (string) $this->bindings[':raw_marc_json'],
                    'searchable_tokenized_text' => (string) $this->bindings[':searchable_text'],
                    'is_active' => 1,
                    'koha_synced_at' => (string) $this->bindings[':koha_synced_at'],
                    'updated_at' => (string) $this->bindings[':updated_at'],
                ]);
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE biblios SET is_active = 0, koha_synced_at = :koha_synced_at')) {
            $matchIls = (string) $this->bindings[':match_ils_id'];
            $matchDirect = (string) $this->bindings[':match_control_direct'];
            $matchPrefixed = (string) $this->bindings[':match_control_prefixed'];
            foreach ($this->db->biblios as $id => $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                if (
                    (string) ($b['ils_biblio_id'] ?? '') === $matchIls
                    || (string) ($b['control_number'] ?? '') === $matchDirect
                    || (string) ($b['control_number'] ?? '') === $matchPrefixed
                ) {
                    $this->db->biblios[$id]['is_active'] = 0;
                    $this->db->biblios[$id]['koha_synced_at'] = (string) $this->bindings[':koha_synced_at'];
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Phase 3: Library News
        if (str_starts_with($normalized, 'INSERT INTO library_news')) {
            $id = $this->db->allocateNewsId();
            $this->db->libraryNews[$id] = [
                'id' => $id,
                'title_th' => (string) $this->bindings[':title_th'],
                'title_en' => $this->bindings[':title_en'] ?? null,
                'body_th' => (string) $this->bindings[':body_th'],
                'body_en' => $this->bindings[':body_en'] ?? null,
                'category' => (string) ($this->bindings[':category'] ?? 'announcement'),
                'is_pinned' => (int) ($this->bindings[':is_pinned'] ?? 0),
                'is_published' => (int) ($this->bindings[':is_published'] ?? 1),
                'published_at' => (string) ($this->bindings[':published_at'] ?? gmdate('Y-m-d H:i:s')),
                'created_by' => $this->bindings[':created_by'] ?? null,
                'created_at' => (string) ($this->bindings[':created_at'] ?? gmdate('Y-m-d H:i:s')),
                'updated_at' => (string) ($this->bindings[':updated_at'] ?? gmdate('Y-m-d H:i:s')),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM library_news WHERE is_published = 1')) {
            $limit = (int) ($this->bindings[':limit'] ?? 6);
            $matched = array_values(array_filter($this->db->libraryNews, static fn (array $n): bool => (int) $n['is_published'] === 1));
            usort($matched, static fn (array $a, array $b): int => ((int) $b['is_pinned'] <=> (int) $a['is_pinned']) ?: strcmp((string) $b['published_at'], (string) $a['published_at']) ?: ((int) $b['id'] <=> (int) $a['id']));
            $this->rows = array_slice($matched, 0, $limit);
            return true;
        }

        if (str_contains($normalized, 'FROM library_news n LEFT JOIN users u ON u.id = n.created_by WHERE n.id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->libraryNews[$id])) {
                $n = $this->db->libraryNews[$id];
                $uid = $n['created_by'];
                $n['author_name'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['full_name'] : null;
                $this->rows = [$n];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM library_news n LEFT JOIN users u ON u.id = n.created_by ORDER BY')) {
            $limit = (int) ($this->bindings[':limit'] ?? 50);
            $all = array_values($this->db->libraryNews);
            usort($all, static fn (array $a, array $b): int => ((int) $b['is_pinned'] <=> (int) $a['is_pinned']) ?: ((int) $b['id'] <=> (int) $a['id']));
            foreach (array_slice($all, 0, $limit) as $n) {
                $uid = $n['created_by'];
                $n['author_name'] = ($uid !== null && isset($this->db->users[(int) $uid])) ? $this->db->users[(int) $uid]['full_name'] : null;
                $this->rows[] = $n;
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE library_news SET ')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->libraryNews[$id])) {
                foreach (['title_th', 'title_en', 'body_th', 'body_en', 'category', 'is_pinned', 'is_published', 'published_at', 'updated_at'] as $col) {
                    if (array_key_exists(':' . $col, $this->bindings)) {
                        $this->db->libraryNews[$id][$col] = $this->bindings[':' . $col];
                    }
                }
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM library_news WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->libraryNews[$id])) {
                unset($this->db->libraryNews[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }

        // Phase 3: Book Reviews
        if (str_starts_with($normalized, 'INSERT INTO book_reviews')) {
            $id = $this->db->allocateReviewId();
            $this->db->bookReviews[$id] = [
                'id' => $id,
                'biblio_id' => (int) $this->bindings[':biblio_id'],
                'user_id' => (int) $this->bindings[':user_id'],
                'rating' => (int) $this->bindings[':rating'],
                'review_text' => (string) $this->bindings[':review_text'],
                'status' => 'pending',
                'moderated_by' => null,
                'moderated_at' => null,
                'created_at' => (string) ($this->bindings[':created_at'] ?? gmdate('Y-m-d H:i:s')),
                'updated_at' => (string) ($this->bindings[':updated_at'] ?? gmdate('Y-m-d H:i:s')),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_contains($normalized, 'FROM book_reviews r INNER JOIN users u ON u.id = r.user_id WHERE r.biblio_id = :biblio_id AND r.status = \'approved\'')) {
            $bid = (int) $this->bindings[':biblio_id'];
            foreach (array_reverse(array_values($this->db->bookReviews)) as $r) {
                if ((int) $r['biblio_id'] === $bid && $r['status'] === 'approved') {
                    $u = $this->db->users[(int) $r['user_id']] ?? ['full_name' => 'Member', 'faculty' => null];
                    $r['reviewer_name'] = $u['full_name'] ?? 'Member';
                    $r['reviewer_faculty'] = $u['faculty'] ?? null;
                    $this->rows[] = $r;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'SELECT COUNT(*) AS cnt, COALESCE(AVG(rating), 0) AS avg_rating FROM book_reviews WHERE biblio_id = :biblio_id AND status = \'approved\'')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $sum = 0;
            $cnt = 0;
            foreach ($this->db->bookReviews as $r) {
                if ((int) $r['biblio_id'] === $bid && $r['status'] === 'approved') {
                    $sum += (int) $r['rating'];
                    $cnt++;
                }
            }
            $this->rows = [['cnt' => $cnt, 'avg_rating' => $cnt > 0 ? ($sum / $cnt) : 0]];
            return true;
        }

        if (str_contains($normalized, 'FROM book_reviews r LEFT JOIN users u ON u.id = r.user_id WHERE r.biblio_id = :biblio_id AND r.user_id = :user_id')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $uid = (int) $this->bindings[':user_id'];
            foreach ($this->db->bookReviews as $r) {
                if ((int) $r['biblio_id'] === $bid && (int) $r['user_id'] === $uid) {
                    $u = $this->db->users[$uid] ?? ['full_name' => 'Member'];
                    $r['reviewer_name'] = $u['full_name'] ?? 'Member';
                    $this->rows = [$r];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE book_reviews SET rating = :rating')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->bookReviews[$id])) {
                $this->db->bookReviews[$id]['rating'] = (int) $this->bindings[':rating'];
                $this->db->bookReviews[$id]['review_text'] = (string) $this->bindings[':review_text'];
                $this->db->bookReviews[$id]['status'] = 'pending';
                $this->db->bookReviews[$id]['moderated_by'] = null;
                $this->db->bookReviews[$id]['moderated_at'] = null;
                $this->db->bookReviews[$id]['updated_at'] = (string) $this->bindings[':updated_at'];
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_contains($normalized, 'FROM book_reviews r INNER JOIN biblios b ON b.id = r.biblio_id INNER JOIN users u ON u.id = r.user_id')) {
            $status = $this->bindings[':status'] ?? null;
            $limit = (int) ($this->bindings[':limit'] ?? 50);
            foreach (array_reverse(array_values($this->db->bookReviews)) as $r) {
                if ($status !== null && $r['status'] !== (string) $status) {
                    continue;
                }
                $b = $this->db->biblios[(int) $r['biblio_id']] ?? ['title' => '', 'call_number' => null];
                $u = $this->db->users[(int) $r['user_id']] ?? ['full_name' => 'Member', 'username' => 'member'];
                $m = $r['moderated_by'] !== null ? ($this->db->users[(int) $r['moderated_by']] ?? null) : null;
                $r['book_title'] = $b['title'];
                $r['book_call_number'] = $b['call_number'] ?? null;
                $r['reviewer_name'] = $u['full_name'] ?? 'Member';
                $r['reviewer_username'] = $u['username'] ?? 'member';
                $r['moderator_name'] = $m['full_name'] ?? null;
                $this->rows[] = $r;
                if (count($this->rows) >= $limit) {
                    break;
                }
            }
            return true;
        }

        if ($normalized === 'SELECT id, biblio_id FROM book_reviews WHERE id = :id LIMIT 1') {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->bookReviews[$id])) {
                $this->rows = [['id' => $id, 'biblio_id' => $this->db->bookReviews[$id]['biblio_id']]];
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE book_reviews SET status = :status')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->bookReviews[$id])) {
                $this->db->bookReviews[$id]['status'] = (string) $this->bindings[':status'];
                $this->db->bookReviews[$id]['moderated_by'] = (int) $this->bindings[':moderated_by'];
                $this->db->bookReviews[$id]['moderated_at'] = (string) $this->bindings[':moderated_at'];
                $this->db->bookReviews[$id]['updated_at'] = (string) $this->bindings[':updated_at'];
                $this->affectedRows = 1;
            }
            return true;
        }

        if (str_contains($normalized, 'FROM book_reviews r LEFT JOIN biblios b ON b.id = r.biblio_id LEFT JOIN users u ON u.id = r.user_id LEFT JOIN users m ON m.id = r.moderated_by WHERE r.id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->bookReviews[$id])) {
                $r = $this->db->bookReviews[$id];
                $b = $this->db->biblios[(int) $r['biblio_id']] ?? ['title' => ''];
                $u = $this->db->users[(int) $r['user_id']] ?? ['full_name' => 'Member'];
                $m = $r['moderated_by'] !== null ? ($this->db->users[(int) $r['moderated_by']] ?? null) : null;
                $r['book_title'] = $b['title'];
                $r['reviewer_name'] = $u['full_name'] ?? 'Member';
                $r['moderator_name'] = $m['full_name'] ?? null;
                $this->rows = [$r];
            }
            return true;
        }

        // Phase 3: Book Tags
        if (str_contains($normalized, 'FROM book_tags WHERE biblio_id = :biblio_id AND status = \'approved\' GROUP BY tag')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $uid = isset($this->bindings[':uid']) ? (int) $this->bindings[':uid'] : null;
            $grouped = [];
            foreach ($this->db->bookTags as $t) {
                if ((int) $t['biblio_id'] !== $bid || $t['status'] !== 'approved') {
                    continue;
                }
                $tag = (string) $t['tag'];
                if (!isset($grouped[$tag])) {
                    $grouped[$tag] = ['tag' => $tag, 'tag_count' => 0, 'is_mine' => 0];
                }
                $grouped[$tag]['tag_count']++;
                if ($uid !== null && (int) $t['user_id'] === $uid) {
                    $grouped[$tag]['is_mine'] = 1;
                }
            }
            $this->rows = array_values($grouped);
            return true;
        }

        if ($normalized === 'SELECT id FROM book_tags WHERE biblio_id = :biblio_id AND user_id = :user_id AND tag = :tag LIMIT 1') {
            $bid = (int) $this->bindings[':biblio_id'];
            $uid = (int) $this->bindings[':user_id'];
            $tag = (string) $this->bindings[':tag'];
            foreach ($this->db->bookTags as $t) {
                if ((int) $t['biblio_id'] === $bid && (int) $t['user_id'] === $uid && (string) $t['tag'] === $tag) {
                    $this->rows = [['id' => $t['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($normalized, 'INSERT INTO book_tags')) {
            $id = $this->db->allocateTagId();
            $this->db->bookTags[$id] = [
                'id' => $id,
                'biblio_id' => (int) $this->bindings[':biblio_id'],
                'user_id' => (int) $this->bindings[':user_id'],
                'tag' => (string) $this->bindings[':tag'],
                'status' => 'approved',
                'created_at' => (string) ($this->bindings[':created_at'] ?? gmdate('Y-m-d H:i:s')),
            ];
            $this->db->setLastInsertId($id);
            $this->affectedRows = 1;
            return true;
        }

        if (str_starts_with($normalized, 'DELETE FROM book_tags WHERE biblio_id = :biblio_id AND user_id = :user_id AND tag = :tag')) {
            $bid = (int) $this->bindings[':biblio_id'];
            $uid = (int) $this->bindings[':user_id'];
            $tag = (string) $this->bindings[':tag'];
            foreach ($this->db->bookTags as $id => $t) {
                if ((int) $t['biblio_id'] === $bid && (int) $t['user_id'] === $uid && (string) $t['tag'] === $tag) {
                    unset($this->db->bookTags[$id]);
                    $this->affectedRows++;
                }
            }
            return true;
        }

        // Phase 3: Shelf Map Zones
        if (str_contains($normalized, 'FROM shelf_map_zones WHERE is_active = 1')) {
            foreach ($this->db->shelfMapZones as $z) {
                if ((int) ($z['is_active'] ?? 1) === 1) {
                    $this->rows[] = $z;
                }
            }
            return true;
        }

        if (str_contains($normalized, 'GROUP BY language')) {
            $counts = [];
            foreach ($this->db->biblios as $b) {
                $l = (string) ($b['language'] ?? '');
                if ($l !== '') {
                    $counts[$l] = ($counts[$l] ?? 0) + 1;
                }
            }
            foreach ($counts as $val => $cnt) {
                $this->rows[] = ['value' => $val, 'count' => $cnt];
            }
            return true;
        }

        if (str_contains($normalized, 'GROUP BY pub_year')) {
            $counts = [];
            foreach ($this->db->biblios as $b) {
                if (isset($b['pub_year'])) {
                    $y = (int) $b['pub_year'];
                    $counts[$y] = ($counts[$y] ?? 0) + 1;
                }
            }
            foreach ($counts as $val => $cnt) {
                $this->rows[] = ['value' => $val, 'count' => $cnt];
            }
            return true;
        }

        // Counts
        if ($normalized === 'SELECT COUNT(*) AS cnt FROM marc_import_jobs') {
            $this->rows = [['cnt' => count($this->db->marcJobs)]];
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) AS cnt FROM biblios WHERE is_active = 1') {
            $this->rows = [['cnt' => count($this->db->biblios)]];
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) AS cnt FROM users') {
            $this->rows = [['cnt' => count($this->db->users)]];
            return true;
        }

        if ($normalized === 'SELECT COUNT(*) AS cnt FROM bookmarks') {
            $this->rows = [['cnt' => count($this->db->bookmarks)]];
            return true;
        }

        if (str_starts_with($normalized, 'SELECT COUNT(*) AS cnt FROM search_logs WHERE created_at >=')) {
            $this->rows = [['cnt' => count($this->db->searchLogs)]];
            return true;
        }

        if (str_contains($normalized, 'COALESCE(ROUND(AVG(response_time_ms), 1), 0) AS avg_latency_ms')) {
            $total = count($this->db->searchLogs);
            $zero = 0;
            $latSum = 0;
            $latCnt = 0;
            foreach ($this->db->searchLogs as $l) {
                if ((int) ($l['result_count'] ?? 0) === 0) {
                    $zero++;
                }
                if (isset($l['response_time_ms']) && $l['response_time_ms'] !== null) {
                    $latSum += (int) $l['response_time_ms'];
                    $latCnt++;
                }
            }
            $this->rows = [[
                'total_searches' => $total,
                'avg_latency_ms' => $latCnt > 0 ? round($latSum / $latCnt, 1) : 0.0,
                'zero_result_count' => $zero,
            ]];
            return true;
        }

        if (str_contains($normalized, 'COALESCE(ROUND(AVG(rating), 2), 0) AS avg_rating, COUNT(*) AS rating_count FROM ai_ratings')) {
            $cnt = count($this->db->ratings);
            $sum = 0;
            foreach ($this->db->ratings as $r) {
                $sum += (int) $r['rating'];
            }
            $this->rows = [['avg_rating' => $cnt > 0 ? round($sum / $cnt, 2) : 0.0, 'rating_count' => $cnt]];
            return true;
        }

        if (str_contains($normalized, 'FROM ai_training_runs')) {
            $runs = array_reverse(array_values($this->db->trainingRuns));
            $limit = (int) ($this->bindings[':limit'] ?? 1);
            foreach (array_slice($runs, 0, $limit) as $run) {
                $uid = $run['triggered_by'] ?? null;
                $run['triggered_by_username'] = ($uid !== null && isset($this->db->users[(int) $uid]))
                    ? $this->db->users[(int) $uid]['username']
                    : null;
                $this->rows[] = $run;
            }
            return true;
        }

        if (str_contains($normalized, 'FROM search_logs s LEFT JOIN interaction_events ie')) {
            $this->rows = [[
                'period' => gmdate('o-\WW'),
                'total_searches' => count($this->db->searchLogs),
                'clicked_top5' => count($this->db->interactions),
            ]];
            return true;
        }

        if (str_contains($normalized, 'FROM ai_ratings WHERE created_at >=')) {
            if ($this->db->ratings !== []) {
                $sum = 0;
                foreach ($this->db->ratings as $r) {
                    $sum += (int) $r['rating'];
                }
                $this->rows = [[
                    'period' => gmdate('o-\WW'),
                    'avg_rating' => round($sum / count($this->db->ratings), 2),
                    'rating_count' => count($this->db->ratings),
                ]];
            }
            return true;
        }

        if (str_contains($normalized, 'FROM search_logs WHERE result_count = 0')) {
            $like = $this->bindings[':s_like'] ?? null;
            $needle = is_string($like) ? trim($like, '%') : '';
            $grouped = [];
            foreach ($this->db->searchLogs as $l) {
                if ((int) ($l['result_count'] ?? 0) !== 0) {
                    continue;
                }
                $q = !empty($l['normalized_query']) ? (string) $l['normalized_query'] : (string) $l['query_text'];
                if ($needle !== '' && stripos($q, $needle) === false) {
                    continue;
                }
                if (!isset($grouped[$q])) {
                    $grouped[$q] = ['query_text' => $q, 'frequency' => 0, 'last_searched_at' => (string) $l['created_at']];
                }
                $grouped[$q]['frequency']++;
                if ((string) $l['created_at'] > $grouped[$q]['last_searched_at']) {
                    $grouped[$q]['last_searched_at'] = (string) $l['created_at'];
                }
            }
            usort($grouped, static fn (array $a, array $b): int => $b['frequency'] <=> $a['frequency']);

            if (str_starts_with($normalized, 'SELECT COUNT(DISTINCT')) {
                $this->rows = [['cnt' => count($grouped)]];
            } else {
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($grouped, $offset, $limit);
            }
            return true;
        }

        if (str_contains($normalized, 'FROM search_logs s LEFT JOIN users u ON u.id = s.user_id')) {
            $fac = [];
            foreach ($this->db->searchLogs as $l) {
                $uid = $l['user_id'] ?? null;
                $f = ($uid !== null && isset($this->db->users[(int) $uid]) && !empty($this->db->users[(int) $uid]['faculty']))
                    ? (string) $this->db->users[(int) $uid]['faculty']
                    : 'Guest / Unspecified';
                if (!isset($fac[$f])) {
                    $fac[$f] = ['faculty' => $f, 'search_count' => 0, 'unique_users' => 0, '_users' => []];
                }
                $fac[$f]['search_count']++;
                if ($uid !== null) {
                    $fac[$f]['_users'][(int) $uid] = true;
                    $fac[$f]['unique_users'] = count($fac[$f]['_users']);
                }
            }
            foreach ($fac as $item) {
                unset($item['_users']);
                $this->rows[] = $item;
            }
            return true;
        }

        if (str_contains($normalized, 'FROM interaction_events WHERE created_at >=')) {
            $rec = 0;
            $borrow = 0;
            $bm = 0;
            $clicks = 0;
            foreach ($this->db->interactions as $e) {
                if ($e['event_type'] === 'rec_click') {
                    $rec++;
                    $clicks++;
                } elseif ($e['event_type'] === 'click') {
                    $clicks++;
                } elseif ($e['event_type'] === 'borrow_click') {
                    $borrow++;
                } elseif ($e['event_type'] === 'bookmark') {
                    $bm++;
                }
            }
            $this->rows = [[
                'rec_clicks' => $rec,
                'borrow_clicks' => $borrow,
                'bookmarks' => $bm,
                'total_clicks' => $clicks,
            ]];
            return true;
        }

        if (str_contains($normalized, 'FROM users WHERE (:s_chk IS NULL')) {
            $like = $this->bindings[':s_user'] ?? null;
            $needle = is_string($like) ? trim($like, '%') : '';
            $matched = [];
            foreach (array_reverse(array_values($this->db->users)) as $u) {
                if ($needle !== '') {
                    $hay = strtolower((string) $u['username'] . ' ' . (string) $u['full_name'] . ' ' . (string) ($u['email'] ?? '') . ' ' . (string) ($u['faculty'] ?? '') . ' ' . (string) ($u['koha_cardnumber'] ?? ''));
                    if (!str_contains($hay, strtolower($needle))) {
                        continue;
                    }
                }
                $matched[] = $u;
            }
            if (str_starts_with($normalized, 'SELECT COUNT(*) AS cnt')) {
                $this->rows = [['cnt' => count($matched)]];
            } else {
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
            }
            return true;
        }

        if (str_starts_with($normalized, 'UPDATE users SET role = :role, is_active = :is_active WHERE id = :id')) {
            $id = (int) $this->bindings[':id'];
            if (isset($this->db->users[$id])) {
                $this->db->users[$id]['role'] = (string) $this->bindings[':role'];
                $this->db->users[$id]['is_active'] = (int) $this->bindings[':is_active'];
                $this->affectedRows = 1;
            }
            return true;
        }

        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        $row = array_values($this->rows[$this->cursor++]);
        return $row[$column] ?? false;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $remaining = array_slice($this->rows, $this->cursor);
        $this->cursor = count($this->rows);
        return $remaining;
    }

    public function rowCount(): int
    {
        return $this->affectedRows;
    }

    /**
     * @param array<string, mixed> $biblio
     * @return array<string, mixed>
     */
    private function enrichBiblioWithCache(array $biblio): array
    {
        $bid = (int) $biblio['id'];
        $cache = $this->db->ilsCache[$bid] ?? null;
        $biblio['available_copies'] = $cache !== null ? (int) $cache['available_copies'] : 0;
        $biblio['total_copies'] = $cache !== null ? (int) $cache['total_copies'] : 0;
        return $biblio;
    }
}
