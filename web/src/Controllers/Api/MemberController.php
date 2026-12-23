<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;

final class MemberController
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly BiblioRepository $biblioRepository,
        private readonly AiClientService $aiClientService
    ) {
    }

    /**
     * GET /api/v1/member/recommendations
     *
     * @param array<string, mixed> $request
     */
    public function recommendations(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $limit = max(1, min(30, (int) ($query['limit'] ?? 12)));
        $userId = (int) $user['id'];
        $faculty = is_string($user['faculty'] ?? null) ? $user['faculty'] : null;

        $interestRows = $this->userRepository->getUserInterests($userId);
        $interestKeywords = array_values(array_map(
            static fn (array $r): string => (string) $r['keyword'],
            $interestRows
        ));

        // 1. Prioritize newly imported books that matched this user's saved interests (from notifications)
        $newArrivalItems = [];
        $seenBiblioIds = [];
        try {
            $notifRows = $this->userRepository->getUserNotifications($userId, min(10, $limit));
            $notifBiblioIds = [];
            $notifMetaByBid = [];
            foreach ($notifRows as $nr) {
                $nbid = isset($nr['biblio_id']) ? (int) $nr['biblio_id'] : 0;
                if ($nbid > 0 && !isset($notifMetaByBid[$nbid])) {
                    $notifBiblioIds[] = $nbid;
                    $notifMetaByBid[$nbid] = [
                        'matched_keyword' => is_string($nr['matched_keyword'] ?? null) ? trim((string) $nr['matched_keyword']) : null,
                        'similarity_score' => (float) ($nr['similarity_score'] ?? 0.9),
                        'is_read' => !empty($nr['is_read']),
                    ];
                }
            }
            if ($notifBiblioIds !== []) {
                $notifBiblioMap = $this->biblioRepository->findByIds($notifBiblioIds);
                foreach ($notifBiblioIds as $nbid) {
                    if (!isset($notifBiblioMap[$nbid])) {
                        continue;
                    }
                    $meta = $notifMetaByBid[$nbid];
                    $kw = $meta['matched_keyword'];
                    $formatted = $this->formatBookCard($notifBiblioMap[$nbid]);
                    $formatted['recommendation_score'] = $meta['similarity_score'];
                    $formatted['is_new_arrival'] = true;
                    $formatted['matched_keyword'] = $kw;
                    $formatted['recommendation_reason'] = $kw !== null && $kw !== ''
                        ? ('หนังสือเข้าใหม่ · ตรงหัวข้อที่สนใจ: ' . $kw)
                        : 'หนังสือเข้าใหม่ตรงกับความสนใจของคุณ';
                    $newArrivalItems[] = $formatted;
                    $seenBiblioIds[$nbid] = true;
                }
            }
        } catch (\Throwable $e) {
            error_log('[OPAC-MEMBER] New-arrival recommendation merge warning: ' . $e->getMessage());
        }

        $items = $newArrivalItems;
        $source = 'cold_start_fallback';

        try {
            $aiRes = $this->aiClientService->getRecommendations([
                'user_id' => $userId,
                'faculty' => $faculty,
                'interests' => $interestKeywords,
                'limit' => $limit,
            ]);

            if ($aiRes['ok'] && is_array($aiRes['data']) && isset($aiRes['data']['items']) && is_array($aiRes['data']['items'])) {
                $rankedIds = [];
                $scoreMap = [];
                foreach ($aiRes['data']['items'] as $entry) {
                    if (!is_array($entry) || !isset($entry['biblio_id'])) {
                        continue;
                    }
                    $bid = (int) $entry['biblio_id'];
                    if ($bid > 0 && !isset($seenBiblioIds[$bid])) {
                        $rankedIds[] = $bid;
                        $scoreMap[$bid] = [
                            'score' => (float) ($entry['score'] ?? $entry['final_score'] ?? 0.0),
                            'reason' => is_string($entry['reason'] ?? null) ? $entry['reason'] : null,
                        ];
                    }
                }

                $biblioMap = $this->biblioRepository->findByIds($rankedIds);
                foreach ($rankedIds as $bid) {
                    if (!isset($biblioMap[$bid])) {
                        continue;
                    }
                    $formatted = $this->formatBookCard($biblioMap[$bid]);
                    $formatted['recommendation_score'] = $scoreMap[$bid]['score'];
                    $formatted['is_new_arrival'] = false;
                    $formatted['matched_keyword'] = $this->findMatchedInterestKeyword($biblioMap[$bid], $interestKeywords);
                    $formatted['recommendation_reason'] = $scoreMap[$bid]['reason']
                        ?? ($formatted['matched_keyword'] !== null
                            ? ('ตรงหัวข้อที่สนใจ: ' . $formatted['matched_keyword'])
                            : 'ตรงกับความสนใจและประวัติการอ่านของคุณ');
                    $items[] = $formatted;
                    $seenBiblioIds[$bid] = true;
                }

                if ($items !== []) {
                    $resolvedSource = $aiRes['data']['strategy'] ?? $aiRes['data']['source'] ?? null;
                    $source = is_string($resolvedSource) && $resolvedSource !== '' ? $resolvedSource : 'personalized_ai';
                }
            }
        } catch (\Throwable $e) {
            error_log('[OPAC-MEMBER] Recommendation AI fallback: ' . $e->getMessage());
        }

        if (count($items) < $limit) {
            $fallbackRows = $this->biblioRepository->findColdStartRecommendations($interestKeywords, $faculty, $limit);
            foreach ($fallbackRows as $row) {
                $bid = (int) ($row['id'] ?? 0);
                if ($bid <= 0 || isset($seenBiblioIds[$bid])) {
                    continue;
                }
                $matchedKw = $this->findMatchedInterestKeyword($row, $interestKeywords);
                $formatted = $this->formatBookCard($row);
                $formatted['recommendation_score'] = (float) ($row['popularity_score'] ?? 0.0);
                $formatted['is_new_arrival'] = false;
                $formatted['matched_keyword'] = $matchedKw;
                $formatted['recommendation_reason'] = $matchedKw !== null
                    ? ('ตรงหัวข้อที่สนใจ: ' . $matchedKw)
                    : ($faculty !== null && $faculty !== '' ? ('แนะนำสำหรับคณะ ' . $faculty) : 'หนังสือยอดนิยมและเข้าใหม่ในห้องสมุด');
                $items[] = $formatted;
                $seenBiblioIds[$bid] = true;
                if (count($items) >= $limit) {
                    break;
                }
            }
        }

        $items = array_slice($items, 0, $limit);

        return Response::success([
            'source' => $source,
            'interests' => $interestKeywords,
            'new_arrivals_count' => count($newArrivalItems),
            'items' => $items,
            'summary' => [
                'bookmarks_count' => $this->userRepository->countUserBookmarks($userId),
                'interests_count' => count($interestRows),
                'unread_notifications_count' => $this->userRepository->countUnreadNotifications($userId),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $biblio
     * @param list<string> $keywords
     */
    private function findMatchedInterestKeyword(array $biblio, array $keywords): ?string
    {
        if ($keywords === []) {
            return null;
        }
        $haystack = mb_strtolower(
            (string) ($biblio['title'] ?? '') . ' '
            . (string) ($biblio['subtitle'] ?? '') . ' '
            . (is_string($biblio['subjects'] ?? null) ? $biblio['subjects'] : json_encode($biblio['subjects'] ?? [], JSON_UNESCAPED_UNICODE)) . ' '
            . (string) ($biblio['abstract'] ?? ''),
            'UTF-8'
        );
        foreach ($keywords as $kw) {
            $clean = trim($kw);
            if ($clean !== '' && str_contains($haystack, mb_strtolower($clean, 'UTF-8'))) {
                return $clean;
            }
        }
        return null;
    }

    /**
     * GET /api/v1/member/history
     * Supports both DataTables server-side params (draw, start, length, search[value]) and page/limit.
     *
     * @param array<string, mixed> $request
     */
    public function listHistory(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $draw = isset($query['draw']) && is_numeric($query['draw']) ? (int) $query['draw'] : 1;

        if (isset($query['start']) || isset($query['length'])) {
            $offset = max(0, (int) ($query['start'] ?? 0));
            $limit = max(1, min(100, (int) ($query['length'] ?? 20)));
            $page = (int) floor($offset / $limit) + 1;
        } else {
            $page = max(1, (int) ($query['page'] ?? 1));
            $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));
            $offset = ($page - 1) * $limit;
        }

        $searchFilter = '';
        if (isset($query['search']) && is_array($query['search']) && is_string($query['search']['value'] ?? null)) {
            $searchFilter = trim($query['search']['value']);
        } elseif (is_string($query['q'] ?? null)) {
            $searchFilter = trim($query['q']);
        }

        $result = $this->userRepository->listUserSearchHistory((int) $user['id'], $searchFilter, $limit, $offset);

        return Response::success([
            'draw' => $draw,
            'recordsTotal' => $result['total'],
            'recordsFiltered' => $result['filtered_total'],
            'items' => $result['items'],
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['filtered_total'],
                'total_pages' => (int) ceil($result['filtered_total'] / $limit),
            ],
        ]);
    }

    /**
     * DELETE /api/v1/member/history/{id}
     *
     * @param array<string, mixed> $request
     */
    public function deleteHistoryItem(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $rawId = (string) ($request['params']['id'] ?? '');
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return Response::validationError('Invalid history record ID.');
        }

        $deleted = $this->userRepository->deleteUserSearchHistoryItem((int) $user['id'], (int) $rawId);
        if (!$deleted) {
            return Response::notFound('Search history item not found.');
        }

        return Response::success([
            'deleted' => true,
            'id' => (int) $rawId,
        ]);
    }

    /**
     * DELETE /api/v1/member/history
     *
     * @param array<string, mixed> $request
     */
    public function clearHistory(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $deletedCount = $this->userRepository->deleteAllUserSearchHistory((int) $user['id']);

        return Response::success([
            'deleted_count' => $deletedCount,
            'message' => 'All search history deleted.',
        ]);
    }

    /**
     * GET /api/v1/member/interests
     *
     * @param array<string, mixed> $request
     */
    public function listInterests(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        return Response::success([
            'items' => $this->userRepository->getUserInterests((int) $user['id']),
        ]);
    }

    /**
     * POST /api/v1/member/interests
     *
     * @param array<string, mixed> $request
     */
    public function addInterest(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $keyword = is_string($body['keyword'] ?? null) ? trim($body['keyword']) : '';
        if ($keyword === '') {
            return Response::validationError('Interest keyword is required.', ['keyword' => 'Required']);
        }
        if (mb_strlen($keyword) > 255) {
            return Response::validationError('Interest keyword exceeds 255 characters.');
        }

        $notify = !isset($body['notify_new_arrivals'])
            || filter_var($body['notify_new_arrivals'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;

        $userId = (int) $user['id'];
        $interest = $this->userRepository->addUserInterest($userId, $keyword, $notify);

        try {
            $this->aiClientService->updateUserVector([
                'user_id' => $userId,
                'interest_id' => (int) ($interest['id'] ?? 0),
                'interest_keyword' => $keyword,
                'event_type' => 'interest',
            ]);
        } catch (\Throwable $e) {
            error_log('[OPAC-INTEREST] Vector sync skipped: ' . $e->getMessage());
        }

        return Response::created([
            'item' => $interest,
        ]);
    }

    /**
     * DELETE /api/v1/member/interests/{id} or DELETE /api/v1/member/interests
     *
     * @param array<string, mixed> $request
     */
    public function deleteInterest(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $userId = (int) $user['id'];
        $paramId = (string) ($request['params']['id'] ?? '');
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];

        if ($paramId !== '' && ctype_digit($paramId) && (int) $paramId > 0) {
            $deleted = $this->userRepository->deleteUserInterestById($userId, (int) $paramId);
            return $deleted
                ? Response::success(['deleted' => true, 'id' => (int) $paramId])
                : Response::notFound('Interest keyword not found.');
        }

        $bodyId = $body['id'] ?? $query['id'] ?? null;
        if ($bodyId !== null && is_numeric($bodyId) && (int) $bodyId > 0) {
            $deleted = $this->userRepository->deleteUserInterestById($userId, (int) $bodyId);
            return $deleted
                ? Response::success(['deleted' => true, 'id' => (int) $bodyId])
                : Response::notFound('Interest keyword not found.');
        }

        $keyword = is_string($body['keyword'] ?? null)
            ? trim($body['keyword'])
            : (is_string($query['keyword'] ?? null) ? trim($query['keyword']) : '');
        if ($keyword !== '') {
            $deleted = $this->userRepository->deleteUserInterestByKeyword($userId, $keyword);
            return $deleted
                ? Response::success(['deleted' => true, 'keyword' => $keyword])
                : Response::notFound('Interest keyword not found.');
        }

        return Response::validationError('Interest id or keyword is required.');
    }

    /**
     * GET /api/v1/member/bookmarks
     *
     * @param array<string, mixed> $request
     */
    public function listBookmarks(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 24)));
        $offset = ($page - 1) * $limit;

        $userId = (int) $user['id'];
        $items = $this->userRepository->getUserBookmarks($userId, $limit, $offset);
        $total = $this->userRepository->countUserBookmarks($userId);

        return Response::success([
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ]);
    }

    /**
     * POST /api/v1/member/bookmarks
     *
     * @param array<string, mixed> $request
     */
    public function addBookmark(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) ? (int) $body['biblio_id'] : 0;
        if ($biblioId <= 0) {
            return Response::validationError('Valid biblio_id is required.', ['biblio_id' => 'Must be positive integer']);
        }

        if ($this->biblioRepository->findById($biblioId) === null) {
            return Response::notFound('Book not found.');
        }

        $note = is_string($body['note'] ?? null) ? trim($body['note']) : null;
        $userId = (int) $user['id'];
        $bookmark = $this->userRepository->upsertBookmark($userId, $biblioId, $note);

        $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'member|' . $userId));
        try {
            $this->biblioRepository->recordInteractionEvent([
                'user_id' => $userId,
                'session_hash' => $sessionHash,
                'biblio_id' => $biblioId,
                'event_type' => 'bookmark',
            ]);
            $this->aiClientService->updateUserVector([
                'user_id' => $userId,
                'biblio_id' => $biblioId,
                'event_type' => 'bookmark',
            ]);
        } catch (\Throwable $e) {
            error_log('[OPAC-BOOKMARK] Interaction/vector sync skipped: ' . $e->getMessage());
        }

        return Response::created([
            'item' => $bookmark,
        ]);
    }

    /**
     * DELETE /api/v1/member/bookmarks/{biblio_id} or DELETE /api/v1/member/bookmarks
     *
     * @param array<string, mixed> $request
     */
    public function deleteBookmark(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];

        $rawId = (string) ($request['params']['biblio_id'] ?? $body['biblio_id'] ?? $query['biblio_id'] ?? '');
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return Response::validationError('Valid biblio_id is required.');
        }

        $biblioId = (int) $rawId;
        $userId = (int) $user['id'];
        $deleted = $this->userRepository->deleteBookmark($userId, $biblioId);
        if (!$deleted) {
            return Response::notFound('Bookmark not found.');
        }

        $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'member|' . $userId));
        try {
            $this->biblioRepository->recordInteractionEvent([
                'user_id' => $userId,
                'session_hash' => $sessionHash,
                'biblio_id' => $biblioId,
                'event_type' => 'unbookmark',
            ]);
            $this->aiClientService->updateUserVector([
                'user_id' => $userId,
                'biblio_id' => $biblioId,
                'event_type' => 'unbookmark',
            ]);
        } catch (\Throwable $e) {
            error_log('[OPAC-BOOKMARK] Unbookmark sync skipped: ' . $e->getMessage());
        }

        return Response::success([
            'deleted' => true,
            'biblio_id' => $biblioId,
        ]);
    }

    /**
     * GET /api/v1/member/notifications
     *
     * @param array<string, mixed> $request
     */
    public function listNotifications(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $limit = max(1, min(100, (int) ($query['limit'] ?? 30)));
        $userId = (int) $user['id'];

        return Response::success([
            'items' => $this->userRepository->getUserNotifications($userId, $limit),
            'unread_count' => $this->userRepository->countUnreadNotifications($userId),
        ]);
    }

    /**
     * PATCH /api/v1/member/notifications
     *
     * @param array<string, mixed> $request
     */
    public function markNotificationsRead(array $request): Response
    {
        $user = $this->requireAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $userId = (int) $user['id'];

        if (!empty($body['mark_all'])) {
            $updated = $this->userRepository->markAllNotificationsRead($userId);
            return Response::success([
                'updated_count' => $updated,
                'unread_count' => $this->userRepository->countUnreadNotifications($userId),
            ]);
        }

        $notifId = isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : 0;
        if ($notifId <= 0) {
            return Response::validationError('Provide notification "id" or "mark_all": true.');
        }

        $marked = $this->userRepository->markNotificationRead($userId, $notifId);
        if (!$marked) {
            return Response::notFound('Notification not found.');
        }

        return Response::success([
            'updated' => true,
            'id' => $notifId,
            'unread_count' => $this->userRepository->countUnreadNotifications($userId),
        ]);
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
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBookCard(array $row): array
    {
        $subjects = is_string($row['subjects'] ?? null) ? json_decode($row['subjects'], true) : ($row['subjects'] ?? []);
        return [
            'id' => (int) $row['id'],
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'call_number' => $row['call_number'] ?? null,
            'language' => $row['language'] ?? null,
            'subjects' => is_array($subjects) ? $subjects : [],
            'cover_url' => $row['cover_url'] ?? null,
            'avg_rating' => (float) ($row['avg_rating'] ?? 0.0),
            'rating_count' => (int) ($row['rating_count'] ?? 0),
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'url' => '/books/' . (int) $row['id'],
        ];
    }
}
