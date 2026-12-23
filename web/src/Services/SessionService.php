<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use DateTimeImmutable;
use PDO;

class SessionService
{
    private readonly string $cookieName;
    private readonly int $ttlDays;
    private readonly bool $cookieSecure;
    private readonly string $cookieSameSite;
    private readonly int $rotateIntervalMinutes;

    public function __construct(
        private readonly PDO $pdo,
        ?string $cookieName = null,
        ?int $ttlDays = null,
        ?bool $cookieSecure = null,
        ?string $cookieSameSite = null,
        ?int $rotateIntervalMinutes = null
    ) {
        $this->cookieName = $cookieName ?? Env::getString('SESSION_COOKIE_NAME', 'opac_session');
        $this->ttlDays = max(1, $ttlDays ?? Env::getInt('SESSION_TTL_DAYS', 30));
        $this->cookieSecure = $cookieSecure ?? Env::getBool('SESSION_COOKIE_SECURE', Env::getString('APP_ENV', 'production') === 'production');
        $sameSite = $cookieSameSite ?? Env::getString('SESSION_COOKIE_SAMESITE', 'Lax');
        $this->cookieSameSite = in_array($sameSite, ['Lax', 'Strict', 'None'], true) ? $sameSite : 'Lax';
        $this->rotateIntervalMinutes = max(1, $rotateIntervalMinutes ?? Env::getInt('SESSION_ROTATE_INTERVAL_MINUTES', 60));
    }

    public function getCookieName(): string
    {
        return $this->cookieName;
    }

    public function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /**
     * Create a new persistent session with a 32-byte random token (SHA-256 hash stored in MySQL).
     *
     * @return array{
     *     session_id: int,
     *     token: string,
     *     token_hash: string,
     *     expires_at: string,
     *     cookie_options: array<string, mixed>
     * }
     */
    public function createSession(int $userId, string $ipAddress, string $userAgent, ?int $now = null): array
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = $this->hashToken($rawToken);
        $currentTs = $now ?? time();
        $expiresTs = $currentTs + ($this->ttlDays * 86400);
        $nowSql = gmdate('Y-m-d H:i:s', $currentTs);
        $expiresSql = gmdate('Y-m-d H:i:s', $expiresTs);

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_sessions (user_id, token_hash, ip_address, user_agent, expires_at, last_activity_at)
             VALUES (:user_id, :token_hash, :ip_address, :user_agent, :expires_at, :last_activity_at)'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', mb_substr($ipAddress, 0, 45), PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', mb_substr($userAgent, 0, 512), PDO::PARAM_STR);
        $stmt->bindValue(':expires_at', $expiresSql, PDO::PARAM_STR);
        $stmt->bindValue(':last_activity_at', $nowSql, PDO::PARAM_STR);
        $stmt->execute();

        return [
            'session_id' => (int) $this->pdo->lastInsertId(),
            'token' => $rawToken,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresSql,
            'cookie_options' => $this->buildCookieOptions($expiresTs),
        ];
    }

    /**
     * Validate a session token, slide expiration by 30 days, and rotate token when due.
     *
     * @return array{
     *     user: array<string, mixed>,
     *     session: array<string, mixed>,
     *     rotated_token: ?string,
     *     cookie_options: ?array<string, mixed>
     * }|null
     */
    public function validateAndRefresh(string $rawToken, string $ipAddress, string $userAgent, ?int $now = null): ?array
    {
        if (trim($rawToken) === '') {
            return null;
        }

        $tokenHash = $this->hashToken($rawToken);
        $currentTs = $now ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $currentTs);

        $stmt = $this->pdo->prepare(
            'SELECT s.id AS session_id, s.user_id, s.token_hash, s.expires_at, s.last_activity_at,
                    u.id, u.ldap_uid, u.username, u.full_name, u.email, u.faculty, u.department,
                    u.user_type, u.role, u.koha_patron_id, u.koha_cardnumber, u.koha_linked_at,
                    u.onboarding_completed, u.pdpa_consent_at, u.is_active, u.last_login_at
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $expiresTs = strtotime((string) $row['expires_at'] . ' UTC');
        if ($expiresTs === false || $expiresTs <= $currentTs) {
            $this->deleteSessionById((int) $row['session_id']);
            return null;
        }

        if ((int) ($row['is_active'] ?? 0) !== 1) {
            $this->deleteSessionById((int) $row['session_id']);
            return null;
        }

        $lastActivityTs = strtotime((string) $row['last_activity_at'] . ' UTC') ?: $currentTs;
        $newExpiresTs = $currentTs + ($this->ttlDays * 86400);
        $newExpiresSql = gmdate('Y-m-d H:i:s', $newExpiresTs);

        $shouldRotate = ($currentTs - $lastActivityTs) >= ($this->rotateIntervalMinutes * 60);
        $rotatedToken = null;
        $newTokenHash = $tokenHash;
        $cookieOptions = null;

        if ($shouldRotate) {
            $rotatedToken = bin2hex(random_bytes(32));
            $newTokenHash = $this->hashToken($rotatedToken);
            $cookieOptions = $this->buildCookieOptions($newExpiresTs);
        }

        $updateStmt = $this->pdo->prepare(
            'UPDATE user_sessions
             SET token_hash = :new_token_hash,
                 ip_address = :ip_address,
                 user_agent = :user_agent,
                 expires_at = :expires_at,
                 last_activity_at = :last_activity_at
             WHERE id = :id'
        );
        $updateStmt->bindValue(':new_token_hash', $newTokenHash, PDO::PARAM_STR);
        $updateStmt->bindValue(':ip_address', mb_substr($ipAddress, 0, 45), PDO::PARAM_STR);
        $updateStmt->bindValue(':user_agent', mb_substr($userAgent, 0, 512), PDO::PARAM_STR);
        $updateStmt->bindValue(':expires_at', $newExpiresSql, PDO::PARAM_STR);
        $updateStmt->bindValue(':last_activity_at', $nowSql, PDO::PARAM_STR);
        $updateStmt->bindValue(':id', (int) $row['session_id'], PDO::PARAM_INT);
        $updateStmt->execute();

        $user = [
            'id' => (int) $row['id'],
            'ldap_uid' => (string) $row['ldap_uid'],
            'username' => (string) $row['username'],
            'full_name' => (string) $row['full_name'],
            'email' => $row['email'],
            'faculty' => $row['faculty'],
            'department' => $row['department'],
            'user_type' => (string) $row['user_type'],
            'role' => (string) $row['role'],
            'koha_patron_id' => isset($row['koha_patron_id']) && $row['koha_patron_id'] !== null ? (int) $row['koha_patron_id'] : null,
            'koha_cardnumber' => isset($row['koha_cardnumber']) && is_string($row['koha_cardnumber']) && $row['koha_cardnumber'] !== '' ? $row['koha_cardnumber'] : null,
            'koha_linked_at' => $row['koha_linked_at'] ?? null,
            'onboarding_completed' => (bool) $row['onboarding_completed'],
            'pdpa_consent_at' => $row['pdpa_consent_at'],
            'is_active' => (bool) $row['is_active'],
            'last_login_at' => $row['last_login_at'],
        ];

        $session = [
            'id' => (int) $row['session_id'],
            'token_hash' => $newTokenHash,
            'expires_at' => $newExpiresSql,
            'last_activity_at' => $nowSql,
        ];

        return [
            'user' => $user,
            'session' => $session,
            'rotated_token' => $rotatedToken,
            'cookie_options' => $cookieOptions,
        ];
    }

    public function revokeByToken(string $rawToken): void
    {
        if (trim($rawToken) === '') {
            return;
        }

        $stmt = $this->pdo->prepare('DELETE FROM user_sessions WHERE token_hash = :token_hash');
        $stmt->bindValue(':token_hash', $this->hashToken($rawToken), PDO::PARAM_STR);
        $stmt->execute();
    }

    public function revokeAllForUser(int $userId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM user_sessions WHERE user_id = :user_id');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function purgeExpired(?int $now = null): int
    {
        $nowSql = gmdate('Y-m-d H:i:s', $now ?? time());
        $stmt = $this->pdo->prepare('DELETE FROM user_sessions WHERE expires_at <= :now');
        $stmt->bindValue(':now', $nowSql, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildCookieOptions(int $expiresTimestamp): array
    {
        return [
            'expires' => $expiresTimestamp,
            'path' => '/',
            'secure' => $this->cookieSecure,
            'httponly' => true,
            'samesite' => $this->cookieSameSite,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildClearCookieOptions(): array
    {
        return $this->buildCookieOptions((new DateTimeImmutable('-1 day'))->getTimestamp());
    }

    private function deleteSessionById(int $sessionId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM user_sessions WHERE id = :id');
        $stmt->bindValue(':id', $sessionId, PDO::PARAM_INT);
        $stmt->execute();
    }
}
