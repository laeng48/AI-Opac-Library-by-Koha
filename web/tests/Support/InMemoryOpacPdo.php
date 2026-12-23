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

    private int $nextUserId = 1;
    private int $nextSessionId = 1;
    private int $nextInterestId = 1;
    private int $nextJobId = 1;
    private int $nextSearchLogId = 1;
    private int $nextInteractionId = 1;
    private int $nextRatingId = 1;
    private int $nextBookmarkId = 1;
    private int $nextNotificationId = 1;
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
            $bid = (int) $this->bindings[':biblio_id'];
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

        if (str_contains($normalized, 'FROM biblios b LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id WHERE b.is_active = 1')) {
            $isCount = str_starts_with($normalized, 'SELECT COUNT(*) AS cnt');
            $q = (string) ($this->bindings[':q_match'] ?? trim((string) ($this->bindings[':lk_title'] ?? ''), '%'));
            $yf = $this->bindings[':yf_val'] ?? null;
            $yt = $this->bindings[':yt_val'] ?? null;
            $lang = $this->bindings[':lang_val'] ?? null;
            $subj = $this->bindings[':subj_chk'] ?? null;
            $availOnly = (int) ($this->bindings[':avail_only'] ?? 0);

            $matched = [];
            foreach ($this->db->biblios as $b) {
                if ((int) $b['is_active'] !== 1) {
                    continue;
                }
                if ($q !== '') {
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
                $limit = (int) ($this->bindings[':limit'] ?? 20);
                $offset = (int) ($this->bindings[':offset'] ?? 0);
                $this->rows = array_slice($matched, $offset, $limit);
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
