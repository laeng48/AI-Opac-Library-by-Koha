<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Csrf;
use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Support\CoinsMetadata;
use App\Support\I18n;
use RuntimeException;

final class PageController
{
    private readonly string $viewsDir;

    public function __construct(
        private readonly Csrf $csrf,
        private readonly BiblioRepository $biblioRepository,
        ?string $viewsDir = null
    ) {
        $this->viewsDir = $viewsDir ?? dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'views';
    }

    /**
     * GET /
     *
     * @param array<string, mixed> $request
     */
    public function home(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $initialQuery = $this->extractSearchQuery($query);
        if ($this->hasActiveSearchQuery($initialQuery)) {
            $qs = http_build_query(array_filter($query, static fn (mixed $v): bool => is_scalar($v) && trim((string) $v) !== ''));
            $target = $this->resolveBaseUrl() . '/search' . ($qs !== '' ? '?' . $qs : '');
            return Response::html('', 302, ['Location' => $target]);
        }

        $totalCatalogCount = 0;
        try {
            $totalCatalogCount = $this->biblioRepository->countActive();
        } catch (\Throwable) {
            $totalCatalogCount = 0;
        }

        $html = $this->renderPage('public/home', [
            'title' => 'สืบค้นหนังสือและทรัพยากรสารสนเทศ',
            'activeNav' => 'home',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => ['/assets/js/search.js'],
            'initialQuery' => $initialQuery,
            'totalCatalogCount' => $totalCatalogCount,
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /search
     *
     * @param array<string, mixed> $request
     */
    public function search(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $totalCatalogCount = 0;
        try {
            $totalCatalogCount = $this->biblioRepository->countActive();
        } catch (\Throwable) {
            $totalCatalogCount = 0;
        }

        $initialQuery = $this->extractSearchQuery($query);
        $pageTitle = $initialQuery['q'] !== ''
            ? 'ผลการสืบค้น: ' . $initialQuery['q']
            : 'ผลการสืบค้นทรัพยากรสารสนเทศ';

        $html = $this->renderPage('public/search', [
            'title' => $pageTitle,
            'activeNav' => 'home',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => ['/assets/js/search.js'],
            'initialQuery' => $initialQuery,
            'totalCatalogCount' => $totalCatalogCount,
        ]);

        return Response::html($html, 200);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function extractSearchQuery(array $query): array
    {
        return [
            'q' => is_string($query['q'] ?? null) ? trim($query['q']) : '',
            'year_from' => is_string($query['year_from'] ?? null) ? trim($query['year_from']) : '',
            'year_to' => is_string($query['year_to'] ?? null) ? trim($query['year_to']) : '',
            'lang' => is_string($query['lang'] ?? null) ? trim($query['lang']) : '',
            'subject' => is_string($query['subject'] ?? null) ? trim($query['subject']) : '',
            'available_only' => ($query['available_only'] ?? '') === '1' || ($query['available_only'] ?? '') === 'true',
            'item_type' => is_string($query['item_type'] ?? null) ? trim($query['item_type']) : '',
            'branch' => is_string($query['branch'] ?? null) ? trim($query['branch']) : '',
            'location' => is_string($query['location'] ?? null) ? trim($query['location']) : '',
            'sort' => is_string($query['sort'] ?? null) ? trim($query['sort']) : 'relevance',
            'adv_field' => is_string($query['adv_field'] ?? null) ? trim($query['adv_field']) : 'all',
            'adv_op' => is_string($query['adv_op'] ?? null) ? trim($query['adv_op']) : 'AND',
            'adv_q2' => is_string($query['adv_q2'] ?? null) ? trim($query['adv_q2']) : '',
            'adv_field2' => is_string($query['adv_field2'] ?? null) ? trim($query['adv_field2']) : 'all',
        ];
    }

    /**
     * @param array<string, mixed> $initialQuery
     */
    private function hasActiveSearchQuery(array $initialQuery): bool
    {
        return ($initialQuery['q'] ?? '') !== ''
            || ($initialQuery['subject'] ?? '') !== ''
            || ($initialQuery['item_type'] ?? '') !== ''
            || ($initialQuery['branch'] ?? '') !== ''
            || ($initialQuery['location'] ?? '') !== ''
            || ($initialQuery['year_from'] ?? '') !== ''
            || ($initialQuery['year_to'] ?? '') !== ''
            || ($initialQuery['lang'] ?? '') !== ''
            || !empty($initialQuery['available_only'])
            || ($initialQuery['adv_q2'] ?? '') !== ''
            || (($initialQuery['adv_field'] ?? 'all') !== '' && ($initialQuery['adv_field'] ?? 'all') !== 'all');
    }

    /**
     * GET /books/{id}
     *
     * @param array<string, mixed> $request
     */
    public function bookDetail(array $request): Response
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $rawId = $params['id'] ?? $request['id'] ?? null;
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $book = null;
        $similarBooks = [];
        $statusCode = 404;

        if ($rawId !== null && ctype_digit((string) $rawId)) {
            $bookId = (int) $rawId;
            if ($bookId > 0) {
                $book = $this->biblioRepository->findById($bookId);
                if (is_array($book)) {
                    $statusCode = 200;
                    if (method_exists($this->biblioRepository, 'findSimilarBySubjects')) {
                        try {
                            /** @var list<array<string, mixed>> $similarBooks */
                            $similarBooks = $this->biblioRepository->findSimilarBySubjects($bookId, 6);
                        } catch (\Throwable) {
                            $similarBooks = [];
                        }
                    }
                }
            }
        }

        $pageTitle = is_array($book) && !empty($book['title'])
            ? (string) $book['title']
            : 'ไม่พบรายการหนังสือ';

        $extraHeadMeta = [];
        if (is_array($book)) {
            $bookUrl = $this->resolveAbsoluteUrl('/books/' . (int) ($book['id'] ?? 0));
            $extraHeadMeta = CoinsMetadata::buildHeadMetaTags($book, $bookUrl);
        }

        $html = $this->renderPage('public/book-detail', [
            'title' => $pageTitle,
            'activeNav' => 'book',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'book' => $book,
            'similarBooks' => $similarBooks,
            'extraHeadMeta' => $extraHeadMeta,
            'extraScripts' => [],
        ]);

        return Response::html($html, $statusCode);
    }

    /**
     * GET /books/{id}/slip
     * Mobile-friendly & printable Call Number Slip (target of QR Code).
     *
     * @param array<string, mixed> $request
     */
    public function bookSlip(array $request): Response
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $rawId = $params['id'] ?? $request['id'] ?? null;
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $book = null;
        $statusCode = 404;

        if ($rawId !== null && ctype_digit((string) $rawId)) {
            $bookId = (int) $rawId;
            if ($bookId > 0) {
                $book = $this->biblioRepository->findById($bookId);
                if (is_array($book)) {
                    $statusCode = 200;
                }
            }
        }

        $pageTitle = is_array($book) && !empty($book['title'])
            ? ('ใบเลขเรียกหนังสือ: ' . (string) $book['title'])
            : 'ไม่พบรายการหนังสือ';

        $html = $this->renderPage('public/book-slip', [
            'title' => $pageTitle,
            'activeNav' => 'book',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'book' => $book,
            'extraScripts' => [],
        ]);

        return Response::html($html, $statusCode);
    }

    /**
     * GET /kiosk
     * Dedicated distraction-free Library Kiosk Mode landing page.
     *
     * @param array<string, mixed> $request
     */
    public function kiosk(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $timeoutSec = 120;
        if (isset($query['timeout']) && ctype_digit((string) $query['timeout'])) {
            $timeoutSec = max(30, min(600, (int) $query['timeout']));
        }

        $totalCatalogCount = 0;
        try {
            $totalCatalogCount = $this->biblioRepository->countActive();
        } catch (\Throwable) {
            $totalCatalogCount = 0;
        }

        $html = $this->renderPage('public/kiosk', [
            'title' => 'โหมดเครื่องสืบค้นห้องสมุด (Kiosk Mode)',
            'activeNav' => 'kiosk',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'totalCatalogCount' => $totalCatalogCount,
            'kioskTimeoutSeconds' => $timeoutSec,
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /ai-reading-pack
     *
     * @param array<string, mixed> $request
     */
    public function aiReadingPack(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $html = $this->renderPage('public/ai-reading-pack', [
            'title' => 'จัดชุดหนังสือ AI (AI Reading Pack Generator)',
            'activeNav' => 'ai_reading_pack',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /login
     *
     * @param array<string, mixed> $request
     */
    public function login(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        $rawRedirect = is_string($query['next'] ?? null)
            ? trim($query['next'])
            : (is_string($query['redirect'] ?? null) ? trim($query['redirect']) : '');

        // Prevent open redirects: only allow same-origin relative paths
        $redirectTo = ($rawRedirect !== '' && str_starts_with($rawRedirect, '/') && !str_starts_with($rawRedirect, '//'))
            ? $rawRedirect
            : '';

        $html = $this->renderPage('auth/login', [
            'title' => 'เข้าสู่ระบบมหาวิทยาลัย',
            'activeNav' => 'login',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'redirectTo' => $redirectTo,
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/dashboard
     *
     * @param array<string, mixed> $request
     */
    public function memberDashboard(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/dashboard');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/dashboard', [
            'title' => 'พอร์ทัลสมาชิก & AI แนะนำสำหรับคุณ',
            'activeNav' => 'member',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/holds
     *
     * @param array<string, mixed> $request
     */
    public function memberHolds(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/holds');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/holds', [
            'title' => 'รายการจองหนังสือของฉัน (Koha)',
            'activeNav' => 'holds',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/checkouts
     *
     * @param array<string, mixed> $request
     */
    public function memberCheckouts(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/checkouts');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/checkouts', [
            'title' => 'หนังสือที่กำลังยืม & ต่ออายุ (Koha)',
            'activeNav' => 'checkouts',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/suggestions
     *
     * @param array<string, mixed> $request
     */
    public function memberSuggestions(array $request): Response
    {
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $prefillTitle = is_string($query['title'] ?? null) ? trim($query['title']) : '';
        $nextPath = '/member/suggestions' . ($prefillTitle !== '' ? ('?title=' . rawurlencode($prefillTitle)) : '');

        $redirect = $this->requireMemberOrRedirect($request, $nextPath);
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/suggestions', [
            'title' => 'เสนอซื้อหนังสือเข้าห้องสมุด (Purchase Suggestions)',
            'activeNav' => 'suggestions',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'prefillTitle' => $prefillTitle,
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/suggestions
     *
     * @param array<string, mixed> $request
     */
    public function adminSuggestions(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/suggestions');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/suggestions', [
            'title' => 'คำขอเสนอซื้อหนังสือ (Purchase Suggestions)',
            'activeAdminNav' => 'suggestions',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/history
     *
     * @param array<string, mixed> $request
     */
    public function memberHistory(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/history');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/history', [
            'title' => 'ประวัติการสืบค้น (PDPA Self-Service)',
            'activeNav' => 'history',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraStyles' => [
                'https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css',
            ],
            'extraExternalScripts' => [
                'https://code.jquery.com/jquery-3.7.1.min.js',
                'https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js',
                'https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js',
            ],
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/interests
     *
     * @param array<string, mixed> $request
     */
    public function memberInterests(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/interests');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/interests', [
            'title' => 'จัดการหัวข้อที่สนใจ & แจ้งเตือนหนังสือใหม่',
            'activeNav' => 'interests',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/bookmarks
     *
     * @param array<string, mixed> $request
     */
    public function memberBookmarks(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/bookmarks');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/bookmarks', [
            'title' => 'รายการหนังสือที่บันทึกไว้',
            'activeNav' => 'bookmarks',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /member/lists
     *
     * @param array<string, mixed> $request
     */
    public function memberLists(array $request): Response
    {
        $redirect = $this->requireMemberOrRedirect($request, '/member/lists');
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderPage('member/lists', [
            'title' => 'รายการหนังสือของฉัน (Reading Lists)',
            'activeNav' => 'lists',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /lists/{token}
     *
     * @param array<string, mixed> $request
     */
    public function sharedList(array $request): Response
    {
        /** @var array<string, mixed> $params */
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $token = is_string($params['token'] ?? null) ? trim($params['token']) : '';
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $html = $this->renderPage('public/shared-list', [
            'title' => 'รายการหนังสือที่แชร์ (Shared Reading List)',
            'activeNav' => 'lists',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'shareToken' => $token,
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /course-reserves
     *
     * @param array<string, mixed> $request
     */
    public function courseReserves(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $html = $this->renderPage('public/course-reserves', [
            'title' => 'หนังสือสำรองรายวิชา (Course Reserves)',
            'activeNav' => 'course-reserves',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /serials
     *
     * @param array<string, mixed> $request
     */
    public function serials(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;

        $html = $this->renderPage('public/serials', [
            'title' => 'วารสารและสิ่งพิมพ์ต่อเนื่อง (Serials & Periodicals)',
            'activeNav' => 'serials',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
            'extraScripts' => [],
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin and GET /admin/dashboard
     *
     * @param array<string, mixed> $request
     */
    public function adminDashboard(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/dashboard');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/dashboard', [
            'title' => 'Admin Analytics Dashboard',
            'activeAdminNav' => 'dashboard',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/marc-import
     *
     * @param array<string, mixed> $request
     */
    public function adminMarcImport(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/marc-import');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/marc-import', [
            'title' => 'นำเข้าไฟล์ MARC 21 (.mrc)',
            'activeAdminNav' => 'marc-import',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/koha-sync
     *
     * @param array<string, mixed> $request
     */
    public function adminKohaSync(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/koha-sync');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/koha-sync', [
            'title' => 'Koha Auto-Sync (ซิงก์ข้อมูลอัตโนมัติ)',
            'activeAdminNav' => 'koha-sync',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/ai-training
     *
     * @param array<string, mixed> $request
     */
    public function adminAiTraining(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/ai-training');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/ai-training', [
            'title' => 'AI Model Training & Re-ranker',
            'activeAdminNav' => 'ai-training',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/zero-results
     *
     * @param array<string, mixed> $request
     */
    public function adminZeroResults(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/zero-results');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/zero-results', [
            'title' => 'รายงานคำค้นหาไม่พบ (Zero-Result Queries)',
            'activeAdminNav' => 'zero-results',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/system
     *
     * @param array<string, mixed> $request
     */
    public function adminSystem(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/system');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/system', [
            'title' => 'System & AI Models',
            'activeAdminNav' => 'system',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/users
     *
     * @param array<string, mixed> $request
     */
    public function adminUsers(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/users');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/users', [
            'title' => 'จัดการสิทธิ์ผู้ใช้งาน (Users & RBAC)',
            'activeAdminNav' => 'users',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * GET /admin/community
     *
     * @param array<string, mixed> $request
     */
    public function adminCommunity(array $request): Response
    {
        $guard = $this->requireAdminOrRespond($request, '/admin/community');
        if ($guard !== null) {
            return $guard;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $html = $this->renderAdminPage('admin/community', [
            'title' => 'จัดการข่าวสารห้องสมุดและรีวิวชุมชน (Community & News)',
            'activeAdminNav' => 'community',
            'user' => $user,
            'locale' => $this->resolveLocale($request),
        ]);

        return Response::html($html, 200);
    }

    /**
     * Render a view template file to string with strict XSS escaping helper `$e`.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $view, array $data = []): string
    {
        $sanitizedView = ltrim(str_replace(['..', '\\'], ['', '/'], $view), '/');
        $filePath = $this->viewsDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sanitizedView) . '.php';

        if (!is_file($filePath)) {
            throw new RuntimeException(sprintf('View template "%s" not found.', $sanitizedView));
        }

        $e = static fn (mixed $value): string => self::e($value);
        $baseUrl = $data['baseUrl'] ?? $this->resolveBaseUrl();
        $publicDir = dirname($this->viewsDir) . DIRECTORY_SEPARATOR . 'public';
        $assetUrl = static function (string $assetPath) use ($baseUrl, $publicDir): string {
            $base = rtrim((string) $baseUrl, '/');
            $normalized = '/' . ltrim($assetPath, '/');
            $cleanPath = (string) (parse_url($normalized, PHP_URL_PATH) ?: $normalized);
            $fullPath = $publicDir . str_replace('/', DIRECTORY_SEPARATOR, $cleanPath);
            $url = $base . $normalized;
            if (is_file($fullPath)) {
                $mtime = @filemtime($fullPath);
                if (is_int($mtime) && $mtime > 0) {
                    $url .= (str_contains($url, '?') ? '&' : '?') . 'v=' . $mtime;
                }
            }
            return $url;
        };
        $locale = is_string($data['locale'] ?? null)
            ? (I18n::normalizeLocale($data['locale']) ?? I18n::DEFAULT_LOCALE)
            : I18n::detectLocale();
        $t = is_callable($data['t'] ?? null)
            ? $data['t']
            : static fn (string $k): string => I18n::t($k, $locale);

        extract($data, EXTR_SKIP);

        ob_start();
        try {
            require $filePath;
            $output = ob_get_clean();
            return is_string($output) ? $output : '';
        } catch (\Throwable $ex) {
            ob_end_clean();
            throw $ex;
        }
    }

    /**
     * Escape output safely for HTML contexts (100% XSS protection).
     */
    public static function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Redirect unauthenticated users to /login?next=...
     *
     * @param array<string, mixed> $request
     */
    private function requireMemberOrRedirect(array $request, string $fallbackPath): ?Response
    {
        if (is_array($request['user'] ?? null)) {
            return null;
        }

        $baseUrl = $this->resolveBaseUrl();
        $path = is_string($request['path'] ?? null) && str_starts_with($request['path'], '/')
            ? $request['path']
            : $fallbackPath;
        $nextUrl = $baseUrl . $path;
        $loginUrl = $baseUrl . '/login?next=' . rawurlencode($nextUrl);

        return Response::html('', 302, ['Location' => $loginUrl]);
    }

    /**
     * Require authenticated admin user:
     * - Guest -> 302 redirect to /login?next=...
     * - Non-admin -> 403 HTML Forbidden page
     *
     * @param array<string, mixed> $request
     */
    private function requireAdminOrRespond(array $request, string $fallbackPath): ?Response
    {
        $redirect = $this->requireMemberOrRedirect($request, $fallbackPath);
        if ($redirect !== null) {
            return $redirect;
        }

        /** @var array<string, mixed> $user */
        $user = $request['user'];
        $role = (string) ($user['role'] ?? 'member');
        if ($role !== 'admin') {
            $baseUrl = $this->resolveBaseUrl();
            $csrfToken = $this->csrf->generateToken();
            $forbiddenContent = '<div class="container py-5"><div class="opac-card p-5 text-center mx-auto" style="max-width: 34rem;">'
                . '<i class="bi bi-shield-exclamation display-4 text-danger d-block mb-3"></i>'
                . '<h1 class="h4 fw-bold mb-2">ไม่มีสิทธิ์เข้าถึงหน้านี้ (403 Forbidden)</h1>'
                . '<p class="small text-body-secondary mb-4">หน้านี้สงวนไว้สำหรับผู้ดูแลระบบ (Admin) เท่านั้น หากคุณต้องการสิทธิ์เข้าถึงกรุณาติดต่อผู้ดูแลระบบห้องสมุด</p>'
                . '<a href="' . self::e($baseUrl . '/') . '" class="btn btn-primary rounded-pill px-4">'
                . '<i class="bi bi-arrow-left me-1"></i>กลับไปหน้าสืบค้นหนังสือ</a>'
                . '</div></div>';

            $locale = $this->resolveLocale($request);
            $t = static fn (string $k): string => I18n::t($k, $locale);
            $html = $this->render('layouts/main', [
                'title' => '403 Forbidden',
                'content' => $forbiddenContent,
                'csrfToken' => $csrfToken,
                'baseUrl' => $baseUrl,
                'user' => $user,
                'locale' => $locale,
                't' => $t,
                'activeNav' => '',
                'extraStyles' => [],
                'extraExternalScripts' => [],
                'extraScripts' => [],
            ]);

            return Response::html($html, 403);
        }

        return null;
    }

    /**
     * Render a view wrapped inside the unified Admin Sidebar layout.
     *
     * @param array<string, mixed> $data
     */
    private function renderAdminPage(string $view, array $data): string
    {
        $baseUrl = $this->resolveBaseUrl();
        $csrfToken = $this->csrf->generateToken();
        $locale = is_string($data['locale'] ?? null)
            ? (I18n::normalizeLocale($data['locale']) ?? I18n::DEFAULT_LOCALE)
            : I18n::detectLocale();
        $t = static fn (string $k): string => I18n::t($k, $locale);

        $viewData = array_merge($data, [
            'baseUrl' => $baseUrl,
            'csrfToken' => $csrfToken,
            'locale' => $locale,
            't' => $t,
        ]);

        $content = $this->render($view, $viewData);

        return $this->render('layouts/admin', [
            'title' => (string) ($data['title'] ?? 'Admin Dashboard'),
            'content' => $content,
            'csrfToken' => $csrfToken,
            'baseUrl' => $baseUrl,
            'user' => $data['user'] ?? null,
            'locale' => $locale,
            't' => $t,
            'activeAdminNav' => (string) ($data['activeAdminNav'] ?? 'dashboard'),
        ]);
    }

    /**
     * Render a view wrapped inside the main public layout.
     *
     * @param array<string, mixed> $data
     */
    private function renderPage(string $view, array $data): string
    {
        $baseUrl = $this->resolveBaseUrl();
        $csrfToken = $this->csrf->generateToken();
        $locale = is_string($data['locale'] ?? null)
            ? (I18n::normalizeLocale($data['locale']) ?? I18n::DEFAULT_LOCALE)
            : I18n::detectLocale();
        $t = static fn (string $k): string => I18n::t($k, $locale);

        $viewData = array_merge($data, [
            'baseUrl' => $baseUrl,
            'csrfToken' => $csrfToken,
            'locale' => $locale,
            't' => $t,
        ]);

        $content = $this->render($view, $viewData);

        return $this->render('layouts/main', [
            'title' => (string) ($data['title'] ?? 'AI Library OPAC'),
            'content' => $content,
            'csrfToken' => $csrfToken,
            'baseUrl' => $baseUrl,
            'user' => $data['user'] ?? null,
            'locale' => $locale,
            't' => $t,
            'activeNav' => (string) ($data['activeNav'] ?? 'home'),
            'extraHeadMeta' => is_array($data['extraHeadMeta'] ?? null) ? $data['extraHeadMeta'] : [],
            'extraStyles' => is_array($data['extraStyles'] ?? null) ? $data['extraStyles'] : [],
            'extraExternalScripts' => is_array($data['extraExternalScripts'] ?? null) ? $data['extraExternalScripts'] : [],
            'extraScripts' => is_array($data['extraScripts'] ?? null) ? $data['extraScripts'] : [],
        ]);
    }

    private function resolveAbsoluteUrl(string $path): string
    {
        $configured = rtrim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/');
        if ($configured !== '' && preg_match('/^https?:\/\//i', $configured) === 1) {
            return $configured . '/' . ltrim($path, '/');
        }

        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            return '';
        }
        $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
        $scheme = $https ? 'https' : 'http';
        $base = $this->resolveBaseUrl();

        return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
    }

    /**
     * Resolve active UI locale from the request query/cookies.
     *
     * @param array<string, mixed> $request
     */
    private function resolveLocale(array $request): string
    {
        $query = is_array($request['query'] ?? null) ? $request['query'] : null;
        $cookies = is_array($request['cookies'] ?? null) ? $request['cookies'] : null;
        return I18n::detectLocale($query, $cookies);
    }

    private function resolveBaseUrl(): string
    {
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptName === '') {
            return '';
        }

        $scriptDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($scriptDir === '' || $scriptDir === '/' || $scriptDir === '.') {
            return '';
        }

        return $scriptDir;
    }
}
