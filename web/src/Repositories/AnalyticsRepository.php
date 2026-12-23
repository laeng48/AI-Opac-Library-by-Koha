<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class AnalyticsRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * High-level KPI overview for Admin Dashboard.
     *
     * @return array<string, mixed>
     */
    public function getOverviewStats(): array
    {
        $bibliosStmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM biblios WHERE is_active = 1');
        $bibliosStmt->execute();
        $totalBiblios = (int) (($bibliosStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $usersStmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM users');
        $usersStmt->execute();
        $totalUsers = (int) (($usersStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $bookmarksStmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM bookmarks');
        $bookmarksStmt->execute();
        $totalBookmarks = (int) (($bookmarksStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $search7Stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM search_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)'
        );
        $search7Stmt->bindValue(':days', 7, PDO::PARAM_INT);
        $search7Stmt->execute();
        $searches7d = (int) (($search7Stmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $search30Stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS total_searches,
                    COALESCE(ROUND(AVG(response_time_ms), 1), 0) AS avg_latency_ms,
                    SUM(CASE WHEN result_count = 0 THEN 1 ELSE 0 END) AS zero_result_count
             FROM search_logs
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)'
        );
        $search30Stmt->bindValue(':days', 30, PDO::PARAM_INT);
        $search30Stmt->execute();
        $search30 = $search30Stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $searches30d = (int) ($search30['total_searches'] ?? 0);
        $avgLatencyMs = (float) ($search30['avg_latency_ms'] ?? 0.0);
        $zeroResultCount = (int) ($search30['zero_result_count'] ?? 0);
        $zeroResultRate = $searches30d > 0 ? round(($zeroResultCount / $searches30d) * 100.0, 2) : 0.0;

        $ratingStmt = $this->pdo->prepare(
            'SELECT COALESCE(ROUND(AVG(rating), 2), 0) AS avg_rating, COUNT(*) AS rating_count
             FROM ai_ratings'
        );
        $ratingStmt->execute();
        $ratingRow = $ratingStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $runStmt = $this->pdo->prepare(
            'SELECT id, model_version, trigger_type, triggered_by, training_samples_count,
                    metrics_json, status, artifact_path, started_at, finished_at
             FROM ai_training_runs
             ORDER BY started_at DESC, id DESC
             LIMIT 1'
        );
        $runStmt->execute();
        $latestRun = $runStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($latestRun)) {
            $decodedMetrics = is_string($latestRun['metrics_json'] ?? null)
                ? json_decode($latestRun['metrics_json'], true)
                : ($latestRun['metrics_json'] ?? []);
            $latestRun['metrics'] = is_array($decodedMetrics) ? $decodedMetrics : [];
        } else {
            $latestRun = null;
        }

        return [
            'total_biblios' => $totalBiblios,
            'total_users' => $totalUsers,
            'total_bookmarks' => $totalBookmarks,
            'searches_7d' => $searches7d,
            'searches_30d' => $searches30d,
            'avg_response_time_ms' => $avgLatencyMs,
            'zero_result_count_30d' => $zeroResultCount,
            'zero_result_rate_30d' => $zeroResultRate,
            'avg_rating' => (float) ($ratingRow['avg_rating'] ?? 0.0),
            'rating_count' => (int) ($ratingRow['rating_count'] ?? 0),
            'latest_training_run' => $latestRun,
        ];
    }

    /**
     * Weekly CTR@5, average rating trends, and ai_training_runs history for Chart.js & comparison table.
     *
     * @return array{
     *     ctr_series: list<array<string, mixed>>,
     *     rating_series: list<array<string, mixed>>,
     *     training_runs: list<array<string, mixed>>
     * }
     */
    public function getAiPerformanceSeries(int $days = 90): array
    {
        $safeDays = max(7, min(365, $days));

        $ctrStmt = $this->pdo->prepare(
            'SELECT DATE_FORMAT(s.created_at, \'%x-W%v\') AS period,
                    COUNT(DISTINCT s.id) AS total_searches,
                    COUNT(DISTINCT CASE WHEN ie.id IS NOT NULL AND (ie.rank_position IS NULL OR ie.rank_position <= 5) THEN s.id END) AS clicked_top5
             FROM search_logs s
             LEFT JOIN interaction_events ie
               ON ie.search_log_id = s.id
              AND ie.event_type IN (\'click\', \'rec_click\', \'borrow_click\', \'bookmark\')
             WHERE s.created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)
             GROUP BY DATE_FORMAT(s.created_at, \'%x-W%v\')
             ORDER BY period ASC'
        );
        $ctrStmt->bindValue(':days', $safeDays, PDO::PARAM_INT);
        $ctrStmt->execute();
        /** @var list<array<string, mixed>> $rawCtr */
        $rawCtr = $ctrStmt->fetchAll(PDO::FETCH_ASSOC);

        $ctrSeries = [];
        foreach ($rawCtr as $row) {
            $total = (int) ($row['total_searches'] ?? 0);
            $clicked = (int) ($row['clicked_top5'] ?? 0);
            $ctrSeries[] = [
                'period' => (string) ($row['period'] ?? ''),
                'total_searches' => $total,
                'clicked_top5' => $clicked,
                'ctr_at_5' => $total > 0 ? round($clicked / $total, 4) : 0.0,
            ];
        }

        $ratingStmt = $this->pdo->prepare(
            'SELECT DATE_FORMAT(created_at, \'%x-W%v\') AS period,
                    ROUND(AVG(rating), 2) AS avg_rating,
                    COUNT(*) AS rating_count
             FROM ai_ratings
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)
             GROUP BY DATE_FORMAT(created_at, \'%x-W%v\')
             ORDER BY period ASC'
        );
        $ratingStmt->bindValue(':days', $safeDays, PDO::PARAM_INT);
        $ratingStmt->execute();
        /** @var list<array<string, mixed>> $ratingSeries */
        $ratingSeries = $ratingStmt->fetchAll(PDO::FETCH_ASSOC);

        $runsStmt = $this->pdo->prepare(
            'SELECT r.id, r.model_version, r.trigger_type, r.triggered_by, u.username AS triggered_by_username,
                    r.training_samples_count, r.metrics_json, r.status, r.artifact_path, r.started_at, r.finished_at
             FROM ai_training_runs r
             LEFT JOIN users u ON u.id = r.triggered_by
             ORDER BY r.started_at DESC, r.id DESC
             LIMIT :limit'
        );
        $runsStmt->bindValue(':limit', 25, PDO::PARAM_INT);
        $runsStmt->execute();
        /** @var list<array<string, mixed>> $rawRuns */
        $rawRuns = $runsStmt->fetchAll(PDO::FETCH_ASSOC);

        $trainingRuns = [];
        foreach ($rawRuns as $run) {
            $metrics = is_string($run['metrics_json'] ?? null)
                ? json_decode($run['metrics_json'], true)
                : ($run['metrics_json'] ?? []);
            $run['metrics'] = is_array($metrics) ? $metrics : [];
            $trainingRuns[] = $run;
        }

        return [
            'ctr_series' => $ctrSeries,
            'rating_series' => $ratingSeries,
            'training_runs' => $trainingRuns,
        ];
    }

    /**
     * DataTables server-side aggregated zero-result queries for acquisition planning.
     *
     * @return array{items: list<array<string, mixed>>, total: int, filtered_total: int}
     */
    public function getZeroResultQueries(int $start = 0, int $length = 20, string $search = ''): array
    {
        $safeStart = max(0, $start);
        $safeLength = max(1, min(200, $length));
        $cleanSearch = trim($search);
        $like = $cleanSearch !== '' ? ('%' . $cleanSearch . '%') : null;

        $totalStmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT COALESCE(NULLIF(normalized_query, \'\'), query_text)) AS cnt
             FROM search_logs
             WHERE result_count = 0'
        );
        $totalStmt->execute();
        $total = (int) (($totalStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $filteredStmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT COALESCE(NULLIF(normalized_query, \'\'), query_text)) AS cnt
             FROM search_logs
             WHERE result_count = 0
               AND (:s_chk IS NULL OR query_text LIKE :s_like OR normalized_query LIKE :s_norm_like)'
        );
        $filteredStmt->bindValue(':s_chk', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_like', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_norm_like', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->execute();
        $filteredTotal = (int) (($filteredStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(NULLIF(normalized_query, \'\'), query_text) AS query_text,
                    COUNT(*) AS frequency,
                    MAX(created_at) AS last_searched_at
             FROM search_logs
             WHERE result_count = 0
               AND (:s_chk IS NULL OR query_text LIKE :s_like OR normalized_query LIKE :s_norm_like)
             GROUP BY COALESCE(NULLIF(normalized_query, \'\'), query_text)
             ORDER BY frequency DESC, last_searched_at DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':s_chk', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_like', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_norm_like', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLength, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $safeStart, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => $items,
            'total' => $total,
            'filtered_total' => $filteredTotal,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAllZeroResultQueriesForExport(int $limit = 5000): array
    {
        $safeLimit = max(1, min(10000, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(NULLIF(normalized_query, \'\'), query_text) AS query_text,
                    COUNT(*) AS frequency,
                    MAX(created_at) AS last_searched_at
             FROM search_logs
             WHERE result_count = 0
             GROUP BY COALESCE(NULLIF(normalized_query, \'\'), query_text)
             ORDER BY frequency DESC, last_searched_at DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Faculty trending insights and AI recommendation conversion metrics.
     *
     * @return array{
     *     by_faculty: list<array<string, mixed>>,
     *     conversion: array<string, mixed>
     * }
     */
    public function getFacultyTrends(int $days = 30): array
    {
        $safeDays = max(1, min(365, $days));

        $facStmt = $this->pdo->prepare(
            'SELECT COALESCE(NULLIF(u.faculty, \'\'), \'Guest / Unspecified\') AS faculty,
                    COUNT(s.id) AS search_count,
                    COUNT(DISTINCT s.user_id) AS unique_users
             FROM search_logs s
             LEFT JOIN users u ON u.id = s.user_id
             WHERE s.created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)
             GROUP BY COALESCE(NULLIF(u.faculty, \'\'), \'Guest / Unspecified\')
             ORDER BY search_count DESC
             LIMIT 15'
        );
        $facStmt->bindValue(':days', $safeDays, PDO::PARAM_INT);
        $facStmt->execute();
        /** @var list<array<string, mixed>> $byFaculty */
        $byFaculty = $facStmt->fetchAll(PDO::FETCH_ASSOC);

        $convStmt = $this->pdo->prepare(
            'SELECT
                SUM(CASE WHEN event_type = \'rec_click\' THEN 1 ELSE 0 END) AS rec_clicks,
                SUM(CASE WHEN event_type = \'borrow_click\' THEN 1 ELSE 0 END) AS borrow_clicks,
                SUM(CASE WHEN event_type = \'bookmark\' THEN 1 ELSE 0 END) AS bookmarks,
                SUM(CASE WHEN event_type IN (\'click\', \'rec_click\') THEN 1 ELSE 0 END) AS total_clicks
             FROM interaction_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)'
        );
        $convStmt->bindValue(':days', $safeDays, PDO::PARAM_INT);
        $convStmt->execute();
        $convRow = $convStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $searchStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM search_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)'
        );
        $searchStmt->bindValue(':days', $safeDays, PDO::PARAM_INT);
        $searchStmt->execute();
        $totalSearches = (int) (($searchStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $recClicks = (int) ($convRow['rec_clicks'] ?? 0);
        $borrowClicks = (int) ($convRow['borrow_clicks'] ?? 0);
        $bookmarks = (int) ($convRow['bookmarks'] ?? 0);
        $totalClicks = (int) ($convRow['total_clicks'] ?? 0);

        return [
            'by_faculty' => $byFaculty,
            'conversion' => [
                'window_days' => $safeDays,
                'total_searches' => $totalSearches,
                'total_clicks' => $totalClicks,
                'rec_clicks' => $recClicks,
                'borrow_clicks' => $borrowClicks,
                'bookmarks' => $bookmarks,
                'search_to_click_rate' => $totalSearches > 0 ? round(($totalClicks / $totalSearches) * 100.0, 2) : 0.0,
                'rec_to_borrow_rate' => $recClicks > 0 ? round(($borrowClicks / $recClicks) * 100.0, 2) : 0.0,
            ],
        ];
    }

    /**
     * DataTables server-side user management listing.
     *
     * @return array{items: list<array<string, mixed>>, total: int, filtered_total: int}
     */
    public function listUsers(int $start = 0, int $length = 20, string $search = ''): array
    {
        $safeStart = max(0, $start);
        $safeLength = max(1, min(100, $length));
        $cleanSearch = trim($search);
        $like = $cleanSearch !== '' ? ('%' . $cleanSearch . '%') : null;

        $totalStmt = $this->pdo->prepare('SELECT COUNT(*) AS cnt FROM users');
        $totalStmt->execute();
        $total = (int) (($totalStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $filteredStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM users
             WHERE (:s_chk IS NULL OR username LIKE :s_user OR full_name LIKE :s_name OR email LIKE :s_email OR faculty LIKE :s_fac OR koha_cardnumber LIKE :s_koha)'
        );
        $filteredStmt->bindValue(':s_chk', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_user', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_name', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_email', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_fac', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->bindValue(':s_koha', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $filteredStmt->execute();
        $filteredTotal = (int) (($filteredStmt->fetch(PDO::FETCH_ASSOC)['cnt'] ?? 0));

        $stmt = $this->pdo->prepare(
            'SELECT id, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at,
                    is_active, onboarding_completed, pdpa_consent_at, last_login_at, created_at
             FROM users
             WHERE (:s_chk IS NULL OR username LIKE :s_user OR full_name LIKE :s_name OR email LIKE :s_email OR faculty LIKE :s_fac OR koha_cardnumber LIKE :s_koha)
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':s_chk', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_user', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_name', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_email', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_fac', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':s_koha', $like, $like === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':limit', $safeLength, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $safeStart, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => $items,
            'total' => $total,
            'filtered_total' => $filteredTotal,
        ];
    }

    /**
     * Update a user's RBAC role and/or active status.
     *
     * @return array<string, mixed>|null
     */
    public function updateUserRoleAndStatus(int $targetUserId, ?string $role, ?bool $isActive): ?array
    {
        $findStmt = $this->pdo->prepare(
            'SELECT id, username, full_name, email, faculty, department, user_type, role,
                    koha_patron_id, koha_cardnumber, koha_linked_at, is_active
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $findStmt->bindValue(':id', $targetUserId, PDO::PARAM_INT);
        $findStmt->execute();
        $existing = $findStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($existing)) {
            return null;
        }

        $newRole = ($role === 'admin' || $role === 'member') ? $role : (string) $existing['role'];
        $newActive = $isActive !== null ? ($isActive ? 1 : 0) : (int) $existing['is_active'];

        $updStmt = $this->pdo->prepare(
            'UPDATE users
             SET role = :role, is_active = :is_active
             WHERE id = :id'
        );
        $updStmt->bindValue(':role', $newRole, PDO::PARAM_STR);
        $updStmt->bindValue(':is_active', $newActive, PDO::PARAM_INT);
        $updStmt->bindValue(':id', $targetUserId, PDO::PARAM_INT);
        $updStmt->execute();

        $findStmt->execute();
        $updated = $findStmt->fetch(PDO::FETCH_ASSOC);
        return is_array($updated) ? $updated : null;
    }
}
