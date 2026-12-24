<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ReadingListRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * List all reading lists owned by a user with item counts.
     *
     * @return list<array<string, mixed>>
     */
    public function listByUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT rl.id, rl.user_id, rl.name, rl.description, rl.is_public, rl.share_token,
                    rl.created_at, rl.updated_at,
                    COUNT(rli.id) AS item_count
             FROM reading_lists rl
             LEFT JOIN reading_list_items rli ON rli.list_id = rl.id
             WHERE rl.user_id = :user_id
             GROUP BY rl.id, rl.user_id, rl.name, rl.description, rl.is_public, rl.share_token,
                      rl.created_at, rl.updated_at
             ORDER BY rl.updated_at DESC, rl.id DESC'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, name, description, is_public, share_token, created_at, updated_at
             FROM reading_lists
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
    public function findByIdForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, name, description, is_public, share_token, created_at, updated_at
             FROM reading_lists
             WHERE id = :id AND user_id = :user_id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Fetch a publicly shared reading list by its share_token (only if is_public = 1).
     *
     * @return array<string, mixed>|null
     */
    public function findPublicByToken(string $token): ?array
    {
        $cleanToken = trim($token);
        if ($cleanToken === '') {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT rl.id, rl.user_id, rl.name, rl.description, rl.is_public, rl.share_token,
                    rl.created_at, rl.updated_at,
                    u.full_name AS owner_name
             FROM reading_lists rl
             LEFT JOIN users u ON u.id = rl.user_id
             WHERE rl.share_token = :share_token AND rl.is_public = 1
             LIMIT 1'
        );
        $stmt->bindValue(':share_token', $cleanToken, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create a new reading list for a user.
     *
     * @return array<string, mixed>
     */
    public function create(int $userId, string $name, ?string $description = null, bool $isPublic = false): array
    {
        $shareToken = bin2hex(random_bytes(16));

        $stmt = $this->pdo->prepare(
            'INSERT INTO reading_lists (user_id, name, description, is_public, share_token)
             VALUES (:user_id, :name, :description, :is_public, :share_token)'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':name', $name, PDO::PARAM_STR);
        $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':is_public', $isPublic ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':share_token', $shareToken, PDO::PARAM_STR);
        $stmt->execute();

        $newId = (int) $this->pdo->lastInsertId();
        $created = $this->findByIdForUser($newId, $userId);
        if ($created !== null) {
            return $created;
        }

        return [
            'id' => $newId,
            'user_id' => $userId,
            'name' => $name,
            'description' => $description,
            'is_public' => $isPublic ? 1 : 0,
            'share_token' => $shareToken,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Update a reading list owned by a user.
     *
     * @param array{name?: string, description?: ?string, is_public?: bool} $fields
     * @return array<string, mixed>|null
     */
    public function update(int $id, int $userId, array $fields): ?array
    {
        $existing = $this->findByIdForUser($id, $userId);
        if ($existing === null) {
            return null;
        }

        $name = array_key_exists('name', $fields) ? (string) $fields['name'] : (string) $existing['name'];
        $description = array_key_exists('description', $fields)
            ? ($fields['description'] !== null ? (string) $fields['description'] : null)
            : ($existing['description'] !== null ? (string) $existing['description'] : null);
        $isPublic = array_key_exists('is_public', $fields)
            ? ($fields['is_public'] ? 1 : 0)
            : (int) ($existing['is_public'] ?? 0);

        $stmt = $this->pdo->prepare(
            'UPDATE reading_lists
             SET name = :name,
                 description = :description,
                 is_public = :is_public
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->bindValue(':name', $name, PDO::PARAM_STR);
        $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':is_public', $isPublic, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $this->findByIdForUser($id, $userId);
    }

    /**
     * Delete a reading list owned by a user.
     */
    public function delete(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM reading_lists
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * List items in a reading list joined with active biblio metadata.
     *
     * @return list<array<string, mixed>>
     */
    public function listItems(int $listId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT rli.id AS item_id, rli.list_id, rli.biblio_id, rli.note, rli.sort_order, rli.created_at AS added_at,
                    b.title, b.subtitle, b.author, b.publisher, b.pub_year, b.isbn, b.call_number,
                    b.language, b.cover_url, b.avg_rating, b.rating_count,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM reading_list_items rli
             INNER JOIN biblios b ON b.id = rli.biblio_id AND b.is_active = 1
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE rli.list_id = :list_id
             ORDER BY rli.sort_order ASC, rli.created_at DESC, rli.id DESC'
        );
        $stmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Add or update a biblio item in a reading list.
     */
    public function addItem(int $listId, int $biblioId, ?string $note = null, int $sortOrder = 0): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO reading_list_items (list_id, biblio_id, note, sort_order)
             VALUES (:list_id, :biblio_id, :note, :sort_order)
             ON DUPLICATE KEY UPDATE
                note = VALUES(note),
                sort_order = VALUES(sort_order)'
        );
        $stmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':note', $note, $note === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':sort_order', $sortOrder, PDO::PARAM_INT);
        $stmt->execute();

        $touchStmt = $this->pdo->prepare(
            'UPDATE reading_lists SET updated_at = NOW() WHERE id = :list_id'
        );
        $touchStmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
        $touchStmt->execute();

        return true;
    }

    /**
     * Remove a biblio item from a reading list.
     */
    public function removeItem(int $listId, int $biblioId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM reading_list_items
             WHERE list_id = :list_id AND biblio_id = :biblio_id'
        );
        $stmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();

        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $touchStmt = $this->pdo->prepare(
                'UPDATE reading_lists SET updated_at = NOW() WHERE id = :list_id'
            );
            $touchStmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
            $touchStmt->execute();
        }

        return $deleted;
    }
}
