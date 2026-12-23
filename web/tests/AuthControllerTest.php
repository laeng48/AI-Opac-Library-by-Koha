<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AuthController;
use App\Core\Csrf;
use App\Repositories\UserRepository;
use App\Services\KohaHoldService;
use App\Services\LdapAuthService;
use App\Services\SessionService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\InMemoryOpacPdo;

final class AuthControllerTest extends TestCase
{
    public function testLoginConsentMeAndLogoutFlow(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $sessionService = new SessionService($pdo, 'opac_session', 30, false, 'Lax', 60);
        $csrf = new Csrf('test-csrf-secret-for-auth-controller-32b', 3600);

        $ldapStub = new class extends LdapAuthService {
            public ?string $mode = 'valid';

            public function authenticate(string $username, string $password): ?array
            {
                if ($this->mode === 'unavailable') {
                    throw new RuntimeException('LDAP connection timed out');
                }
                if ($this->mode === 'invalid' || $password !== 'correct-pass') {
                    return null;
                }
                return [
                    'ldap_uid' => $username,
                    'username' => $username,
                    'full_name' => 'Dr. Suda Research',
                    'email' => 'suda@univ.ac.th',
                    'faculty' => 'Information Technology',
                    'department' => 'Data Science',
                    'user_type' => 'faculty',
                    'role' => 'member',
                ];
            }
        };

        $controller = new AuthController($ldapStub, $userRepo, $sessionService, $csrf);

        // 1. CSRF endpoint
        $csrfRes = $controller->csrf([]);
        $this->assertSame(200, $csrfRes->getStatusCode());
        $this->assertTrue($csrf->validateToken($csrfRes->getPayload()['data']['csrf_token']));

        // 2. Empty credentials -> 422
        $emptyRes = $controller->login(['body' => ['username' => '', 'password' => '']]);
        $this->assertSame(422, $emptyRes->getStatusCode());

        // 3. Invalid credentials -> 401
        $badRes = $controller->login(['body' => ['username' => 'suda', 'password' => 'wrong']]);
        $this->assertSame(401, $badRes->getStatusCode());
        $this->assertSame('INVALID_CREDENTIALS', $badRes->getPayload()['error']['code']);

        // 4. LDAP unavailable -> 503
        $ldapStub->mode = 'unavailable';
        $downRes = $controller->login(['body' => ['username' => 'suda', 'password' => 'correct-pass']]);
        $this->assertSame(503, $downRes->getStatusCode());
        $this->assertSame('LDAP_UNAVAILABLE', $downRes->getPayload()['error']['code']);

        // 5. Successful login -> 200 + HttpOnly cookie + needs_onboarding=true
        $ldapStub->mode = 'valid';
        $okRes = $controller->login([
            'body' => ['username' => 'suda', 'password' => 'correct-pass'],
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);
        $this->assertSame(200, $okRes->getStatusCode());
        $this->assertTrue($okRes->getPayload()['data']['authenticated']);
        $this->assertTrue($okRes->getPayload()['data']['needs_onboarding']);
        $this->assertCount(1, $okRes->getCookies());
        $sessionToken = $okRes->getCookies()[0]['value'];
        $user = $okRes->getPayload()['data']['user'];

        // 6. Consent requires accepted=true
        $rejectConsent = $controller->consent([
            'user' => $user,
            'body' => ['accepted' => false, 'keywords' => ['AI']],
        ]);
        $this->assertSame(422, $rejectConsent->getStatusCode());

        // 7. Consent accepted -> saves pdpa_consent_at & user_interests
        $consentRes = $controller->consent([
            'user' => $user,
            'body' => ['accepted' => true, 'keywords' => ['Machine Learning', 'Thai NLP', 'Machine Learning']],
        ]);
        $this->assertSame(200, $consentRes->getStatusCode());
        $this->assertFalse($consentRes->getPayload()['data']['needs_onboarding']);
        $this->assertNotNull($consentRes->getPayload()['data']['user']['pdpa_consent_at']);
        $this->assertCount(2, $consentRes->getPayload()['data']['interests']);

        // 8. /me when authenticated
        $meRes = $controller->me(['user' => $consentRes->getPayload()['data']['user']]);
        $this->assertSame(200, $meRes->getStatusCode());
        $this->assertTrue($meRes->getPayload()['data']['authenticated']);
        $this->assertCount(2, $meRes->getPayload()['data']['interests']);

        // 9. Logout revokes session and clears cookie
        $logoutRes = $controller->logout(['cookies' => ['opac_session' => $sessionToken]]);
        $this->assertSame(200, $logoutRes->getStatusCode());
        $this->assertSame('', $logoutRes->getCookies()[0]['value']);
        $this->assertNull($sessionService->validateAndRefresh($sessionToken, '127.0.0.1', 'PHPUnit'));
    }

    public function testHybridLoginSupportsBothLdapAndKohaAndUnifiesSamePatronAccount(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $sessionService = new SessionService($pdo);
        $csrf = new Csrf('hybrid-auth-test-secret');

        $ldapStub = new class extends LdapAuthService {
            public bool $unavailable = false;

            public function __construct()
            {
                parent::__construct(['host' => 'ldap.test', 'base_dn' => 'dc=test']);
            }

            public function authenticate(string $username, string $password): ?array
            {
                if ($this->unavailable) {
                    throw new RuntimeException('LDAP unreachable');
                }
                if ($username === 'somchai_ldap' && $password === 'ldap-pass') {
                    return [
                        'ldap_uid' => 'somchai_ldap',
                        'username' => 'somchai_ldap',
                        'full_name' => 'Somchai LDAP',
                        'email' => 'somchai@uni.ac.th',
                        'faculty' => 'Science',
                        'department' => 'CS',
                        'user_type' => 'student',
                        'role' => 'member',
                    ];
                }
                return null;
            }
        };

        $kohaStub = new class extends KohaHoldService {
            public function __construct()
            {
                parent::__construct([
                    'adapter' => 'koha',
                    'base_url' => 'https://koha.test/api/v1',
                    'client_id' => 'cid',
                    'client_secret' => 'csec',
                ]);
            }

            protected function kohaRequest(string $method, string $url, ?array $jsonBody = null): array
            {
                $patron1 = [
                    'patron_id' => 501,
                    'userid' => 'somchai_koha',
                    'cardnumber' => '2000003724',
                    'library_id' => 'MAIN',
                    'firstname' => 'Somchai',
                    'surname' => 'Koha',
                    'email' => 'somchai@uni.ac.th',
                ];
                $patron2 = [
                    'patron_id' => 502,
                    'userid' => 'ext_reader',
                    'cardnumber' => 'EXT999',
                    'library_id' => 'MAIN',
                    'firstname' => 'External',
                    'surname' => 'Patron',
                    'email' => 'ext@gmail.com',
                ];

                if ($method === 'POST' && str_ends_with($url, '/auth/password/validation')) {
                    $id = (string) ($jsonBody['identifier'] ?? '');
                    $pw = (string) ($jsonBody['password'] ?? '');
                    if (($id === '2000003724' || $id === 'somchai_koha') && $pw === 'koha-pass') {
                        return ['ok' => true, 'status_code' => 201, 'data' => ['patron_id' => 501], 'error' => null];
                    }
                    if (($id === 'EXT999' || $id === 'ext_reader') && $pw === 'ext-pass') {
                        return ['ok' => true, 'status_code' => 201, 'data' => ['patron_id' => 502], 'error' => null];
                    }
                    return ['ok' => false, 'status_code' => 401, 'data' => ['error' => 'Invalid'], 'error' => 'Invalid'];
                }

                if ($method === 'GET' && str_ends_with($url, '/patrons/501')) {
                    return ['ok' => true, 'status_code' => 200, 'data' => $patron1, 'error' => null];
                }
                if ($method === 'GET' && str_ends_with($url, '/patrons/502')) {
                    return ['ok' => true, 'status_code' => 200, 'data' => $patron2, 'error' => null];
                }
                if ($method === 'GET' && str_contains($url, '/patrons?')) {
                    if (str_contains($url, 'email=somchai%40uni.ac.th') || str_contains($url, 'cardnumber=2000003724')) {
                        return ['ok' => true, 'status_code' => 200, 'data' => [$patron1], 'error' => null];
                    }
                    return ['ok' => true, 'status_code' => 200, 'data' => [], 'error' => null];
                }

                return ['ok' => false, 'status_code' => 404, 'data' => null, 'error' => 'Not found'];
            }
        };

        $controller = new AuthController($ldapStub, $userRepo, $sessionService, $csrf, $kohaStub, 'hybrid');

        // 1. LDAP login succeeds and auto-links matching Koha patron (by email)
        $ldapRes = $controller->login([
            'body' => ['username' => 'somchai_ldap', 'password' => 'ldap-pass'],
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);
        $this->assertSame(200, $ldapRes->getStatusCode());
        $this->assertSame('ldap', $ldapRes->getPayload()['data']['auth_provider']);
        $this->assertSame(501, $ldapRes->getPayload()['data']['user']['koha_patron_id']);
        $this->assertSame('2000003724', $ldapRes->getPayload()['data']['user']['koha_cardnumber']);
        $ldapUserId = (int) $ldapRes->getPayload()['data']['user']['id'];

        // 2. Same person logs in with Koha cardnumber + Koha password -> reuses the EXACT same OPAC user_id!
        $kohaSameUserRes = $controller->login([
            'body' => ['username' => '2000003724', 'password' => 'koha-pass'],
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);
        $this->assertSame(200, $kohaSameUserRes->getStatusCode());
        $this->assertSame('koha', $kohaSameUserRes->getPayload()['data']['auth_provider']);
        $this->assertSame($ldapUserId, (int) $kohaSameUserRes->getPayload()['data']['user']['id']);
        $this->assertSame(501, $kohaSameUserRes->getPayload()['data']['user']['koha_patron_id']);

        // 3. External Koha-only patron logs in even when LDAP server is down -> succeeds with koha_patron_id linked!
        $ldapStub->unavailable = true;
        $extRes = $controller->login([
            'body' => ['username' => 'EXT999', 'password' => 'ext-pass'],
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);
        $this->assertSame(200, $extRes->getStatusCode());
        $this->assertSame('koha', $extRes->getPayload()['data']['auth_provider']);
        $this->assertSame(502, $extRes->getPayload()['data']['user']['koha_patron_id']);
        $this->assertSame('EXT999', $extRes->getPayload()['data']['user']['koha_cardnumber']);
    }
}
