<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\EngagementController;
use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Repositories\BiblioRepository;
use App\Repositories\EngagementRepository;
use App\Support\I18n;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase7UxEngagementTest extends TestCase
{
    public function testI18nLocaleDetectionAndTranslationsWorkForThaiAndEnglish(): void
    {
        $this->assertSame('th', I18n::detectLocale([], []));
        $this->assertSame('en', I18n::detectLocale(['lang' => 'en'], []));
        $this->assertSame('en', I18n::detectLocale([], [I18n::COOKIE_NAME => 'en']));
        // Invalid locale falls back to 'th'
        $this->assertSame('th', I18n::detectLocale(['lang' => 'fr'], [I18n::COOKIE_NAME => 'xx']));

        $this->assertNotSame('', I18n::t('nav.search', 'th'));
        $this->assertNotSame('', I18n::t('nav.search', 'en'));
        $this->assertNotSame(I18n::t('nav.search', 'th'), I18n::t('nav.search', 'en'));
    }

    public function testDiscoveryHubAndAdminNewsCrudEnforceRbacAndPublishVisibility(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['title' => 'New AI Book', 'popularity_score' => 5.0]);
        $pdo->seedBiblio(2, ['title' => 'Popular Data Science', 'popularity_score' => 99.0]);
        $pdo->users[1] = ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin User', 'role' => 'admin'];
        $pdo->users[2] = ['id' => 2, 'username' => 'member', 'full_name' => 'Member User', 'role' => 'member'];

        $controller = new EngagementController(new BiblioRepository($pdo), new EngagementRepository($pdo));

        // Non-admin blocked from admin news endpoints
        $this->assertSame(403, $controller->adminListNews(['user' => $pdo->users[2]])->getStatusCode());
        $this->assertSame(403, $controller->adminCreateNews(['user' => $pdo->users[2], 'body' => ['title_th' => 'X', 'body_th' => 'Y']])->getStatusCode());

        // Admin creates 1 published + 1 draft news
        $pubRes = $controller->adminCreateNews([
            'user' => $pdo->users[1],
            'body' => [
                'title_th' => 'เปิดบริการใหม่',
                'title_en' => 'New Service Launched',
                'body_th' => 'รายละเอียดบริการ',
                'body_en' => 'Service details',
                'category' => 'new_service',
                'is_pinned' => true,
                'is_published' => true,
            ],
        ]);
        $this->assertSame(201, $pubRes->getStatusCode());
        $pubId = (int) $pubRes->getPayload()['data']['item']['id'];

        $draftRes = $controller->adminCreateNews([
            'user' => $pdo->users[1],
            'body' => [
                'title_th' => 'ข่าวร่างยังไม่เผยแพร่',
                'body_th' => 'ยังไม่พร้อม',
                'is_published' => false,
            ],
        ]);
        $this->assertSame(201, $draftRes->getStatusCode());

        // Public Discovery Hub must ONLY return published news (never drafts)
        $hubRes = $controller->discoveryHub(['query' => []]);
        $this->assertSame(200, $hubRes->getStatusCode());
        $hubData = $hubRes->getPayload()['data'];
        $this->assertCount(1, $hubData['news']);
        $this->assertSame('เปิดบริการใหม่', $hubData['news'][0]['title_th']);
        $this->assertTrue($hubData['news'][0]['is_pinned']);

        // Admin can list all (2), update, and delete
        $allNews = $controller->adminListNews(['user' => $pdo->users[1]]);
        $this->assertSame(200, $allNews->getStatusCode());
        $this->assertCount(2, $allNews->getPayload()['data']['items']);

        $updRes = $controller->adminUpdateNews([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $pubId],
            'body' => ['is_pinned' => false],
        ]);
        $this->assertSame(200, $updRes->getStatusCode());
        $this->assertFalse($updRes->getPayload()['data']['item']['is_pinned']);

        $delRes = $controller->adminDeleteNews([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $pubId],
        ]);
        $this->assertSame(200, $delRes->getStatusCode());
    }

    public function testReaderReviewsRequireModerationAndNeverLeakPendingOrRejectedPublicly(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, ['title' => 'Clean Code']);
        $pdo->users[1] = ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin', 'role' => 'admin'];
        $pdo->users[2] = ['id' => 2, 'username' => 'alice', 'full_name' => 'Alice', 'role' => 'member'];
        $pdo->users[3] = ['id' => 3, 'username' => 'bob', 'full_name' => 'Bob', 'role' => 'member'];

        $controller = new EngagementController(new BiblioRepository($pdo), new EngagementRepository($pdo));

        // 1. Guest cannot submit review
        $guestSubmit = $controller->submitBookReview([
            'params' => ['id' => '10'],
            'body' => ['rating' => 5, 'review_text' => 'Great!'],
        ]);
        $this->assertSame(401, $guestSubmit->getStatusCode());

        // 2. Alice submits a review -> status MUST be 'pending'
        $submitRes = $controller->submitBookReview([
            'user' => $pdo->users[2],
            'params' => ['id' => '10'],
            'body' => ['rating' => 5, 'review_text' => 'Must read for developers!'],
        ]);
        $this->assertSame(201, $submitRes->getStatusCode());
        $reviewId = (int) $submitRes->getPayload()['data']['review']['id'];
        $this->assertSame('pending', $submitRes->getPayload()['data']['review']['status']);

        // 3. Public GET /reviews MUST NOT leak pending review to Guest or Bob
        $publicBefore = $controller->listBookReviews(['params' => ['id' => '10']]);
        $this->assertSame(200, $publicBefore->getStatusCode());
        $this->assertCount(0, $publicBefore->getPayload()['data']['items']);
        $this->assertNull($publicBefore->getPayload()['data']['my_review']);
        $this->assertSame(0, $publicBefore->getPayload()['data']['summary']['count']);

        $bobBefore = $controller->listBookReviews(['user' => $pdo->users[3], 'params' => ['id' => '10']]);
        $this->assertCount(0, $bobBefore->getPayload()['data']['items']);
        $this->assertNull($bobBefore->getPayload()['data']['my_review']);

        // Alice sees her own pending review in `my_review` only (not in `items`)
        $aliceBefore = $controller->listBookReviews(['user' => $pdo->users[2], 'params' => ['id' => '10']]);
        $this->assertCount(0, $aliceBefore->getPayload()['data']['items']);
        $this->assertSame('pending', $aliceBefore->getPayload()['data']['my_review']['status']);

        // 4. Non-admin cannot moderate reviews
        $memberMod = $controller->adminModerateReview([
            'user' => $pdo->users[2],
            'params' => ['id' => (string) $reviewId],
            'body' => ['status' => 'approved'],
        ]);
        $this->assertSame(403, $memberMod->getStatusCode());

        // 5. Admin approves review -> now visible publicly with summary
        $approveRes = $controller->adminModerateReview([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $reviewId],
            'body' => ['status' => 'approved'],
        ]);
        $this->assertSame(200, $approveRes->getStatusCode());
        $this->assertSame('approved', $approveRes->getPayload()['data']['review']['status']);

        $publicAfter = $controller->listBookReviews(['params' => ['id' => '10']]);
        $this->assertCount(1, $publicAfter->getPayload()['data']['items']);
        $this->assertSame(1, $publicAfter->getPayload()['data']['summary']['count']);
        $this->assertSame(5.0, (float) $publicAfter->getPayload()['data']['summary']['avg_rating']);

        // 6. Admin rejects review -> disappears from public list again
        $rejectRes = $controller->adminModerateReview([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $reviewId],
            'body' => ['status' => 'rejected'],
        ]);
        $this->assertSame(200, $rejectRes->getStatusCode());
        $publicRejected = $controller->listBookReviews(['params' => ['id' => '10']]);
        $this->assertCount(0, $publicRejected->getPayload()['data']['items']);
    }

    public function testUserTagsShelfMapAndLocalePreferenceEndpoints(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(7, ['title' => 'AI Engineering', 'call_number' => 'QA76.76 .A35', 'shelving_location' => 'FL2']);
        $pdo->users[2] = ['id' => 2, 'username' => 'alice', 'full_name' => 'Alice', 'role' => 'member'];
        $pdo->users[3] = ['id' => 3, 'username' => 'bob', 'full_name' => 'Bob', 'role' => 'member'];

        $controller = new EngagementController(new BiblioRepository($pdo), new EngagementRepository($pdo));

        // 1. Tag validation rejects control chars and >40 chars
        $badTag = $controller->addBookTag([
            'user' => $pdo->users[2],
            'params' => ['id' => '7'],
            'body' => ['tag' => "bad\x00tag"],
        ]);
        $this->assertSame(422, $badTag->getStatusCode());

        // 2. Alice & Bob add same tag -> count=2, mine=true for Alice
        $addAlice = $controller->addBookTag([
            'user' => $pdo->users[2],
            'params' => ['id' => '7'],
            'body' => ['tag' => '  Machine   Learning  '],
        ]);
        $this->assertSame(201, $addAlice->getStatusCode());
        $this->assertSame('Machine Learning', $addAlice->getPayload()['data']['tag']);

        $controller->addBookTag([
            'user' => $pdo->users[3],
            'params' => ['id' => '7'],
            'body' => ['tag' => 'Machine Learning'],
        ]);

        $tagsAlice = $controller->listBookTags(['user' => $pdo->users[2], 'params' => ['id' => '7']]);
        $this->assertCount(1, $tagsAlice->getPayload()['data']['items']);
        $this->assertSame(2, $tagsAlice->getPayload()['data']['items'][0]['count']);
        $this->assertTrue($tagsAlice->getPayload()['data']['items'][0]['mine']);

        // 3. Alice deletes her own tag -> Bob's tag remains (count=1, mine=false for Alice)
        $delAlice = $controller->deleteBookTag([
            'user' => $pdo->users[2],
            'params' => ['id' => '7'],
            'query' => ['tag' => 'Machine Learning'],
        ]);
        $this->assertSame(200, $delAlice->getStatusCode());
        $this->assertTrue($delAlice->getPayload()['data']['deleted']);
        $this->assertSame(1, $delAlice->getPayload()['data']['items'][0]['count']);
        $this->assertFalse($delAlice->getPayload()['data']['items'][0]['mine']);

        // 4. Shelf Map resolves QA76.76 -> Floor 2 LC Zone J-Q (via default fallback zones)
        $mapRes = $controller->bookShelfMap(['params' => ['id' => '7']]);
        $this->assertSame(200, $mapRes->getStatusCode());
        $mapData = $mapRes->getPayload()['data'];
        $this->assertNotNull($mapData['matched_zone']);
        $this->assertSame(2, (int) $mapData['matched_zone']['floor_number']);
        $this->assertGreaterThanOrEqual(6, count($mapData['all_zones']));

        // 5. Locale preference validates th|en and sets cookie
        $badLoc = $controller->setLocalePreference(['body' => ['locale' => 'jp']]);
        $this->assertSame(422, $badLoc->getStatusCode());

        $okLoc = $controller->setLocalePreference(['body' => ['locale' => 'en']]);
        $this->assertSame(200, $okLoc->getStatusCode());
        $this->assertSame('en', $okLoc->getPayload()['data']['locale']);
    }

    public function testShelfMapSubstitutesCleanUtf8DefaultsWhenDbRowsAreCorrupted(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->shelfMapZones = [
            [
                'id' => 3,
                'branch_code' => null,
                'floor_number' => 2,
                'zone_code' => 'FL2-LC-JQ',
                'zone_name_th' => '???????????????????????? J???Q (?????????)',
                'zone_name_en' => 'LC Zone J???Q (Political Science, Law, Literature & Science)',
                'call_prefix_start' => 'J',
                'call_prefix_end' => 'Q',
                'location_keyword' => 'FL2,FLOOR2,SCIENCE,LAW',
                'map_x' => 28,
                'map_y' => 48,
                'description_th' => '???????????? 2: ???????? J???Q',
                'description_en' => 'Floor 2 West Wing: LC Classes J???Q',
                'is_active' => 1,
            ],
            [
                'id' => 99,
                'branch_code' => null,
                'floor_number' => 4,
                'zone_code' => 'FL4-CUSTOM',
                'zone_name_th' => 'โซนหนังสือหายาก',
                'zone_name_en' => 'Rare Books Zone',
                'call_prefix_start' => 'RARE',
                'call_prefix_end' => 'RARE',
                'location_keyword' => 'RARE',
                'map_x' => 50,
                'map_y' => 50,
                'description_th' => 'ชั้น 4: หนังสือหายาก',
                'description_en' => 'Floor 4: Rare books.',
                'is_active' => 1,
            ],
        ];

        $repo = new EngagementRepository($pdo);
        $zones = $repo->listActiveShelfZones();

        $this->assertCount(2, $zones);
        $this->assertSame('FL2-LC-JQ', $zones[0]['zone_code']);
        $this->assertStringNotContainsString('???', (string) $zones[0]['zone_name_th']);
        $this->assertStringContainsString('โซนหนังสือหมวด J–Q', (string) $zones[0]['zone_name_th']);
        $this->assertStringNotContainsString('???', (string) $zones[0]['zone_name_en']);
        $this->assertStringContainsString('J–Q', (string) $zones[0]['zone_name_en']);
        $this->assertStringNotContainsString('???', (string) $zones[0]['description_th']);
        $this->assertStringNotContainsString('???', (string) $zones[0]['description_en']);

        // Valid custom zone remains untouched
        $this->assertSame('โซนหนังสือหายาก', $zones[1]['zone_name_th']);
    }

    public function testHomeShowsFullDiscoveryHubAndSearchQueriesUseDedicatedSearchPage(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['title' => 'AI Fundamentals', 'item_type' => 'BOOK', 'pub_year' => 2025, 'popularity_score' => 50.0]);
        $pdo->seedBiblio(2, ['title' => 'Data Engineering', 'item_type' => 'BOOK', 'pub_year' => 2024, 'popularity_score' => 20.0]);
        $pdo->seedBiblio(3, ['title' => 'Journal of Library AI', 'item_type' => 'SERIAL', 'pub_year' => 2026, 'popularity_score' => 15.0]);

        $csrf = new Csrf(str_repeat('b', 64));
        $pageController = new PageController($csrf, new BiblioRepository($pdo));

        // 1. Home page without query renders full Discovery Hub (including new journals & recommended strip) and NO filter/results sidebar
        $homeRes = $pageController->home(['path' => '/', 'query' => []]);
        $this->assertSame(200, $homeRes->getStatusCode());
        $homeHtml = (string) $homeRes->getRawBody();
        $this->assertStringContainsString('data-search-redirect="1"', $homeHtml);
        $this->assertStringContainsString('id="opacDiscoveryNewArrivalsStrip"', $homeHtml);
        $this->assertStringContainsString('id="opacDiscoveryNewJournalsStrip"', $homeHtml);
        $this->assertStringContainsString('id="opacDiscoveryRecommendedStrip"', $homeHtml);
        $this->assertStringContainsString('data-autoscroll="1"', $homeHtml);
        $this->assertStringNotContainsString('id="opacFilterForm"', $homeHtml);
        $this->assertStringNotContainsString('id="opacSearchResults"', $homeHtml);

        // 2. Home page with ?q=... redirects to /search?q=...
        $redirectRes = $pageController->home(['path' => '/', 'query' => ['q' => 'AI']]);
        $this->assertSame(302, $redirectRes->getStatusCode());
        $this->assertStringContainsString('/search?q=AI', (string) ($redirectRes->getHeaders()['Location'] ?? ''));

        // 3. Dedicated /search page renders faceted filters and search results workspace
        $searchRes = $pageController->search(['path' => '/search', 'query' => ['q' => 'AI']]);
        $this->assertSame(200, $searchRes->getStatusCode());
        $searchHtml = (string) $searchRes->getRawBody();
        $this->assertStringContainsString('id="opacFilterForm"', $searchHtml);
        $this->assertStringContainsString('id="opacSearchResults"', $searchHtml);
        $this->assertStringNotContainsString('id="opacDiscoveryHubSection"', $searchHtml);

        // 4. Discovery Hub API separates new_arrivals (books) and new_journals (serials) alongside popular & recommended
        $engController = new EngagementController(new BiblioRepository($pdo), new EngagementRepository($pdo));
        $hubRes = $engController->discoveryHub(['query' => ['limit' => 10]]);
        $this->assertSame(200, $hubRes->getStatusCode());
        $hubData = $hubRes->getPayload()['data'];
        $this->assertArrayHasKey('new_journals', $hubData);
        $this->assertCount(2, $hubData['new_arrivals']);
        $this->assertCount(1, $hubData['new_journals']);
        $this->assertSame('Journal of Library AI', $hubData['new_journals'][0]['title']);
        $this->assertArrayHasKey('recommended_books', $hubData);
        $this->assertTrue(count($hubData['recommended_books']) > 0);
    }
}
