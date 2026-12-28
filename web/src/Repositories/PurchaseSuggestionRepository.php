<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class PurchaseSuggestionRepository
{
    public const VALID_STATUSES = ['pending', 'reviewing', 'approved', 'ordered', 'available', 'rejected'];
    public const VALID_ITEM_TYPES = ['BOOK', 'EBOOK', 'SERIAL', 'AV', 'OTHER'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(int $userId, array $data): int
    {
        $sql = 'INSERT INTO purchase_suggestions
                (user_id, title, author, isbn, publisher, pub_year, item_type, reason, source_query, status, created_at, updated_at)
                VALUES (:user_id, :title, :author, :isbn, :publisher, :pub_year, :item_type, :reason, :source_query, :status, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':title' => (string) ($data['title'] ?? ''),
            ':author' => $data['author'] !== null && $data['author'] !== '' ? (string) $data['author'] : null,
            ':isbn' => $data['isbn'] !== null && $data['isbn'] !== '' ? (string) $data['isbn'] : null,
            ':publisher' => $data['publisher'] !== null && $data['publisher'] !== '' ? (string) $data['publisher'] : null,
            ':pub_year' => $data['pub_year'] !== null && $data['pub_year'] !== '' ? (string) $data['pub_year'] : null,
            ':item_type' => (string) ($data['item_type'] ?? 'BOOK'),
            ':reason' => $data['reason'] !== null && $data['reason'] !== '' ? (string) $data['reason'] : null,
            ':source_query' => $data['source_query'] !== null && $data['source_query'] !== '' ? (string) $data['source_query'] : null,
            ':status' => 'pending',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ps.*, u.username, u.full_name, u.faculty
             FROM purchase_suggestions ps
             LEFT JOIN users u ON u.id = ps.user_id
             WHERE ps.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listByUser(int $userId, int $limit = 50): array
    {
        $safeLimit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, title, author, isbn, publisher, pub_year, item_type, reason, source_query,
                    status, admin_note, reviewed_at, created_at, updated_at
             FROM purchase_suggestions
             WHERE user_id = :user_id
             ORDER BY created_at DESC, id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Cancel (delete) a suggestion only if owned by $userId and still in 'pending' status.
     */
    public function cancelByUser(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM purchase_suggestions
             WHERE id = :id AND user_id = :user_id AND status = :status'
        );
        $stmt->execute([
            ':id' => $id,
            ':user_id' => $userId,
            ':status' => 'pending',
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForAdmin(?string $status = null, int $limit = 100): array
    {
        $safeLimit = max(1, min(200, $limit));
        if ($status !== null && in_array($status, self::VALID_STATUSES, true)) {
            $stmt = $this->pdo->prepare(
                'SELECT ps.*, u.username, u.full_name, u.faculty, r.full_name AS reviewer_name
                 FROM purchase_suggestions ps
                 LEFT JOIN users u ON u.id = ps.user_id
                 LEFT JOIN users r ON r.id = ps.reviewed_by
                 WHERE ps.status = :status
                 ORDER BY ps.created_at DESC, ps.id DESC
                 LIMIT :lim'
            );
            $stmt->bindValue(':status', $status, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT ps.*, u.username, u.full_name, u.faculty, r.full_name AS reviewer_name
                 FROM purchase_suggestions ps
                 LEFT JOIN users u ON u.id = ps.user_id
                 LEFT JOIN users r ON r.id = ps.reviewed_by
                 ORDER BY ps.created_at DESC, ps.id DESC
                 LIMIT :lim'
            );
            $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();
        }

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateStatusByAdmin(int $id, int $adminUserId, string $status, ?string $adminNote): bool
    {
        if (!in_array($status, self::VALID_STATUSES, true)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE purchase_suggestions
             SET status = :status,
                 admin_note = :admin_note,
                 reviewed_by = :reviewed_by,
                 reviewed_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute([
            ':status' => $status,
            ':admin_note' => $adminNote !== null && trim($adminNote) !== '' ? trim($adminNote) : null,
            ':reviewed_by' => $adminUserId,
            ':id' => $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, int>
     */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::VALID_STATUSES, 0);
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS cnt FROM purchase_suggestions GROUP BY status');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $st = (string) ($row['status'] ?? '');
            if (isset($counts[$st])) {
                $counts[$st] = (int) ($row['cnt'] ?? 0);
            }
        }

        return $counts;
    }
}
