<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\KohaSyncController;
use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Repositories\BiblioRepository;
use App\Repositories\KohaSyncRepository;
use App\Services\KohaSyncService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\InMemoryOpacPdo;

final class Phase6KohaSyncTest extends TestCase
{
    public function testOaiPmhSsrfUrlValidationBlocksDangerousTargetsAndAllowsValidHttp(): void
    {
        $pdo = new InMemoryOpacPdo();
        $service = new KohaSyncService(new KohaSyncRepository($pdo));

        $blockedUrls = [
            'file:///etc/passwd',
            'ftp://koha.univ.ac.th/oai',
            'gopher://127.0.0.1:6379/_INFO',
            'http://169.254.169.254/latest/meta-data/',
            'http://169.254.170.2/v2/credentials',
            'http://metadata.google.internal/computeMetadata/v1/',
            'http://100.100.100.200/latest/meta-data/',
            'http://[fd00:ec2::254]/latest/meta-data/',
            'http://[::ffff:169.254.169.254]/latest/meta-data/',
            'http://[fe80::1]/oai',
            'http://0.0.0.0/oai',
            'http://2852039166/latest/meta-data/',
            'http://0xa9fea9fe/latest/meta-data/',
        ];

        foreach ($blockedUrls as $url) {
            $res = $service->validateOaiPmhUrl($url);
            $this->assertFalse($res['valid'], 'Expected SSRF/invalid URL to be blocked: ' . $url);
        }

        $valid = $service->validateOaiPmhUrl('https://koha.library.ac.th/cgi-bin/koha/oai.pl');
        $this->assertTrue($valid['valid']);
        $this->assertNull($valid['error']);
    }

    public function testOaiPmhXmlParserRejectsXxeDoctypeAndEntityPayloads(): void
    {
        $pdo = new InMemoryOpacPdo();
        $service = new KohaSyncService(new KohaSyncRepository($pdo));

        $xxePayload = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE foo [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>
<OAI-PMH><ListRecords><record><header><identifier>oai:koha:1</identifier></header></record></ListRecords></OAI-PMH>
XML;

        $threw = false;
        try {
            $service->parseOaiPmhResponse($xxePayload);
        } catch (RuntimeException $e) {
            $threw = true;
            $this->assertStringContainsString('DOCTYPE/ENTITY', $e->getMessage());
        }
        $this->assertTrue($threw, 'Expected XXE XML payload to throw RuntimeException');
    }

    public function testKohaRestIncrementalSyncInsertsUpdatesSuppressesAndRespectsDryRun(): void
    {
        $pdo = new InMemoryOpacPdo();
        // Existing biblio #10 (will be updated) and #20 (will be suppressed)
        $pdo->seedBiblio(10, ['ils_biblio_id' => '100', 'control_number' => 'KOHA-100', 'title' => 'Old Title', 'is_active' => 1]);
        $pdo->seedBiblio(20, ['ils_biblio_id' => '200', 'control_number' => 'KOHA-200', 'title' => 'To Be Deleted', 'is_active' => 1]);

        $repo = new KohaSyncRepository($pdo);
        $mockFetcher = static function (string $method, string $url): array {
            $payload = [
                [
                    'biblio_id' => 100,
                    'title' => 'Updated AI Textbook',
                    'author' => 'Dr. Somchai',
                    'publication_year' => '2025',
                    'isbn' => '9786161234567',
                    'opac_suppressed' => false,
                ],
                [
                    'biblio_id' => 200,
                    'title' => 'To Be Deleted',
                    'opac_suppressed' => true,
                ],
                [
                    'biblio_id' => 300,
                    'title' => 'Brand New Koha Book',
                    'author' => 'Suda Librarian',
                    'publication_year' => '2026',
                    'item_type' => 'EBOOK',
                    'opac_suppressed' => false,
                ],
            ];
            return ['ok' => true, 'status_code' => 200, 'body' => (string) json_encode($payload), 'error' => null];
        };

        $service = new KohaSyncService($repo, null, ['base_url' => 'https://koha.univ.ac.th'], $mockFetcher);

        // 1. Dry run must NOT modify biblios table
        $dryRes = $service->runSync(['mode' => 'koha_rest', 'dry_run' => true]);
        $this->assertTrue($dryRes['ok']);
        $this->assertSame(3, $dryRes['run']['fetched_count']);
        $this->assertSame(1, $dryRes['run']['suppressed_count']);
        $this->assertTrue((bool) ($dryRes['run']['summary']['dry_run'] ?? false));
        $this->assertSame('Old Title', $pdo->biblios[10]['title']);
        $this->assertSame(1, $pdo->biblios[20]['is_active']);
        $this->assertCount(2, $pdo->biblios);

        // 2. Real run: 1 updated (#100), 1 suppressed (#200), 1 inserted (#300)
        $liveRes = $service->runSync(['mode' => 'koha_rest', 'dry_run' => false]);
        $this->assertTrue($liveRes['ok']);
        $this->assertSame('completed', $liveRes['run']['status']);
        $this->assertSame(3, $liveRes['run']['fetched_count']);
        $this->assertSame(1, $liveRes['run']['inserted_count']);
        $this->assertSame(1, $liveRes['run']['updated_count']);
        $this->assertSame(1, $liveRes['run']['suppressed_count']);
        $this->assertSame(0, $liveRes['run']['failed_count']);

        $this->assertSame('Updated AI Textbook', $pdo->biblios[10]['title']);
        $this->assertSame(0, $pdo->biblios[20]['is_active']);
        $this->assertCount(3, $pdo->biblios);
    }

    public function testKohaRestFallsBackToItemsAndSingleBiblioWhenBibliosListReturns404(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(30, ['ils_biblio_id' => '999', 'control_number' => 'KOHA-999', 'title' => 'Deleted On Koha', 'is_active' => 1]);

        $repo = new KohaSyncRepository($pdo);
        $mockFetcher = static function (string $method, string $url): array {
            if (str_contains($url, '/api/v1/biblios?')) {
                return ['ok' => false, 'status_code' => 404, 'body' => 'Page not found', 'error' => 'HTTP 404'];
            }
            if (str_contains($url, '/api/v1/items?')) {
                // Duplicate biblio_id 501 should be deduplicated
                return ['ok' => true, 'status_code' => 200, 'body' => (string) json_encode([
                    ['item_id' => 10, 'biblio_id' => 501],
                    ['item_id' => 11, 'biblio_id' => 501],
                    ['item_id' => 12, 'biblio_id' => 999],
                ]), 'error' => null];
            }
            if (str_contains($url, '/api/v1/biblios/501')) {
                return ['ok' => true, 'status_code' => 200, 'body' => (string) json_encode([
                    'fields' => [
                        ['001' => 'vtls000501'],
                        ['245' => ['ind1' => '1', 'ind2' => '0', 'subfields' => [['a' => 'Fallback Sync Book']]]],
                        ['100' => ['ind1' => '1', 'ind2' => ' ', 'subfields' => [['a' => 'Somying Author']]]],
                        ['999' => ['ind1' => ' ', 'ind2' => ' ', 'subfields' => [['c' => '501']]]],
                    ],
                ]), 'error' => null];
            }
            if (str_contains($url, '/api/v1/biblios/999')) {
                return ['ok' => false, 'status_code' => 404, 'body' => 'Not found', 'error' => 'HTTP 404'];
            }
            return ['ok' => false, 'status_code' => 500, 'body' => '', 'error' => 'Unexpected URL: ' . $url];
        };

        $service = new KohaSyncService($repo, null, ['base_url' => 'https://staff01.stou.ac.th/api/v1'], $mockFetcher);
        $res = $service->runSync(['mode' => 'koha_rest', 'dry_run' => false]);

        $this->assertTrue($res['ok']);
        $this->assertSame('completed', $res['run']['status']);
        $this->assertSame('items_then_biblio', $res['run']['summary']['rest_strategy'] ?? null);
        $this->assertSame(2, $res['run']['fetched_count']);
        $this->assertSame(1, $res['run']['inserted_count']);
        $this->assertSame(1, $res['run']['suppressed_count']);
        $this->assertSame(0, $res['run']['failed_count']);
        $this->assertSame(0, $pdo->biblios[30]['is_active']);
    }

    public function testOaiPmhMarcXmlSyncHandlesResumptionTokenAndDeletedHeader(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(55, ['ils_biblio_id' => '555', 'control_number' => 'KOHA-555', 'title' => 'Withdrawn Book', 'is_active' => 1]);

        $repo = new KohaSyncRepository($pdo);
        $repo->saveSettings([
            'sync_mode' => 'oai_pmh',
            'oai_pmh_url' => 'https://koha.univ.ac.th/cgi-bin/koha/oai.pl',
            'oai_metadata_prefix' => 'marcxml',
            'auto_suppress_deleted' => '1',
        ]);

        $callCount = 0;
        $oaiFetcher = static function (string $method, string $url) use (&$callCount): array {
            $callCount++;
            if ($callCount === 1) {
                $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/">
  <ListRecords>
    <record>
      <header>
        <identifier>oai:koha.univ.ac.th:777</identifier>
      </header>
      <metadata>
        <record xmlns="http://www.loc.gov/MARC21/slim">
          <controlfield tag="001">777</controlfield>
          <datafield tag="245" ind1="1" ind2="0">
            <subfield code="a">Quantum Computing Primer</subfield>
          </datafield>
          <datafield tag="100" ind1="1" ind2=" ">
            <subfield code="a">Alice Quantum</subfield>
          </datafield>
          <datafield tag="999" ind1=" " ind2=" ">
            <subfield code="c">777</subfield>
          </datafield>
        </record>
      </metadata>
    </record>
    <resumptionToken>PAGE2_TOKEN</resumptionToken>
  </ListRecords>
</OAI-PMH>
XML;
                return ['ok' => true, 'status_code' => 200, 'body' => $xml, 'error' => null];
            }

            $xmlPage2 = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/">
  <ListRecords>
    <record>
      <header status="deleted">
        <identifier>oai:koha.univ.ac.th:555</identifier>
      </header>
    </record>
  </ListRecords>
</OAI-PMH>
XML;
            return ['ok' => true, 'status_code' => 200, 'body' => $xmlPage2, 'error' => null];
        };

        $service = new KohaSyncService($repo, null, [], $oaiFetcher);
        $res = $service->runSync(['mode' => 'oai_pmh', 'dry_run' => false]);

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $callCount);
        $this->assertSame(2, $res['run']['fetched_count']);
        $this->assertSame(1, $res['run']['inserted_count']);
        $this->assertSame(1, $res['run']['suppressed_count']);
        $this->assertSame(0, $pdo->biblios[55]['is_active']);
    }

    public function testKohaSyncControllerEnforcesAdminRbacAndValidatesSettings(): void
    {
        $pdo = new InMemoryOpacPdo();
        $repo = new KohaSyncRepository($pdo);
        $service = new KohaSyncService($repo, null, ['base_url' => 'https://koha.univ.ac.th']);
        $controller = new KohaSyncController($repo, $service);

        $memberReq = ['user' => ['id' => 2, 'role' => 'member']];
        $adminReq = ['user' => ['id' => 1, 'role' => 'admin']];

        // Non-admin must receive 403 on all endpoints
        $this->assertSame(403, $controller->status($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->updateSettings($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->triggerRun($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->listRuns($memberReq)->getStatusCode());

        // Admin status works
        $statusRes = $controller->status($adminReq);
        $this->assertSame(200, $statusRes->getStatusCode());
        $this->assertTrue($statusRes->getPayload()['data']['koha_configured']);

        // Admin settings rejects SSRF OAI-PMH URL
        $badSettings = $controller->updateSettings(array_merge($adminReq, [
            'body' => [
                'sync_mode' => 'oai_pmh',
                'oai_pmh_url' => 'http://169.254.169.254/latest/meta-data/',
            ],
        ]));
        $this->assertSame(422, $badSettings->getStatusCode());

        // Admin settings accepts valid configuration
        $okSettings = $controller->updateSettings(array_merge($adminReq, [
            'body' => [
                'sync_enabled' => true,
                'sync_mode' => 'oai_pmh',
                'oai_pmh_url' => 'https://koha.univ.ac.th/cgi-bin/koha/oai.pl',
                'oai_metadata_prefix' => 'marcxml',
                'sync_interval_hours' => 6,
                'auto_suppress_deleted' => true,
            ],
        ]));
        $this->assertSame(200, $okSettings->getStatusCode());
        $saved = $okSettings->getPayload()['data']['settings'];
        $this->assertSame('1', $saved['sync_enabled']);
        $this->assertSame('oai_pmh', $saved['sync_mode']);
        $this->assertSame('6', $saved['sync_interval_hours']);

        // Reject out-of-range sync_interval_hours
        $badInterval = $controller->updateSettings(array_merge($adminReq, [
            'body' => ['sync_interval_hours' => 0],
        ]));
        $this->assertSame(422, $badInterval->getStatusCode());

        // Switching back to koha_rest with sync_enabled = false succeeds
        $resetSettings = $controller->updateSettings(array_merge($adminReq, [
            'body' => [
                'sync_enabled' => false,
                'sync_mode' => 'koha_rest',
                'oai_pmh_url' => '',
                'sync_interval_hours' => 24,
                'auto_suppress_deleted' => false,
            ],
        ]));
        $this->assertSame(200, $resetSettings->getStatusCode());
        $afterReset = $resetSettings->getPayload()['data']['settings'];
        $this->assertSame('0', $afterReset['sync_enabled']);
        $this->assertSame('koha_rest', $afterReset['sync_mode']);
        $this->assertSame('24', $afterReset['sync_interval_hours']);
        $this->assertSame('0', $afterReset['auto_suppress_deleted']);
    }

    public function testAdminKohaSyncPageRendersCacheBustedScriptsAndFeedbackContainer(): void
    {
        $pdo = new InMemoryOpacPdo();
        $csrf = new Csrf(str_repeat('a', 64));
        $pageController = new PageController($csrf, new BiblioRepository($pdo));

        $res = $pageController->adminKohaSync([
            'path' => '/admin/koha-sync',
            'user' => ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin', 'role' => 'admin'],
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $html = (string) $res->getRawBody();
        $this->assertStringContainsString('data-admin-page="koha-sync"', $html);
        $this->assertStringContainsString('id="kohaSyncSettingsForm"', $html);
        $this->assertStringContainsString('id="kohaSettingsFeedback"', $html);
        $this->assertTrue(preg_match('#/assets/js/api\.js\?v=\d+#', $html) === 1, 'Expected cache-busted api.js?v=...');
        $this->assertTrue(preg_match('#/assets/js/admin-dashboard\.js\?v=\d+#', $html) === 1, 'Expected cache-busted admin-dashboard.js?v=...');
        $this->assertTrue(preg_match('#/assets/css/app\.css\?v=\d+#', $html) === 1, 'Expected cache-busted app.css?v=...');
    }
}
