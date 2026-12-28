<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Config\Env;
use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Repositories\EngagementRepository;
use App\Services\IlsAvailabilityService;
use App\Services\KohaItemImageService;
use App\Support\I18n;
use InvalidArgumentException;

/**
 * API Controller for Phase 3 UX & Engagement:
 * - Discovery Hub & Library News
 * - Reader Reviews & Admin Moderation
 * - User Tags
 * - Shelf Map / Floor Guide
 * - Locale Preferences (TH / EN)
 */
final class EngagementController
{
    private const MAX_REVIEW_LENGTH = 2000;
    private const MAX_NEWS_TITLE_LENGTH = 255;
    private const MAX_NEWS_BODY_LENGTH = 10000;

    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly EngagementRepository $engagementRepository,
        private readonly ?IlsAvailabilityService $ilsAvailabilityService = null,
        private readonly ?KohaItemImageService $kohaItemImageService = null
    ) {
    }

    // =========================================================================
    // Public / Member Endpoints
    // =========================================================================

    /**
     * GET /api/v1/discovery/hub
     *
     * @param array<string, mixed> $request
     */
    public function discoveryHub(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $bookLimit = max(1, min(24, (int) ($query['limit'] ?? 14)));
        $newsLimit = max(1, min(20, (int) ($query['news_limit'] ?? 6)));

        $newArrivals = $this->engagementRepository->getNewArrivals($bookLimit);
        $newJournals = $this->engagementRepository->getNewJournals($bookLimit);
        $popularBooks = $this->engagementRepository->getPopularBooks($bookLimit);
        $excludeIds = [];
        foreach (array_merge($newArrivals, $newJournals, $popularBooks) as $item) {
            if (isset($item['id']) && is_numeric($item['id'])) {
                $excludeIds[] = (int) $item['id'];
            }
        }
        $recommendedBooks = $this->engagementRepository->getRecommendedBooks($bookLimit, array_values(array_unique($excludeIds)));
        $news = $this->engagementRepository->listPublishedNews($newsLimit);

        return Response::success([
            'new_arrivals' => array_map(fn (array $b): array => $this->formatBookCard($b), $newArrivals),
            'new_journals' => array_map(fn (array $b): array => $this->formatBookCard($b) + [
                'latest_issue' => isset($b['latest_issue']) && trim((string) $b['latest_issue']) !== ''
                    ? trim((string) $b['latest_issue'])
                    : null,
            ], $newJournals),
            'popular_books' => array_map(fn (array $b): array => $this->formatBookCard($b), $popularBooks),
            'recommended_books' => array_map(fn (array $b): array => $this->formatBookCard($b), $recommendedBooks),
            'news' => array_map(fn (array $n): array => $this->formatNewsItem($n), $news),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/reviews
     * Returns ONLY approved reviews in `items`. If authenticated, also returns the user's own review in `my_review`.
     *
     * @param array<string, mixed> $request
     */
    public function listBookReviews(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        $approved = $this->engagementRepository->listApprovedReviews($biblioId);
        $summary = $this->engagementRepository->getReviewSummary($biblioId);

        $user = $this->getAuthenticatedUser($request);
        $myReview = null;
        if ($user !== null) {
            $rawMine = $this->engagementRepository->getUserReviewForBiblio($biblioId, (int) $user['id']);
            if ($rawMine !== null) {
                $myReview = $this->formatReviewItem($rawMine);
            }
        }

        return Response::success([
            'items' => array_map(fn (array $r): array => $this->formatReviewItem($r), $approved),
            'my_review' => $myReview,
            'summary' => [
                'count' => $summary['count'],
                'avg_rating' => $summary['avg_rating'],
            ],
        ]);
    }

    /**
     * POST /api/v1/books/{id}/reviews
     * Body: { rating: 1..5, review_text: "..." }
     *
     * @param array<string, mixed> $request
     */
    public function submitBookReview(array $request): Response
    {
        $user = $this->getAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $rawRating = $body['rating'] ?? null;
        $rating = is_numeric($rawRating) ? (int) $rawRating : 0;
        $reviewText = is_string($body['review_text'] ?? null) ? trim($body['review_text']) : '';

        $errors = [];
        if ($rating < 1 || $rating > 5) {
            $errors['rating'] = 'Rating must be an integer between 1 and 5.';
        }
        if ($reviewText === '') {
            $errors['review_text'] = 'Review text is required.';
        } elseif (mb_strlen($reviewText, 'UTF-8') > self::MAX_REVIEW_LENGTH) {
            $errors['review_text'] = sprintf('Review text must not exceed %d characters.', self::MAX_REVIEW_LENGTH);
        }

        if ($errors !== []) {
            return Response::validationError('Invalid review submission.', $errors);
        }

        $saved = $this->engagementRepository->upsertReview($biblioId, (int) $user['id'], $rating, $reviewText);

        return Response::created([
            'review' => $this->formatReviewItem($saved),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/tags
     *
     * @param array<string, mixed> $request
     */
    public function listBookTags(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        $user = $this->getAuthenticatedUser($request);
        $userId = $user !== null ? (int) $user['id'] : null;

        return Response::success([
            'items' => $this->engagementRepository->listTagsForBiblio($biblioId, $userId),
        ]);
    }

    /**
     * POST /api/v1/books/{id}/tags
     * Body: { tag: "..." }
     *
     * @param array<string, mixed> $request
     */
    public function addBookTag(array $request): Response
    {
        $user = $this->getAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $rawTag = is_string($body['tag'] ?? null) ? $body['tag'] : '';

        try {
            $result = $this->engagementRepository->addTag($biblioId, (int) $user['id'], $rawTag);
        } catch (InvalidArgumentException $e) {
            return Response::validationError($e->getMessage(), ['tag' => $e->getMessage()]);
        }

        return Response::created([
            'tag' => $result['tag'],
            'created' => $result['created'],
            'items' => $this->engagementRepository->listTagsForBiblio($biblioId, (int) $user['id']),
        ]);
    }

    /**
     * DELETE /api/v1/books/{id}/tags
     * Accepts { tag } in JSON body or ?tag= in query string.
     *
     * @param array<string, mixed> $request
     */
    public function deleteBookTag(array $request): Response
    {
        $user = $this->getAuthenticatedUser($request);
        if ($user === null) {
            return Response::unauthorized();
        }

        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];

        $rawTag = is_string($body['tag'] ?? null)
            ? $body['tag']
            : (is_string($query['tag'] ?? null) ? $query['tag'] : '');

        $normalized = EngagementRepository::normalizeTag($rawTag);
        if ($normalized === null) {
            return Response::validationError('A valid tag is required.', ['tag' => 'Required']);
        }

        $deleted = $this->engagementRepository->deleteTag($biblioId, (int) $user['id'], $normalized);

        return Response::success([
            'deleted' => $deleted,
            'tag' => $normalized,
            'items' => $this->engagementRepository->listTagsForBiblio($biblioId, (int) $user['id']),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/shelf-map
     *
     * @param array<string, mixed> $request
     */
    public function bookShelfMap(array $request): Response
    {
        $biblioId = $this->extractPositiveIntParam($request, 'id');
        if ($biblioId === null) {
            return Response::validationError('Invalid book ID.');
        }

        $biblio = $this->biblioRepository->findById($biblioId);
        if ($biblio === null) {
            return Response::notFound('Book not found.');
        }

        $callNumber = isset($biblio['call_number']) && is_string($biblio['call_number'])
            ? trim($biblio['call_number'])
            : null;
        $shelvingLocation = isset($biblio['shelving_location']) && is_string($biblio['shelving_location'])
            ? trim($biblio['shelving_location'])
            : null;
        $branchCode = isset($biblio['branch_code']) && is_string($biblio['branch_code'])
            ? trim($biblio['branch_code'])
            : null;

        $resolved = $this->engagementRepository->resolveShelfLocation(
            $callNumber,
            $shelvingLocation,
            $branchCode
        );

        // Resolve real Koha item-level floor/shelf map images when ILS & image service are configured
        $kohaItemMaps = [];
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $forceRefresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true', 'yes'], true);
        if ($this->ilsAvailabilityService !== null && $this->kohaItemImageService !== null && !empty($biblio['ils_biblio_id'])) {
            try {
                $avail = $this->ilsAvailabilityService->getAvailability($biblio, $forceRefresh);
                $items = is_array($avail['items'] ?? null) ? $avail['items'] : [];
                if ($items !== []) {
                    $kohaItemMaps = $this->kohaItemImageService->resolveItemMapsForBiblio($items, $forceRefresh);
                }
            } catch (\Throwable $e) {
                error_log('[OPAC-SHELFMAP] Failed to resolve Koha item images: ' . $e->getMessage());
            }
        }

        return Response::success([
            'biblio_id' => $biblioId,
            'call_number' => $callNumber !== '' ? $callNumber : null,
            'shelving_location' => $shelvingLocation !== '' ? $shelvingLocation : null,
            'branch_code' => $branchCode !== '' ? $branchCode : null,
            'matched_zone' => $resolved['matched_zone'],
            'all_zones' => $resolved['all_zones'],
            'koha_item_maps' => $kohaItemMaps,
        ]);
    }

    /**
     * GET /api/v1/items/{item_id}/image
     * Proxies & caches a Koha item-level image (e.g. shelf/floor map) with safe headers.
     *
     * @param array<string, mixed> $request
     */
    public function itemImage(array $request): Response
    {
        $itemId = $this->extractPositiveIntParam($request, 'item_id');
        if ($itemId === null) {
            return Response::validationError('Invalid Koha item ID.');
        }

        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $forceRefresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true', 'yes'], true);

        $service = $this->kohaItemImageService ?? new KohaItemImageService();
        $result = $service->getItemImage($itemId, null, $forceRefresh);

        if (!$result['found'] || $result['bytes'] === '') {
            return Response::notFound('No item-level image available for this Koha item.');
        }

        return Response::binary($result['bytes'], $result['content_type'], 200, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Shelf-Map-Source' => $result['source'],
            'X-Shelf-Map-Cache' => $result['cached'] ? 'HIT' : 'MISS',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * GET /api/v1/shelf-maps/location/{location}
     * Proxies & caches Koha shelving location floor map images (e.g. /map/13014.gif).
     *
     * @param array<string, mixed> $request
     */
    public function locationMapImage(array $request): Response
    {
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $location = trim((string) ($params['location'] ?? ''));
        if ($location === '' || preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $location) !== 1) {
            return Response::validationError('Invalid shelving location code.');
        }

        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $forceRefresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true', 'yes'], true);

        $service = $this->kohaItemImageService ?? new KohaItemImageService();
        $result = $service->getLocationMapImage($location, $forceRefresh);

        if (!$result['found'] || $result['bytes'] === '') {
            return Response::notFound('No floor map image available for this shelving location.');
        }

        return Response::binary($result['bytes'], $result['content_type'], 200, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Shelf-Map-Source' => $result['source'],
            'X-Shelf-Map-Cache' => $result['cached'] ? 'HIT' : 'MISS',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/v1/preferences/locale
     * Body: { locale: "th"|"en" }
     * Sets opac_lang cookie (SameSite=Lax, 1 year).
     *
     * @param array<string, mixed> $request
     */
    public function setLocalePreference(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $rawLocale = is_string($body['locale'] ?? null) ? $body['locale'] : null;
        $locale = I18n::normalizeLocale($rawLocale);

        if ($locale === null) {
            return Response::validationError(
                'Unsupported locale. Allowed values: th, en.',
                ['locale' => 'Must be "th" or "en".']
            );
        }

        $isSecure = Env::getBool('SESSION_COOKIE_SECURE', false)
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

        return Response::success([
            'locale' => $locale,
        ])->withCookie(I18n::COOKIE_NAME, $locale, [
            'expires' => time() + 31536000, // 1 year
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    // =========================================================================
    // Admin Endpoints (requireAdmin + CSRF on mutations)
    // =========================================================================

    /**
     * GET /api/v1/admin/news
     *
     * @param array<string, mixed> $request
     */
    public function adminListNews(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));

        $items = $this->engagementRepository->listAllNews($limit);

        return Response::success([
            'items' => array_map(fn (array $n): array => $this->formatNewsItem($n), $items),
            'total' => count($items),
        ]);
    }

    /**
     * POST /api/v1/admin/news
     *
     * @param array<string, mixed> $request
     */
    public function adminCreateNews(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $titleTh = is_string($body['title_th'] ?? null) ? trim($body['title_th']) : '';
        $bodyTh = is_string($body['body_th'] ?? null) ? trim($body['body_th']) : '';
        $titleEn = is_string($body['title_en'] ?? null) ? trim($body['title_en']) : null;
        $bodyEn = is_string($body['body_en'] ?? null) ? trim($body['body_en']) : null;
        $category = is_string($body['category'] ?? null) ? trim($body['category']) : 'announcement';

        $errors = [];
        if ($titleTh === '') {
            $errors['title_th'] = 'Thai title is required.';
        } elseif (mb_strlen($titleTh, 'UTF-8') > self::MAX_NEWS_TITLE_LENGTH) {
            $errors['title_th'] = 'Thai title exceeds maximum length.';
        }
        if ($titleEn !== null && mb_strlen($titleEn, 'UTF-8') > self::MAX_NEWS_TITLE_LENGTH) {
            $errors['title_en'] = 'English title exceeds maximum length.';
        }
        if ($bodyTh === '') {
            $errors['body_th'] = 'Thai body content is required.';
        } elseif (mb_strlen($bodyTh, 'UTF-8') > self::MAX_NEWS_BODY_LENGTH) {
            $errors['body_th'] = 'Thai body content exceeds maximum length.';
        }
        if ($bodyEn !== null && mb_strlen($bodyEn, 'UTF-8') > self::MAX_NEWS_BODY_LENGTH) {
            $errors['body_en'] = 'English body content exceeds maximum length.';
        }
        if (!in_array($category, EngagementRepository::ALLOWED_NEWS_CATEGORIES, true)) {
            $errors['category'] = 'Invalid category. Allowed: announcement, event, new_service, maintenance.';
        }

        if ($errors !== []) {
            return Response::validationError('Invalid news payload.', $errors);
        }

        $created = $this->engagementRepository->createNews([
            'title_th' => $titleTh,
            'title_en' => $titleEn !== '' ? $titleEn : null,
            'body_th' => $bodyTh,
            'body_en' => $bodyEn !== '' ? $bodyEn : null,
            'category' => $category,
            'is_pinned' => !empty($body['is_pinned']),
            'is_published' => !array_key_exists('is_published', $body) || !empty($body['is_published']),
            'published_at' => is_string($body['published_at'] ?? null) ? trim($body['published_at']) : null,
            'created_by' => (int) $admin['id'],
        ]);

        return Response::created([
            'item' => $this->formatNewsItem($created),
        ]);
    }

    /**
     * PATCH /api/v1/admin/news/{id}
     *
     * @param array<string, mixed> $request
     */
    public function adminUpdateNews(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        $newsId = $this->extractPositiveIntParam($request, 'id');
        if ($newsId === null) {
            return Response::validationError('Invalid news ID.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $errors = [];

        if (array_key_exists('title_th', $body)) {
            $val = trim((string) $body['title_th']);
            if ($val === '' || mb_strlen($val, 'UTF-8') > self::MAX_NEWS_TITLE_LENGTH) {
                $errors['title_th'] = 'Thai title must be 1 to 255 characters.';
            }
        }
        if (array_key_exists('body_th', $body)) {
            $val = trim((string) $body['body_th']);
            if ($val === '' || mb_strlen($val, 'UTF-8') > self::MAX_NEWS_BODY_LENGTH) {
                $errors['body_th'] = 'Thai body must be non-empty and within length limits.';
            }
        }
        if (array_key_exists('category', $body)) {
            if (!in_array((string) $body['category'], EngagementRepository::ALLOWED_NEWS_CATEGORIES, true)) {
                $errors['category'] = 'Invalid category.';
            }
        }

        if ($errors !== []) {
            return Response::validationError('Invalid news update payload.', $errors);
        }

        $updated = $this->engagementRepository->updateNews($newsId, $body);
        if ($updated === null) {
            return Response::notFound('News item not found.');
        }

        return Response::success([
            'item' => $this->formatNewsItem($updated),
        ]);
    }

    /**
     * DELETE /api/v1/admin/news/{id}
     *
     * @param array<string, mixed> $request
     */
    public function adminDeleteNews(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        $newsId = $this->extractPositiveIntParam($request, 'id');
        if ($newsId === null) {
            return Response::validationError('Invalid news ID.');
        }

        $deleted = $this->engagementRepository->deleteNews($newsId);
        if (!$deleted) {
            return Response::notFound('News item not found.');
        }

        return Response::success([
            'deleted' => true,
            'id' => $newsId,
        ]);
    }

    /**
     * GET /api/v1/admin/reviews?status=pending|approved|rejected|all
     *
     * @param array<string, mixed> $request
     */
    public function adminListReviews(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $rawStatus = is_string($query['status'] ?? null) ? strtolower(trim($query['status'])) : 'pending';
        $statusFilter = in_array($rawStatus, EngagementRepository::ALLOWED_REVIEW_STATUSES, true)
            ? $rawStatus
            : ($rawStatus === 'all' || $rawStatus === '' ? null : 'pending');
        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));

        $items = $this->engagementRepository->listReviewsForModeration($statusFilter, $limit);

        return Response::success([
            'items' => array_map(fn (array $r): array => $this->formatReviewItem($r), $items),
            'total' => count($items),
            'status' => $statusFilter ?? 'all',
        ]);
    }

    /**
     * PATCH /api/v1/admin/reviews/{id}
     * Body: { status: "approved"|"rejected" }
     *
     * @param array<string, mixed> $request
     */
    public function adminModerateReview(array $request): Response
    {
        $admin = $this->requireAdminUser($request);
        if ($admin === null) {
            return Response::forbidden('Admin privileges required.');
        }

        $reviewId = $this->extractPositiveIntParam($request, 'id');
        if ($reviewId === null) {
            return Response::validationError('Invalid review ID.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $status = is_string($body['status'] ?? null) ? strtolower(trim($body['status'])) : '';

        if (!in_array($status, ['approved', 'rejected'], true)) {
            return Response::validationError(
                'Status must be "approved" or "rejected".',
                ['status' => 'Allowed values: approved, rejected.']
            );
        }

        $updated = $this->engagementRepository->moderateReview($reviewId, $status, (int) $admin['id']);
        if ($updated === null) {
            return Response::notFound('Review not found.');
        }

        return Response::success([
            'review' => $this->formatReviewItem($updated),
        ]);
    }

    // =========================================================================
    // Helpers & Formatters
    // =========================================================================

    /**
     * @param array<string, mixed> $request
     */
    private function extractPositiveIntParam(array $request, string $name): ?int
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $raw = $params[$name] ?? $request[$name] ?? null;
        if ($raw === null || !ctype_digit((string) $raw)) {
            return null;
        }
        $val = (int) $raw;
        return $val > 0 ? $val : null;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function getAuthenticatedUser(array $request): ?array
    {
        $user = $request['user'] ?? null;
        if (!is_array($user) || empty($user['id'])) {
            return null;
        }
        return $user;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function requireAdminUser(array $request): ?array
    {
        $user = $this->getAuthenticatedUser($request);
        if ($user === null) {
            return null;
        }
        return ((string) ($user['role'] ?? 'member')) === 'admin' ? $user : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBookCard(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        return [
            'id' => $id,
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'call_number' => $row['call_number'] ?? null,
            'isbn' => $row['isbn'] ?? null,
            'cover_url' => $row['cover_url'] ?? null,
            'language' => $row['language'] ?? null,
            'item_type' => $row['item_type'] ?? 'BOOK',
            'branch_code' => $row['branch_code'] ?? null,
            'shelving_location' => $row['shelving_location'] ?? null,
            'popularity_score' => isset($row['popularity_score']) ? (float) $row['popularity_score'] : 0.0,
            'avg_rating' => isset($row['avg_rating']) ? (float) $row['avg_rating'] : 0.0,
            'rating_count' => (int) ($row['rating_count'] ?? 0),
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'url' => '/books/' . $id,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatNewsItem(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'title_th' => (string) ($row['title_th'] ?? ''),
            'title_en' => $row['title_en'] ?? null,
            'body_th' => (string) ($row['body_th'] ?? ''),
            'body_en' => $row['body_en'] ?? null,
            'category' => (string) ($row['category'] ?? 'announcement'),
            'is_pinned' => !empty($row['is_pinned']),
            'is_published' => !empty($row['is_published']),
            'published_at' => $row['published_at'] ?? null,
            'created_by' => isset($row['created_by']) && $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'author_name' => $row['author_name'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatReviewItem(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'biblio_id' => (int) ($row['biblio_id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'rating' => (int) ($row['rating'] ?? 0),
            'review_text' => (string) ($row['review_text'] ?? ''),
            'status' => (string) ($row['status'] ?? 'pending'),
            'reviewer_name' => $row['reviewer_name'] ?? null,
            'reviewer_username' => $row['reviewer_username'] ?? null,
            'reviewer_faculty' => $row['reviewer_faculty'] ?? null,
            'book_title' => $row['book_title'] ?? null,
            'book_call_number' => $row['book_call_number'] ?? null,
            'moderated_by' => isset($row['moderated_by']) && $row['moderated_by'] !== null ? (int) $row['moderated_by'] : null,
            'moderator_name' => $row['moderator_name'] ?? null,
            'moderated_at' => $row['moderated_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
