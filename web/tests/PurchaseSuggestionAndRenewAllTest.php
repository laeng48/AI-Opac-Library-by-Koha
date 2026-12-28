<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\HoldController;
use App\Controllers\Api\PurchaseSuggestionController;
use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Repositories\BiblioRepository;
use App\Repositories\PurchaseSuggestionRepository;
use App\Services\AiClientService;
use App\Services\KohaHoldService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class PurchaseSuggestionAndRenewAllTest extends TestCase
{
    public function testMemberCreateListIdorCancelAndAdminReviewWorkflow(): void
    {
        $pdo = $this->createSuggestionPdo();
        $repo = new PurchaseSuggestionRepository($pdo);
        $controller = new PurchaseSuggestionController($repo);

        $member1 = ['id' => 11, 'username' => 'student1', 'full_name' => 'Student One', 'role' => 'member'];
        $member2 = ['id' => 12, 'username' => 'student2', 'full_name' => 'Student Two', 'role' => 'member'];
        $admin = ['id' => 1, 'username' => 'admin', 'full_name' => 'Head Librarian', 'role' => 'admin'];

        // 1. Validation rejects empty title or bad year
        $badRes = $controller->createMemberSuggestion([
            'user' => $member1,
            'body' => ['title' => 'A', 'pub_year' => '99'],
        ]);
        $this->assertSame(422, $badRes->getStatusCode());

        // 2. Member 1 creates a valid suggestion
        $createRes = $controller->createMemberSuggestion([
            'user' => $member1,
            'body' => [
                'title' => 'Designing Data-Intensive Applications',
                'author' => 'Martin Kleppmann',
                'isbn' => '978-1449373320',
                'publisher' => "O'Reilly Media",
                'pub_year' => '2017',
                'item_type' => 'BOOK',
                'reason' => 'ใช้ประกอบการเรียนวิชา Distributed Systems',
            ],
        ]);
        $this->assertSame(201, $createRes->getStatusCode());
        $createdId = (int) $createRes->getPayload()['data']['id'];
        $this->assertTrue($createdId > 0);

        // 3. Member 1 lists their own suggestions
        $listRes = $controller->listMemberSuggestions(['user' => $member1]);
        $this->assertSame(200, $listRes->getStatusCode());
        $this->assertSame(1, $listRes->getPayload()['data']['total']);

        // 4. IDOR protection: Member 2 cannot cancel Member 1's suggestion
        $idorRes = $controller->cancelMemberSuggestion([
            'user' => $member2,
            'params' => ['id' => (string) $createdId],
        ]);
        $this->assertSame(403, $idorRes->getStatusCode());

        // 5. RBAC: Non-admin cannot view or update admin queue
        $nonAdminList = $controller->listAdminSuggestions(['user' => $member1, 'query' => []]);
        $this->assertSame(403, $nonAdminList->getStatusCode());
        $nonAdminPatch = $controller->updateAdminSuggestion([
            'user' => $member1,
            'params' => ['id' => (string) $createdId],
            'body' => ['status' => 'approved'],
        ]);
        $this->assertSame(403, $nonAdminPatch->getStatusCode());

        // 6. Admin reviews and approves suggestion with note
        $approveRes = $controller->updateAdminSuggestion([
            'user' => $admin,
            'params' => ['id' => (string) $createdId],
            'body' => ['status' => 'approved', 'admin_note' => 'อนุมัติจัดซื้อรอบไตรมาส 1'],
        ]);
        $this->assertSame(200, $approveRes->getStatusCode());
        $this->assertSame('approved', $approveRes->getPayload()['data']['suggestion']['status']);
        $this->assertSame('อนุมัติจัดซื้อรอบไตรมาส 1', $approveRes->getPayload()['data']['suggestion']['admin_note']);

        // 7. Member 1 can no longer cancel after admin approved (409)
        $cantCancel = $controller->cancelMemberSuggestion([
            'user' => $member1,
            'params' => ['id' => (string) $createdId],
        ]);
        $this->assertSame(409, $cantCancel->getStatusCode());

        // 8. Admin status counts reflect approved=1
        $adminList = $controller->listAdminSuggestions(['user' => $admin, 'query' => ['status' => 'approved']]);
        $this->assertSame(200, $adminList->getStatusCode());
        $this->assertSame(1, $adminList->getPayload()['data']['counts']['approved']);
        $this->assertSame(1, $adminList->getPayload()['data']['total']);
    }

    public function testBatchRenewAllHandlesMixedRenewableAndBlockedCheckouts(): void
    {
        $pdo = new InMemoryOpacPdo();
        $kohaStub = new class extends KohaHoldService {
            public function __construct()
            {
                parent::__construct([
                    'adapter' => 'koha',
                    'base_url' => 'https://koha.example.edu/api/v1',
                    'client_id' => 'cid',
                    'client_secret' => 'csec',
                ]);
            }

            protected function kohaRequest(string $method, string $url, ?array $jsonBody = null): array
            {
                if ($method === 'GET' && str_contains($url, '/patrons/500')) {
                    return ['ok' => true, 'status_code' => 200, 'data' => ['patron_id' => 500, 'cardnumber' => 'ST001', 'library_id' => 'MAIN'], 'error' => null];
                }
                if ($method === 'GET' && str_contains($url, '/checkouts')) {
                    return [
                        'ok' => true,
                        'status_code' => 200,
                        'data' => [
                            ['checkout_id' => 101, 'patron_id' => 500, 'item_id' => 1, 'due_date' => '2026-12-30T23:59:00+07:00'],
                            ['checkout_id' => 102, 'patron_id' => 500, 'item_id' => 2, 'due_date' => '2026-12-30T23:59:00+07:00'],
                        ],
                        'error' => null,
                    ];
                }
                if ($method === 'POST' && str_contains($url, '/checkouts/101/renewal')) {
                    return ['ok' => true, 'status_code' => 201, 'data' => ['checkout_id' => 101, 'due_date' => '2027-01-13T23:59:00+07:00'], 'error' => null];
                }
                if ($method === 'POST' && str_contains($url, '/checkouts/102/renewal')) {
                    return ['ok' => false, 'status_code' => 403, 'data' => null, 'error' => 'on_reserve'];
                }
                return ['ok' => false, 'status_code' => 404, 'data' => null, 'error' => 'Not found'];
            }
        };

        $holdController = new HoldController(
            $kohaStub,
            new BiblioRepository($pdo),
            new AiClientService('http://127.0.0.1:1', 'key', 1, 1)
        );

        $res = $holdController->renewAllMemberCheckouts([
            'user' => ['id' => 11, 'username' => 'st001', 'koha_patron_id' => 500, 'role' => 'member'],
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $data = $res->getPayload()['data'];
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, $data['renewed_count']);
        $this->assertSame(1, $data['failed_count']);
        $this->assertTrue($data['results'][0]['renewed']);
        $this->assertFalse($data['results'][1]['renewed']);
        $this->assertStringContainsString('จอง', (string) $data['results'][1]['error']);
    }

    public function testMemberAndAdminSuggestionPagesRenderProperly(): void
    {
        $pdo = new InMemoryOpacPdo();
        $controller = new PageController(new Csrf(str_repeat('c', 64)), new BiblioRepository($pdo));

        $memberRes = $controller->memberSuggestions([
            'user' => ['id' => 11, 'username' => 'st001', 'full_name' => 'Student', 'role' => 'member'],
            'query' => ['title' => 'Quantum Computing'],
            'cookies' => [],
        ]);
        $this->assertSame(200, $memberRes->getStatusCode());
        $this->assertStringContainsString('Quantum Computing', (string) $memberRes->getRawBody());
        $this->assertStringContainsString('opacSuggestionForm', (string) $memberRes->getRawBody());

        $adminRes = $controller->adminSuggestions([
            'user' => ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin', 'role' => 'admin'],
            'query' => [],
            'cookies' => [],
        ]);
        $this->assertSame(200, $adminRes->getStatusCode());
        $this->assertStringContainsString('opacAdminSugContainer', (string) $adminRes->getRawBody());
    }

    private function createSuggestionPdo(): PDO
    {
        return new class extends PDO {
            /** @var array<int, array<string, mixed>> */
            public array $rows = [];
            public int $seq = 0;

            public function __construct()
            {
            }

            public function lastInsertId(?string $name = null): string|false
            {
                return (string) $this->seq;
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $pdo = $this;
                return new class($pdo, $query) extends PDOStatement {
                    /** @var array<string, mixed> */
                    private array $bound = [];
                    /** @var list<array<string, mixed>> */
                    private array $result = [];
                    private int $affected = 0;

                    public function __construct(private readonly object $pdo, private readonly string $sql)
                    {
                    }

                    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
                    {
                        $this->bound[(string) $param] = $value;
                        return true;
                    }

                    public function execute(?array $params = null): bool
                    {
                        $p = array_merge($this->bound, $params ?? []);
                        $sql = $this->sql;
                        $this->result = [];
                        $this->affected = 0;

                        if (stripos($sql, 'INSERT INTO purchase_suggestions') !== false) {
                            $this->pdo->seq++;
                            $id = $this->pdo->seq;
                            $this->pdo->rows[$id] = [
                                'id' => $id,
                                'user_id' => (int) ($p[':user_id'] ?? 0),
                                'title' => (string) ($p[':title'] ?? ''),
                                'author' => $p[':author'] ?? null,
                                'isbn' => $p[':isbn'] ?? null,
                                'publisher' => $p[':publisher'] ?? null,
                                'pub_year' => $p[':pub_year'] ?? null,
                                'item_type' => (string) ($p[':item_type'] ?? 'BOOK'),
                                'reason' => $p[':reason'] ?? null,
                                'source_query' => $p[':source_query'] ?? null,
                                'status' => (string) ($p[':status'] ?? 'pending'),
                                'admin_note' => null,
                                'reviewed_by' => null,
                                'reviewed_at' => null,
                                'created_at' => '2026-12-28 10:00:00',
                                'updated_at' => '2026-12-28 10:00:00',
                            ];
                            $this->affected = 1;
                            return true;
                        }

                        if (stripos($sql, 'GROUP BY status') !== false) {
                            $counts = [];
                            foreach ($this->pdo->rows as $r) {
                                $st = (string) $r['status'];
                                $counts[$st] = ($counts[$st] ?? 0) + 1;
                            }
                            foreach ($counts as $st => $cnt) {
                                $this->result[] = ['status' => $st, 'cnt' => $cnt];
                            }
                            return true;
                        }

                        if (stripos($sql, 'WHERE ps.id = :id') !== false) {
                            $id = (int) ($p[':id'] ?? 0);
                            if (isset($this->pdo->rows[$id])) {
                                $this->result = [$this->pdo->rows[$id]];
                            }
                            return true;
                        }

                        if (stripos($sql, 'WHERE user_id = :user_id') !== false && stripos($sql, 'SELECT') === 0) {
                            $uid = (int) ($p[':user_id'] ?? 0);
                            foreach ($this->pdo->rows as $r) {
                                if ((int) $r['user_id'] === $uid) {
                                    $this->result[] = $r;
                                }
                            }
                            return true;
                        }

                        if (stripos($sql, 'DELETE FROM purchase_suggestions') !== false) {
                            $id = (int) ($p[':id'] ?? 0);
                            $uid = (int) ($p[':user_id'] ?? 0);
                            $st = (string) ($p[':status'] ?? 'pending');
                            if (isset($this->pdo->rows[$id]) && (int) $this->pdo->rows[$id]['user_id'] === $uid && $this->pdo->rows[$id]['status'] === $st) {
                                unset($this->pdo->rows[$id]);
                                $this->affected = 1;
                            }
                            return true;
                        }

                        if (stripos($sql, 'UPDATE purchase_suggestions') !== false) {
                            $id = (int) ($p[':id'] ?? 0);
                            if (isset($this->pdo->rows[$id])) {
                                $this->pdo->rows[$id]['status'] = (string) ($p[':status'] ?? 'pending');
                                $this->pdo->rows[$id]['admin_note'] = $p[':admin_note'] ?? null;
                                $this->pdo->rows[$id]['reviewed_by'] = (int) ($p[':reviewed_by'] ?? 0);
                                $this->pdo->rows[$id]['reviewed_at'] = '2026-12-28 10:30:00';
                                $this->affected = 1;
                            }
                            return true;
                        }

                        if (stripos($sql, 'FROM purchase_suggestions ps') !== false) {
                            $filterStatus = $p[':status'] ?? null;
                            foreach ($this->pdo->rows as $r) {
                                if ($filterStatus === null || $r['status'] === $filterStatus) {
                                    $this->result[] = $r;
                                }
                            }
                            return true;
                        }

                        return true;
                    }

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return $this->result[0] ?? false;
                    }

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return $this->result;
                    }

                    public function rowCount(): int
                    {
                        return $this->affected;
                    }
                };
            }
        };
    }
}
