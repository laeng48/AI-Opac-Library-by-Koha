<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class KohaSyncRepository
{
    /** @var array<string, string> */
    public const DEFAULT_SETTINGS = [
        'sync_enabled' => '0',
        'sync_mode' => 'koha_rest',
        'oai_pmh_url' => '',
        'oai_metadata_prefix' => 'marcxml',
        'sync_interval_hours' => '24',
        'auto_suppress_deleted' => '1',
        'last_successful_sync_at' => '',
    ];

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Fetch all Koha Auto-Sync settings merged with defaults.
     *
     * @return array<string, string>
     */
    public function getSettings(): array
    {
        $settings = self::DEFAULT_SETTINGS;

        $stmt = $this->pdo->prepare(
            'SELECT setting_key, setting_value FROM koha_sync_settings'
        );
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if ($key !== '' && array_key_exists($key, $settings)) {
                $settings[$key] = $row['setting_value'] === null ? '' : (string) $row['setting_value'];
            }
        }

        return $settings;
    }

    /**
     * Save whitelisted Koha Auto-Sync settings (idempotent upsert compatible with MySQL 8.0 and SQLite).
     *
     * @param array<string, string|int|bool|null> $settings
     */
    public function saveSettings(array $settings): void
    {
        $now = date('Y-m-d H:i:s');
        $startedTx = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $checkStmt = $this->pdo->prepare(
                'SELECT 1 FROM koha_sync_settings WHERE setting_key = :check_key LIMIT 1'
            );
            $updateStmt = $this->pdo->prepare(
                'UPDATE koha_sync_settings
                 SET setting_value = :update_val, updated_at = :update_now
                 WHERE setting_key = :update_key'
            );
            $insertStmt = $this->pdo->prepare(
                'INSERT INTO koha_sync_settings (setting_key, setting_value, updated_at)
                 VALUES (:insert_key, :insert_val, :insert_now)'
            );

            foreach ($settings as $key => $rawValue) {
                if (!array_key_exists($key, self::DEFAULT_SETTINGS)) {
                    continue;
                }
                $strValue = is_bool($rawValue)
                    ? ($rawValue ? '1' : '0')
                    : ($rawValue === null ? '' : (string) $rawValue);

                $checkStmt->bindValue(':check_key', $key, PDO::PARAM_STR);
                $checkStmt->execute();
                $exists = $checkStmt->fetchColumn() !== false;

                if ($exists) {
                    $updateStmt->bindValue(':update_val', $strValue, PDO::PARAM_STR);
                    $updateStmt->bindValue(':update_now', $now, PDO::PARAM_STR);
                    $updateStmt->bindValue(':update_key', $key, PDO::PARAM_STR);
                    $updateStmt->execute();
                } else {
                    $insertStmt->bindValue(':insert_key', $key, PDO::PARAM_STR);
                    $insertStmt->bindValue(':insert_val', $strValue, PDO::PARAM_STR);
                    $insertStmt->bindValue(':insert_now', $now, PDO::PARAM_STR);
                    $insertStmt->execute();
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Create a new sync run record with status = 'running'.
     */
    public function createRun(
        string $syncMode,
        string $triggerType = 'manual',
        ?int $triggeredBy = null,
        ?string $sinceTimestamp = null
    ): int {
        $safeMode = in_array($syncMode, ['oai_pmh', 'koha_rest'], true) ? $syncMode : 'koha_rest';
        $safeTrigger = in_array($triggerType, ['scheduled', 'manual'], true) ? $triggerType : 'manual';
        $startedAt = date('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO koha_sync_runs
                (sync_mode, trigger_type, triggered_by, since_timestamp, status, started_at)
             VALUES
                (:sync_mode, :trigger_type, :triggered_by, :since_timestamp, :status, :started_at)'
        );
        $stmt->bindValue(':sync_mode', $safeMode, PDO::PARAM_STR);
        $stmt->bindValue(':trigger_type', $safeTrigger, PDO::PARAM_STR);
        if ($triggeredBy !== null && $triggeredBy > 0) {
            $stmt->bindValue(':triggered_by', $triggeredBy, PDO::PARAM_INT);
        } else {
            $stmt->bindValue(':triggered_by', null, PDO::PARAM_NULL);
        }
        if ($sinceTimestamp !== null && trim($sinceTimestamp) !== '') {
            $stmt->bindValue(':since_timestamp', trim($sinceTimestamp), PDO::PARAM_STR);
        } else {
            $stmt->bindValue(':since_timestamp', null, PDO::PARAM_NULL);
        }
        $stmt->bindValue(':status', 'running', PDO::PARAM_STR);
        $stmt->bindValue(':started_at', $startedAt, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Mark a sync run as completed or failed with counters and optional summary.
     *
     * @param array{fetched?: int, inserted?: int, updated?: int, suppressed?: int, failed?: int} $counts
     * @param array<string, mixed>|null $summary
     */
    public function finishRun(
        int $runId,
        string $status,
        array $counts = [],
        ?string $errorMessage = null,
        ?array $summary = null
    ): void {
        $safeStatus = in_array($status, ['completed', 'failed'], true) ? $status : 'failed';
        $finishedAt = date('Y-m-d H:i:s');
        $summaryJson = $summary !== null
            ? json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        if ($summaryJson === false) {
            $summaryJson = null;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE koha_sync_runs
             SET status = :status,
                 fetched_count = :fetched_count,
                 inserted_count = :inserted_count,
                 updated_count = :updated_count,
                 suppressed_count = :suppressed_count,
                 failed_count = :failed_count,
                 error_message = :error_message,
                 summary_json = :summary_json,
                 finished_at = :finished_at
             WHERE id = :run_id'
        );
        $stmt->bindValue(':status', $safeStatus, PDO::PARAM_STR);
        $stmt->bindValue(':fetched_count', max(0, (int) ($counts['fetched'] ?? 0)), PDO::PARAM_INT);
        $stmt->bindValue(':inserted_count', max(0, (int) ($counts['inserted'] ?? 0)), PDO::PARAM_INT);
        $stmt->bindValue(':updated_count', max(0, (int) ($counts['updated'] ?? 0)), PDO::PARAM_INT);
        $stmt->bindValue(':suppressed_count', max(0, (int) ($counts['suppressed'] ?? 0)), PDO::PARAM_INT);
        $stmt->bindValue(':failed_count', max(0, (int) ($counts['failed'] ?? 0)), PDO::PARAM_INT);
        if ($errorMessage !== null && trim($errorMessage) !== '') {
            $stmt->bindValue(':error_message', mb_substr(trim($errorMessage), 0, 2000), PDO::PARAM_STR);
        } else {
            $stmt->bindValue(':error_message', null, PDO::PARAM_NULL);
        }
        if ($summaryJson !== null) {
            $stmt->bindValue(':summary_json', $summaryJson, PDO::PARAM_STR);
        } else {
            $stmt->bindValue(':summary_json', null, PDO::PARAM_NULL);
        }
        $stmt->bindValue(':finished_at', $finishedAt, PDO::PARAM_STR);
        $stmt->bindValue(':run_id', $runId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Fetch a single sync run by ID.
     *
     * @return array<string, mixed>|null
     */
    public function getRunById(int $runId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.sync_mode, r.trigger_type, r.triggered_by, r.since_timestamp,
                    r.status, r.fetched_count, r.inserted_count, r.updated_count,
                    r.suppressed_count, r.failed_count, r.error_message, r.summary_json,
                    r.started_at, r.finished_at,
                    u.username AS triggered_by_username,
                    u.full_name AS triggered_by_name
             FROM koha_sync_runs r
             LEFT JOIN users u ON u.id = r.triggered_by
             WHERE r.id = :run_id
             LIMIT 1'
        );
        $stmt->bindValue(':run_id', $runId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRunRow($row) : null;
    }

    /**
     * Fetch the most recent sync run.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestRun(): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.sync_mode, r.trigger_type, r.triggered_by, r.since_timestamp,
                    r.status, r.fetched_count, r.inserted_count, r.updated_count,
                    r.suppressed_count, r.failed_count, r.error_message, r.summary_json,
                    r.started_at, r.finished_at,
                    u.username AS triggered_by_username,
                    u.full_name AS triggered_by_name
             FROM koha_sync_runs r
             LEFT JOIN users u ON u.id = r.triggered_by
             ORDER BY r.id DESC
             LIMIT 1'
        );
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeRunRow($row) : null;
    }

    /**
     * List sync runs with pagination.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listRuns(int $limit = 20, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM koha_sync_runs');
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.sync_mode, r.trigger_type, r.triggered_by, r.since_timestamp,
                    r.status, r.fetched_count, r.inserted_count, r.updated_count,
                    r.suppressed_count, r.failed_count, r.error_message, r.summary_json,
                    r.started_at, r.finished_at,
                    u.username AS triggered_by_username,
                    u.full_name AS triggered_by_name
             FROM koha_sync_runs r
             LEFT JOIN users u ON u.id = r.triggered_by
             ORDER BY r.id DESC
             LIMIT :limit_rows OFFSET :offset_rows'
        );
        $stmt->bindValue(':limit_rows', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':offset_rows', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->normalizeRunRow($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * Insert or update a synced biblio record matched by `ils_biblio_id` or `control_number`.
     * Sets `is_active = 1` and `koha_synced_at = NOW()`.
     *
     * @param array<string, mixed> $record
     * @return 'inserted'|'updated'
     */
    public function upsertSyncedBiblio(array $record): string
    {
        $ilsBiblioId = trim((string) ($record['ils_biblio_id'] ?? ''));
        $controlNumber = trim((string) ($record['control_number'] ?? ''));

        if ($controlNumber === '') {
            if ($ilsBiblioId !== '') {
                $controlNumber = 'KOHA-' . $ilsBiblioId;
            } else {
                $controlNumber = 'SYNC-' . substr(hash('sha256', (string) json_encode($record)), 0, 16);
            }
        }
        $controlNumber = mb_substr($controlNumber, 0, 100);
        $ilsBiblioIdOrNull = $ilsBiblioId !== '' ? mb_substr($ilsBiblioId, 0, 100) : null;

        $existingId = $this->findExistingBiblioId($ilsBiblioIdOrNull, $controlNumber);

        $title = trim((string) ($record['title'] ?? ''));
        if ($title === '') {
            $title = 'Untitled Record (' . $controlNumber . ')';
        }
        $subtitle = $this->nullableTrimmed($record['subtitle'] ?? null);
        $author = $this->nullableTrimmed($record['author'] ?? null);
        $additionalAuthorsJson = $this->encodeNullableJsonArray($record['additional_authors'] ?? null);
        $publisher = $this->nullableTrimmed($record['publisher'] ?? null);
        $pubYear = $this->normalizeYear($record['pub_year'] ?? null);
        $edition = $this->nullableTrimmed($record['edition'] ?? null, 100);
        $isbn = $this->nullableTrimmed($record['isbn'] ?? null, 64);
        $callNumber = $this->nullableTrimmed($record['call_number'] ?? null, 128);
        $subjectsJson = $this->encodeNullableJsonArray($record['subjects'] ?? null);
        $abstract = $this->nullableTrimmed($record['abstract'] ?? null);
        $language = $this->nullableTrimmed($record['language'] ?? null, 20);
        $itemType = $this->nullableTrimmed($record['item_type'] ?? null, 64) ?? 'BOOK';
        $branchCode = $this->nullableTrimmed($record['branch_code'] ?? null, 64);
        $shelvingLocation = $this->nullableTrimmed($record['shelving_location'] ?? null, 128);
        $coverUrl = $this->nullableTrimmed($record['cover_url'] ?? null);

        $rawMarc = $record['raw_marc_json'] ?? '{}';
        if (is_array($rawMarc)) {
            $encodedRaw = json_encode($rawMarc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rawMarcJson = $encodedRaw === false ? '{}' : $encodedRaw;
        } else {
            $rawMarcJson = trim((string) $rawMarc) !== '' ? (string) $rawMarc : '{}';
        }

        $searchableText = $this->buildSearchableText(
            $title,
            $subtitle,
            $author,
            $publisher,
            $isbn,
            $callNumber,
            $abstract,
            $record['subjects'] ?? null
        );

        $now = date('Y-m-d H:i:s');

        if ($existingId !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE biblios
                 SET isbn = :isbn,
                     title = :title,
                     subtitle = :subtitle,
                     author = :author,
                     additional_authors = :additional_authors,
                     publisher = :publisher,
                     pub_year = :pub_year,
                     edition = :edition,
                     call_number = :call_number,
                     subjects = :subjects,
                     abstract = :abstract,
                     language = :language,
                     item_type = :item_type,
                     branch_code = :branch_code,
                     shelving_location = :shelving_location,
                     cover_url = COALESCE(:cover_url, cover_url),
                     ils_biblio_id = COALESCE(:ils_biblio_id, ils_biblio_id),
                     raw_marc_json = :raw_marc_json,
                     searchable_tokenized_text = :searchable_text,
                     is_active = 1,
                     koha_synced_at = :koha_synced_at,
                     updated_at = :updated_at
                 WHERE id = :biblio_id'
            );
            $this->bindNullableString($stmt, ':isbn', $isbn);
            $stmt->bindValue(':title', $title, PDO::PARAM_STR);
            $this->bindNullableString($stmt, ':subtitle', $subtitle);
            $this->bindNullableString($stmt, ':author', $author);
            $this->bindNullableString($stmt, ':additional_authors', $additionalAuthorsJson);
            $this->bindNullableString($stmt, ':publisher', $publisher);
            $this->bindNullableInt($stmt, ':pub_year', $pubYear);
            $this->bindNullableString($stmt, ':edition', $edition);
            $this->bindNullableString($stmt, ':call_number', $callNumber);
            $this->bindNullableString($stmt, ':subjects', $subjectsJson);
            $this->bindNullableString($stmt, ':abstract', $abstract);
            $this->bindNullableString($stmt, ':language', $language);
            $stmt->bindValue(':item_type', $itemType, PDO::PARAM_STR);
            $this->bindNullableString($stmt, ':branch_code', $branchCode);
            $this->bindNullableString($stmt, ':shelving_location', $shelvingLocation);
            $this->bindNullableString($stmt, ':cover_url', $coverUrl);
            $this->bindNullableString($stmt, ':ils_biblio_id', $ilsBiblioIdOrNull);
            $stmt->bindValue(':raw_marc_json', $rawMarcJson, PDO::PARAM_STR);
            $stmt->bindValue(':searchable_text', $searchableText, PDO::PARAM_STR);
            $stmt->bindValue(':koha_synced_at', $now, PDO::PARAM_STR);
            $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
            $stmt->bindValue(':biblio_id', $existingId, PDO::PARAM_INT);
            $stmt->execute();

            return 'updated';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO biblios (
                control_number, isbn, title, subtitle, author, additional_authors,
                publisher, pub_year, edition, call_number, subjects, abstract,
                language, item_type, branch_code, shelving_location, cover_url,
                ils_biblio_id, koha_synced_at, raw_marc_json, searchable_tokenized_text,
                is_active, imported_at, updated_at
             ) VALUES (
                :control_number, :isbn, :title, :subtitle, :author, :additional_authors,
                :publisher, :pub_year, :edition, :call_number, :subjects, :abstract,
                :language, :item_type, :branch_code, :shelving_location, :cover_url,
                :ils_biblio_id, :koha_synced_at, :raw_marc_json, :searchable_text,
                1, :imported_at, :updated_at
             )'
        );
        $stmt->bindValue(':control_number', $controlNumber, PDO::PARAM_STR);
        $this->bindNullableString($stmt, ':isbn', $isbn);
        $stmt->bindValue(':title', $title, PDO::PARAM_STR);
        $this->bindNullableString($stmt, ':subtitle', $subtitle);
        $this->bindNullableString($stmt, ':author', $author);
        $this->bindNullableString($stmt, ':additional_authors', $additionalAuthorsJson);
        $this->bindNullableString($stmt, ':publisher', $publisher);
        $this->bindNullableInt($stmt, ':pub_year', $pubYear);
        $this->bindNullableString($stmt, ':edition', $edition);
        $this->bindNullableString($stmt, ':call_number', $callNumber);
        $this->bindNullableString($stmt, ':subjects', $subjectsJson);
        $this->bindNullableString($stmt, ':abstract', $abstract);
        $this->bindNullableString($stmt, ':language', $language);
        $stmt->bindValue(':item_type', $itemType, PDO::PARAM_STR);
        $this->bindNullableString($stmt, ':branch_code', $branchCode);
        $this->bindNullableString($stmt, ':shelving_location', $shelvingLocation);
        $this->bindNullableString($stmt, ':cover_url', $coverUrl);
        $this->bindNullableString($stmt, ':ils_biblio_id', $ilsBiblioIdOrNull);
        $stmt->bindValue(':koha_synced_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':raw_marc_json', $rawMarcJson, PDO::PARAM_STR);
        $stmt->bindValue(':searchable_text', $searchableText, PDO::PARAM_STR);
        $stmt->bindValue(':imported_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->execute();

        return 'inserted';
    }

    /**
     * Suppress/hide a deleted or OPAC-suppressed biblio by ILS biblio ID (or matching control_number).
     * Sets `is_active = 0` and `koha_synced_at = NOW()`.
     * Returns true if at least one active record was suppressed.
     */
    public function suppressBiblioByIlsId(string $ilsBiblioId): bool
    {
        $cleanId = trim($ilsBiblioId);
        if ($cleanId === '') {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $prefixedControl = 'KOHA-' . $cleanId;

        $stmt = $this->pdo->prepare(
            'UPDATE biblios
             SET is_active = 0,
                 koha_synced_at = :koha_synced_at,
                 updated_at = :updated_at
             WHERE is_active = 1
               AND (
                   ils_biblio_id = :match_ils_id
                   OR control_number = :match_control_direct
                   OR control_number = :match_control_prefixed
               )'
        );
        $stmt->bindValue(':koha_synced_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':match_ils_id', $cleanId, PDO::PARAM_STR);
        $stmt->bindValue(':match_control_direct', $cleanId, PDO::PARAM_STR);
        $stmt->bindValue(':match_control_prefixed', $prefixedControl, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    private function findExistingBiblioId(?string $ilsBiblioId, string $controlNumber): ?int
    {
        if ($ilsBiblioId !== null && $ilsBiblioId !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM biblios WHERE ils_biblio_id = :ils_id LIMIT 1'
            );
            $stmt->bindValue(':ils_id', $ilsBiblioId, PDO::PARAM_STR);
            $stmt->execute();
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        if ($controlNumber !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT id FROM biblios WHERE control_number = :ctrl_num LIMIT 1'
            );
            $stmt->bindValue(':ctrl_num', $controlNumber, PDO::PARAM_STR);
            $stmt->execute();
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRunRow(array $row): array
    {
        $summary = null;
        if (isset($row['summary_json']) && is_string($row['summary_json']) && trim($row['summary_json']) !== '') {
            $decoded = json_decode($row['summary_json'], true);
            if (is_array($decoded)) {
                $summary = $decoded;
            }
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'sync_mode' => (string) ($row['sync_mode'] ?? 'koha_rest'),
            'trigger_type' => (string) ($row['trigger_type'] ?? 'manual'),
            'triggered_by' => isset($row['triggered_by']) && $row['triggered_by'] !== null ? (int) $row['triggered_by'] : null,
            'triggered_by_username' => $row['triggered_by_username'] ?? null,
            'triggered_by_name' => $row['triggered_by_name'] ?? null,
            'since_timestamp' => $row['since_timestamp'] ?? null,
            'status' => (string) ($row['status'] ?? 'running'),
            'fetched_count' => (int) ($row['fetched_count'] ?? 0),
            'inserted_count' => (int) ($row['inserted_count'] ?? 0),
            'updated_count' => (int) ($row['updated_count'] ?? 0),
            'suppressed_count' => (int) ($row['suppressed_count'] ?? 0),
            'failed_count' => (int) ($row['failed_count'] ?? 0),
            'error_message' => $row['error_message'] ?? null,
            'summary' => $summary,
            'started_at' => $row['started_at'] ?? null,
            'finished_at' => $row['finished_at'] ?? null,
        ];
    }

    private function nullableTrimmed(mixed $value, ?int $maxLength = null): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        if ($maxLength !== null && $maxLength > 0) {
            $str = mb_substr($str, 0, $maxLength);
        }
        return $str;
    }

    private function encodeNullableJsonArray(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = [$trimmed];
            }
        }
        if (!is_array($value)) {
            return null;
        }
        $clean = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), $value),
            static fn (string $v): bool => $v !== ''
        )));
        if ($clean === []) {
            return null;
        }
        $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? null : $encoded;
    }

    private function normalizeYear(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return ($value >= 1000 && $value <= 2999) ? $value : null;
        }
        $str = trim((string) $value);
        if (preg_match('/(\d{4})/', $str, $m) === 1) {
            $yr = (int) $m[1];
            return ($yr >= 1000 && $yr <= 2999) ? $yr : null;
        }
        return null;
    }

    private function buildSearchableText(
        string $title,
        ?string $subtitle,
        ?string $author,
        ?string $publisher,
        ?string $isbn,
        ?string $callNumber,
        ?string $abstract,
        mixed $subjects
    ): string {
        $parts = [$title];
        foreach ([$subtitle, $author, $publisher, $isbn, $callNumber, $abstract] as $part) {
            if ($part !== null && $part !== '') {
                $parts[] = $part;
            }
        }
        if (is_array($subjects)) {
            foreach ($subjects as $s) {
                $clean = trim((string) $s);
                if ($clean !== '') {
                    $parts[] = $clean;
                }
            }
        } elseif (is_string($subjects) && trim($subjects) !== '') {
            $decoded = json_decode($subjects, true);
            if (is_array($decoded)) {
                foreach ($decoded as $s) {
                    $clean = trim((string) $s);
                    if ($clean !== '') {
                        $parts[] = $clean;
                    }
                }
            } else {
                $parts[] = trim($subjects);
            }
        }

        $joined = preg_replace('/\s+/u', ' ', implode(' ', $parts));
        return is_string($joined) ? trim($joined) : $title;
    }

    private function bindNullableString(\PDOStatement $stmt, string $param, ?string $value): void
    {
        if ($value === null) {
            $stmt->bindValue($param, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($param, $value, PDO::PARAM_STR);
        }
    }

    private function bindNullableInt(\PDOStatement $stmt, string $param, ?int $value): void
    {
        if ($value === null) {
            $stmt->bindValue($param, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue($param, $value, PDO::PARAM_INT);
        }
    }
}
