<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Controllers\Api\AcademicController;
use App\Controllers\Api\AdminController;
use App\Controllers\Api\AiDiscoveryController;
use App\Controllers\Api\AuthController;
use App\Controllers\Api\BookController;
use App\Controllers\Api\EngagementController;
use App\Controllers\Api\FeedbackController;
use App\Controllers\Api\HoldController;
use App\Controllers\Api\KohaSyncController;
use App\Controllers\Api\MemberController;
use App\Controllers\Api\PurchaseSuggestionController;
use App\Controllers\Api\SearchController;
use App\Controllers\Api\SystemUpdateController;
use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Core\Response;
use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Repositories\AcademicRepository;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\EngagementRepository;
use App\Repositories\KohaSyncRepository;
use App\Repositories\PurchaseSuggestionRepository;
use App\Repositories\ReadingListRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\AiDiscoveryService;
use App\Services\CitationService;
use App\Services\IlsAvailabilityService;
use App\Services\KohaHoldService;
use App\Services\KohaItemImageService;
use App\Services\KohaSyncService;
use App\Services\LdapAuthService;
use App\Services\MigrationService;
use App\Services\SessionService;
use App\Services\SystemUpdateService;

$autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoloadPath)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'data' => null,
        'meta' => ['timestamp' => gmdate('c')],
        'error' => ['code' => 'BOOTSTRAP_ERROR', 'message' => 'Composer dependencies are not installed.'],
    ]);
    exit(1);
}

require_once $autoloadPath;

Env::load();
date_default_timezone_set(Env::getString('APP_TIMEZONE', 'Asia/Bangkok'));

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf('[OPAC-BOOT] Uncaught %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    $debug = Env::getBool('APP_DEBUG', false);
    Response::serverError(
        $debug ? $e->getMessage() : 'Internal server error.',
        $debug ? ['exception' => $e::class, 'file' => basename($e->getFile()), 'line' => $e->getLine()] : null
    )->send();
});

$pdo = Database::getConnection();
$csrf = new Csrf();
$sessionService = new SessionService($pdo);
$ldapAuthService = new LdapAuthService();
$aiClientService = new AiClientService();
$ilsAvailabilityService = new IlsAvailabilityService($pdo);
$userRepository = new UserRepository($pdo);
$biblioRepository = new BiblioRepository($pdo);
$analyticsRepository = new AnalyticsRepository($pdo);
$readingListRepository = new ReadingListRepository($pdo);
$academicRepository = new AcademicRepository($pdo);
$engagementRepository = new EngagementRepository($pdo);
$purchaseSuggestionRepository = new PurchaseSuggestionRepository($pdo);
$citationService = new CitationService();

$authMiddleware = new AuthMiddleware($sessionService);
$loginRateLimit = new RateLimitMiddleware(15, 60, 'auth_login');
$chatRateLimit = new RateLimitMiddleware(30, 60, 'ai_chat');
$feedbackRateLimit = new RateLimitMiddleware(120, 60, 'feedback_events');
$engagementRateLimit = new RateLimitMiddleware(30, 60, 'engagement_write');
$uploadRateLimit = new RateLimitMiddleware(20, 300, 'admin_marc_upload');
$retrainRateLimit = new RateLimitMiddleware(5, 300, 'admin_ai_retrain');
$kohaSyncRateLimit = new RateLimitMiddleware(10, 300, 'admin_koha_sync_run');

$kohaHoldService = new KohaHoldService();
$kohaSyncRepository = new KohaSyncRepository($pdo);
$kohaSyncService = new KohaSyncService($kohaSyncRepository, $aiClientService);
$kohaSyncController = new KohaSyncController($kohaSyncRepository, $kohaSyncService);
$migrationService = new MigrationService($pdo);
$systemUpdateService = new SystemUpdateService($pdo, $migrationService);
$systemUpdateController = new SystemUpdateController($systemUpdateService, $migrationService);
$authController = new AuthController($ldapAuthService, $userRepository, $sessionService, $csrf, $kohaHoldService);
$adminController = new AdminController(
    $biblioRepository,
    $userRepository,
    $aiClientService,
    $ldapAuthService,
    $pdo,
    null,
    null,
    $analyticsRepository,
    $kohaHoldService
);
$searchController = new SearchController($biblioRepository, $aiClientService);
$bookController = new BookController($biblioRepository, $ilsAvailabilityService);
$feedbackController = new FeedbackController($biblioRepository, $aiClientService);
$memberController = new MemberController($userRepository, $biblioRepository, $aiClientService);
$holdController = new HoldController($kohaHoldService, $biblioRepository, $aiClientService, $userRepository);
$kohaItemImageService = new KohaItemImageService();
$academicController = new AcademicController($biblioRepository, $readingListRepository, $academicRepository, $citationService);
$engagementController = new EngagementController($biblioRepository, $engagementRepository, $ilsAvailabilityService, $kohaItemImageService);
$purchaseSuggestionController = new PurchaseSuggestionController($purchaseSuggestionRepository);
$aiDiscoveryService = new AiDiscoveryService($biblioRepository, $aiClientService, $analyticsRepository, $purchaseSuggestionRepository);
$aiDiscoveryController = new AiDiscoveryController($aiDiscoveryService);

$router = new Router();

// Web Portal routes (Public, Guest, Member & Admin UI)
if (class_exists(PageController::class)) {
    $pageController = new PageController($csrf, $biblioRepository);
    $router->get('/', [$pageController, 'home'], [$authMiddleware->optional()]);
    $router->get('/search', [$pageController, 'search'], [$authMiddleware->optional()]);
    $router->get('/kiosk', [$pageController, 'kiosk'], [$authMiddleware->optional()]);
    $router->get('/books/{id}/slip', [$pageController, 'bookSlip'], [$authMiddleware->optional()]);
    $router->get('/books/{id}', [$pageController, 'bookDetail'], [$authMiddleware->optional()]);
    $router->get('/login', [$pageController, 'login'], [$authMiddleware->optional()]);
    $router->get('/lists/{token}', [$pageController, 'sharedList'], [$authMiddleware->optional()]);
    $router->get('/course-reserves', [$pageController, 'courseReserves'], [$authMiddleware->optional()]);
    $router->get('/serials', [$pageController, 'serials'], [$authMiddleware->optional()]);
    $router->get('/ai-reading-pack', [$pageController, 'aiReadingPack'], [$authMiddleware->optional()]);

    if (method_exists($pageController, 'memberDashboard')) {
        $router->get('/member/dashboard', [$pageController, 'memberDashboard'], [$authMiddleware->optional()]);
        $router->get('/member/history', [$pageController, 'memberHistory'], [$authMiddleware->optional()]);
        $router->get('/member/interests', [$pageController, 'memberInterests'], [$authMiddleware->optional()]);
        $router->get('/member/bookmarks', [$pageController, 'memberBookmarks'], [$authMiddleware->optional()]);
        $router->get('/member/lists', [$pageController, 'memberLists'], [$authMiddleware->optional()]);
        $router->get('/member/holds', [$pageController, 'memberHolds'], [$authMiddleware->optional()]);
        $router->get('/member/checkouts', [$pageController, 'memberCheckouts'], [$authMiddleware->optional()]);
        $router->get('/member/suggestions', [$pageController, 'memberSuggestions'], [$authMiddleware->optional()]);
    }

    if (method_exists($pageController, 'adminDashboard')) {
        $router->get('/admin', [$pageController, 'adminDashboard'], [$authMiddleware->optional()]);
        $router->get('/admin/dashboard', [$pageController, 'adminDashboard'], [$authMiddleware->optional()]);
        $router->get('/admin/marc-import', [$pageController, 'adminMarcImport'], [$authMiddleware->optional()]);
        $router->get('/admin/koha-sync', [$pageController, 'adminKohaSync'], [$authMiddleware->optional()]);
        $router->get('/admin/ai-training', [$pageController, 'adminAiTraining'], [$authMiddleware->optional()]);
        $router->get('/admin/zero-results', [$pageController, 'adminZeroResults'], [$authMiddleware->optional()]);
        $router->get('/admin/users', [$pageController, 'adminUsers'], [$authMiddleware->optional()]);
        $router->get('/admin/system', [$pageController, 'adminSystem'], [$authMiddleware->optional()]);
        $router->get('/admin/community', [$pageController, 'adminCommunity'], [$authMiddleware->optional()]);
        $router->get('/admin/suggestions', [$pageController, 'adminSuggestions'], [$authMiddleware->optional()]);
    }
}

// System & CSRF endpoints
$router->get('/api/v1/health', [$adminController, 'health']);
$router->get('/api/v1/csrf', [$authController, 'csrf']);

// Auth, Persistent Session & PDPA Consent endpoints
$router->post('/api/v1/auth/login', [$authController, 'login'], [
    $loginRateLimit->handle(),
    $csrf->middleware(),
]);
$router->post('/api/v1/auth/logout', [$authController, 'logout'], [
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->get('/api/v1/auth/me', [$authController, 'me'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/auth/consent', [$authController, 'consent'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);

// Search, Strict RAG Chat & Book endpoints (Phase 2)
$router->get('/api/v1/search', [$searchController, 'search'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/search/suggest', [$searchController, 'suggest'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/ai/chat', [$searchController, 'chat'], [
    $chatRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->post('/api/v1/ai/reading-pack', [$aiDiscoveryController, 'generateReadingPack'], [
    $chatRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->post('/api/v1/ai/compare-books', [$aiDiscoveryController, 'compareBooks'], [
    $chatRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->post('/api/v1/admin/analytics/collection-gap-advisor', [$aiDiscoveryController, 'collectionGapAdvisor'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/books/{id}', [$bookController, 'show'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/availability', [$bookController, 'availability'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/cover', [$bookController, 'cover']);
$router->get('/api/v1/items/{item_id}/image', [$engagementController, 'itemImage']);
$router->get('/api/v1/shelf-maps/location/{location}', [$engagementController, 'locationMapImage']);
$router->get('/api/v1/books/{id}/citations', [$academicController, 'bookCitations'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/citations/export', [$academicController, 'exportBookCitation'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/citations/batch', [$academicController, 'batchCitations'], [
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/shelf-browse', [$academicController, 'shelfBrowse'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/serials', [$academicController, 'bookSerials'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/lists/public/{token}', [$academicController, 'getPublicList'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/course-reserves', [$academicController, 'listCourseReserves'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/serials', [$academicController, 'listSerials'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/member/lists', [$academicController, 'listMemberLists'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/lists', [$academicController, 'createMemberList'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->patch('/api/v1/member/lists/{id}', [$academicController, 'updateMemberList'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/lists/{id}', [$academicController, 'deleteMemberList'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/lists/{id}/items', [$academicController, 'addMemberListItem'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/lists/{id}/items/{biblio_id}', [$academicController, 'removeMemberListItem'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/admin/course-reserves', [$academicController, 'createCourseReserve'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->delete('/api/v1/admin/course-reserves/{id}', [$academicController, 'deleteCourseReserve'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/serials', [$academicController, 'createSerial'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->delete('/api/v1/admin/serials/{id}', [$academicController, 'deleteSerial'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/ils/libraries', [$holdController, 'listLibraries'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/books/{id}/hold', [$holdController, 'placeHold'], [
    $feedbackRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/holds', [$holdController, 'listMemberHolds'], [
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/holds/{hold_id}', [$holdController, 'cancelMemberHold'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/checkouts', [$holdController, 'listMemberCheckouts'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/checkouts/{checkout_id}/renew', [$holdController, 'renewMemberCheckout'], [
    $feedbackRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/koha-link', [$holdController, 'getKohaLinkStatus'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/koha-link', [$holdController, 'linkKohaAccount'], [
    $loginRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/koha-link', [$holdController, 'unlinkKohaAccount'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);

// Feedback & Tracking endpoints (Phase 3)
$router->post('/api/v1/events/interaction', [$feedbackController, 'recordInteraction'], [
    $feedbackRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->optional(),
]);
$router->post('/api/v1/ratings', [$feedbackController, 'recordRating'], [
    $feedbackRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->optional(),
]);

// Member Portal APIs (Phase 3)
$router->get('/api/v1/member/recommendations', [$memberController, 'recommendations'], [
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/history', [$memberController, 'listHistory'], [
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/history/{id}', [$memberController, 'deleteHistoryItem'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/history', [$memberController, 'clearHistory'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/interests', [$memberController, 'listInterests'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/interests', [$memberController, 'addInterest'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/interests/{id}', [$memberController, 'deleteInterest'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/interests', [$memberController, 'deleteInterest'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/bookmarks', [$memberController, 'listBookmarks'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/bookmarks', [$memberController, 'addBookmark'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/bookmarks/{biblio_id}', [$memberController, 'deleteBookmark'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/bookmarks', [$memberController, 'deleteBookmark'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/notifications', [$memberController, 'listNotifications'], [
    $authMiddleware->requireAuth(),
]);
$router->patch('/api/v1/member/notifications', [$memberController, 'markNotificationsRead'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);

// Batch Online Renewal & Purchase Suggestions (Patron + Admin)
$router->post('/api/v1/member/checkouts/renew-all', [$holdController, 'renewAllMemberCheckouts'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/suggestions/isbn-lookup', [$purchaseSuggestionController, 'lookupIsbn'], [
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/member/suggestions', [$purchaseSuggestionController, 'listMemberSuggestions'], [
    $authMiddleware->requireAuth(),
]);
$router->post('/api/v1/member/suggestions', [$purchaseSuggestionController, 'createMemberSuggestion'], [
    $engagementRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/member/suggestions/{id}', [$purchaseSuggestionController, 'cancelMemberSuggestion'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/admin/suggestions', [$purchaseSuggestionController, 'listAdminSuggestions'], [
    $authMiddleware->requireAdmin(),
]);
$router->patch('/api/v1/admin/suggestions/{id}', [$purchaseSuggestionController, 'updateAdminSuggestion'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);

// Admin APIs (Phase 1 & Phase 4 — strictly requireAdmin + CSRF on POST/PATCH)
$router->post('/api/v1/admin/marc/upload', [$adminController, 'uploadMarc'], [
    $uploadRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/marc/jobs', [$adminController, 'listMarcJobs'], [
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/analytics/overview', [$adminController, 'analyticsOverview'], [
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/analytics/ai-performance', [$adminController, 'analyticsAiPerformance'], [
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/analytics/zero-results', [$adminController, 'analyticsZeroResults'], [
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/analytics/faculty-trends', [$adminController, 'analyticsFacultyTrends'], [
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/ai/retrain', [$adminController, 'triggerAiRetrain'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/users', [$adminController, 'listUsers'], [
    $authMiddleware->requireAdmin(),
]);
$router->patch('/api/v1/admin/users', [$adminController, 'updateUser'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/system/status', [$adminController, 'systemStatus'], [
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/ollama/pull', [$adminController, 'pullOllamaModel'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/system/ollama/pull-status', [$adminController, 'ollamaPullStatus'], [
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/ollama/switch', [$adminController, 'switchOllamaModel'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/ollama/delete', [$adminController, 'deleteOllamaModel'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/services/action', [$adminController, 'triggerServiceAction'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/system/update/status', [$systemUpdateController, 'status'], [
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/update/apply', [$systemUpdateController, 'apply'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/update/migrate', [$systemUpdateController, 'runMigrations'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/system/update/rollback', [$systemUpdateController, 'rollback'], [
    $retrainRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/koha-sync/status', [$kohaSyncController, 'status'], [
    $authMiddleware->requireAdmin(),
]);
$router->patch('/api/v1/admin/koha-sync/settings', [$kohaSyncController, 'updateSettings'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/koha-sync/run', [$kohaSyncController, 'triggerRun'], [
    $kohaSyncRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/koha-sync/runs', [$kohaSyncController, 'listRuns'], [
    $authMiddleware->requireAdmin(),
]);

// Phase 3 UX & Engagement APIs (Discovery Hub, Reviews, Tags, Shelf Map, Locale)
$router->get('/api/v1/discovery/hub', [$engagementController, 'discoveryHub'], [
    $authMiddleware->optional(),
]);
$router->get('/api/v1/books/{id}/reviews', [$engagementController, 'listBookReviews'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/books/{id}/reviews', [$engagementController, 'submitBookReview'], [
    $engagementRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/books/{id}/tags', [$engagementController, 'listBookTags'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/books/{id}/tags', [$engagementController, 'addBookTag'], [
    $engagementRateLimit->handle(),
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->delete('/api/v1/books/{id}/tags', [$engagementController, 'deleteBookTag'], [
    $csrf->middleware(),
    $authMiddleware->requireAuth(),
]);
$router->get('/api/v1/books/{id}/shelf-map', [$engagementController, 'bookShelfMap'], [
    $authMiddleware->optional(),
]);
$router->post('/api/v1/preferences/locale', [$engagementController, 'setLocalePreference'], [
    $csrf->middleware(),
]);

// Phase 3 Admin Community APIs (News CRUD & Review Moderation)
$router->get('/api/v1/admin/news', [$engagementController, 'adminListNews'], [
    $authMiddleware->requireAdmin(),
]);
$router->post('/api/v1/admin/news', [$engagementController, 'adminCreateNews'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->patch('/api/v1/admin/news/{id}', [$engagementController, 'adminUpdateNews'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->delete('/api/v1/admin/news/{id}', [$engagementController, 'adminDeleteNews'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);
$router->get('/api/v1/admin/reviews', [$engagementController, 'adminListReviews'], [
    $authMiddleware->requireAdmin(),
]);
$router->patch('/api/v1/admin/reviews/{id}', [$engagementController, 'adminModerateReview'], [
    $csrf->middleware(),
    $authMiddleware->requireAdmin(),
]);

$request = Router::captureRequestFromGlobals();

// Maintenance Mode guard during active system updates (allows Admin & Health routes)
$reqPath = (string) ($request['path'] ?? '/');
if (
    $systemUpdateService->isMaintenanceMode()
    && !str_starts_with($reqPath, '/admin')
    && !str_starts_with($reqPath, '/api/v1/admin')
    && $reqPath !== '/api/v1/health'
) {
    if (str_starts_with($reqPath, '/api/')) {
        Response::error('MAINTENANCE_MODE', 'System update is in progress. Please retry in a moment.', 503)->send();
        exit;
    }
    Response::html(
        '<!DOCTYPE html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>กำลังปรับปรุงระบบ | AI OPAC</title>'
        . '<style>body{font-family:system-ui,-apple-system,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f8fafc;color:#0f172a;}'
        . '.box{max-width:460px;padding:2rem;background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.08);text-align:center;}'
        . 'h1{font-size:1.35rem;margin:.5rem 0;}p{color:#475569;font-size:.95rem;line-height:1.6;}</style></head>'
        . '<body><div class="box"><div style="font-size:2.5rem;">🔧</div><h1>ระบบกำลังอัปเดตเวอร์ชัน</h1>'
        . '<p>ห้องสมุดกำลังปรับปรุงระบบและฐานข้อมูลอัตโนมัติ กรุณารอสักครู่แล้วรีเฟรชหน้าใหม่อีกครั้ง</p></div></body></html>',
        503,
        ['Retry-After' => '30']
    )->send();
    exit;
}

$response = $router->dispatch($request);
$response->send();
