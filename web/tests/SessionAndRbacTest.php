<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Response;
use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Repositories\UserRepository;
use App\Services\SessionService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class SessionAndRbacTest extends TestCase
{
    public function testPersistentSessionLifecycleRotationAndRevocation(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $user = $userRepo->upsertFromLdap([
            'ldap_uid' => 'student01',
            'username' => 'student01',
            'full_name' => 'Somchai Jaidee',
            'email' => 'somchai@univ.ac.th',
            'faculty' => 'Engineering',
            'department' => 'Computer Engineering',
            'user_type' => 'student',
            'role' => 'member',
        ]);

        $sessionService = new SessionService($pdo, 'opac_session', 30, true, 'Lax', 60);
        $t0 = 1_700_000_000;

        $created = $sessionService->createSession((int) $user['id'], '10.0.0.5', 'PHPUnit', $t0);
        $this->assertSame(64, strlen($created['token'])); // 32 random bytes hex
        $this->assertNotSame($created['token'], $created['token_hash']);
        $this->assertSame(hash('sha256', $created['token']), $created['token_hash']);
        $this->assertTrue($created['cookie_options']['httponly']);
        $this->assertTrue($created['cookie_options']['secure']);
        $this->assertSame('Lax', $created['cookie_options']['samesite']);

        // Validate within rotate interval -> no rotation yet, expiration slides
        $check1 = $sessionService->validateAndRefresh($created['token'], '10.0.0.5', 'PHPUnit', $t0 + 600);
        $this->assertNotNull($check1);
        $this->assertNull($check1['rotated_token']);
        $this->assertSame('student01', $check1['user']['username']);

        // Validate after rotate interval (61 min later) -> token rotates
        $check2 = $sessionService->validateAndRefresh($created['token'], '10.0.0.5', 'PHPUnit', $t0 + 600 + 3660);
        $this->assertNotNull($check2);
        $this->assertNotNull($check2['rotated_token']);
        $this->assertNotSame($created['token'], $check2['rotated_token']);

        // Old token is immediately invalid after rotation
        $this->assertNull($sessionService->validateAndRefresh($created['token'], '10.0.0.5', 'PHPUnit', $t0 + 5000));

        // Rotated token works
        $rotatedToken = (string) $check2['rotated_token'];
        $check3 = $sessionService->validateAndRefresh($rotatedToken, '10.0.0.5', 'PHPUnit', $t0 + 5100);
        $this->assertNotNull($check3);

        // Revoke session -> token invalid
        $sessionService->revokeByToken($rotatedToken);
        $this->assertNull($sessionService->validateAndRefresh($rotatedToken, '10.0.0.5', 'PHPUnit', $t0 + 5200));
    }

    public function testRbacMiddlewareEnforcesGuestMemberAndAdminBoundaries(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);

        $member = $userRepo->upsertFromLdap([
            'ldap_uid' => 'member01',
            'username' => 'member01',
            'full_name' => 'Member One',
            'email' => 'member@univ.ac.th',
            'faculty' => 'Science',
            'department' => null,
            'user_type' => 'student',
            'role' => 'member',
        ]);
        $admin = $userRepo->upsertFromLdap([
            'ldap_uid' => 'admin01',
            'username' => 'admin01',
            'full_name' => 'Librarian Admin',
            'email' => 'admin@univ.ac.th',
            'faculty' => 'Library',
            'department' => null,
            'user_type' => 'staff',
            'role' => 'admin',
        ]);

        $sessionService = new SessionService($pdo, 'opac_session', 30, false, 'Lax', 60);
        $memberSession = $sessionService->createSession((int) $member['id'], '127.0.0.1', 'Test');
        $adminSession = $sessionService->createSession((int) $admin['id'], '127.0.0.1', 'Test');

        $auth = new AuthMiddleware($sessionService);
        $router = new Router();
        $router->get('/api/v1/member-only', static fn (array $req): Response => Response::success(['role' => $req['user']['role']]), [
            $auth->requireAuth(),
        ]);
        $router->get('/api/v1/admin-only', static fn (array $req): Response => Response::success(['role' => $req['user']['role']]), [
            $auth->requireAdmin(),
        ]);

        // Guest -> 401 on both
        $this->assertSame(401, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/member-only', 'cookies' => []])->getStatusCode());
        $this->assertSame(401, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/admin-only', 'cookies' => []])->getStatusCode());

        // Member -> 200 on member-only, 403 on admin-only
        $memberCookies = ['opac_session' => $memberSession['token']];
        $this->assertSame(200, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/member-only', 'cookies' => $memberCookies])->getStatusCode());
        $this->assertSame(403, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/admin-only', 'cookies' => $memberCookies])->getStatusCode());

        // Admin -> 200 on both
        $adminCookies = ['opac_session' => $adminSession['token']];
        $this->assertSame(200, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/member-only', 'cookies' => $adminCookies])->getStatusCode());
        $this->assertSame(200, $router->dispatch(['method' => 'GET', 'path' => '/api/v1/admin-only', 'cookies' => $adminCookies])->getStatusCode());
    }
}
