<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AdminController;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\LdapAuthService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class MarcUploadValidatorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '{*,.[!.]*}', GLOB_BRACE) ?: [];
            foreach ($files as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->tempDir);
        }
    }

    public function testValidBinaryMarcHeaderPassesAndInvalidFilesAreRejected(): void
    {
        $pdo = new InMemoryOpacPdo();
        $controller = new AdminController(
            new BiblioRepository($pdo),
            new UserRepository($pdo),
            new AiClientService('http://127.0.0.1:8001', 'key'),
            new LdapAuthService(),
            $pdo,
            $this->tempDir,
            10
        );

        // Build a minimal valid ISO 2709 MARC 21 binary record
        $marcBytes = $this->buildMinimalValidMarcRecord('000012345', 'AI Library Systems');
        $validPath = $this->tempDir . DIRECTORY_SEPARATOR . 'valid.mrc';
        file_put_contents($validPath, $marcBytes);

        $validResult = $controller->validateUploadedMarcFile([
            'name' => 'catalog_2026.mrc',
            'tmp_name' => $validPath,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($marcBytes),
        ]);
        $this->assertTrue($validResult['valid'], (string) ($validResult['error'] ?? ''));
        $this->assertSame('catalog_2026.mrc', $validResult['original_name']);

        // Reject wrong extension
        $wrongExt = $controller->validateUploadedMarcFile([
            'name' => 'shell.php',
            'tmp_name' => $validPath,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($marcBytes),
        ]);
        $this->assertFalse($wrongExt['valid']);

        // Reject PHP script disguised with .mrc extension
        $phpDisguised = $this->tempDir . DIRECTORY_SEPARATOR . 'evil.mrc';
        file_put_contents($phpDisguised, '<?php system($_GET["c"]); ?> padding-to-exceed-24-bytes');
        $evilResult = $controller->validateUploadedMarcFile([
            'name' => 'evil.mrc',
            'tmp_name' => $phpDisguised,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($phpDisguised),
        ]);
        $this->assertFalse($evilResult['valid']);

        // Reject plain text with non-numeric leader
        $textFile = $this->tempDir . DIRECTORY_SEPARATOR . 'plain.mrc';
        file_put_contents($textFile, 'NOT_A_MARC_HEADER_AT_ALL_1234567890');
        $textResult = $controller->validateUploadedMarcFile([
            'name' => 'plain.mrc',
            'tmp_name' => $textFile,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($textFile),
        ]);
        $this->assertFalse($textResult['valid']);
    }

    public function testAdminUploadCreatesJobStoresInNonExecutableDirAndTriggersAiService(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $admin = $userRepo->upsertFromLdap([
            'ldap_uid' => 'admin01',
            'username' => 'admin01',
            'full_name' => 'Library Admin',
            'email' => 'admin@univ.ac.th',
            'faculty' => 'Library',
            'department' => null,
            'user_type' => 'staff',
            'role' => 'admin',
        ]);

        $triggered = [];
        $aiClient = new class($triggered) extends AiClientService {
            /** @var array<int, array<string, mixed>> */
            public array $calls = [];

            public function __construct(array &$unused)
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 3);
            }

            public function triggerMarcImport(int $jobId, string $storedPath, string $filename, bool $runAsync = true): array
            {
                $this->calls[] = ['job_id' => $jobId, 'stored_path' => $storedPath, 'filename' => $filename];
                return [
                    'ok' => true,
                    'status_code' => 202,
                    'data' => ['queued' => true, 'job_id' => $jobId],
                    'error' => null,
                ];
            }
        };

        $storageDir = $this->tempDir . DIRECTORY_SEPARATOR . 'storage_marc';
        $controller = new AdminController(
            new BiblioRepository($pdo),
            $userRepo,
            $aiClient,
            new LdapAuthService(),
            $pdo,
            $storageDir,
            10
        );

        // Non-admin must be rejected with 403
        $forbiddenRes = $controller->uploadMarc([
            'user' => ['id' => 99, 'role' => 'member'],
            'files' => [],
        ]);
        $this->assertSame(403, $forbiddenRes->getStatusCode());

        // Valid admin upload
        $tmpUpload = $this->tempDir . DIRECTORY_SEPARATOR . 'upload_tmp.mrc';
        file_put_contents($tmpUpload, $this->buildMinimalValidMarcRecord('CTRL-001', 'Thai Library AI'));

        $res = $controller->uploadMarc([
            'user' => $admin,
            'files' => [
                'file' => [
                    'name' => 'new_books.mrc',
                    'tmp_name' => $tmpUpload,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize($tmpUpload),
                ],
            ],
        ]);

        $this->assertSame(202, $res->getStatusCode());
        $payload = $res->getPayload();
        $this->assertTrue($payload['success']);
        $this->assertSame('new_books.mrc', $payload['data']['job']['filename']);
        $this->assertTrue($payload['data']['ai_dispatch']['accepted']);
        $this->assertCount(1, $aiClient->calls);
        $this->assertFileExists($storageDir . DIRECTORY_SEPARATOR . '.htaccess');
        $this->assertFileExists($aiClient->calls[0]['stored_path']);

        // Clean up nested storage dir
        foreach (glob($storageDir . DIRECTORY_SEPARATOR . '{*,.[!.]*}', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($storageDir);
    }

    private function buildMinimalValidMarcRecord(string $controlNumber, string $title): string
    {
        $ft = "\x1E"; // Field terminator
        $rt = "\x1D"; // Record terminator
        $us = "\x1F"; // Subfield delimiter

        $field001 = $controlNumber . $ft;
        $field245 = '10' . $us . 'a' . $title . $ft;

        $directory = sprintf('001%04d%05d', strlen($field001), 0)
            . sprintf('245%04d%05d', strlen($field245), strlen($field001))
            . $ft;

        $baseAddress = 24 + strlen($directory);
        $data = $field001 . $field245 . $rt;
        $recordLength = $baseAddress + strlen($data);

        $leader = sprintf('%05dnam a22%05d a 4500', $recordLength, $baseAddress);
        return $leader . $directory . $data;
    }
}
