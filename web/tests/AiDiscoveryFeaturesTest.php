<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AiDiscoveryController;
use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Services\AiClientService;
use App\Services\AiDiscoveryService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class AiDiscoveryFeaturesTest extends TestCase
{
    public function testReadingPackGeneratorReturnsGroundedCatalogTiersAndRejectsEmptyInput(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['title' => 'Python Basics 101', 'author' => 'Alice', 'pub_year' => 2024, 'call_number' => 'QA76.73 P98']);
        $pdo->seedBiblio(2, ['title' => 'Python Data Structures', 'author' => 'Bob', 'pub_year' => 2025, 'call_number' => 'QA76.73 D38']);
        $pdo->seedBiblio(3, ['title' => 'Advanced Python Research & Applied AI', 'author' => 'Carol', 'pub_year' => 2026, 'call_number' => 'Q335 C37']);

        $service = new AiDiscoveryService(
            new BiblioRepository($pdo),
            new AiClientService('http://127.0.0.1:1', 'key', 1, 1),
            null,
            null,
            '',
            '',
            ''
        );
        $controller = new AiDiscoveryController($service);

        // Validation error when both topic and syllabus are empty
        $emptyRes = $controller->generateReadingPack(['body' => ['topic' => '', 'syllabus' => '']]);
        $this->assertSame(422, $emptyRes->getStatusCode());

        // Generates grounded 3-tier reading pack using real catalog books only
        $okRes = $controller->generateReadingPack([
            'body' => [
                'topic' => 'Python',
                'syllabus' => 'Week 1: Python Basics, Week 2: Data Structures, Week 3: Applied AI Research',
                'max_books' => 6,
            ],
        ]);
        $this->assertSame(200, $okRes->getStatusCode());
        $data = $okRes->getPayload()['data'];
        $this->assertTrue($data['total_books'] >= 2);
        $this->assertTrue(count($data['tiers']) >= 2);
        foreach ($data['all_biblio_ids'] as $id) {
            $this->assertTrue(in_array($id, [1, 2, 3], true), 'Must only cite real catalog biblio_ids');
        }
    }

    public function testAiBookComparatorComparesRealBooksAndValidatesMinimumTwo(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, ['title' => 'Introduction to Machine Learning', 'author' => 'Author A', 'pub_year' => 2025, 'subjects' => '["Machine Learning"]']);
        $pdo->seedBiblio(11, ['title' => 'Advanced Deep Learning Research', 'author' => 'Author B', 'pub_year' => 2021, 'subjects' => '["Deep Learning"]']);

        $service = new AiDiscoveryService(
            new BiblioRepository($pdo),
            new AiClientService('http://127.0.0.1:1', 'key', 1, 1),
            null,
            null,
            '',
            '',
            ''
        );
        $controller = new AiDiscoveryController($service);

        $badRes = $controller->compareBooks(['body' => ['biblio_ids' => [10]]]);
        $this->assertSame(422, $badRes->getStatusCode());

        $okRes = $controller->compareBooks(['body' => ['biblio_ids' => [10, 11]]]);
        $this->assertSame(200, $okRes->getStatusCode());
        $data = $okRes->getPayload()['data'];
        $this->assertCount(2, $data['books']);
        $this->assertStringContainsString('พื้นฐาน', (string) $data['books'][0]['difficulty_level']);
        $this->assertStringContainsString('ขั้นสูง', (string) $data['books'][1]['difficulty_level']);
        $this->assertStringContainsString('Introduction to Machine Learning', (string) $data['recommendation']);
    }

    public function testCollectionGapAdvisorEnforcesAdminRbacAndClustersZeroResults(): void
    {
        $pdo = new InMemoryOpacPdo();
        // Seed zero-result search logs directly in InMemoryOpacPdo
        $pdo->searchLogs = [
            ['id' => 1, 'query_text' => 'quantum computing', 'normalized_query' => 'quantum computing', 'result_count' => 0, 'created_at' => '2026-12-27 10:00:00'],
            ['id' => 2, 'query_text' => 'quantum computing', 'normalized_query' => 'quantum computing', 'result_count' => 0, 'created_at' => '2026-12-28 09:00:00'],
            ['id' => 3, 'query_text' => 'quantum algorithms', 'normalized_query' => 'quantum algorithms', 'result_count' => 0, 'created_at' => '2026-12-28 09:30:00'],
            ['id' => 4, 'query_text' => 'rust programming', 'normalized_query' => 'rust programming', 'result_count' => 0, 'created_at' => '2026-12-28 10:00:00'],
        ];

        $service = new AiDiscoveryService(
            new BiblioRepository($pdo),
            new AiClientService('http://127.0.0.1:1', 'key', 1, 1),
            new AnalyticsRepository($pdo),
            null,
            '',
            '',
            ''
        );
        $controller = new AiDiscoveryController($service);

        // Non-admin must be forbidden
        $forbidden = $controller->collectionGapAdvisor(['user' => ['id' => 2, 'role' => 'member'], 'body' => []]);
        $this->assertSame(403, $forbidden->getStatusCode());

        // Admin receives clustered gap report
        $ok = $controller->collectionGapAdvisor(['user' => ['id' => 1, 'role' => 'admin'], 'body' => ['limit' => 50]]);
        $this->assertSame(200, $ok->getStatusCode());
        $data = $ok->getPayload()['data'];
        $this->assertTrue($data['total_zero_queries'] >= 2);
        $this->assertTrue(count($data['clusters']) >= 1);
        $this->assertSame(3, $data['clusters'][0]['total_frequency']);

        // Reading Pack public page renders cleanly
        $pageCtrl = new PageController(new Csrf(str_repeat('d', 64)), new BiblioRepository($pdo));
        $pageRes = $pageCtrl->aiReadingPack(['query' => [], 'cookies' => []]);
        $this->assertSame(200, $pageRes->getStatusCode());
        $this->assertStringContainsString('opacReadingPackForm', (string) $pageRes->getRawBody());
    }
}
