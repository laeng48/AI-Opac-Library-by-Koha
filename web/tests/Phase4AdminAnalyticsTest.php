<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AdminController;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\LdapAuthService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase4AdminAnalyticsTest extends TestCase
{
    public function testAdminAnalyticsOverviewPerformanceFacultyZeroResultsCsvAndUsers(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $biblioRepo = new BiblioRepository($pdo);
        $analyticsRepo = new AnalyticsRepository($pdo);

        $admin = $userRepo->upsertFromLdap([
            'ldap_uid' => 'admin1',
            'username' => 'admin1',
            'full_name' => 'Head Librarian',
            'email' => 'admin@univ.ac.th',
            'faculty' => 'Library',
            'department' => 'Admin',
            'user_type' => 'staff',
            'role' => 'admin',
        ]);
        $member = $userRepo->upsertFromLdap([
            'ldap_uid' => 'student1',
            'username' => 'student1',
            'full_name' => 'Somying Student',
            'email' => 'somying@univ.ac.th',
            'faculty' => 'Engineering',
            'department' => 'CPE',
            'user_type' => 'student',
            'role' => 'member',
        ]);

        $pdo->seedBiblio(1, ['title' => 'AI Library Discovery']);
        $biblioRepo->logSearch([
            'user_id' => (int) $member['id'],
            'session_hash' => hash('sha256', 's1'),
            'query_text' => 'Quantum Computing 2099',
            'normalized_query' => 'Quantum Computing 2099',
            'search_mode' => 'hybrid',
            'result_count' => 0,
            'response_time_ms' => 45,
        ]);
        // Seed a formula-injection zero-result query to verify CSV sanitization
        $biblioRepo->logSearch([
            'user_id' => (int) $member['id'],
            'session_hash' => hash('sha256', 's1'),
            'query_text' => '=CMD|calc!A0',
            'normalized_query' => '=CMD|calc!A0',
            'search_mode' => 'hybrid',
            'result_count' => 0,
            'response_time_ms' => 30,
        ]);

        $pdo->trainingRuns[1] = [
            'id' => 1,
            'model_version' => 'v20261221_01',
            'trigger_type' => 'manual',
            'triggered_by' => (int) $admin['id'],
            'training_samples_count' => 120,
            'metrics_json' => '{"ndcg_at_5":0.84,"mrr":0.79,"ctr_at_5":0.42}',
            'status' => 'completed',
            'artifact_path' => 'data/models/reranker_v20261221_01.json',
            'started_at' => gmdate('Y-m-d H:i:s'),
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ];

        $aiStub = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 3);
            }

            public function checkHealth(): array
            {
                return [
                    'ok' => true,
                    'status_code' => 200,
                    'data' => ['status' => 'ok', 'qdrant_books_count' => 1500],
                    'error' => null,
                ];
            }

            public function triggerRetrain(array $payload): array
            {
                return [
                    'ok' => true,
                    'status_code' => 200,
                    'data' => ['status' => 'completed', 'model_version' => 'v20261221_02', 'ndcg_at_5' => 0.87],
                    'error' => null,
                ];
            }
        };

        $controller = new AdminController(
            $biblioRepo,
            $userRepo,
            $aiStub,
            new LdapAuthService(),
            $pdo,
            null,
            null,
            $analyticsRepo
        );

        // 1. Non-admin rejected with 403
        $this->assertSame(403, $controller->analyticsOverview(['user' => $member])->getStatusCode());

        // 2. Overview + System Health
        $overviewRes = $controller->analyticsOverview(['user' => $admin]);
        $this->assertSame(200, $overviewRes->getStatusCode());
        $ovData = $overviewRes->getPayload()['data'];
        $this->assertSame(1, $ovData['overview']['total_biblios']);
        $this->assertSame(2, $ovData['overview']['total_users']);
        $this->assertSame(2, $ovData['overview']['zero_result_count_30d']);
        $this->assertSame(1500, $ovData['system_health']['ai_service']['qdrant_vectors']);

        // 3. AI Performance series
        $perfRes = $controller->analyticsAiPerformance(['user' => $admin, 'query' => ['days' => '90']]);
        $this->assertSame(200, $perfRes->getStatusCode());
        $this->assertCount(1, $perfRes->getPayload()['data']['training_runs']);
        $this->assertSame(0.84, (float) $perfRes->getPayload()['data']['training_runs'][0]['metrics']['ndcg_at_5']);

        // 4. Zero-results DataTables JSON + CSV export with UTF-8 BOM & formula neutralization
        $zrJson = $controller->analyticsZeroResults(['user' => $admin, 'query' => ['draw' => '2', 'start' => '0', 'length' => '10']]);
        $this->assertSame(200, $zrJson->getStatusCode());
        $this->assertSame(2, $zrJson->getPayload()['data']['recordsTotal']);

        $zrCsv = $controller->analyticsZeroResults(['user' => $admin, 'query' => ['export' => 'csv']]);
        $this->assertSame(200, $zrCsv->getStatusCode());
        $this->assertSame('text/csv; charset=utf-8', $zrCsv->getHeaders()['Content-Type']);
        $rawCsv = (string) $zrCsv->getRawBody();
        $this->assertTrue(str_starts_with($rawCsv, "\xEF\xBB\xBF"));
        $this->assertStringContainsString("'=CMD|calc!A0", $rawCsv);

        // 5. Faculty Trends
        $facRes = $controller->analyticsFacultyTrends(['user' => $admin, 'query' => ['days' => '30']]);
        $this->assertSame(200, $facRes->getStatusCode());
        $this->assertSame('Engineering', $facRes->getPayload()['data']['by_faculty'][0]['faculty']);

        // 6. Manual AI Retrain
        $retrainRes = $controller->triggerAiRetrain(['user' => $admin]);
        $this->assertSame(200, $retrainRes->getStatusCode());
        $this->assertTrue($retrainRes->getPayload()['data']['triggered']);

        // 7. Users list & update (with self-demotion / self-deactivation guard)
        $usersRes = $controller->listUsers(['user' => $admin, 'query' => ['draw' => '1', 'start' => '0', 'length' => '10']]);
        $this->assertSame(200, $usersRes->getStatusCode());
        $this->assertSame(2, $usersRes->getPayload()['data']['recordsTotal']);

        $selfDemote = $controller->updateUser([
            'user' => $admin,
            'body' => ['user_id' => (int) $admin['id'], 'role' => 'member'],
        ]);
        $this->assertSame(422, $selfDemote->getStatusCode());
        $this->assertSame('SELF_MODIFICATION_BLOCKED', $selfDemote->getPayload()['error']['code']);

        $promoteMember = $controller->updateUser([
            'user' => $admin,
            'body' => ['user_id' => (int) $member['id'], 'role' => 'admin', 'is_active' => true],
        ]);
        $this->assertSame(200, $promoteMember->getStatusCode());
        $this->assertSame('admin', $promoteMember->getPayload()['data']['user']['role']);
    }
}
