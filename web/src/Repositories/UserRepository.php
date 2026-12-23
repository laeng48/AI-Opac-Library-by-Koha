<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;
use Throwable;

final class UserRepository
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
            'SELECT id, ldap_uid, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at,
                    qdrant_user_point_id, onboarding_completed, pdpa_consent_at, is_active,
                    last_login_at, created_at, updated_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ldap_uid, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at,
                    qdrant_user_point_id, onboarding_completed, pdpa_consent_at, is_active,
                    last_login_at, created_at, updated_at
             FROM users
             WHERE username = :username
             LIMIT 1'
        );
        $stmt->bindValue(':username', $username, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByLdapUid(string $ldapUid): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ldap_uid, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at,
                    qdrant_user_point_id, onboarding_completed, pdpa_consent_at, is_active,
                    last_login_at, created_at, updated_at
             FROM users
             WHERE ldap_uid = :ldap_uid
             LIMIT 1'
        );
        $stmt->bindValue(':ldap_uid', $ldapUid, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByKohaPatronId(int $kohaPatronId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ldap_uid, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at,
                    qdrant_user_point_id, onboarding_completed, pdpa_consent_at, is_active,
                    last_login_at, created_at, updated_at
             FROM users
             WHERE koha_patron_id = :koha_patron_id
             LIMIT 1'
        );
        $stmt->bindValue(':koha_patron_id', $kohaPatronId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Persist explicit LDAP user <-> Koha patron linkage.
     *
     * @return array<string, mixed>|null
     */
    public function linkKohaPatron(int $userId, int $kohaPatronId, string $cardnumber): ?array
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET koha_patron_id = :koha_patron_id,
                 koha_cardnumber = :koha_cardnumber,
                 koha_linked_at = NOW()
             WHERE id = :id'
        );
        $stmt->bindValue(':koha_patron_id', $kohaPatronId, PDO::PARAM_INT);
        $stmt->bindValue(':koha_cardnumber', mb_substr(trim($cardnumber), 0, 100), PDO::PARAM_STR);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $this->findById($userId);
    }

    /**
     * Remove explicit LDAP user <-> Koha patron linkage.
     *
     * @return array<string, mixed>|null
     */
    public function unlinkKohaPatron(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET koha_patron_id = NULL,
                 koha_cardnumber = NULL,
                 koha_linked_at = NULL
             WHERE id = :id'
        );
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $this->findById($userId);
    }

    /**
     * Upsert or unify an OPAC user from an authenticated Koha patron record.
     * Reuses an existing OPAC user if already linked by koha_patron_id or matching username/cardnumber
     * so LDAP and Koha logins share the exact same OPAC profile, bookmarks, and history.
     *
     * @param array<string, mixed> $patron
     * @return array<string, mixed>
     */
    public function upsertFromKohaPatron(array $patron): array
    {
        $patronId = (int) ($patron['patron_id'] ?? 0);
        if ($patronId <= 0) {
            throw new \RuntimeException('Invalid Koha patron_id.');
        }

        $cardnumber = trim((string) ($patron['cardnumber'] ?? ''));
        $userid = trim((string) ($patron['userid'] ?? ''));
        $preferredUsername = $userid !== '' ? $userid : ($cardnumber !== '' ? $cardnumber : ('koha_' . $patronId));
        $fullName = trim((string) ($patron['firstname'] ?? '') . ' ' . (string) ($patron['surname'] ?? ''));
        if ($fullName === '') {
            $fullName = $preferredUsername;
        }
        $email = isset($patron['email']) && is_string($patron['email']) && trim($patron['email']) !== ''
            ? trim($patron['email'])
            : null;
        $libraryId = isset($patron['library_id']) && is_string($patron['library_id']) && trim($patron['library_id']) !== ''
            ? trim($patron['library_id'])
            : null;

        // 1. Reuse existing OPAC account already linked to this koha_patron_id
        $existing = $this->findByKohaPatronId($patronId);
        // 2. Or match existing LDAP/OPAC user by userid or cardnumber
        if ($existing === null && $userid !== '') {
            $existing = $this->findByUsername($userid);
        }
        if ($existing === null && $cardnumber !== '' && $cardnumber !== $userid) {
            $existing = $this->findByUsername($cardnumber);
        }

        if ($existing !== null) {
            $existingId = (int) $existing['id'];
            $this->linkKohaPatron($existingId, $patronId, $cardnumber !== '' ? $cardnumber : $preferredUsername);
            $touch = $this->pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
            $touch->bindValue(':id', $existingId, PDO::PARAM_INT);
            $touch->execute();
            $refreshed = $this->findById($existingId);
            if ($refreshed !== null) {
                return $refreshed;
            }
        }

        // 3. Create or update standalone Koha-backed OPAC account
        $ldapUid = 'koha:' . $patronId;
        $user = $this->upsertFromLdap([
            'ldap_uid' => $ldapUid,
            'username' => mb_substr($preferredUsername, 0, 128),
            'full_name' => mb_substr($fullName, 0, 255),
            'email' => $email,
            'faculty' => $libraryId,
            'department' => null,
            'user_type' => 'member',
            'role' => 'member',
        ]);

        $linked = $this->linkKohaPatron(
            (int) $user['id'],
            $patronId,
            $cardnumber !== '' ? $cardnumber : $preferredUsername
        );

        return $linked ?? $user;
    }

    /**
     * @param array{
     *     ldap_uid: string,
     *     username: string,
     *     full_name: string,
     *     email: ?string,
     *     faculty: ?string,
     *     department: ?string,
     *     user_type: string,
     *     role: string
     * } $profile
     * @return array<string, mixed>
     */
    public function upsertFromLdap(array $profile): array
    {
        $role = $profile['role'] === 'admin' ? 'admin' : 'member';

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (
                ldap_uid, username, full_name, email, faculty, department, user_type, role, last_login_at
             ) VALUES (
                :ldap_uid, :username, :full_name, :email, :faculty, :department, :user_type, :role, NOW()
             )
             ON DUPLICATE KEY UPDATE
                username = VALUES(username),
                full_name = VALUES(full_name),
                email = VALUES(email),
                faculty = VALUES(faculty),
                department = VALUES(department),
                user_type = VALUES(user_type),
                role = IF(role = \'admin\', \'admin\', VALUES(role)),
                last_login_at = NOW()'
        );

        $stmt->bindValue(':ldap_uid', $profile['ldap_uid'], PDO::PARAM_STR);
        $stmt->bindValue(':username', $profile['username'], PDO::PARAM_STR);
        $stmt->bindValue(':full_name', $profile['full_name'], PDO::PARAM_STR);
        $stmt->bindValue(':email', $profile['email'], $profile['email'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':faculty', $profile['faculty'], $profile['faculty'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':department', $profile['department'], $profile['department'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':user_type', $profile['user_type'], PDO::PARAM_STR);
        $stmt->bindValue(':role', $role, PDO::PARAM_STR);
        $stmt->execute();

        $user = $this->findByLdapUid($profile['ldap_uid']);
        if ($user === null) {
            throw new \RuntimeException('Failed to retrieve user after LDAP upsert.');
        }

        return $user;
    }

    /**
     * @param list<string> $keywords
     * @return array{user: array<string, mixed>, interests: list<array<string, mixed>>}
     */
    public function recordPdpaConsentAndInterests(int $userId, array $keywords): array
    {
        $startedTx = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $updateStmt = $this->pdo->prepare(
                'UPDATE users
                 SET pdpa_consent_at = COALESCE(pdpa_consent_at, NOW()),
                     onboarding_completed = 1
                 WHERE id = :id'
            );
            $updateStmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $updateStmt->execute();

            if ($keywords !== []) {
                $insertInterest = $this->pdo->prepare(
                    'INSERT IGNORE INTO user_interests (user_id, keyword, notify_new_arrivals)
                     VALUES (:user_id, :keyword, 1)'
                );

                foreach ($keywords as $rawKeyword) {
                    $keyword = trim($rawKeyword);
                    if ($keyword === '') {
                        continue;
                    }
                    $insertInterest->bindValue(':user_id', $userId, PDO::PARAM_INT);
                    $insertInterest->bindValue(':keyword', mb_substr($keyword, 0, 255), PDO::PARAM_STR);
                    $insertInterest->execute();
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $user = $this->findById($userId);
        if ($user === null) {
            throw new \RuntimeException('User not found after recording PDPA consent.');
        }

        return [
            'user' => $user,
            'interests' => $this->getUserInterests($userId),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserInterests(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, keyword, qdrant_interest_point_id, notify_new_arrivals, created_at
             FROM user_interests
             WHERE user_id = :user_id
             ORDER BY id ASC'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function addUserInterest(int $userId, string $keyword, bool $notifyNewArrivals = true): array
    {
        $clean = mb_substr(trim($keyword), 0, 255);
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_interests (user_id, keyword, notify_new_arrivals)
             VALUES (:user_id, :keyword, :notify)
             ON DUPLICATE KEY UPDATE notify_new_arrivals = VALUES(notify_new_arrivals)'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':keyword', $clean, PDO::PARAM_STR);
        $stmt->bindValue(':notify', $notifyNewArrivals ? 1 : 0, PDO::PARAM_INT);
        $stmt->execute();

        $fetch = $this->pdo->prepare(
            'SELECT id, user_id, keyword, qdrant_interest_point_id, notify_new_arrivals, created_at
             FROM user_interests
             WHERE user_id = :user_id AND keyword = :keyword
             LIMIT 1'
        );
        $fetch->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $fetch->bindValue(':keyword', $clean, PDO::PARAM_STR);
        $fetch->execute();

        $row = $fetch->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [
            'id' => (int) $this->pdo->lastInsertId(),
            'user_id' => $userId,
            'keyword' => $clean,
            'notify_new_arrivals' => $notifyNewArrivals ? 1 : 0,
        ];
    }

    public function deleteUserInterestById(int $userId, int $interestId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM user_interests WHERE id = :id AND user_id = :user_id'
        );
        $stmt->bindValue(':id', $interestId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    public function deleteUserInterestByKeyword(int $userId, string $keyword): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM user_interests WHERE user_id = :user_id AND keyword = :keyword'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':keyword', trim($keyword), PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserBookmarks(int $userId, int $limit = 50, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);

        $stmt = $this->pdo->prepare(
            'SELECT bm.id, bm.user_id, bm.biblio_id, bm.note, bm.created_at,
                    b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                    b.language, b.cover_url, b.avg_rating, b.rating_count
             FROM bookmarks bm
             INNER JOIN biblios b ON b.id = bm.biblio_id
             WHERE bm.user_id = :user_id AND b.is_active = 1
             ORDER BY bm.created_at DESC, bm.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function countUserBookmarks(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM bookmarks WHERE user_id = :user_id');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function upsertBookmark(int $userId, int $biblioId, ?string $note = null): array
    {
        $cleanNote = $note !== null ? mb_substr(trim($note), 0, 2000) : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO bookmarks (user_id, biblio_id, note)
             VALUES (:user_id, :biblio_id, :note)
             ON DUPLICATE KEY UPDATE note = VALUES(note)'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':note', $cleanNote, $cleanNote === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        $fetch = $this->pdo->prepare(
            'SELECT id, user_id, biblio_id, note, created_at
             FROM bookmarks
             WHERE user_id = :user_id AND biblio_id = :biblio_id
             LIMIT 1'
        );
        $fetch->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $fetch->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $fetch->execute();

        $row = $fetch->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [
            'id' => (int) $this->pdo->lastInsertId(),
            'user_id' => $userId,
            'biblio_id' => $biblioId,
            'note' => $cleanNote,
        ];
    }

    public function deleteBookmark(int $userId, int $biblioId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM bookmarks WHERE user_id = :user_id AND biblio_id = :biblio_id'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserNotifications(int $userId, int $limit = 30): array
    {
        $safeLimit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.user_id, n.biblio_id, n.matched_keyword, n.similarity_score,
                    n.title, n.message, n.is_read, n.created_at,
                    b.title AS book_title, b.call_number AS book_call_number
             FROM notifications n
             LEFT JOIN biblios b ON b.id = n.biblio_id
             WHERE n.user_id = :user_id
             ORDER BY n.is_read ASC, n.created_at DESC, n.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function countUnreadNotifications(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM notifications WHERE user_id = :user_id AND is_read = 0'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }

    public function markNotificationRead(int $userId, int $notificationId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :user_id'
        );
        $stmt->bindValue(':id', $notificationId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    public function markAllNotificationsRead(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND is_read = 0'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Paginated & DataTables-compatible user search history.
     *
     * @return array{items: list<array<string, mixed>>, total: int, filtered_total: int}
     */
    public function listUserSearchHistory(int $userId, string $searchFilter = '', int $limit = 20, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);
        $cleanFilter = trim($searchFilter);
        $likeFilter = $cleanFilter !== '' ? ('%' . $cleanFilter . '%') : null;

        $totalStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM search_logs WHERE user_id = :user_id'
        );
        $totalStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $totalStmt->execute();
        $totalRow = $totalStmt->fetch(PDO::FETCH_ASSOC);
        $total = is_array($totalRow) ? (int) ($totalRow['cnt'] ?? 0) : 0;

        $filteredStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM search_logs
             WHERE user_id = :user_id
               AND (:filter_chk IS NULL OR query_text LIKE :filter_like)'
        );
        $filteredStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $filteredStmt->bindValue(':filter_chk', $likeFilter, $likeFilter === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':filter_like', $likeFilter, $likeFilter === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->execute();
        $filteredRow = $filteredStmt->fetch(PDO::FETCH_ASSOC);
        $filteredTotal = is_array($filteredRow) ? (int) ($filteredRow['cnt'] ?? 0) : 0;

        $stmt = $this->pdo->prepare(
            'SELECT id, query_text, normalized_query, search_mode, filters_json,
                    result_count, response_time_ms, created_at
             FROM search_logs
             WHERE user_id = :user_id
               AND (:filter_chk IS NULL OR query_text LIKE :filter_like)
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':filter_chk', $likeFilter, $likeFilter === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':filter_like', $likeFilter, $likeFilter === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => $items,
            'total' => $total,
            'filtered_total' => $filteredTotal,
        ];
    }

    public function deleteUserSearchHistoryItem(int $userId, int $searchLogId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM search_logs WHERE id = :id AND user_id = :user_id'
        );
        $stmt->bindValue(':id', $searchLogId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    public function deleteAllUserSearchHistory(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM search_logs WHERE user_id = :user_id'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    public function countUsers(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM users');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }
}
