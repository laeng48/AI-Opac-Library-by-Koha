<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\SystemUpdateController;
use App\Services\MigrationService;
use App\Services\SystemUpdateService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase8SystemUpdaterTest extends TestCase
{
    public function testMigrationSqlSplitterRespectsQuotesAndComments(): void
    {
        $pdo = new InMemoryOpacPdo();
        $service = new MigrationService($pdo, __DIR__);

        $sql = <<<'SQL'
-- Leading comment
CREATE TABLE demo_a (id INT PRIMARY KEY, note VARCHAR(50));
/* Block comment ; ignored */
INSERT INTO demo_a (id, note) VALUES (1, 'hello;world');
# Hash comment
CREATE TABLE demo_b (id INT PRIMARY KEY);
SQL;
        $stmts = $service->splitSqlStatements($sql);
        $this->assertCount(3, $stmts);
        $this->assertStringContainsString('CREATE TABLE demo_a', $stmts[0]);
        $this->assertStringContainsString("'hello;world'", $stmts[1]);
        $this->assertStringContainsString('CREATE TABLE demo_b', $stmts[2]);
    }

    public function testSystemUpdateServiceGuardsDownloadUrlsProtectedPathsMaintenanceAndRbac(): void
    {
        $pdo = new InMemoryOpacPdo();
        $tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'opac_upd_test_' . bin2hex(random_bytes(4));
        mkdir($tmpRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations', 0775, true);
        mkdir($tmpRoot . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'ratelimit', 0775, true);
        file_put_contents($tmpRoot . DIRECTORY_SEPARATOR . 'version.json', json_encode([
            'version' => '1.1.0',
            'released_at' => '2026-12-25',
            'github_repo' => 'laeng48/AI-Opac-Library-by-Koha',
        ]));

        $mockHttp = static function (string $url): array {
            return [
                'ok' => true,
                'status_code' => 200,
                'body' => (string) json_encode([
                    'tag_name' => 'v1.2.0',
                    'name' => 'Release v1.2.0',
                    'body' => '- Added awesome feature',
                    'published_at' => '2026-12-26T00:00:00Z',
                    'html_url' => 'https://github.com/laeng48/AI-Opac-Library-by-Koha/releases/tag/v1.2.0',
                    'zipball_url' => 'https://api.github.com/repos/laeng48/AI-Opac-Library-by-Koha/zipball/v1.2.0',
                ]),
                'error' => null,
            ];
        };

        $migService = new MigrationService($pdo, $tmpRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        $updService = new SystemUpdateService($pdo, $migService, $tmpRoot, $mockHttp);

        // Local version.json parsing
        $ver = $updService->getCurrentVersionInfo();
        $this->assertSame('1.1.0', $ver['version']);
        $this->assertSame('laeng48/AI-Opac-Library-by-Koha', $ver['github_repo']);

        // URL whitelist (SSRF guard)
        $this->assertTrue($updService->isAllowedDownloadUrl('https://api.github.com/repos/laeng48/AI-Opac-Library-by-Koha/zipball/v1.2.0'));
        $this->assertFalse($updService->isAllowedDownloadUrl('http://api.github.com/repos/laeng48/AI-Opac-Library-by-Koha/zipball/v1.2.0'));
        $this->assertFalse($updService->isAllowedDownloadUrl('https://evil.example.com/release.zip'));
        $this->assertFalse($updService->isAllowedDownloadUrl('http://169.254.169.254/latest/meta-data/'));

        // Protected paths must never be overwritten during ZIP updates
        $this->assertTrue($updService->isProtectedRelativePath('.env'));
        $this->assertTrue($updService->isProtectedRelativePath('web/storage/uploads/marc/test.mrc'));
        $this->assertTrue($updService->isProtectedRelativePath('data/faiss/books.index'));
        $this->assertTrue($updService->isProtectedRelativePath('ai-service/data/models/x'));
        $this->assertFalse($updService->isProtectedRelativePath('web/views/public/home.php'));

        // Maintenance mode toggle
        $this->assertFalse($updService->isMaintenanceMode());
        $updService->enableMaintenanceMode('1.2.0');
        $this->assertTrue($updService->isMaintenanceMode());
        $updService->disableMaintenanceMode();
        $this->assertFalse($updService->isMaintenanceMode());

        // Controller RBAC + confirmation enforcement
        $controller = new SystemUpdateController($updService, $migService);
        $memberReq = ['user' => ['id' => 2, 'role' => 'member']];
        $adminReq = ['user' => ['id' => 1, 'role' => 'admin']];

        $this->assertSame(403, $controller->status($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->apply($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->runMigrations($memberReq)->getStatusCode());
        $this->assertSame(403, $controller->rollback($memberReq)->getStatusCode());
        $this->assertSame(422, $controller->apply(array_merge($adminReq, ['body' => []]))->getStatusCode());
        $this->assertSame(422, $controller->rollback(array_merge($adminReq, ['body' => []]))->getStatusCode());

        // Optional SQLite integration check when pdo_sqlite is loaded
        if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $sqlite = new PDO('sqlite::memory:');
            $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $sqMig = new MigrationService($sqlite, $tmpRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
            $sqUpd = new SystemUpdateService($sqlite, $sqMig, $tmpRoot, $mockHttp);
            $status = $sqUpd->checkForUpdates(true);
            $this->assertSame('1.2.0', $status['latest_version']);
            $this->assertTrue($status['update_available']);
        }
    }
}
