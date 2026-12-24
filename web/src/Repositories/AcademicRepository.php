<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class AcademicRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Virtual Shelf Browser: fetch prev N + target + next N active biblios ordered by (call_number, id).
     *
     * @return array{
     *     current: array<string, mixed>,
     *     previous: list<array<string, mixed>>,
     *     next: list<array<string, mixed>>,
     *     items: list<array<string, mixed>>
     * }|null
     */
    public function getShelfBrowse(int $biblioId, int $window = 5): ?array
    {
        $safeWindow = max(1, min(15, $window));

        $curStmt = $this->pdo->prepare(
            'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                    b.cover_url, b.language, b.avg_rating, b.rating_count,
                    COALESCE(c.available_copies, 0) AS available_copies,
                    COALESCE(c.total_copies, 0) AS total_copies
             FROM biblios b
             LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
             WHERE b.id = :id AND b.is_active = 1
             LIMIT 1'
        );
        $curStmt->bindValue(':id', $biblioId, PDO::PARAM_INT);
        $curStmt->execute();
        $current = $curStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($current)) {
            return null;
        }

        $callNumber = trim((string) ($current['call_number'] ?? ''));

        if ($callNumber !== '') {
            $prevStmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                        b.cover_url, b.language, b.avg_rating, b.rating_count,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1
                   AND b.call_number IS NOT NULL
                   AND b.call_number <> \'\'
                   AND (
                       b.call_number < :cn_lt
                       OR (b.call_number = :cn_eq AND b.id < :id_lt)
                   )
                 ORDER BY b.call_number DESC, b.id DESC
                 LIMIT :limit'
            );
            $prevStmt->bindValue(':cn_lt', $callNumber, PDO::PARAM_STR);
            $prevStmt->bindValue(':cn_eq', $callNumber, PDO::PARAM_STR);
            $prevStmt->bindValue(':id_lt', $biblioId, PDO::PARAM_INT);
            $prevStmt->bindValue(':limit', $safeWindow, PDO::PARAM_INT);
            $prevStmt->execute();
            /** @var list<array<string, mixed>> $prevDesc */
            $prevDesc = $prevStmt->fetchAll(PDO::FETCH_ASSOC);
            $previous = array_reverse($prevDesc);

            $nextStmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                        b.cover_url, b.language, b.avg_rating, b.rating_count,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1
                   AND b.call_number IS NOT NULL
                   AND b.call_number <> \'\'
                   AND (
                       b.call_number > :cn_gt
                       OR (b.call_number = :cn_eq AND b.id > :id_gt)
                   )
                 ORDER BY b.call_number ASC, b.id ASC
                 LIMIT :limit'
            );
            $nextStmt->bindValue(':cn_gt', $callNumber, PDO::PARAM_STR);
            $nextStmt->bindValue(':cn_eq', $callNumber, PDO::PARAM_STR);
            $nextStmt->bindValue(':id_gt', $biblioId, PDO::PARAM_INT);
            $nextStmt->bindValue(':limit', $safeWindow, PDO::PARAM_INT);
            $nextStmt->execute();
            /** @var list<array<string, mixed>> $next */
            $next = $nextStmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            // Fallback neighbor ordering by ID when call_number is absent
            $prevStmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                        b.cover_url, b.language, b.avg_rating, b.rating_count,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1 AND b.id < :id_lt
                 ORDER BY b.id DESC
                 LIMIT :limit'
            );
            $prevStmt->bindValue(':id_lt', $biblioId, PDO::PARAM_INT);
            $prevStmt->bindValue(':limit', $safeWindow, PDO::PARAM_INT);
            $prevStmt->execute();
            /** @var list<array<string, mixed>> $prevDesc */
            $prevDesc = $prevStmt->fetchAll(PDO::FETCH_ASSOC);
            $previous = array_reverse($prevDesc);

            $nextStmt = $this->pdo->prepare(
                'SELECT b.id, b.title, b.subtitle, b.author, b.pub_year, b.call_number, b.isbn,
                        b.cover_url, b.language, b.avg_rating, b.rating_count,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM biblios b
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 WHERE b.is_active = 1 AND b.id > :id_gt
                 ORDER BY b.id ASC
                 LIMIT :limit'
            );
            $nextStmt->bindValue(':id_gt', $biblioId, PDO::PARAM_INT);
            $nextStmt->bindValue(':limit', $safeWindow, PDO::PARAM_INT);
            $nextStmt->execute();
            /** @var list<array<string, mixed>> $next */
            $next = $nextStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $items = [];
        foreach ($previous as $row) {
            $row['is_current'] = false;
            $items[] = $row;
        }
        $currentWithFlag = $current;
        $currentWithFlag['is_current'] = true;
        $items[] = $currentWithFlag;
        foreach ($next as $row) {
            $row['is_current'] = false;
            $items[] = $row;
        }

        return [
            'current' => $currentWithFlag,
            'previous' => $previous,
            'next' => $next,
            'items' => $items,
        ];
    }

    /**
     * Search Course Reserves with optional filters.
     *
     * @param array{
     *     q?: ?string,
     *     course_code?: ?string,
     *     instructor?: ?string,
     *     department?: ?string,
     *     semester?: ?string,
     *     active_only?: bool
     * } $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     facets: array{semesters: list<string>, departments: list<string>}
     * }
     */
    public function searchCourseReserves(array $filters = [], int $page = 1, int $limit = 20): array
    {
        $safePage = max(1, $page);
        $safeLimit = max(1, min(100, $limit));
        $offset = ($safePage - 1) * $safeLimit;

        $q = isset($filters['q']) && trim((string) $filters['q']) !== '' ? trim((string) $filters['q']) : null;
        $courseCode = isset($filters['course_code']) && trim((string) $filters['course_code']) !== '' ? trim((string) $filters['course_code']) : null;
        $instructor = isset($filters['instructor']) && trim((string) $filters['instructor']) !== '' ? trim((string) $filters['instructor']) : null;
        $department = isset($filters['department']) && trim((string) $filters['department']) !== '' ? trim((string) $filters['department']) : null;
        $semester = isset($filters['semester']) && trim((string) $filters['semester']) !== '' ? trim((string) $filters['semester']) : null;
        $activeOnly = !array_key_exists('active_only', $filters) || !empty($filters['active_only']) ? 1 : 0;

        $qLike = $q !== null ? ('%' . $q . '%') : null;
        $ccLike = $courseCode !== null ? ('%' . $courseCode . '%') : null;
        $instLike = $instructor !== null ? ('%' . $instructor . '%') : null;
        $deptLike = $department !== null ? ('%' . $department . '%') : null;

        $whereSql = 'WHERE (:active_only = 0 OR cr.is_active = 1)
                       AND (:q_chk IS NULL OR cr.course_code LIKE :q_cc OR cr.course_name LIKE :q_cn OR cr.instructor_name LIKE :q_in OR cr.department LIKE :q_dp OR b.title LIKE :q_bt OR b.author LIKE :q_ba)
                       AND (:cc_chk IS NULL OR cr.course_code LIKE :cc_lk)
                       AND (:in_chk IS NULL OR cr.instructor_name LIKE :in_lk)
                       AND (:dp_chk IS NULL OR cr.department LIKE :dp_lk)
                       AND (:sem_chk IS NULL OR cr.semester = :sem_val)';

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM course_reserves cr
             INNER JOIN biblios b ON b.id = cr.biblio_id AND b.is_active = 1
             ' . $whereSql
        );
        $this->bindCourseReserveFilters($countStmt, $activeOnly, $q, $qLike, $courseCode, $ccLike, $instructor, $instLike, $department, $deptLike, $semester);
        $countStmt->execute();
        $totalRow = $countStmt->fetch(PDO::FETCH_ASSOC);
        $total = is_array($totalRow) ? (int) ($totalRow['cnt'] ?? 0) : 0;

        $items = [];
        if ($total > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT cr.id, cr.course_code, cr.course_name, cr.instructor_name, cr.department,
                        cr.semester, cr.biblio_id, cr.note, cr.is_active, cr.created_at,
                        b.title AS book_title, b.subtitle AS book_subtitle, b.author AS book_author,
                        b.pub_year AS book_pub_year, b.call_number AS book_call_number,
                        b.isbn AS book_isbn, b.cover_url AS book_cover_url,
                        COALESCE(c.available_copies, 0) AS available_copies,
                        COALESCE(c.total_copies, 0) AS total_copies
                 FROM course_reserves cr
                 INNER JOIN biblios b ON b.id = cr.biblio_id AND b.is_active = 1
                 LEFT JOIN ils_availability_cache c ON c.biblio_id = b.id
                 ' . $whereSql . '
                 ORDER BY cr.semester DESC, cr.course_code ASC, cr.id DESC
                 LIMIT :limit OFFSET :offset'
            );
            $this->bindCourseReserveFilters($stmt, $activeOnly, $q, $qLike, $courseCode, $ccLike, $instructor, $instLike, $department, $deptLike, $semester);
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            /** @var list<array<string, mixed>> $items */
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'items' => $items,
            'total' => $total,
            'facets' => $this->getCourseReserveFacets(),
        ];
    }

    /**
     * @param array{
     *     course_code: string,
     *     course_name: string,
     *     instructor_name: string,
     *     department?: ?string,
     *     semester: string,
     *     biblio_id: int,
     *     note?: ?string,
     *     is_active?: bool
     * } $data
     * @return array<string, mixed>
     */
    public function createCourseReserve(array $data): array
    {
        $department = isset($data['department']) && trim((string) $data['department']) !== ''
            ? trim((string) $data['department'])
            : null;
        $note = isset($data['note']) && trim((string) $data['note']) !== ''
            ? trim((string) $data['note'])
            : null;
        $isActive = !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0;

        $stmt = $this->pdo->prepare(
            'INSERT INTO course_reserves (
                course_code, course_name, instructor_name, department, semester, biblio_id, note, is_active
             ) VALUES (
                :course_code, :course_name, :instructor_name, :department, :semester, :biblio_id, :note, :is_active
             )'
        );
        $stmt->bindValue(':course_code', $data['course_code'], PDO::PARAM_STR);
        $stmt->bindValue(':course_name', $data['course_name'], PDO::PARAM_STR);
        $stmt->bindValue(':instructor_name', $data['instructor_name'], PDO::PARAM_STR);
        $stmt->bindValue(':department', $department, $department === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':semester', $data['semester'], PDO::PARAM_STR);
        $stmt->bindValue(':biblio_id', (int) $data['biblio_id'], PDO::PARAM_INT);
        $stmt->bindValue(':note', $note, $note === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':is_active', $isActive, PDO::PARAM_INT);
        $stmt->execute();

        $id = (int) $this->pdo->lastInsertId();
        $created = $this->findCourseReserveById($id);
        return $created ?? array_merge($data, ['id' => $id, 'is_active' => $isActive]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCourseReserveById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT cr.id, cr.course_code, cr.course_name, cr.instructor_name, cr.department,
                    cr.semester, cr.biblio_id, cr.note, cr.is_active, cr.created_at,
                    b.title AS book_title, b.author AS book_author, b.call_number AS book_call_number
             FROM course_reserves cr
             LEFT JOIN biblios b ON b.id = cr.biblio_id
             WHERE cr.id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function deleteCourseReserve(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM course_reserves WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * List serial holdings for a specific biblio.
     *
     * @return list<array<string, mixed>>
     */
    public function listSerialsByBiblio(int $biblioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT sh.id, sh.biblio_id, sh.branch_code, sh.issn, sh.volume, sh.issue,
                    sh.pub_date, sh.status, sh.call_number, sh.note, sh.created_at
             FROM serial_holdings sh
             WHERE sh.biblio_id = :biblio_id
             ORDER BY sh.pub_date DESC, sh.volume DESC, sh.issue DESC, sh.id DESC'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * Search serial holdings across the catalog.
     *
     * @param array{
     *     q?: ?string,
     *     issn?: ?string,
     *     branch?: ?string,
     *     status?: ?string,
     *     biblio_id?: ?int
     * } $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int
     * }
     */
    public function searchSerials(array $filters = [], int $page = 1, int $limit = 20): array
    {
        $safePage = max(1, $page);
        $safeLimit = max(1, min(100, $limit));
        $offset = ($safePage - 1) * $safeLimit;

        $q = isset($filters['q']) && trim((string) $filters['q']) !== '' ? trim((string) $filters['q']) : null;
        $issn = isset($filters['issn']) && trim((string) $filters['issn']) !== '' ? trim((string) $filters['issn']) : null;
        $branch = isset($filters['branch']) && trim((string) $filters['branch']) !== '' ? trim((string) $filters['branch']) : null;
        $status = isset($filters['status']) && in_array($filters['status'], ['received', 'expected', 'missing', 'bound'], true)
            ? (string) $filters['status']
            : null;
        $biblioId = isset($filters['biblio_id']) && (int) $filters['biblio_id'] > 0 ? (int) $filters['biblio_id'] : null;

        $qLike = $q !== null ? ('%' . $q . '%') : null;
        $issnLike = $issn !== null ? ('%' . $issn . '%') : null;

        $whereSql = 'WHERE (:q_chk IS NULL OR b.title LIKE :q_bt OR sh.issn LIKE :q_issn OR sh.call_number LIKE :q_cn OR sh.volume LIKE :q_vol OR sh.issue LIKE :q_iss OR sh.note LIKE :q_note)
                       AND (:issn_chk IS NULL OR sh.issn LIKE :issn_lk)
                       AND (:branch_chk IS NULL OR sh.branch_code = :branch_val)
                       AND (:status_chk IS NULL OR sh.status = :status_val)
                       AND (:bib_chk IS NULL OR sh.biblio_id = :bib_val)';

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM serial_holdings sh
             INNER JOIN biblios b ON b.id = sh.biblio_id AND b.is_active = 1
             ' . $whereSql
        );
        $this->bindSerialFilters($countStmt, $q, $qLike, $issn, $issnLike, $branch, $status, $biblioId);
        $countStmt->execute();
        $totalRow = $countStmt->fetch(PDO::FETCH_ASSOC);
        $total = is_array($totalRow) ? (int) ($totalRow['cnt'] ?? 0) : 0;

        $items = [];
        if ($total > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT sh.id, sh.biblio_id, sh.branch_code, sh.issn, sh.volume, sh.issue,
                        sh.pub_date, sh.status, sh.call_number, sh.note, sh.created_at,
                        b.title AS book_title, b.publisher AS book_publisher, b.cover_url AS book_cover_url
                 FROM serial_holdings sh
                 INNER JOIN biblios b ON b.id = sh.biblio_id AND b.is_active = 1
                 ' . $whereSql . '
                 ORDER BY sh.pub_date DESC, sh.volume DESC, sh.issue DESC, sh.id DESC
                 LIMIT :limit OFFSET :offset'
            );
            $this->bindSerialFilters($stmt, $q, $qLike, $issn, $issnLike, $branch, $status, $biblioId);
            $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            /** @var list<array<string, mixed>> $items */
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * @param array{
     *     biblio_id: int,
     *     branch_code?: ?string,
     *     issn?: ?string,
     *     volume?: ?string,
     *     issue?: ?string,
     *     pub_date?: ?string,
     *     status?: string,
     *     call_number?: ?string,
     *     note?: ?string
     * } $data
     * @return array<string, mixed>
     */
    public function createSerialHolding(array $data): array
    {
        $branchCode = isset($data['branch_code']) && trim((string) $data['branch_code']) !== '' ? trim((string) $data['branch_code']) : null;
        $issn = isset($data['issn']) && trim((string) $data['issn']) !== '' ? trim((string) $data['issn']) : null;
        $volume = isset($data['volume']) && trim((string) $data['volume']) !== '' ? trim((string) $data['volume']) : null;
        $issue = isset($data['issue']) && trim((string) $data['issue']) !== '' ? trim((string) $data['issue']) : null;
        $pubDate = isset($data['pub_date']) && trim((string) $data['pub_date']) !== '' ? trim((string) $data['pub_date']) : null;
        $status = isset($data['status']) && in_array($data['status'], ['received', 'expected', 'missing', 'bound'], true)
            ? (string) $data['status']
            : 'received';
        $callNumber = isset($data['call_number']) && trim((string) $data['call_number']) !== '' ? trim((string) $data['call_number']) : null;
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO serial_holdings (
                biblio_id, branch_code, issn, volume, issue, pub_date, status, call_number, note
             ) VALUES (
                :biblio_id, :branch_code, :issn, :volume, :issue, :pub_date, :status, :call_number, :note
             )'
        );
        $stmt->bindValue(':biblio_id', (int) $data['biblio_id'], PDO::PARAM_INT);
        $stmt->bindValue(':branch_code', $branchCode, $branchCode === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':issn', $issn, $issn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':volume', $volume, $volume === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':issue', $issue, $issue === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':pub_date', $pubDate, $pubDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':call_number', $callNumber, $callNumber === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':note', $note, $note === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        $id = (int) $this->pdo->lastInsertId();
        $created = $this->findSerialHoldingById($id);
        return $created ?? array_merge($data, ['id' => $id, 'status' => $status]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findSerialHoldingById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT sh.id, sh.biblio_id, sh.branch_code, sh.issn, sh.volume, sh.issue,
                    sh.pub_date, sh.status, sh.call_number, sh.note, sh.created_at,
                    b.title AS book_title
             FROM serial_holdings sh
             LEFT JOIN biblios b ON b.id = sh.biblio_id
             WHERE sh.id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function deleteSerialHolding(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM serial_holdings WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    private function bindCourseReserveFilters(
        \PDOStatement $stmt,
        int $activeOnly,
        ?string $q,
        ?string $qLike,
        ?string $courseCode,
        ?string $ccLike,
        ?string $instructor,
        ?string $instLike,
        ?string $department,
        ?string $deptLike,
        ?string $semester
    ): void {
        $stmt->bindValue(':active_only', $activeOnly, PDO::PARAM_INT);
        $stmt->bindValue(':q_chk', $q, $q === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_cc', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_cn', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_in', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_dp', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_bt', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_ba', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':cc_chk', $courseCode, $courseCode === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':cc_lk', $ccLike, $ccLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':in_chk', $instructor, $instructor === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':in_lk', $instLike, $instLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':dp_chk', $department, $department === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':dp_lk', $deptLike, $deptLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':sem_chk', $semester, $semester === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':sem_val', $semester, $semester === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    }

    private function bindSerialFilters(
        \PDOStatement $stmt,
        ?string $q,
        ?string $qLike,
        ?string $issn,
        ?string $issnLike,
        ?string $branch,
        ?string $status,
        ?int $biblioId
    ): void {
        $stmt->bindValue(':q_chk', $q, $q === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_bt', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_issn', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_cn', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_vol', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_iss', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':q_note', $qLike, $qLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':issn_chk', $issn, $issn === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':issn_lk', $issnLike, $issnLike === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':branch_chk', $branch, $branch === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':branch_val', $branch, $branch === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':status_chk', $status, $status === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':status_val', $status, $status === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':bib_chk', $biblioId, $biblioId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':bib_val', $biblioId, $biblioId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    }

    /**
     * @return array{semesters: list<string>, departments: list<string>}
     */
    private function getCourseReserveFacets(): array
    {
        $semesters = [];
        $departments = [];
        try {
            $semStmt = $this->pdo->prepare(
                'SELECT DISTINCT semester FROM course_reserves WHERE is_active = 1 AND semester <> \'\' ORDER BY semester DESC LIMIT 20'
            );
            $semStmt->execute();
            foreach ($semStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($r['semester']) && is_string($r['semester'])) {
                    $semesters[] = $r['semester'];
                }
            }

            $deptStmt = $this->pdo->prepare(
                'SELECT DISTINCT department FROM course_reserves WHERE is_active = 1 AND department IS NOT NULL AND department <> \'\' ORDER BY department ASC LIMIT 50'
            );
            $deptStmt->execute();
            foreach ($deptStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($r['department']) && is_string($r['department'])) {
                    $departments[] = $r['department'];
                }
            }
        } catch (\Throwable) {
            // Non-fatal
        }

        return [
            'semesters' => $semesters,
            'departments' => $departments,
        ];
    }
}
