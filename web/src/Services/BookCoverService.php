<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;

/**
 * Fetches and caches book cover images from Koha OPAC (opac-image.pl) with Open Library ISBN fallback.
 * Strictly filters out Koha's 43-byte 1x1 transparent placeholder GIF.
 */
final class BookCoverService
{
    private const POSITIVE_TTL_SECONDS = 604800; // 7 days
    private const NEGATIVE_TTL_SECONDS = 86400;  // 24 hours
    private const MIN_REAL_IMAGE_BYTES = 250;

    private readonly string $opacBaseUrl;
    private readonly bool $verifySsl;
    private readonly int $timeoutSeconds;
    private readonly string $cacheDir;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $configuredOpac = trim((string) ($config['opac_base_url'] ?? Env::getString('ILS_OPAC_BASE_URL', '')));
        if ($configuredOpac === '') {
            $configuredOpac = self::deriveOpacBaseUrl(Env::getString('ILS_BASE_URL', ''));
        }
        $this->opacBaseUrl = rtrim($configuredOpac, '/');
        $this->verifySsl = isset($config['verify_ssl']) ? (bool) $config['verify_ssl'] : Env::getBool('ILS_VERIFY_SSL', true);
        $this->timeoutSeconds = max(2, isset($config['timeout_seconds']) ? (int) $config['timeout_seconds'] : 6);

        $webRoot = dirname(__DIR__, 2);
        $this->cacheDir = (string) ($config['cache_dir'] ?? ($webRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'covers'));
    }

    /**
     * Resolve cover image bytes for a biblio record (from disk cache, Koha OPAC, or Open Library).
     *
     * @param array<string, mixed> $book
     * @return array{found: bool, bytes: string, content_type: string, source: string, cached: bool}
     */
    public function getCover(array $book, string $size = 'thumb', bool $forceRefresh = false): array
    {
        $biblioId = (int) ($book['id'] ?? 0);
        if ($biblioId <= 0) {
            return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
        }

        $safeSize = $size === 'full' ? 'full' : 'thumb';
        $this->ensureCacheDir();

        $imgPath = $this->cacheDir . DIRECTORY_SEPARATOR . $biblioId . '_' . $safeSize . '.img';
        $metaPath = $this->cacheDir . DIRECTORY_SEPARATOR . $biblioId . '_' . $safeSize . '.meta.json';
        $nonePath = $this->cacheDir . DIRECTORY_SEPARATOR . $biblioId . '_' . $safeSize . '.none';

        if (!$forceRefresh) {
            // Positive disk cache hit
            if (is_file($imgPath) && is_file($metaPath)) {
                $metaRaw = @file_get_contents($metaPath);
                $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : null;
                if (is_array($meta) && (int) ($meta['expires_at'] ?? 0) > time()) {
                    $bytes = @file_get_contents($imgPath);
                    if (is_string($bytes) && strlen($bytes) >= self::MIN_REAL_IMAGE_BYTES) {
                        return [
                            'found' => true,
                            'bytes' => $bytes,
                            'content_type' => (string) ($meta['content_type'] ?? 'image/png'),
                            'source' => (string) ($meta['source'] ?? 'cache'),
                            'cached' => true,
                        ];
                    }
                }
            }

            // Negative disk cache hit (avoid hammering Koha for books without covers)
            if (is_file($nonePath)) {
                $noneRaw = @file_get_contents($nonePath);
                $expires = is_string($noneRaw) ? (int) trim($noneRaw) : 0;
                if ($expires > time()) {
                    return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => true];
                }
            }
        }

        // 1. Primary source: Koha OPAC local cover image (opac-image.pl)
        $kohaBiblioId = trim((string) ($book['ils_biblio_id'] ?? ''));
        if ($this->opacBaseUrl !== '' && $kohaBiblioId !== '' && ctype_digit($kohaBiblioId)) {
            $kohaUrl = $this->opacBaseUrl . '/cgi-bin/koha/opac-image.pl?biblionumber=' . rawurlencode($kohaBiblioId);
            if ($safeSize === 'thumb') {
                $kohaUrl .= '&thumbnail=1';
            }
            $fetched = $this->fetchImage($kohaUrl, $this->verifySsl);
            if ($fetched['ok']) {
                $this->writePositiveCache($imgPath, $metaPath, $nonePath, $fetched['bytes'], $fetched['content_type'], 'koha');
                return [
                    'found' => true,
                    'bytes' => $fetched['bytes'],
                    'content_type' => $fetched['content_type'],
                    'source' => 'koha',
                    'cached' => false,
                ];
            }
        }

        // 2. Fallback source: Open Library Covers API by ISBN
        $rawIsbn = trim((string) ($book['isbn'] ?? ''));
        $cleanIsbn = preg_replace('/[^0-9Xx]/', '', $rawIsbn) ?? '';
        if (strlen($cleanIsbn) === 10 || strlen($cleanIsbn) === 13) {
            $olSize = $safeSize === 'full' ? 'L' : 'M';
            $olUrl = 'https://covers.openlibrary.org/b/isbn/' . rawurlencode($cleanIsbn) . '-' . $olSize . '.jpg?default=false';
            $fetched = $this->fetchImage($olUrl, true, 4);
            if ($fetched['ok']) {
                $this->writePositiveCache($imgPath, $metaPath, $nonePath, $fetched['bytes'], $fetched['content_type'], 'openlibrary');
                return [
                    'found' => true,
                    'bytes' => $fetched['bytes'],
                    'content_type' => $fetched['content_type'],
                    'source' => 'openlibrary',
                    'cached' => false,
                ];
            }
        }

        // Cache negative lookup for 24h
        @file_put_contents($nonePath, (string) (time() + self::NEGATIVE_TTL_SECONDS));
        @unlink($imgPath);
        @unlink($metaPath);

        return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
    }

    /**
     * @return array{ok: bool, bytes: string, content_type: string}
     */
    private function fetchImage(string $url, bool $verifySsl, ?int $timeoutOverride = null): array
    {
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        $timeout = $timeoutOverride ?? $this->timeoutSeconds;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_USERAGENT => 'AI-OPAC-CoverProxy/1.0',
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $rawType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($body) || $status !== 200) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        // Filter out Koha's 43-byte 1x1 transparent GIF and any tiny/corrupt payloads
        if (strlen($body) < self::MIN_REAL_IMAGE_BYTES || strlen($body) > 5 * 1024 * 1024) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        $mime = strtolower(trim(explode(';', $rawType, 2)[0]));
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/jpg', 'image/webp', 'image/gif'], true)) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }

        return ['ok' => true, 'bytes' => $body, 'content_type' => $mime];
    }

    private function writePositiveCache(
        string $imgPath,
        string $metaPath,
        string $nonePath,
        string $bytes,
        string $contentType,
        string $source
    ): void {
        @file_put_contents($imgPath, $bytes);
        @file_put_contents($metaPath, json_encode([
            'content_type' => $contentType,
            'source' => $source,
            'expires_at' => time() + self::POSITIVE_TTL_SECONDS,
        ], JSON_UNESCAPED_SLASHES));
        @unlink($nonePath);
    }

    private function ensureCacheDir(): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0750, true);
        }
        $htaccess = $this->cacheDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes -ExecCGI\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n");
        }
    }

    private static function deriveOpacBaseUrl(string $ilsBaseUrl): string
    {
        $trimmed = trim($ilsBaseUrl);
        if ($trimmed === '') {
            return '';
        }
        $parsed = parse_url($trimmed);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return '';
        }
        $scheme = (string) ($parsed['scheme'] ?? 'https');
        $host = (string) $parsed['host'];
        $port = isset($parsed['port']) ? (':' . $parsed['port']) : '';
        if (str_starts_with(strtolower($host), 'staff')) {
            $host = 'opac' . substr($host, 5);
        }
        return $scheme . '://' . $host . $port;
    }
}
