<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\BookController;
use App\Controllers\Api\SearchController;
use App\Repositories\BiblioRepository;
use App\Services\AiClientService;
use App\Services\IlsAvailabilityService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase2SearchIlsBookTest extends TestCase
{
    public function testHybridSearchMergesAiRankingAndFallsBackToMysqlFulltextOnTimeout(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, [
            'title' => 'Deep Learning for Thai NLP',
            'author' => 'Somchai AI',
            'pub_year' => 2025,
            'language' => 'th',
            'searchable_tokenized_text' => 'Deep Learning Thai NLP ปัญญาประดิษฐ์',
        ]);
        $pdo->seedBiblio(20, [
            'title' => 'Introduction to Machine Learning',
            'author' => 'Suda Data',
            'pub_year' => 2024,
            'language' => 'en',
            'searchable_tokenized_text' => 'Introduction Machine Learning AI',
        ]);

        $biblioRepo = new BiblioRepository($pdo);

        // Case 1: Python AI Hybrid Search succeeds and re-orders results (20 before 10)
        $aiSuccess = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'key', 3);
            }

            public function hybridSearch(array $payload, ?int $timeoutSeconds = null): array
            {
                return [
                    'ok' => true,
                    'status_code' => 200,
                    'data' => [
                        'items' => [
                            ['biblio_id' => 20, 'rrf_score' => 0.032, 'semantic_score' => 0.91, 'keyword_score' => 0.7, 'final_score' => 0.95],
                            ['biblio_id' => 10, 'rrf_score' => 0.025, 'semantic_score' => 0.80, 'keyword_score' => 0.9, 'final_score' => 0.85],
                        ],
                        'total' => 2,
                        'normalized_query' => 'learning',
                        'search_mode' => 'hybrid',
                    ],
                    'error' => null,
                ];
            }
        };

        $searchController = new SearchController($biblioRepo, $aiSuccess);
        $resHybrid = $searchController->search([
            'query' => ['q' => 'Learning', 'page' => '1', 'limit' => '10'],
            'ip' => '127.0.0.1',
        ]);

        $this->assertSame(200, $resHybrid->getStatusCode());
        $payload = $resHybrid->getPayload();
        $this->assertTrue($payload['success']);
        $this->assertSame('hybrid', $payload['data']['search_mode']);
        $this->assertFalse($payload['meta']['fallback_used']);
        $this->assertSame(20, $payload['data']['items'][0]['id']);
        $this->assertSame(10, $payload['data']['items'][1]['id']);
        $this->assertNotNull($payload['data']['search_log_id']);
        $this->assertCount(1, $pdo->searchLogs);

        // Case 2: Python AI times out -> Graceful fallback to MySQL FULLTEXT (no error!)
        $aiTimeout = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'key', 3);
            }

            public function hybridSearch(array $payload, ?int $timeoutSeconds = null): array
            {
                return [
                    'ok' => false,
                    'status_code' => 0,
                    'data' => null,
                    'error' => 'cURL error (28): Operation timed out after 3000 ms',
                ];
            }
        };

        $fallbackController = new SearchController($biblioRepo, $aiTimeout);
        $resFallback = $fallbackController->search([
            'query' => ['q' => 'Learning', 'page' => '1', 'limit' => '10'],
            'ip' => '127.0.0.1',
        ]);

        $this->assertSame(200, $resFallback->getStatusCode());
        $fbPayload = $resFallback->getPayload();
        $this->assertTrue($fbPayload['success']);
        $this->assertSame('keyword_fallback', $fbPayload['data']['search_mode']);
        $this->assertTrue($fbPayload['meta']['fallback_used']);
        $this->assertCount(2, $fbPayload['data']['items']);

        // Case 3: Suggest autocomplete
        $suggestRes = $fallbackController->suggest(['query' => ['q' => 'Deep']]);
        $this->assertSame(200, $suggestRes->getStatusCode());
        $this->assertCount(1, $suggestRes->getPayload()['data']['suggestions']);
        $this->assertSame(10, $suggestRes->getPayload()['data']['suggestions'][0]['id']);
    }

    public function testIlsAvailabilityServiceCachesFor120SecondsAndRefreshesAfterTtl(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(5, ['title' => 'Library Science 101', 'ils_biblio_id' => 'KOHA-5']);

        $ils = new class($pdo) extends IlsAvailabilityService {
            public int $liveFetchCount = 0;
            public string $lastUrl = '';

            public function __construct(\PDO $pdo, string $baseUrl = 'https://koha.univ.ac.th')
            {
                parent::__construct($pdo, [
                    'adapter' => 'koha',
                    'base_url' => $baseUrl,
                    'cache_ttl_seconds' => 120,
                ]);
            }

            protected function httpGetJson(string $url, ?string $bearerToken = null): array
            {
                $this->liveFetchCount++;
                $this->lastUrl = $url;
                return [
                    'ok' => true,
                    'status_code' => 200,
                    'data' => [
                        ['item_id' => 1, 'external_id' => 'BC001', 'callnumber' => 'Z665', 'holding_library_id' => 'MAIN', 'location' => 'FL2'],
                        ['item_id' => 2, 'external_id' => 'BC002', 'callnumber' => 'Z665', 'holding_library_id' => 'MAIN', 'location' => 'FL2', 'checked_out_date' => '2026-12-30'],
                    ],
                    'error' => null,
                ];
            }
        };

        $t0 = 1_700_000_000;
        $first = $ils->getAvailability($pdo->biblios[5], false, $t0);
        $this->assertFalse($first['cached']);
        $this->assertSame('https://koha.univ.ac.th/api/v1/biblios/KOHA-5/items', $ils->lastUrl);
        $this->assertSame('available', $first['status']);
        $this->assertSame(1, $first['available_copies']);
        $this->assertSame(2, $first['total_copies']);
        $this->assertSame(1, $ils->liveFetchCount);

        // Verify base_url already ending with /api/v1 does not duplicate /api/v1
        $ilsWithPrefix = new class($pdo) extends IlsAvailabilityService {
            public string $lastUrl = '';

            public function __construct(\PDO $pdo)
            {
                parent::__construct($pdo, [
                    'adapter' => 'koha',
                    'base_url' => 'https://koha.univ.ac.th/api/v1',
                    'cache_ttl_seconds' => 120,
                ]);
            }

            protected function httpGetJson(string $url, ?string $bearerToken = null): array
            {
                $this->lastUrl = $url;
                return ['ok' => true, 'status_code' => 200, 'data' => [], 'error' => null];
            }
        };
        $ilsWithPrefix->getAvailability($pdo->biblios[5], true, $t0);
        $this->assertSame('https://koha.univ.ac.th/api/v1/biblios/KOHA-5/items', $ilsWithPrefix->lastUrl);

        // Re-prime cache with $ils for TTL verification
        $ils->getAvailability($pdo->biblios[5], true, $t0);
        $this->assertSame(2, $ils->liveFetchCount);

        // Within 120s TTL -> cache hit, no extra Koha call
        $second = $ils->getAvailability($pdo->biblios[5], false, $t0 + 60);
        $this->assertTrue($second['cached']);
        $this->assertSame(1, $second['available_copies']);
        $this->assertSame(2, $ils->liveFetchCount);

        // After 120s TTL -> cache expired, fetches live again
        $third = $ils->getAvailability($pdo->biblios[5], false, $t0 + 125);
        $this->assertFalse($third['cached']);
        $this->assertSame(3, $ils->liveFetchCount);
    }

    public function testBookControllerReturnsFullBookSimilarBooksAndAvailability(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['title' => 'AI in Libraries', 'subjects' => '["Library Science","AI"]']);
        $pdo->seedBiblio(2, ['title' => 'Digital Archives', 'subjects' => '["Library Science"]']);

        $biblioRepo = new BiblioRepository($pdo);
        $ils = new IlsAvailabilityService($pdo, ['adapter' => 'disabled']);
        $controller = new BookController($biblioRepo, $ils);

        $showRes = $controller->show(['params' => ['id' => '1']]);
        $this->assertSame(200, $showRes->getStatusCode());
        $this->assertSame('AI in Libraries', $showRes->getPayload()['data']['book']['title']);
        $this->assertCount(1, $showRes->getPayload()['data']['similar_books']);

        $notFoundRes = $controller->show(['params' => ['id' => '999']]);
        $this->assertSame(404, $notFoundRes->getStatusCode());

        $availRes = $controller->availability(['params' => ['id' => '1'], 'query' => []]);
        $this->assertSame(200, $availRes->getStatusCode());
        $this->assertSame('disabled', $availRes->getPayload()['data']['adapter']);
    }

    public function testStrictRagChatSseProxyAndGroundedFallback(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(7, ['title' => 'Thai Natural Language Processing', 'call_number' => 'QA76.9.N38']);
        $biblioRepo = new BiblioRepository($pdo);

        // Case 1: Python AI streams SSE chunks
        $aiStreamOk = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'key', 3, 60);
            }

            public function streamRagChat(array $payload, callable $onChunk, ?int $timeoutSeconds = null): array
            {
                $onChunk("event: books\ndata: {\"books\":[{\"biblio_id\":7}]}\n\n");
                $onChunk("event: token\ndata: {\"delta\":\"แนะนำหนังสือ [biblio_id:7]\"}\n\n");
                $onChunk("event: done\ndata: {\"cited_biblio_ids\":[7]}\n\n");
                return ['ok' => true, 'status_code' => 200, 'error' => null];
            }
        };

        $controller = new SearchController($biblioRepo, $aiStreamOk);
        $res = $controller->chat(['body' => ['message' => 'หนังสือ Thai NLP'], 'ip' => '127.0.0.1']);
        $this->assertTrue($res->isStream());
        $this->assertSame('text/event-stream; charset=utf-8', $res->getHeaders()['Content-Type']);

        ob_start();
        $res->send();
        $output = (string) ob_get_clean();
        $this->assertStringContainsString('event: books', $output);
        $this->assertStringContainsString('[biblio_id:7]', $output);
        $this->assertCount(1, $pdo->searchLogs);
        $this->assertSame('rag_chat', $pdo->searchLogs[1]['search_mode']);

        // Case 2: Python AI unreachable -> grounded MySQL fallback SSE
        $aiDown = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'key', 3, 60);
            }

            public function streamRagChat(array $payload, callable $onChunk, ?int $timeoutSeconds = null): array
            {
                return ['ok' => false, 'status_code' => 0, 'error' => 'Connection refused'];
            }
        };

        $fbController = new SearchController($biblioRepo, $aiDown);
        $fbRes = $fbController->chat(['body' => ['message' => 'Thai'], 'ip' => '127.0.0.1']);
        ob_start();
        $fbRes->send();
        $fbOutput = (string) ob_get_clean();
        $this->assertStringContainsString('event: books', $fbOutput);
        $this->assertStringContainsString('Thai Natural Language Processing', $fbOutput);
        $this->assertStringContainsString('event: done', $fbOutput);
    }
}
