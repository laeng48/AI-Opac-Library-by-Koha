<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Csrf;
use App\Core\Response;
use App\Core\Router;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CsrfAndRouterTest extends TestCase
{
    public function testCsrfTokenGenerationValidationAndTamperRejection(): void
    {
        $csrf = new Csrf('unit-test-secret-key-32-characters-long', 3600);
        $now = 1_700_000_000;

        $token = $csrf->generateToken('', $now);
        $this->assertTrue($csrf->validateToken($token, '', $now + 60));

        // Expired token must fail
        $this->assertFalse($csrf->validateToken($token, '', $now + 4000));

        // Tampered token must fail
        $tampered = substr($token, 0, -2) . 'XX';
        $this->assertFalse($csrf->validateToken($tampered, '', $now + 10));

        // Wrong context must fail
        $this->assertFalse($csrf->validateToken($token, 'other-context', $now + 10));

        // Header and body extraction
        $this->assertSame($token, $csrf->extractFromRequest(['x-csrf-token' => $token], []));
        $this->assertSame($token, $csrf->extractFromRequest([], ['_csrf' => $token]));
        $this->assertNull($csrf->extractFromRequest([], []));
    }

    public function testCsrfMiddlewareBlocksUnsafeMethodsWithoutValidToken(): void
    {
        $csrf = new Csrf('unit-test-secret-key-32-characters-long', 3600);
        $router = new Router();
        $router->post('/api/v1/test-action', static fn (array $req): Response => Response::success(['ok' => true]), [
            $csrf->middleware(),
        ]);

        // Missing token -> 403 CSRF_INVALID
        $resMissing = $router->dispatch([
            'method' => 'POST',
            'path' => '/api/v1/test-action',
            'headers' => [],
            'body' => [],
        ]);
        $this->assertSame(403, $resMissing->getStatusCode());
        $this->assertFalse($resMissing->getPayload()['success']);
        $this->assertSame('CSRF_INVALID', $resMissing->getPayload()['error']['code']);

        // Valid X-CSRF-Token header -> 200 OK
        $token = $csrf->generateToken();
        $resValidHeader = $router->dispatch([
            'method' => 'POST',
            'path' => '/api/v1/test-action',
            'headers' => ['x-csrf-token' => $token],
            'body' => [],
        ]);
        $this->assertSame(200, $resValidHeader->getStatusCode());
        $this->assertTrue($resValidHeader->getPayload()['success']);

        // Valid _csrf body field -> 200 OK
        $resValidBody = $router->dispatch([
            'method' => 'POST',
            'path' => '/api/v1/test-action',
            'headers' => [],
            'body' => ['_csrf' => $token],
        ]);
        $this->assertSame(200, $resValidBody->getStatusCode());
    }

    public function testRouterHandlesParams404405AndGlobalJsonExceptions(): void
    {
        $router = new Router();
        $router->get('/api/v1/books/{id}', static fn (array $req): Response => Response::success([
            'id' => $req['params']['id'],
        ]));
        $router->get('/api/v1/boom', static function (): Response {
            throw new RuntimeException('Simulated failure');
        });

        $ok = $router->dispatch(['method' => 'GET', 'path' => '/api/v1/books/42']);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('42', $ok->getPayload()['data']['id']);

        $notFound = $router->dispatch(['method' => 'GET', 'path' => '/api/v1/nonexistent']);
        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertSame('NOT_FOUND', $notFound->getPayload()['error']['code']);

        $methodNotAllowed = $router->dispatch(['method' => 'DELETE', 'path' => '/api/v1/books/42']);
        $this->assertSame(405, $methodNotAllowed->getStatusCode());
        $this->assertSame('GET', $methodNotAllowed->getHeaders()['Allow']);

        $boom = $router->dispatch(['method' => 'GET', 'path' => '/api/v1/boom']);
        $this->assertSame(500, $boom->getStatusCode());
        $this->assertFalse($boom->getPayload()['success']);
        $this->assertSame('INTERNAL_ERROR', $boom->getPayload()['error']['code']);
        $this->assertArrayHasKey('meta', $boom->getPayload());
    }
}
