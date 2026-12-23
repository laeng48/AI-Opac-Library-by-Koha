<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Config\Env;
use App\Core\Csrf;
use App\Core\Response;
use App\Repositories\UserRepository;
use App\Services\KohaHoldService;
use App\Services\LdapAuthService;
use App\Services\SessionService;
use RuntimeException;

final class AuthController
{
    private readonly string $authMode;

    public function __construct(
        private readonly LdapAuthService $ldapAuthService,
        private readonly UserRepository $userRepository,
        private readonly SessionService $sessionService,
        private readonly Csrf $csrf,
        private readonly ?KohaHoldService $kohaHoldService = null,
        ?string $authMode = null
    ) {
        $mode = strtolower(trim($authMode ?? Env::getString('AUTH_MODE', 'hybrid')));
        $this->authMode = in_array($mode, ['hybrid', 'koha_first', 'ldap', 'koha'], true) ? $mode : 'hybrid';
    }

    /**
     * GET /api/v1/csrf
     */
    public function csrf(array $request): Response
    {
        return Response::success([
            'csrf_token' => $this->csrf->generateToken(),
        ]);
    }

    /**
     * POST /api/v1/auth/login
     * Supports Hybrid authentication: University LDAP + Koha Patron (auto-unifying linked accounts).
     *
     * @param array<string, mixed> $request
     */
    public function login(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($username === '' || $password === '') {
            return Response::validationError('Username and password are required.', [
                'username' => $username === '' ? 'Required' : null,
                'password' => $password === '' ? 'Required' : null,
            ]);
        }

        if (mb_strlen($username) > 128) {
            return Response::validationError('Username exceeds maximum length.');
        }

        $canTryKoha = $this->kohaHoldService !== null && $this->kohaHoldService->isConfigured();
        $providers = match ($this->authMode) {
            'ldap' => ['ldap'],
            'koha' => ['koha'],
            'koha_first' => ['koha', 'ldap'],
            default => ['ldap', 'koha'],
        };

        $user = null;
        $authProvider = null;
        $ldapUnavailable = false;
        $kohaUnavailable = false;
        $kohaPermissionError = null;

        foreach ($providers as $provider) {
            if ($provider === 'ldap') {
                try {
                    $ldapProfile = $this->ldapAuthService->authenticate($username, $password);
                } catch (RuntimeException $e) {
                    error_log('[OPAC-AUTH] LDAP service error: ' . $e->getMessage());
                    $ldapUnavailable = true;
                    continue;
                }

                if ($ldapProfile !== null) {
                    $user = $this->userRepository->upsertFromLdap($ldapProfile);
                    $user = $this->tryAutoLinkKohaPatron($user);
                    $authProvider = 'ldap';
                    break;
                }
            } elseif ($provider === 'koha') {
                if (!$canTryKoha || $this->kohaHoldService === null) {
                    continue;
                }

                $kohaRes = $this->kohaHoldService->authenticatePatron($username, $password);
                if (!empty($kohaRes['permission_error'])) {
                    $kohaPermissionError = (string) $kohaRes['permission_error'];
                }
                if (!$kohaRes['service_available']) {
                    error_log('[OPAC-AUTH] Koha auth error: ' . (string) ($kohaRes['error'] ?? 'unavailable'));
                    $kohaUnavailable = true;
                    continue;
                }

                if ($kohaRes['ok'] && is_array($kohaRes['patron'])) {
                    $user = $this->userRepository->upsertFromKohaPatron($kohaRes['patron']);
                    $authProvider = 'koha';
                    break;
                }
            }
        }

        if ($user === null) {
            $kohaEnabledInMode = $canTryKoha && in_array('koha', $providers, true);
            $ldapEnabledInMode = in_array('ldap', $providers, true);

            if ($kohaPermissionError !== null) {
                return Response::error(
                    'KOHA_AUTH_PERMISSION_REQUIRED',
                    $kohaPermissionError,
                    503
                );
            }
            if ($ldapEnabledInMode && $ldapUnavailable && (!$kohaEnabledInMode || $kohaUnavailable)) {
                return Response::error(
                    'LDAP_UNAVAILABLE',
                    'University authentication service is temporarily unavailable.',
                    503
                );
            }
            if (!$ldapEnabledInMode && $kohaUnavailable) {
                return Response::error(
                    'AUTH_UNAVAILABLE',
                    'Koha authentication service is temporarily unavailable.',
                    503
                );
            }

            return Response::error(
                'INVALID_CREDENTIALS',
                'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง (รองรับทั้งบัญชี LDAP มหาวิทยาลัย และบัญชีสมาชิกห้องสมุด Koha)',
                401
            );
        }

        if ((int) ($user['is_active'] ?? 0) !== 1) {
            return Response::forbidden('Your account is currently disabled. Please contact library staff.');
        }

        $ip = (string) ($request['ip'] ?? '127.0.0.1');
        $userAgent = (string) ($request['user_agent'] ?? '');
        $session = $this->sessionService->createSession((int) $user['id'], $ip, $userAgent);

        $sanitizedUser = $this->formatUser($user);
        $needsOnboarding = !$sanitizedUser['onboarding_completed'] || $sanitizedUser['pdpa_consent_at'] === null;

        return Response::success([
            'authenticated' => true,
            'auth_provider' => $authProvider,
            'user' => $sanitizedUser,
            'needs_onboarding' => $needsOnboarding,
            'session_expires_at' => $session['expires_at'],
            'csrf_token' => $this->csrf->generateToken(),
        ])->withCookie(
            $this->sessionService->getCookieName(),
            $session['token'],
            $session['cookie_options']
        );
    }

    /**
     * Automatically link an LDAP user to their matching Koha patron record on login when possible.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function tryAutoLinkKohaPatron(array $user): array
    {
        if (!empty($user['koha_patron_id']) || $this->kohaHoldService === null || !$this->kohaHoldService->isConfigured()) {
            return $user;
        }

        try {
            $patronRes = $this->kohaHoldService->resolvePatron($user);
            if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
                return $user;
            }
            $patron = $patronRes['patron'];
            $patronId = (int) ($patron['patron_id'] ?? 0);
            if ($patronId <= 0) {
                return $user;
            }

            $existingOwner = $this->userRepository->findByKohaPatronId($patronId);
            if ($existingOwner !== null && (int) $existingOwner['id'] !== (int) $user['id']) {
                return $user;
            }

            $cardnumber = trim((string) ($patron['cardnumber'] ?? ''));
            if ($cardnumber === '') {
                $cardnumber = trim((string) ($patron['userid'] ?? $user['username'] ?? ''));
            }
            $linked = $this->userRepository->linkKohaPatron((int) $user['id'], $patronId, $cardnumber);
            return $linked ?? $user;
        } catch (\Throwable $e) {
            error_log('[OPAC-AUTH] Koha auto-link skipped: ' . $e->getMessage());
            return $user;
        }
    }

    /**
     * POST /api/v1/auth/logout
     *
     * @param array<string, mixed> $request
     */
    public function logout(array $request): Response
    {
        $cookieName = $this->sessionService->getCookieName();
        /** @var array<string, mixed> $cookies */
        $cookies = is_array($request['cookies'] ?? null) ? $request['cookies'] : [];
        $rawToken = isset($cookies[$cookieName]) && is_string($cookies[$cookieName])
            ? $cookies[$cookieName]
            : '';

        if ($rawToken !== '') {
            $this->sessionService->revokeByToken($rawToken);
        }

        return Response::success([
            'authenticated' => false,
            'message' => 'Signed out successfully.',
        ])->withCookie(
            $cookieName,
            '',
            $this->sessionService->buildClearCookieOptions()
        );
    }

    /**
     * GET /api/v1/auth/me
     *
     * @param array<string, mixed> $request
     */
    public function me(array $request): Response
    {
        if (!is_array($request['user'] ?? null)) {
            return Response::success([
                'authenticated' => false,
                'role' => 'guest',
                'user' => null,
                'csrf_token' => $this->csrf->generateToken(),
            ]);
        }

        $user = $this->formatUser($request['user']);
        $interests = $this->userRepository->getUserInterests((int) $user['id']);
        $needsOnboarding = !$user['onboarding_completed'] || $user['pdpa_consent_at'] === null;

        return Response::success([
            'authenticated' => true,
            'role' => $user['role'],
            'user' => $user,
            'interests' => $interests,
            'needs_onboarding' => $needsOnboarding,
            'csrf_token' => $this->csrf->generateToken(),
        ]);
    }

    /**
     * POST /api/v1/auth/consent
     *
     * @param array<string, mixed> $request
     */
    public function consent(array $request): Response
    {
        if (!is_array($request['user'] ?? null)) {
            return Response::unauthorized('Authentication required.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $accepted = $body['accepted'] ?? false;
        if ($accepted !== true && $accepted !== 1 && $accepted !== '1' && $accepted !== 'true') {
            return Response::validationError('PDPA consent must be explicitly accepted.', [
                'accepted' => 'Must be true',
            ]);
        }

        $rawKeywords = $body['keywords'] ?? [];
        if (!is_array($rawKeywords)) {
            return Response::validationError('Keywords must be an array of strings.', [
                'keywords' => 'Invalid format',
            ]);
        }

        $keywords = [];
        foreach ($rawKeywords as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $keywords[] = mb_substr($trimmed, 0, 255);
            }
            if (count($keywords) >= 20) {
                break;
            }
        }
        $keywords = array_values(array_unique($keywords));

        $userId = (int) $request['user']['id'];
        $result = $this->userRepository->recordPdpaConsentAndInterests($userId, $keywords);

        return Response::success([
            'user' => $this->formatUser($result['user']),
            'interests' => $result['interests'],
            'needs_onboarding' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function formatUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'full_name' => (string) $user['full_name'],
            'email' => $user['email'] ?? null,
            'faculty' => $user['faculty'] ?? null,
            'department' => $user['department'] ?? null,
            'user_type' => (string) ($user['user_type'] ?? 'student'),
            'role' => (string) ($user['role'] ?? 'member'),
            'koha_patron_id' => isset($user['koha_patron_id']) && $user['koha_patron_id'] !== null ? (int) $user['koha_patron_id'] : null,
            'koha_cardnumber' => isset($user['koha_cardnumber']) && is_string($user['koha_cardnumber']) && $user['koha_cardnumber'] !== '' ? $user['koha_cardnumber'] : null,
            'koha_linked_at' => $user['koha_linked_at'] ?? null,
            'onboarding_completed' => (bool) ($user['onboarding_completed'] ?? false),
            'pdpa_consent_at' => $user['pdpa_consent_at'] ?? null,
            'last_login_at' => $user['last_login_at'] ?? null,
        ];
    }
}
