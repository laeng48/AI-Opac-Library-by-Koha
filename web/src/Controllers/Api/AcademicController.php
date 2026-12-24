<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\AcademicRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\ReadingListRepository;
use App\Services\CitationService;

final class AcademicController
{
    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly ReadingListRepository $readingListRepository,
        private readonly AcademicRepository $academicRepository,
        private readonly CitationService $citationService
    ) {
    }

    /**
     * GET /api/v1/books/{id}/citations
     *
     * @param array<string, mixed> $request
     */
    public function bookCitations(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        return Response::success([
            'biblio_id' => $biblioId,
            'title' => (string) ($biblio['title'] ?? ''),
            'citations' => $this->citationService->generateAll($biblio),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/citations/export?format=bibtex|ris
     *
     * @param array<string, mixed> $request
     */
    public function exportBookCitation(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $format = strtolower(trim((string) ($query['format'] ?? 'bibtex')));
        if (!in_array($format, ['bibtex', 'ris', 'apa', 'mla', 'chicago', 'ieee'], true)) {
            return Response::validationError('Unsupported citation export format. Allowed: bibtex, ris, apa, mla, chicago, ieee.');
        }

        $exported = $this->citationService->exportSingle($biblio, $format);
        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($exported['filename'])) ?: 'citation.bib';

        return new Response(
            200,
            [],
            [
                'Content-Type' => $exported['content_type'],
                'Content-Disposition' => 'attachment; filename="' . $safeFilename . '"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ],
            $exported['content']
        );
    }

    /**
     * POST /api/v1/citations/batch
     * Body: { "biblio_ids": [1, 2, 3], "format": "bibtex"|"ris"|"apa"|"mla"|"chicago"|"ieee" }
     *
     * @param array<string, mixed> $request
     */
    public function batchCitations(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $rawIds = $body['biblio_ids'] ?? null;
        $format = strtolower(trim((string) ($body['format'] ?? 'bibtex')));

        if (!is_array($rawIds) || $rawIds === []) {
            return Response::validationError('biblio_ids must be a non-empty array of book IDs.', ['biblio_ids' => 'Required']);
        }

        if (!in_array($format, ['bibtex', 'ris', 'apa', 'mla', 'chicago', 'ieee'], true)) {
            return Response::validationError('Unsupported citation format. Allowed: bibtex, ris, apa, mla, chicago, ieee.');
        }

        $cleanIds = [];
        foreach ($rawIds as $rid) {
            $intId = (int) $rid;
            if ($intId > 0 && !in_array($intId, $cleanIds, true)) {
                $cleanIds[] = $intId;
                if (count($cleanIds) >= 100) {
                    break;
                }
            }
        }

        if ($cleanIds === []) {
            return Response::validationError('No valid biblio_ids provided.');
        }

        $biblioMap = $this->biblioRepository->findByIds($cleanIds);
        $orderedBiblios = [];
        foreach ($cleanIds as $id) {
            if (isset($biblioMap[$id])) {
                $orderedBiblios[] = $biblioMap[$id];
            }
        }

        if ($orderedBiblios === []) {
            return Response::notFound('No active books found for the requested biblio_ids.');
        }

        $exported = $this->citationService->exportBatch($orderedBiblios, $format);

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $download = isset($query['download']) && in_array(strtolower((string) $query['download']), ['1', 'true', 'yes'], true);
        if ($download) {
            $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($exported['filename'])) ?: 'citations_batch.bib';
            return new Response(
                200,
                [],
                [
                    'Content-Type' => $exported['content_type'],
                    'Content-Disposition' => 'attachment; filename="' . $safeFilename . '"',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                ],
                $exported['content']
            );
        }

        return Response::success([
            'format' => $format,
            'count' => count($orderedBiblios),
            'filename' => $exported['filename'],
            'content_type' => $exported['content_type'],
            'content' => $exported['content'],
        ]);
    }

    /**
     * GET /api/v1/books/{id}/shelf-browse
     *
     * @param array<string, mixed> $request
     */
    public function shelfBrowse(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $window = max(1, min(15, (int) ($query['window'] ?? 5)));

        $result = $this->academicRepository->getShelfBrowse($biblioId, $window);
        if ($result === null) {
            return Response::notFound('Book not found.');
        }

        $formatItem = static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'call_number' => $row['call_number'] ?? null,
            'isbn' => $row['isbn'] ?? null,
            'cover_url' => $row['cover_url'] ?? null,
            'language' => $row['language'] ?? null,
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'is_current' => !empty($row['is_current']),
            'url' => '/books/' . (int) $row['id'],
        ];

        return Response::success([
            'biblio_id' => $biblioId,
            'current' => $formatItem($result['current']),
            'previous' => array_map($formatItem, $result['previous']),
            'next' => array_map($formatItem, $result['next']),
            'items' => array_map($formatItem, $result['items']),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/serials
     *
     * @param array<string, mixed> $request
     */
    public function bookSerials(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        $holdings = $this->academicRepository->listSerialsByBiblio($biblioId);

        return Response::success([
            'biblio_id' => $biblioId,
            'title' => (string) ($biblio['title'] ?? ''),
            'items' => array_map(fn (array $r): array => $this->formatSerialHolding($r), $holdings),
            'total' => count($holdings),
        ]);
    }

    /**
     * GET /api/v1/member/lists
     *
     * @param array<string, mixed> $request
     */
    public function listMemberLists(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $userId = (int) $user['id'];
        $lists = $this->readingListRepository->listByUser($userId);

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $includeItems = isset($query['include_items']) && in_array(strtolower((string) $query['include_items']), ['1', 'true', 'yes'], true);

        $formatted = [];
        foreach ($lists as $list) {
            $entry = $this->formatReadingList($list);
            if ($includeItems) {
                $items = $this->readingListRepository->listItems((int) $list['id']);
                $entry['items'] = array_map(fn (array $i): array => $this->formatReadingListItem($i), $items);
            }
            $formatted[] = $entry;
        }

        return Response::success([
            'items' => $formatted,
            'total' => count($formatted),
        ]);
    }

    /**
     * POST /api/v1/member/lists
     *
     * @param array<string, mixed> $request
     */
    public function createMemberList(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 255) {
            return Response::validationError('List name is required (max 255 characters).', ['name' => 'Required']);
        }

        $description = isset($body['description']) && trim((string) $body['description']) !== ''
            ? mb_substr(trim((string) $body['description']), 0, 2000, 'UTF-8')
            : null;
        $isPublic = !empty($body['is_public']);

        $created = $this->readingListRepository->create((int) $user['id'], $name, $description, $isPublic);

        return Response::created([
            'list' => $this->formatReadingList($created),
        ]);
    }

    /**
     * PATCH /api/v1/member/lists/{id}
     *
     * @param array<string, mixed> $request
     */
    public function updateMemberList(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $listId = $this->extractPositiveIntParam($request, 'id');
        if ($listId === null) {
            return Response::validationError('Invalid list ID.');
        }

        $userId = (int) $user['id'];
        $existing = $this->readingListRepository->findByIdForUser($listId, $userId);
        if ($existing === null) {
            return Response::notFound('Reading list not found or access denied.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $fields = [];

        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '' || mb_strlen($name, 'UTF-8') > 255) {
                return Response::validationError('List name cannot be empty (max 255 characters).', ['name' => 'Invalid']);
            }
            $fields['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $desc = trim((string) ($body['description'] ?? ''));
            $fields['description'] = $desc !== '' ? mb_substr($desc, 0, 2000, 'UTF-8') : null;
        }
        if (array_key_exists('is_public', $body)) {
            $fields['is_public'] = (bool) $body['is_public'];
        }

        $updated = $this->readingListRepository->update($listId, $userId, $fields);
        if ($updated === null) {
            return Response::notFound('Reading list not found.');
        }

        return Response::success([
            'list' => $this->formatReadingList($updated),
        ]);
    }

    /**
     * DELETE /api/v1/member/lists/{id}
     *
     * @param array<string, mixed> $request
     */
    public function deleteMemberList(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $listId = $this->extractPositiveIntParam($request, 'id');
        if ($listId === null) {
            return Response::validationError('Invalid list ID.');
        }

        $deleted = $this->readingListRepository->delete($listId, (int) $user['id']);
        if (!$deleted) {
            return Response::notFound('Reading list not found or access denied.');
        }

        return Response::success(['deleted' => true, 'id' => $listId]);
    }

    /**
     * POST /api/v1/member/lists/{id}/items
     *
     * @param array<string, mixed> $request
     */
    public function addMemberListItem(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $listId = $this->extractPositiveIntParam($request, 'id');
        if ($listId === null) {
            return Response::validationError('Invalid list ID.');
        }

        $userId = (int) $user['id'];
        $list = $this->readingListRepository->findByIdForUser($listId, $userId);
        if ($list === null) {
            return Response::notFound('Reading list not found or access denied.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) ? (int) $body['biblio_id'] : 0;
        if ($biblioId <= 0) {
            return Response::validationError('Valid biblio_id is required.', ['biblio_id' => 'Required']);
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        $note = isset($body['note']) && trim((string) $body['note']) !== ''
            ? mb_substr(trim((string) $body['note']), 0, 1000, 'UTF-8')
            : null;
        $sortOrder = isset($body['sort_order']) && is_numeric($body['sort_order']) ? (int) $body['sort_order'] : 0;

        $this->readingListRepository->addItem($listId, $biblioId, $note, $sortOrder);
        $items = $this->readingListRepository->listItems($listId);

        return Response::created([
            'list_id' => $listId,
            'biblio_id' => $biblioId,
            'items' => array_map(fn (array $i): array => $this->formatReadingListItem($i), $items),
        ]);
    }

    /**
     * DELETE /api/v1/member/lists/{id}/items/{biblio_id}
     *
     * @param array<string, mixed> $request
     */
    public function removeMemberListItem(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $listId = $this->extractPositiveIntParam($request, 'id');
        $biblioId = $this->extractPositiveIntParam($request, 'biblio_id');
        if ($listId === null || $biblioId === null) {
            return Response::validationError('Invalid list ID or biblio ID.');
        }

        $list = $this->readingListRepository->findByIdForUser($listId, (int) $user['id']);
        if ($list === null) {
            return Response::notFound('Reading list not found or access denied.');
        }

        $removed = $this->readingListRepository->removeItem($listId, $biblioId);
        if (!$removed) {
            return Response::notFound('Item not found in this reading list.');
        }

        return Response::success([
            'deleted' => true,
            'list_id' => $listId,
            'biblio_id' => $biblioId,
        ]);
    }

    /**
     * GET /api/v1/lists/public/{token}
     *
     * @param array<string, mixed> $request
     */
    public function getPublicList(array $request): Response
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $token = trim((string) ($params['token'] ?? ''));

        if ($token === '' || !preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $token)) {
            return Response::notFound('Shared reading list not found.');
        }

        $list = $this->readingListRepository->findPublicByToken($token);
        if ($list === null) {
            return Response::notFound('Shared reading list not found or is private.');
        }

        $items = $this->readingListRepository->listItems((int) $list['id']);

        return Response::success([
            'list' => [
                'id' => (int) $list['id'],
                'name' => (string) $list['name'],
                'description' => $list['description'] ?? null,
                'owner_name' => $list['owner_name'] ?? null,
                'share_token' => (string) $list['share_token'],
                'created_at' => $list['created_at'] ?? null,
                'updated_at' => $list['updated_at'] ?? null,
            ],
            'items' => array_map(fn (array $i): array => $this->formatReadingListItem($i), $items),
            'total' => count($items),
        ]);
    }

    /**
     * GET /api/v1/course-reserves
     *
     * @param array<string, mixed> $request
     */
    public function listCourseReserves(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));

        $activeOnly = !isset($query['include_inactive'])
            || !in_array(strtolower((string) $query['include_inactive']), ['1', 'true', 'yes'], true);

        $result = $this->academicRepository->searchCourseReserves([
            'q' => isset($query['q']) ? (string) $query['q'] : null,
            'course_code' => isset($query['course_code']) ? (string) $query['course_code'] : null,
            'instructor' => isset($query['instructor']) ? (string) $query['instructor'] : null,
            'department' => isset($query['department']) ? (string) $query['department'] : null,
            'semester' => isset($query['semester']) ? (string) $query['semester'] : null,
            'active_only' => $activeOnly,
        ], $page, $limit);

        return Response::success([
            'items' => array_map(fn (array $r): array => $this->formatCourseReserve($r), $result['items']),
            'facets' => $result['facets'],
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['total'],
                'total_pages' => $limit > 0 ? (int) ceil($result['total'] / $limit) : 0,
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/course-reserves
     *
     * @param array<string, mixed> $request
     */
    public function createCourseReserve(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];

        $courseCode = trim((string) ($body['course_code'] ?? ''));
        $courseName = trim((string) ($body['course_name'] ?? ''));
        $instructorName = trim((string) ($body['instructor_name'] ?? ''));
        $semester = trim((string) ($body['semester'] ?? ''));
        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) ? (int) $body['biblio_id'] : 0;

        $errors = [];
        if ($courseCode === '' || mb_strlen($courseCode, 'UTF-8') > 64) {
            $errors['course_code'] = 'Required (max 64 chars)';
        }
        if ($courseName === '' || mb_strlen($courseName, 'UTF-8') > 255) {
            $errors['course_name'] = 'Required (max 255 chars)';
        }
        if ($instructorName === '' || mb_strlen($instructorName, 'UTF-8') > 255) {
            $errors['instructor_name'] = 'Required (max 255 chars)';
        }
        if ($semester === '' || mb_strlen($semester, 'UTF-8') > 64) {
            $errors['semester'] = 'Required (max 64 chars)';
        }
        if ($biblioId <= 0) {
            $errors['biblio_id'] = 'Valid biblio_id is required';
        }
        if ($errors !== []) {
            return Response::validationError('Invalid course reserve data.', $errors);
        }

        if ($this->biblioRepository->findById($biblioId) === null) {
            return Response::notFound('Referenced book not found.');
        }

        $created = $this->academicRepository->createCourseReserve([
            'course_code' => $courseCode,
            'course_name' => $courseName,
            'instructor_name' => $instructorName,
            'department' => isset($body['department']) ? (string) $body['department'] : null,
            'semester' => $semester,
            'biblio_id' => $biblioId,
            'note' => isset($body['note']) ? (string) $body['note'] : null,
            'is_active' => !array_key_exists('is_active', $body) || (bool) $body['is_active'],
        ]);

        return Response::created([
            'course_reserve' => $this->formatCourseReserve($created),
        ]);
    }

    /**
     * DELETE /api/v1/admin/course-reserves/{id}
     *
     * @param array<string, mixed> $request
     */
    public function deleteCourseReserve(array $request): Response
    {
        $id = $this->extractPositiveIntParam($request, 'id');
        if ($id === null) {
            return Response::validationError('Invalid course reserve ID.');
        }

        $deleted = $this->academicRepository->deleteCourseReserve($id);
        if (!$deleted) {
            return Response::notFound('Course reserve entry not found.');
        }

        return Response::success(['deleted' => true, 'id' => $id]);
    }

    /**
     * GET /api/v1/serials
     *
     * @param array<string, mixed> $request
     */
    public function listSerials(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));

        $result = $this->academicRepository->searchSerials([
            'q' => isset($query['q']) ? (string) $query['q'] : null,
            'issn' => isset($query['issn']) ? (string) $query['issn'] : null,
            'branch' => isset($query['branch']) ? (string) $query['branch'] : null,
            'status' => isset($query['status']) ? (string) $query['status'] : null,
            'biblio_id' => isset($query['biblio_id']) && is_numeric($query['biblio_id']) ? (int) $query['biblio_id'] : null,
        ], $page, $limit);

        return Response::success([
            'items' => array_map(fn (array $r): array => $this->formatSerialHolding($r), $result['items']),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['total'],
                'total_pages' => $limit > 0 ? (int) ceil($result['total'] / $limit) : 0,
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/serials
     *
     * @param array<string, mixed> $request
     */
    public function createSerial(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) ? (int) $body['biblio_id'] : 0;

        if ($biblioId <= 0) {
            return Response::validationError('Valid biblio_id is required.', ['biblio_id' => 'Required']);
        }

        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'received';
        if (!in_array($status, ['received', 'expected', 'missing', 'bound'], true)) {
            return Response::validationError('Invalid status. Allowed: received, expected, missing, bound.', ['status' => 'Invalid']);
        }

        if ($this->biblioRepository->findById($biblioId) === null) {
            return Response::notFound('Referenced book/journal not found.');
        }

        $created = $this->academicRepository->createSerialHolding([
            'biblio_id' => $biblioId,
            'branch_code' => isset($body['branch_code']) ? (string) $body['branch_code'] : null,
            'issn' => isset($body['issn']) ? (string) $body['issn'] : null,
            'volume' => isset($body['volume']) ? (string) $body['volume'] : null,
            'issue' => isset($body['issue']) ? (string) $body['issue'] : null,
            'pub_date' => isset($body['pub_date']) ? (string) $body['pub_date'] : null,
            'status' => $status,
            'call_number' => isset($body['call_number']) ? (string) $body['call_number'] : null,
            'note' => isset($body['note']) ? (string) $body['note'] : null,
        ]);

        return Response::created([
            'serial' => $this->formatSerialHolding($created),
        ]);
    }

    /**
     * DELETE /api/v1/admin/serials/{id}
     *
     * @param array<string, mixed> $request
     */
    public function deleteSerial(array $request): Response
    {
        $id = $this->extractPositiveIntParam($request, 'id');
        if ($id === null) {
            return Response::validationError('Invalid serial holding ID.');
        }

        $deleted = $this->academicRepository->deleteSerialHolding($id);
        if (!$deleted) {
            return Response::notFound('Serial holding not found.');
        }

        return Response::success(['deleted' => true, 'id' => $id]);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function requireAuthenticatedUser(array $request): ?array
    {
        return is_array($request['user'] ?? null) ? $request['user'] : null;
    }

    /**
     * @param array<string, mixed> $request
     */
    private function extractPositiveIntParam(array $request, string $name): ?int
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $raw = $params[$name] ?? null;
        if ($raw === null || !ctype_digit((string) $raw)) {
            return null;
        }
        $val = (int) $raw;
        return $val > 0 ? $val : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatReadingList(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'description' => $row['description'] ?? null,
            'is_public' => !empty($row['is_public']),
            'share_token' => (string) ($row['share_token'] ?? ''),
            'share_url' => '/lists/' . (string) ($row['share_token'] ?? ''),
            'item_count' => isset($row['item_count']) ? (int) $row['item_count'] : 0,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatReadingListItem(array $row): array
    {
        $biblioId = (int) ($row['biblio_id'] ?? 0);
        return [
            'item_id' => (int) ($row['item_id'] ?? 0),
            'list_id' => (int) ($row['list_id'] ?? 0),
            'biblio_id' => $biblioId,
            'note' => $row['note'] ?? null,
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'added_at' => $row['added_at'] ?? null,
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'publisher' => $row['publisher'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'isbn' => $row['isbn'] ?? null,
            'call_number' => $row['call_number'] ?? null,
            'language' => $row['language'] ?? null,
            'cover_url' => $row['cover_url'] ?? null,
            'avg_rating' => (float) ($row['avg_rating'] ?? 0.0),
            'rating_count' => (int) ($row['rating_count'] ?? 0),
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'url' => '/books/' . $biblioId,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatCourseReserve(array $row): array
    {
        $biblioId = (int) ($row['biblio_id'] ?? 0);
        return [
            'id' => (int) ($row['id'] ?? 0),
            'course_code' => (string) ($row['course_code'] ?? ''),
            'course_name' => (string) ($row['course_name'] ?? ''),
            'instructor_name' => (string) ($row['instructor_name'] ?? ''),
            'department' => $row['department'] ?? null,
            'semester' => (string) ($row['semester'] ?? ''),
            'biblio_id' => $biblioId,
            'note' => $row['note'] ?? null,
            'is_active' => !empty($row['is_active']),
            'created_at' => $row['created_at'] ?? null,
            'book_title' => $row['book_title'] ?? null,
            'book_subtitle' => $row['book_subtitle'] ?? null,
            'book_author' => $row['book_author'] ?? null,
            'book_pub_year' => isset($row['book_pub_year']) && $row['book_pub_year'] !== null ? (int) $row['book_pub_year'] : null,
            'book_call_number' => $row['book_call_number'] ?? null,
            'book_isbn' => $row['book_isbn'] ?? null,
            'book_cover_url' => $row['book_cover_url'] ?? null,
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'book_url' => '/books/' . $biblioId,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatSerialHolding(array $row): array
    {
        $biblioId = (int) ($row['biblio_id'] ?? 0);
        return [
            'id' => (int) ($row['id'] ?? 0),
            'biblio_id' => $biblioId,
            'branch_code' => $row['branch_code'] ?? null,
            'issn' => $row['issn'] ?? null,
            'volume' => $row['volume'] ?? null,
            'issue' => $row['issue'] ?? null,
            'pub_date' => $row['pub_date'] ?? null,
            'status' => (string) ($row['status'] ?? 'received'),
            'call_number' => $row['call_number'] ?? null,
            'note' => $row['note'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'book_title' => $row['book_title'] ?? null,
            'book_publisher' => $row['book_publisher'] ?? null,
            'book_cover_url' => $row['book_cover_url'] ?? null,
            'book_url' => '/books/' . $biblioId,
        ];
    }
}
