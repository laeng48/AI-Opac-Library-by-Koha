<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\EngagementController;
use App\Repositories\BiblioRepository;
use App\Repositories\EngagementRepository;
use App\Services\IlsAvailabilityService;
use App\Services\KohaItemImageService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class KohaItemShelfMapTest extends TestCase
{
    public function testResolvesKohaItemImageCachesItAndRejectsUnsafeUris(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'opac_shelfmap_test_' . bin2hex(random_bytes(4));
        $fakePng = str_repeat("\x89PNG\r\n\x1a\n", 45); // > 250 bytes

        $service = new class(['opac_base_url' => 'https://opac.example.edu', 'cache_dir' => $tmpDir], $fakePng) extends KohaItemImageService {
            public int $fetchCount = 0;

            public function __construct(array $config, private readonly string $fakeBytes)
            {
                parent::__construct($config);
            }

            protected function fetchImage(string $url, bool $verifySsl): array
            {
                $this->fetchCount++;
                if (str_contains($url, 'itemnumber=607544')) {
                    return ['ok' => true, 'bytes' => $this->fakeBytes, 'content_type' => 'image/png'];
                }
                if (str_contains($url, '/map/13014.gif')) {
                    return ['ok' => true, 'bytes' => $this->fakeBytes, 'content_type' => 'image/gif'];
                }
                return ['ok' => false, 'bytes' => '', 'content_type' => ''];
            }
        };

        // 0. Default constructor (deriving OPAC URL from BookCoverService::deriveOpacBaseUrl) must not fail
        $defaultInstance = new KohaItemImageService();
        $this->assertFalse($defaultInstance->getItemImage(0)['found']);

        // 1. SSRF / unsafe URI rejection
        $this->assertNull($service->sanitizeItemImageUri('javascript:alert(1)'));
        $this->assertNull($service->sanitizeItemImageUri('http://127.0.0.1/map.png'));
        $this->assertNull($service->sanitizeItemImageUri('https://example.com/not-an-image.html'));
        $this->assertSame('https://cdn.example.edu/maps/floor2.png', $service->sanitizeItemImageUri('https://cdn.example.edu/maps/floor2.png'));

        // 2. Live fetch + disk cache hit on second call
        $first = $service->getItemImage(607544);
        $this->assertTrue($first['found']);
        $this->assertSame('koha_item', $first['source']);
        $this->assertFalse($first['cached']);
        $this->assertSame(1, $service->fetchCount);

        $second = $service->getItemImage(607544);
        $this->assertTrue($second['found']);
        $this->assertTrue($second['cached']);
        $this->assertSame(1, $service->fetchCount);

        // 3. Item without image caches negative result
        $missing = $service->getItemImage(999999);
        $this->assertFalse($missing['found']);

        // 4. EngagementController exposes koha_item_maps and proxies raw image bytes
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(55, [
            'title' => 'Personal Finance 101',
            'ils_biblio_id' => '174417',
            'call_number' => 'HG179 M556 2567',
        ]);

        $ilsStub = new class($pdo) extends IlsAvailabilityService {
            public function getAvailability(array $biblio, bool $forceRefresh = false, ?int $now = null): array
            {
                return [
                    'adapter' => 'koha',
                    'status' => 'available',
                    'available_copies' => 1,
                    'total_copies' => 1,
                    'items' => [
                        [
                            'item_id' => 607544,
                            'barcode' => '1000547584',
                            'call_number' => 'HG179 M556 2567',
                            'library' => '10000',
                            'library_name' => 'ODI General Collection',
                            'location' => '10014',
                            'uri' => '',
                            'status' => 'available',
                        ],
                    ],
                ];
            }
        };

        $controller = new EngagementController(
            new BiblioRepository($pdo),
            new EngagementRepository($pdo),
            $ilsStub,
            $service
        );

        $mapRes = $controller->bookShelfMap(['params' => ['id' => '55'], 'query' => []]);
        $this->assertSame(200, $mapRes->getStatusCode());
        $maps = $mapRes->getPayload()['data']['koha_item_maps'];
        $this->assertCount(1, $maps);
        $this->assertSame('/api/v1/items/607544/image', $maps[0]['image_url']);
        $this->assertSame('ODI General Collection', $maps[0]['library_name']);

        // 5. Location map (/map/13014.gif) proxy endpoint works and caches
        $locRes = $controller->locationMapImage(['params' => ['location' => '13014'], 'query' => []]);
        $this->assertSame(200, $locRes->getStatusCode());
        $this->assertSame('image/gif', $locRes->getHeaders()['Content-Type'] ?? '');
        $this->assertSame($fakePng, (string) $locRes->getRawBody());

        $imgRes = $controller->itemImage(['params' => ['item_id' => '607544'], 'query' => []]);
        $this->assertSame(200, $imgRes->getStatusCode());
        $this->assertSame('image/png', $imgRes->getHeaders()['Content-Type'] ?? '');
        $this->assertSame($fakePng, (string) $imgRes->getRawBody());

        // Cleanup temp dir
        foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
}
