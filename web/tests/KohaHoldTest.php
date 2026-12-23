<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AdminController;
use App\Controllers\Api\HoldController;
use App\Controllers\Api\SearchController;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\KohaHoldService;
use App\Services\LdapAuthService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class KohaHoldTest extends TestCase
{
    public function testListLibrariesPlaceHoldListHoldsAndIdorCancelProtection(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->biblios[1] = [
            'id' => 1,
            'control_number' => 'CTRL-1',
            'isbn' => '9781234567890',
            'title' => 'AI Library Discovery',
            'subtitle' => null,
            'author' => 'Somchai',
            'additional_authors' => '[]',
            'publisher' => 'STOU Press',
            'pub_year' => 2025,
            'edition' => null,
            'call_number' => 'Z665 A1 2025',
            'subjects' => '["AI"]',
            'abstract' => 'Test book',
            'language' => 'eng',
            'cover_url' => null,
            'ils_biblio_id' => '170000',
            'raw_marc_json' => '{}',
            'searchable_tokenized_text' => 'ai library discovery',
            'qdrant_point_id' => null,
            'popularity_score' => 1.0,
            'avg_rating' => 0.0,
            'rating_count' => 0,
            'is_active' => 1,
        ];

        $kohaStub = new class extends KohaHoldService {
            /** @var list<array{method: string, url: string, body: ?array<string, mixed>}> */
            public array $calls = [];
            /** @var array<int, array<string, mixed>> */
            public array $holds = [];

            public function __construct()
            {
                parent::__construct([
                    'adapter' => 'koha',
                    'base_url' => 'https://staff01.stou.ac.th/api/v1',
                    'client_id' => 'cid',
                    'client_secret' => 'csec',
                ]);
            }

            protected function kohaRequest(string $method, string $url, ?array $jsonBody = null): array
            {
                $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $jsonBody];

                if ($method === 'GET' && str_contains($url, '/libraries')) {
                    return [
                        'ok' => true,
                        'status_code' => 200,
                        'data' => [
                            ['library_id' => '10000', 'name' => 'ODI General Collection'],
                        ],
                        'error' => null,
                    ];
                }

                if ($method === 'GET' && str_contains($url, '/patrons?')) {
                    return [
                        'ok' => true,
                        'status_code' => 200,
                        'data' => [
                            [
                                'patron_id' => 555,
                                'userid' => 'somchai',
                                'cardnumber' => 'STOU555',
                                'library_id' => '10000',
                                'firstname' => 'Somchai',
                                'surname' => 'Jaidee',
                                'email' => 'somchai@stou.ac.th',
                            ],
                        ],
                        'error' => null,
                    ];
                }

                if ($method === 'POST' && str_ends_with($url, '/holds')) {
                    $hold = [
                        'hold_id' => 9001,
                        'biblio_id' => (int) ($jsonBody['biblio_id'] ?? 0),
                        'item_id' => $jsonBody['item_id'] ?? null,
                        'patron_id' => (int) ($jsonBody['patron_id'] ?? 0),
                        'pickup_library_id' => (string) ($jsonBody['pickup_library_id'] ?? ''),
                        'hold_date' => '2026-12-23',
                        'expiration_date' => '2027-01-06',
                        'priority' => 1,
                        'status' => 'pending',
                        'suspended' => false,
                        'notes' => $jsonBody['notes'] ?? null,
                    ];
                    $this->holds[9001] = $hold;
                    return ['ok' => true, 'status_code' => 201, 'data' => $hold, 'error' => null];
                }

                if ($method === 'GET' && str_contains($url, '/holds?')) {
                    return ['ok' => true, 'status_code' => 200, 'data' => array_values($this->holds), 'error' => null];
                }

                if ($method === 'DELETE' && str_ends_with($url, '/holds/9001')) {
                    unset($this->holds[9001]);
                    return ['ok' => true, 'status_code' => 204, 'data' => null, 'error' => null];
                }

                return ['ok' => false, 'status_code' => 404, 'data' => null, 'error' => 'Not found'];
            }
        };

        $aiStub = new class extends AiClientService {
            public int $vectorCalls = 0;

            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 2);
            }

            public function updateUserVector(array $payload): array
            {
                $this->vectorCalls++;
                return ['ok' => true, 'status_code' => 200, 'data' => ['updated' => true], 'error' => null];
            }
        };

        $controller = new HoldController($kohaStub, new BiblioRepository($pdo), $aiStub);

        // 1. Libraries
        $libRes = $controller->listLibraries(['query' => ['refresh' => '1']]);
        $this->assertSame(200, $libRes->getStatusCode());
        $this->assertSame('10000', $libRes->getPayload()['data']['items'][0]['library_id']);

        // 2. Guest cannot place hold
        $guestRes = $controller->placeHold(['params' => ['id' => '1'], 'body' => ['pickup_library_id' => '10000']]);
        $this->assertSame(401, $guestRes->getStatusCode());

        // 3. Member places hold -> Koha POST /holds + borrow_click telemetry + AI vector update
        $memberUser = ['id' => 7, 'username' => 'somchai', 'email' => 'somchai@stou.ac.th', 'role' => 'member'];
        $holdRes = $controller->placeHold([
            'user' => $memberUser,
            'params' => ['id' => '1'],
            'body' => ['pickup_library_id' => '10000', 'notes' => 'รับวันศุกร์'],
        ]);
        $this->assertSame(201, $holdRes->getStatusCode());
        $this->assertSame(9001, $holdRes->getPayload()['data']['hold']['hold_id']);
        $this->assertSame(170000, $holdRes->getPayload()['data']['hold']['koha_biblio_id']);
        $this->assertSame(1, $aiStub->vectorCalls);
        $this->assertCount(1, $pdo->interactions);

        // 4. List member holds
        $listRes = $controller->listMemberHolds(['user' => $memberUser]);
        $this->assertSame(200, $listRes->getStatusCode());
        $this->assertCount(1, $listRes->getPayload()['data']['items']);
        $this->assertSame(9001, $listRes->getPayload()['data']['items'][0]['hold_id']);

        // 5. IDOR protection: cancelling non-owned hold_id returns 404
        $idorRes = $controller->cancelMemberHold(['user' => $memberUser, 'params' => ['hold_id' => '8888']]);
        $this->assertSame(404, $idorRes->getStatusCode());

        // 6. Cancel owned hold succeeds
        $cancelRes = $controller->cancelMemberHold(['user' => $memberUser, 'params' => ['hold_id' => '9001']]);
        $this->assertSame(200, $cancelRes->getStatusCode());
        $this->assertTrue($cancelRes->getPayload()['data']['cancelled']);
    }

    public function testKohaAccountLinkingVerificationDuplicateProtectionAndAdminOverride(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['ils_biblio_id' => '170001']);
        $userRepo = new UserRepository($pdo);
        $ldapUser = $userRepo->upsertFromLdap([
            'ldap_uid' => 'ldap_mismatch_user',
            'username' => 'ldap_mismatch_user',
            'full_name' => 'สมชาย ใจดี',
            'email' => 'ldap_only@uni.ac.th',
            'faculty' => 'Science',
            'department' => null,
            'user_type' => 'student',
            'role' => 'member',
        ]);
        $otherUser = $userRepo->upsertFromLdap([
            'ldap_uid' => 'other_student',
            'username' => 'other_student',
            'full_name' => 'สมหญิง รักเรียน',
            'email' => 'other@uni.ac.th',
            'faculty' => 'Arts',
            'department' => null,
            'user_type' => 'student',
            'role' => 'member',
        ]);
        $adminUser = $userRepo->upsertFromLdap([
            'ldap_uid' => 'lib_admin',
            'username' => 'lib_admin',
            'full_name' => 'Librarian Admin',
            'email' => 'admin@uni.ac.th',
            'faculty' => 'Library',
            'department' => null,
            'user_type' => 'staff',
            'role' => 'admin',
        ]);

        $kohaStub = new class extends KohaHoldService {
            public function __construct()
            {
                parent::__construct([
                    'adapter' => 'koha',
                    'base_url' => 'https://koha.example.ac.th/api/v1',
                    'client_id' => 'cid',
                    'client_secret' => 'csec',
                ]);
            }

            protected function kohaRequest(string $method, string $url, ?array $jsonBody = null): array
            {
                $patron = [
                    'patron_id' => 777,
                    'userid' => 'koha_65001',
                    'cardnumber' => '6500123456',
                    'library_id' => 'MAIN',
                    'firstname' => 'Somchai',
                    'surname' => 'Jaidee',
                    'email' => 'personal@gmail.com',
                    'date_of_birth' => '2001-04-15',
                ];

                if ($method === 'GET' && str_ends_with($url, '/patrons/777')) {
                    return ['ok' => true, 'status_code' => 200, 'data' => $patron, 'error' => null];
                }

                if ($method === 'GET' && str_contains($url, '/patrons?')) {
                    if (str_contains($url, 'cardnumber=6500123456') || str_contains($url, 'userid=koha_65001')) {
                        return ['ok' => true, 'status_code' => 200, 'data' => [$patron], 'error' => null];
                    }
                    return ['ok' => true, 'status_code' => 200, 'data' => [], 'error' => null];
                }

                if ($method === 'POST' && str_ends_with($url, '/auth/password/validation')) {
                    $pw = (string) ($jsonBody['password'] ?? '');
                    if ($pw === 'secret-koha-pw') {
                        return ['ok' => true, 'status_code' => 201, 'data' => ['patron_id' => 777], 'error' => null];
                    }
                    return ['ok' => false, 'status_code' => 401, 'data' => ['error' => 'Invalid password'], 'error' => 'Invalid password'];
                }

                if ($method === 'POST' && str_ends_with($url, '/holds')) {
                    return [
                        'ok' => true,
                        'status_code' => 201,
                        'data' => [
                            'hold_id' => 9100,
                            'biblio_id' => (int) ($jsonBody['biblio_id'] ?? 0),
                            'patron_id' => (int) ($jsonBody['patron_id'] ?? 0),
                            'pickup_library_id' => (string) ($jsonBody['pickup_library_id'] ?? 'MAIN'),
                            'status' => 'pending',
                        ],
                        'error' => null,
                    ];
                }

                return ['ok' => false, 'status_code' => 404, 'data' => null, 'error' => 'Not found'];
            }
        };

        $aiStub = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 2);
            }

            public function updateUserVector(array $payload): array
            {
                return ['ok' => true, 'status_code' => 200, 'data' => ['updated' => true], 'error' => null];
            }
        };

        $holdController = new HoldController($kohaStub, new BiblioRepository($pdo), $aiStub, $userRepo);

        // 1. Before linking, placeHold fails with PATRON_NOT_FOUND + needs_koha_link
        $unlinkedHold = $holdController->placeHold([
            'user' => $ldapUser,
            'params' => ['id' => '1'],
            'body' => ['pickup_library_id' => 'MAIN'],
        ]);
        $this->assertSame(422, $unlinkedHold->getStatusCode());
        $this->assertSame('PATRON_NOT_FOUND', $unlinkedHold->getPayload()['error']['code']);
        $this->assertTrue($unlinkedHold->getPayload()['error']['details']['needs_koha_link']);

        // 2. Link with cardnumber only -> succeeds immediately without DOB/password
        $linkedRes = $holdController->linkKohaAccount([
            'user' => $ldapUser,
            'body' => ['cardnumber' => '6500123456'],
        ]);
        $this->assertSame(200, $linkedRes->getStatusCode());
        $this->assertTrue($linkedRes->getPayload()['data']['linked']);
        $this->assertSame(777, $linkedRes->getPayload()['data']['koha_patron_id']);
        $this->assertSame('6500123456', $linkedRes->getPayload()['data']['koha_cardnumber']);

        // 3. Another user cannot hijack the already-linked Koha patron (409)
        $dupRes = $holdController->linkKohaAccount([
            'user' => $otherUser,
            'body' => ['cardnumber' => '6500123456'],
        ]);
        $this->assertSame(409, $dupRes->getStatusCode());
        $this->assertSame('PATRON_ALREADY_LINKED', $dupRes->getPayload()['error']['code']);

        // 4. Reload user from DB and placeHold now succeeds via linked koha_patron_id!
        $reloadedUser = $userRepo->findById((int) $ldapUser['id']);
        $this->assertNotNull($reloadedUser);
        $okHold = $holdController->placeHold([
            'user' => $reloadedUser,
            'params' => ['id' => '1'],
            'body' => ['pickup_library_id' => 'MAIN'],
        ]);
        $this->assertSame(201, $okHold->getStatusCode());
        $this->assertSame(9100, $okHold->getPayload()['data']['hold']['hold_id']);

        // 5. Unlink succeeds, then re-link by Koha userid succeeds
        $unlinkRes = $holdController->unlinkKohaAccount(['user' => $reloadedUser]);
        $this->assertSame(200, $unlinkRes->getStatusCode());
        $this->assertFalse($unlinkRes->getPayload()['data']['linked']);

        $relinkRes = $holdController->linkKohaAccount([
            'user' => $ldapUser,
            'body' => ['cardnumber' => 'koha_65001'],
        ]);
        $this->assertSame(200, $relinkRes->getStatusCode());
        $this->assertSame('6500123456', $relinkRes->getPayload()['data']['koha_cardnumber']);

        // 8. Admin can unlink and link another user via PATCH /api/v1/admin/users
        $adminController = new AdminController(
            new BiblioRepository($pdo),
            $userRepo,
            $aiStub,
            new LdapAuthService(),
            $pdo,
            null,
            null,
            new AnalyticsRepository($pdo),
            $kohaStub
        );
        $adminUnlink = $adminController->updateUser([
            'user' => $adminUser,
            'body' => ['user_id' => (int) $ldapUser['id'], 'koha_cardnumber' => ''],
        ]);
        $this->assertSame(200, $adminUnlink->getStatusCode());
        $this->assertNull($adminUnlink->getPayload()['data']['user']['koha_patron_id']);

        $adminLinkOther = $adminController->updateUser([
            'user' => $adminUser,
            'body' => ['user_id' => (int) $otherUser['id'], 'koha_cardnumber' => '6500123456'],
        ]);
        $this->assertSame(200, $adminLinkOther->getStatusCode());
        $this->assertSame(777, (int) $adminLinkOther->getPayload()['data']['user']['koha_patron_id']);
        $this->assertSame('6500123456', $adminLinkOther->getPayload()['data']['user']['koha_cardnumber']);
    }

    public function testAiChatDetectsHoldIntentAndEmitsConfirmHoldSseEvent(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, [
            'title' => 'Python for Data Science',
            'ils_biblio_id' => '170010',
            'call_number' => 'QA76.73 P98',
        ]);
        $pdo->seedBiblio(11, [
            'title' => 'Machine Learning Basics',
            'ils_biblio_id' => '170011',
            'call_number' => 'Q325.5 M33',
        ]);

        $aiStub = new class extends AiClientService {
            public int $streamCalls = 0;

            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 2);
            }

            public function streamRagChat(array $payload, callable $onChunk, ?int $timeoutSeconds = null): array
            {
                $this->streamCalls++;
                $onChunk("event: token\ndata: {\"delta\":\"วิธีจองหนังสือคือ...\"}\n\n");
                $onChunk("event: done\ndata: {\"response_text\":\"วิธีจองหนังสือคือ...\"}\n\n");
                return ['ok' => true, 'status_code' => 200, 'error' => null];
            }
        };

        $searchController = new SearchController(new BiblioRepository($pdo), $aiStub);

        // 1. Ordinal hold command ("จองเล่มที่ 2") resolves recent_book_ids[1] -> biblio 11
        $res1 = $searchController->chat([
            'user' => ['id' => 7, 'username' => 'somchai'],
            'body' => [
                'message' => 'ช่วยจองเล่มที่ 2 ให้หน่อย',
                'recent_book_ids' => [10, 11],
            ],
        ]);
        ob_start();
        $res1->send();
        $sse1 = (string) ob_get_clean();
        $this->assertStringContainsString('event: hold_action', $sse1);
        $this->assertStringContainsString('"type":"confirm_hold"', $sse1);
        $this->assertStringContainsString('Machine Learning Basics', $sse1);
        $this->assertSame(0, $aiStub->streamCalls);

        // 2. View holds intent ("ดูรายการจองของฉัน") emits view_holds action
        $res2 = $searchController->chat([
            'user' => ['id' => 7, 'username' => 'somchai'],
            'body' => ['message' => 'ดูรายการจองของฉัน'],
        ]);
        ob_start();
        $res2->send();
        $sse2 = (string) ob_get_clean();
        $this->assertStringContainsString('"type":"view_holds"', $sse2);
        $this->assertSame(0, $aiStub->streamCalls);

        // 3. Informational question ("จองหนังสือยังไง") falls through to normal RAG LLM
        $res3 = $searchController->chat([
            'user' => ['id' => 7, 'username' => 'somchai'],
            'body' => ['message' => 'จองหนังสือยังไง'],
        ]);
        ob_start();
        $res3->send();
        $sse3 = (string) ob_get_clean();
        $this->assertStringNotContainsString('event: hold_action', $sse3);
        $this->assertSame(1, $aiStub->streamCalls);
    }
}
