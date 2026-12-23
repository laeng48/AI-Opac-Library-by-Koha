<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use LDAP\Connection;
use RuntimeException;

class LdapAuthService
{
    private readonly string $host;
    private readonly int $port;
    private readonly bool $useSsl;
    private readonly bool $useTls;
    private readonly string $baseDn;
    private readonly string $bindDn;
    private readonly string $bindPassword;
    private readonly string $userFilter;
    private readonly string $adminGroupDn;
    private readonly string $attrUsername;
    private readonly string $attrFullname;
    private readonly string $attrEmail;
    private readonly string $attrFaculty;
    private readonly string $attrDepartment;
    private readonly string $attrUserType;
    private readonly int $timeoutSeconds;
    private readonly int $maxRetries;

    /**
     * @param array<string, mixed> $config Optional overrides (defaults read from .env)
     */
    public function __construct(array $config = [])
    {
        $this->useSsl = isset($config['use_ssl']) ? (bool) $config['use_ssl'] : Env::getBool('LDAP_USE_SSL', false);
        $this->useTls = isset($config['use_tls']) ? (bool) $config['use_tls'] : Env::getBool('LDAP_USE_TLS', false);
        $this->host = (string) ($config['host'] ?? Env::getString('LDAP_HOST', ''));
        $defaultPort = $this->useSsl ? 636 : 389;
        $this->port = isset($config['port']) ? (int) $config['port'] : Env::getInt('LDAP_PORT', $defaultPort);
        $this->baseDn = (string) ($config['base_dn'] ?? Env::getString('LDAP_BASE_DN', ''));
        $this->bindDn = (string) ($config['bind_dn'] ?? Env::getString('LDAP_BIND_DN', ''));
        $this->bindPassword = (string) ($config['bind_password'] ?? Env::getString('LDAP_BIND_PASSWORD', ''));
        $this->userFilter = (string) ($config['user_filter'] ?? Env::getString('LDAP_USER_FILTER', '(|(uid=%s)(sAMAccountName=%s))'));
        $this->adminGroupDn = (string) ($config['admin_group_dn'] ?? Env::getString('LDAP_ADMIN_GROUP_DN', ''));
        $this->attrUsername = strtolower((string) ($config['attr_username'] ?? Env::getString('LDAP_ATTR_USERNAME', 'uid')));
        $this->attrFullname = strtolower((string) ($config['attr_fullname'] ?? Env::getString('LDAP_ATTR_FULLNAME', 'cn')));
        $this->attrEmail = strtolower((string) ($config['attr_email'] ?? Env::getString('LDAP_ATTR_EMAIL', 'mail')));
        $this->attrFaculty = strtolower((string) ($config['attr_faculty'] ?? Env::getString('LDAP_ATTR_FACULTY', 'ou')));
        $this->attrDepartment = strtolower((string) ($config['attr_department'] ?? Env::getString('LDAP_ATTR_DEPARTMENT', 'department')));
        $this->attrUserType = strtolower((string) ($config['attr_user_type'] ?? Env::getString('LDAP_ATTR_USER_TYPE', 'eduPersonAffiliation')));
        $this->timeoutSeconds = max(1, isset($config['timeout']) ? (int) $config['timeout'] : Env::getInt('LDAP_TIMEOUT', 5));
        $this->maxRetries = max(1, isset($config['max_retries']) ? (int) $config['max_retries'] : 2);
    }

    /**
     * Authenticate user credentials against university LDAP/LDAPS server.
     *
     * @return array{
     *     ldap_uid: string,
     *     username: string,
     *     full_name: string,
     *     email: ?string,
     *     faculty: ?string,
     *     department: ?string,
     *     user_type: string,
     *     role: string
     * }|null Returns mapped LDAP profile on success, null on invalid credentials.
     *
     * @throws RuntimeException When LDAP extension/configuration/server is unavailable.
     */
    public function authenticate(string $username, string $password): ?array
    {
        $cleanUsername = trim($username);
        // Reject empty password to prevent anonymous LDAP bind bypass
        if ($cleanUsername === '' || $password === '') {
            return null;
        }

        if (!extension_loaded('ldap')) {
            throw new RuntimeException('PHP ext-ldap extension is not loaded.');
        }

        if ($this->host === '' || $this->baseDn === '') {
            throw new RuntimeException('LDAP_HOST and LDAP_BASE_DN must be configured in environment.');
        }

        $lastError = null;
        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            try {
                return $this->attemptAuthenticate($cleanUsername, $password);
            } catch (RuntimeException $e) {
                $lastError = $e;
                if ($attempt < $this->maxRetries) {
                    usleep(150_000 * $attempt);
                }
            }
        }

        throw $lastError ?? new RuntimeException('LDAP authentication failed due to connection error.');
    }

    /**
     * Check LDAP extension and server reachability for health diagnostics.
     *
     * @return array{configured: bool, extension_loaded: bool, reachable: bool, message: string}
     */
    public function checkHealth(): array
    {
        $extLoaded = extension_loaded('ldap');
        $configured = $this->host !== '' && $this->baseDn !== '';

        if (!$extLoaded) {
            return [
                'configured' => $configured,
                'extension_loaded' => false,
                'reachable' => false,
                'message' => 'ext-ldap not loaded',
            ];
        }

        if (!$configured) {
            return [
                'configured' => false,
                'extension_loaded' => true,
                'reachable' => false,
                'message' => 'LDAP_HOST or LDAP_BASE_DN not configured',
            ];
        }

        $hosts = $this->parseHosts();
        $lastMessage = 'LDAP bind failed';

        foreach ($hosts as $targetHost) {
            $conn = null;
            try {
                $conn = $this->openConnection($targetHost);
                $bound = $this->bindDn !== ''
                    ? @ldap_bind($conn, $this->bindDn, $this->bindPassword)
                    : @ldap_bind($conn);

                if ($bound === true) {
                    return [
                        'configured' => true,
                        'extension_loaded' => true,
                        'reachable' => true,
                        'message' => 'ok (' . $targetHost . ')',
                    ];
                }
                $lastMessage = 'LDAP bind failed (' . $targetHost . '): ' . ldap_error($conn);
            } catch (RuntimeException $e) {
                $lastMessage = $e->getMessage();
            } finally {
                if ($conn instanceof Connection) {
                    @ldap_unbind($conn);
                }
            }
        }

        return [
            'configured' => true,
            'extension_loaded' => true,
            'reachable' => false,
            'message' => $lastMessage,
        ];
    }

    /**
     * @return array{
     *     ldap_uid: string,
     *     username: string,
     *     full_name: string,
     *     email: ?string,
     *     faculty: ?string,
     *     department: ?string,
     *     user_type: string,
     *     role: string
     * }|null
     */
    private function attemptAuthenticate(string $username, string $password): ?array
    {
        $conn = null;
        $lastBindError = null;
        foreach ($this->parseHosts() as $targetHost) {
            try {
                $candidate = $this->openConnection($targetHost);
                $bound = $this->bindDn !== ''
                    ? @ldap_bind($candidate, $this->bindDn, $this->bindPassword)
                    : @ldap_bind($candidate);
                if ($bound) {
                    $conn = $candidate;
                    break;
                }
                $lastBindError = new RuntimeException('LDAP service account bind failed (' . $targetHost . '): ' . ldap_error($candidate));
                @ldap_unbind($candidate);
            } catch (RuntimeException $e) {
                $lastBindError = $e;
            }
        }

        if (!$conn instanceof Connection) {
            throw $lastBindError ?? new RuntimeException('LDAP connection failed.');
        }

        try {
            $escapedUsername = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
            $filter = str_replace('%s', $escapedUsername, $this->userFilter);

            $attributes = array_values(array_unique([
                $this->attrUsername,
                $this->attrFullname,
                $this->attrEmail,
                $this->attrFaculty,
                $this->attrDepartment,
                $this->attrUserType,
                'uid',
                'samaccountname',
                'userprincipalname',
                'cn',
                'displayname',
                'company',
                'ou',
                'memberof',
            ]));

            $entry = null;
            $lastSearchError = null;
            foreach ($this->parseBaseDns() as $searchBaseDn) {
                $search = @ldap_search(
                    $conn,
                    $searchBaseDn,
                    $filter,
                    $attributes,
                    0,
                    2,
                    $this->timeoutSeconds
                );

                if ($search === false) {
                    $errno = ldap_errno($conn);
                    // 32 = LDAP_NO_SUCH_OBJECT (OU may not exist on all servers)
                    if ($errno === 32) {
                        continue;
                    }
                    $lastSearchError = ldap_error($conn);
                    continue;
                }

                $entries = @ldap_get_entries($conn, $search);
                if (is_array($entries) && (int) ($entries['count'] ?? 0) === 1) {
                    $entry = $entries[0];
                    break;
                }
            }

            if ($entry === null) {
                if ($lastSearchError !== null) {
                    throw new RuntimeException('LDAP directory search failed: ' . $lastSearchError);
                }
                return null;
            }
            $userDn = is_string($entry['dn'] ?? null) ? $entry['dn'] : '';
            if ($userDn === '') {
                return null;
            }

            // Verify the user's actual password by binding as their DN
            if (!@ldap_bind($conn, $userDn, $password)) {
                $errno = ldap_errno($conn);
                // 49 = LDAP_INVALID_CREDENTIALS
                if ($errno === 49) {
                    return null;
                }
                throw new RuntimeException('LDAP user bind error: ' . ldap_error($conn));
            }

            return $this->mapLdapEntry($entry, $username);
        } finally {
            @ldap_unbind($conn);
        }
    }

    /**
     * @return list<string>
     */
    private function parseHosts(): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $this->host)), static fn (string $h): bool => $h !== ''));
        return $parts !== [] ? $parts : [$this->host];
    }

    /**
     * @return list<string>
     */
    private function parseBaseDns(): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(';', $this->baseDn)), static fn (string $dn): bool => $dn !== ''));
        return $parts !== [] ? $parts : [$this->baseDn];
    }

    private function openConnection(?string $targetHost = null): Connection
    {
        $host = $targetHost ?? $this->parseHosts()[0];
        $scheme = $this->useSsl ? 'ldaps' : 'ldap';
        $uri = str_contains($host, '://')
            ? $host
            : sprintf('%s://%s:%d', $scheme, $host, $this->port);

        $conn = @ldap_connect($uri);
        if ($conn === false) {
            throw new RuntimeException('Unable to initialize LDAP connection.');
        }

        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $this->timeoutSeconds);
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $this->timeoutSeconds);

        if ($this->useTls && !$this->useSsl) {
            if (!@ldap_start_tls($conn)) {
                $err = ldap_error($conn);
                @ldap_unbind($conn);
                throw new RuntimeException('LDAP StartTLS failed: ' . $err);
            }
        }

        return $conn;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{
     *     ldap_uid: string,
     *     username: string,
     *     full_name: string,
     *     email: ?string,
     *     faculty: ?string,
     *     department: ?string,
     *     user_type: string,
     *     role: string
     * }
     */
    private function mapLdapEntry(array $entry, string $fallbackUsername): array
    {
        $mappedUsername = $this->extractFirstAttr($entry, $this->attrUsername)
            ?? $this->extractFirstAttr($entry, 'uid')
            ?? $this->extractFirstAttr($entry, 'samaccountname')
            ?? $fallbackUsername;

        $fullName = $this->extractFirstAttr($entry, $this->attrFullname)
            ?? $this->extractFirstAttr($entry, 'displayname')
            ?? $this->extractFirstAttr($entry, 'cn')
            ?? $mappedUsername;

        $email = $this->extractFirstAttr($entry, $this->attrEmail)
            ?? $this->extractFirstAttr($entry, 'userprincipalname');
        $department = $this->extractFirstAttr($entry, $this->attrDepartment);
        $userDn = is_string($entry['dn'] ?? null) ? $entry['dn'] : '';
        $dnOus = $this->extractOusFromDn($userDn);

        $faculty = $this->extractFirstAttr($entry, $this->attrFaculty)
            ?? $this->extractFirstAttr($entry, 'ou')
            ?? $this->extractFirstAttr($entry, 'company')
            ?? ($dnOus[0] ?? $department);

        $rawUserType = $this->extractFirstAttr($entry, $this->attrUserType);
        $userType = $rawUserType !== null
            ? strtolower($rawUserType)
            : $this->inferUserTypeFromOus($dnOus);

        $role = 'member';
        if ($this->adminGroupDn !== '' && isset($entry['memberof']) && is_array($entry['memberof'])) {
            $count = (int) ($entry['memberof']['count'] ?? 0);
            for ($i = 0; $i < $count; $i++) {
                $groupDn = (string) ($entry['memberof'][$i] ?? '');
                if (strcasecmp($groupDn, $this->adminGroupDn) === 0) {
                    $role = 'admin';
                    break;
                }
            }
        }

        return [
            'ldap_uid' => $mappedUsername,
            'username' => $mappedUsername,
            'full_name' => $fullName,
            'email' => $email,
            'faculty' => $faculty,
            'department' => $department,
            'user_type' => $userType !== '' ? $userType : 'student',
            'role' => $role,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function extractFirstAttr(array $entry, string $attr): ?string
    {
        $key = strtolower($attr);
        if (!isset($entry[$key]) || !is_array($entry[$key])) {
            return null;
        }

        $value = $entry[$key][0] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Extract OU values from an LDAP Distinguished Name (innermost first).
     *
     * @return list<string>
     */
    private function extractOusFromDn(string $dn): array
    {
        if ($dn === '' || !preg_match_all('/(?:^|,)OU=([^,]+)/i', $dn, $matches)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $matches[1]), static fn (string $v): bool => $v !== ''));
    }

    /**
     * Infer user_type from Active Directory OU hierarchy when eduPersonAffiliation is absent.
     *
     * @param list<string> $ous
     */
    private function inferUserTypeFromOus(array $ous): string
    {
        foreach ($ous as $ou) {
            $lower = strtolower($ou);
            if (str_contains($lower, 'student')) {
                return 'student';
            }
            if (str_contains($lower, 'school') || str_contains($lower, 'faculty')) {
                return 'faculty';
            }
            if (str_contains($lower, 'office') || str_contains($lower, 'staff')) {
                return 'staff';
            }
        }

        return 'member';
    }
}
