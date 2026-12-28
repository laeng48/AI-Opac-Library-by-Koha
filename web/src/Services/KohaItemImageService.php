<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;

/**
 * Fetches and caches Koha item-level images (e.g. shelf/floor maps uploaded per item in Koha)
 * via Koha OPAC `opac-image.pl?itemnumber={item_id}` or item-level image URI (`952$u`).
 * Strictly filters out Koha's 43-byte 1x1 transparent placeholder GIF.
 */
class KohaItemImageService
{
    private const POSITIVE_TTL_SECONDS = 604800; // 7 days
    private const NEGATIVE_TTL_SECONDS = 43200;  // 12 hours
    private const MIN_REAL_IMAGE_BYTES = 250;
    private const MAX_ITEMS_PER_BIBLIO = 6;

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
            $configuredOpac = BookCoverService::deriveOpacBaseUrl(Env::getString('ILS_BASE_URL', ''));
        }
        $this->opacBaseUrl = rtrim($configuredOpac, '/');
        $this->verifySsl = isset($config['verify_ssl']) ? (bool) $config['verify_ssl'] : Env::getBool('ILS_VERIFY_SSL', true);
        $this->timeoutSeconds = max(2, isset($config['timeout_seconds']) ? (int) $config['timeout_seconds'] : 5);

        $webRoot = dirname(__DIR__, 2);
        $this->cacheDir = (string) ($config['cache_dir'] ?? ($webRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'shelf-maps'));
    }

    /**
     * Resolve image bytes for a single Koha item (`itemnumber`) or optional item image URI.
     *
     * @return array{found: bool, bytes: string, content_type: string, source: string, cached: bool}
     */
    public function getItemImage(int $itemId, ?string $itemUri = null, bool $forceRefresh = false): array
    {
        if ($itemId <= 0) {
            return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
        }

        $this->ensureCacheDir();

        $imgPath = $this->cacheDir . DIRECTORY_SEPARATOR . 'item_' . $itemId . '.img';
        $metaPath = $this->cacheDir . DIRECTORY_SEPARATOR . 'item_' . $itemId . '.meta.json';
        $nonePath = $this->cacheDir . DIRECTORY_SEPARATOR . 'item_' . $itemId . '.none';

        if (!$forceRefresh) {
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
                            'source' => (string) ($meta['source'] ?? 'koha_item'),
                            'cached' => true,
                        ];
                    }
                }
            }

            if (is_file($nonePath)) {
                $noneRaw = @file_get_contents($nonePath);
                $expires = is_string($noneRaw) ? (int) trim($noneRaw) : 0;
                if ($expires > time()) {
                    return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => true];
                }
            }
        }

        // 1. Primary source: Koha OPAC item-level local image (opac-image.pl?itemnumber=...)
        if ($this->opacBaseUrl !== '') {
            $kohaUrl = $this->opacBaseUrl . '/cgi-bin/koha/opac-image.pl?itemnumber=' . rawurlencode((string) $itemId);
            $fetched = $this->fetchImage($kohaUrl, $this->verifySsl);
            if ($fetched['ok']) {
                $this->writePositiveCache($imgPath, $metaPath, $nonePath, $fetched['bytes'], $fetched['content_type'], 'koha_item');
                return [
                    'found' => true,
                    'bytes' => $fetched['bytes'],
                    'content_type' => $fetched['content_type'],
                    'source' => 'koha_item',
                    'cached' => false,
                ];
            }
        }

        // 2. Secondary source: Direct image URL stored in Koha item URI (MARC 952$u)
        $safeUri = $this->sanitizeItemImageUri($itemUri);
        if ($safeUri !== null) {
            $fetched = $this->fetchImage($safeUri, $this->verifySsl);
            if ($fetched['ok']) {
                $this->writePositiveCache($imgPath, $metaPath, $nonePath, $fetched['bytes'], $fetched['content_type'], 'item_uri');
                return [
                    'found' => true,
                    'bytes' => $fetched['bytes'],
                    'content_type' => $fetched['content_type'],
                    'source' => 'item_uri',
                    'cached' => false,
                ];
            }
        }

        @file_put_contents($nonePath, (string) (time() + self::NEGATIVE_TTL_SECONDS));
        @unlink($imgPath);
        @unlink($metaPath);

        return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
    }

    /**
     * Resolve a Koha shelving-location floor map image (e.g. `{opac_base_url}/map/{location}.gif`, `.png`, `.jpg`).
     * Cached on disk by location code so all books on the same shelf share one cached image.
     *
     * @return array{found: bool, bytes: string, content_type: string, source: string, cached: bool}
     */
    public function getLocationMapImage(string $locationCode, bool $forceRefresh = false): array
    {
        $cleanLoc = trim($locationCode);
        if ($cleanLoc === '' || preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $cleanLoc) !== 1) {
            return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
        }

        $this->ensureCacheDir();

        $safeFileKey = 'loc_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $cleanLoc);
        $imgPath = $this->cacheDir . DIRECTORY_SEPARATOR . $safeFileKey . '.img';
        $metaPath = $this->cacheDir . DIRECTORY_SEPARATOR . $safeFileKey . '.meta.json';
        $nonePath = $this->cacheDir . DIRECTORY_SEPARATOR . $safeFileKey . '.none';

        if (!$forceRefresh) {
            if (is_file($imgPath) && is_file($metaPath)) {
                $metaRaw = @file_get_contents($metaPath);
                $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : null;
                if (is_array($meta) && (int) ($meta['expires_at'] ?? 0) > time()) {
                    $bytes = @file_get_contents($imgPath);
                    if (is_string($bytes) && strlen($bytes) >= self::MIN_REAL_IMAGE_BYTES) {
                        return [
                            'found' => true,
                            'bytes' => $bytes,
                            'content_type' => (string) ($meta['content_type'] ?? 'image/gif'),
                            'source' => (string) ($meta['source'] ?? 'koha_location_map'),
                            'cached' => true,
                        ];
                    }
                }
            }

            if (is_file($nonePath)) {
                $noneRaw = @file_get_contents($nonePath);
                $expires = is_string($noneRaw) ? (int) trim($noneRaw) : 0;
                if ($expires > time()) {
                    return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => true];
                }
            }
        }

        if ($this->opacBaseUrl !== '') {
            $customTemplate = trim(Env::getString('ILS_SHELF_MAP_URL_TEMPLATE', ''));
            $candidates = [];
            if ($customTemplate !== '' && str_contains($customTemplate, '{location}')) {
                $candidates[] = str_replace('{location}', rawurlencode($cleanLoc), $customTemplate);
            } else {
                foreach (['gif', 'png', 'jpg'] as $ext) {
                    $candidates[] = $this->opacBaseUrl . '/map/' . rawurlencode($cleanLoc) . '.' . $ext;
                }
            }

            foreach ($candidates as $url) {
                $fetched = $this->fetchImage($url, $this->verifySsl);
                if ($fetched['ok']) {
                    $this->writePositiveCache($imgPath, $metaPath, $nonePath, $fetched['bytes'], $fetched['content_type'], 'koha_location_map');
                    return [
                        'found' => true,
                        'bytes' => $fetched['bytes'],
                        'content_type' => $fetched['content_type'],
                        'source' => 'koha_location_map',
                        'cached' => false,
                    ];
                }
            }
        }

        @file_put_contents($nonePath, (string) (time() + self::NEGATIVE_TTL_SECONDS));
        @unlink($imgPath);
        @unlink($metaPath);

        return ['found' => false, 'bytes' => '', 'content_type' => '', 'source' => 'none', 'cached' => false];
    }

    /**
     * Probe Koha items belonging to a biblio and return metadata for items that have
     * a real shelf map image (via Koha `/map/{location}.gif|png|jpg`, `opac-image.pl?itemnumber=...`,
     * or item URI `952$u`).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function resolveItemMapsForBiblio(array $items, bool $forceRefresh = false): array
    {
        $maps = [];
        $seenLocations = [];
        $seenItemIds = [];
        $locChecks = 0;
        $itemChecks = 0;

        // 1. Primary: Check Koha shelving location maps (/map/{location}.gif|.png|.jpg)
        foreach ($items as $item) {
            if (!is_array($item) || $locChecks >= self::MAX_ITEMS_PER_BIBLIO) {
                break;
            }
            $locCode = trim((string) ($item['location'] ?? ''));
            if ($locCode === '' || isset($seenLocations[$locCode])) {
                continue;
            }
            $seenLocations[$locCode] = true;
            $locChecks++;

            $locRes = $this->getLocationMapImage($locCode, $forceRefresh);
            if ($locRes['found']) {
                $maps[] = [
                    'item_id' => isset($item['item_id']) && is_numeric($item['item_id']) ? (int) $item['item_id'] : 0,
                    'barcode' => (string) ($item['barcode'] ?? ''),
                    'call_number' => (string) ($item['call_number'] ?? ''),
                    'library' => (string) ($item['library'] ?? ''),
                    'library_name' => (string) ($item['library_name'] ?? ''),
                    'location' => $locCode,
                    'source' => $locRes['source'],
                    'image_url' => '/api/v1/shelf-maps/location/' . rawurlencode($locCode),
                ];
            }
        }

        // If location maps were found, return them right away without extra per-item network calls
        if ($maps !== []) {
            return $maps;
        }

        // 2. Fallback: Check per-item Koha cover/map images (opac-image.pl?itemnumber=...) & item URI (952$u)
        foreach ($items as $item) {
            if (!is_array($item) || $itemChecks >= self::MAX_ITEMS_PER_BIBLIO) {
                break;
            }
            $itemId = isset($item['item_id']) && is_numeric($item['item_id']) ? (int) $item['item_id'] : 0;
            if ($itemId <= 0 || isset($seenItemIds[$itemId])) {
                continue;
            }
            $seenItemIds[$itemId] = true;
            $itemChecks++;

            $itemUri = is_string($item['uri'] ?? null) ? trim($item['uri']) : null;
            $res = $this->getItemImage($itemId, $itemUri, $forceRefresh);
            if ($res['found']) {
                $maps[] = [
                    'item_id' => $itemId,
                    'barcode' => (string) ($item['barcode'] ?? ''),
                    'call_number' => (string) ($item['call_number'] ?? ''),
                    'library' => (string) ($item['library'] ?? ''),
                    'library_name' => (string) ($item['library_name'] ?? ''),
                    'location' => (string) ($item['location'] ?? ''),
                    'source' => $res['source'],
                    'image_url' => '/api/v1/items/' . $itemId . '/image',
                ];
            }
        }

        return $maps;
    }

    /**
     * Validate an optional item-level URI so only safe HTTP(S) image links are fetched.
     */
    public function sanitizeItemImageUri(?string $uri): ?string
    {
        if ($uri === null) {
            return null;
        }
        $clean = trim($uri);
        if ($clean === '' || preg_match('/^https?:\/\//i', $clean) !== 1) {
            return null;
        }

        $parsed = parse_url($clean);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return null;
        }
        $host = strtolower((string) $parsed['host']);
        $path = strtolower((string) ($parsed['path'] ?? ''));

        // Must look like an image file or Koha opac-image.pl
        $looksLikeImage = preg_match('/\.(png|jpe?g|webp|gif)$/i', $path) === 1
            || str_contains($path, 'opac-image.pl');
        if (!$looksLikeImage) {
            return null;
        }

        // Prevent SSRF to loopback / cloud metadata IPs unless it matches configured Koha OPAC host
        $opacHost = strtolower((string) (parse_url($this->opacBaseUrl, PHP_URL_HOST) ?? ''));
        if ($host !== $opacHost && in_array($host, ['localhost', '127.0.0.1', '::1', '169.254.169.254'], true)) {
            return null;
        }

        return $clean;
    }

    /**
     * Perform HTTP GET for image bytes. Protected so unit tests can stub cleanly.
     *
     * @return array{ok: bool, bytes: string, content_type: string}
     */
    protected function fetchImage(string $url, bool $verifySsl): array
    {
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_USERAGENT => 'AI-OPAC-ShelfMapProxy/1.0',
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $rawType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if (!is_string($body) || $status !== 200 || strlen($body) < self::MIN_REAL_IMAGE_BYTES) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        $mime = strtolower(trim(explode(';', $rawType)[0]));
        if (!str_starts_with($mime, 'image/')) {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        // Reject SVG from remote sources to prevent embedded script XSS
        if ($mime === 'image/svg+xml') {
            return ['ok' => false, 'bytes' => '', 'content_type' => ''];
        }

        return [
            'ok' => true,
            'bytes' => $body,
            'content_type' => $mime,
        ];
    }

    private function ensureCacheDir(): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0750, true);
        }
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
        @file_put_contents($metaPath, (string) json_encode([
            'content_type' => $contentType,
            'source' => $source,
            'expires_at' => time() + self::POSITIVE_TTL_SECONDS,
        ]));
        @unlink($nonePath);
    }
}
