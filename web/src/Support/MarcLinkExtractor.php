<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Extracts sanitized online resource / E-Book links from MARC-in-JSON (tags 850 and 856).
 */
final class MarcLinkExtractor
{
    /**
     * Extract unique, safe HTTP(S) links from MARC tag 850 and tag 856.
     *
     * @param mixed $rawMarcJson JSON string or decoded MARC-in-JSON array
     * @return list<array{url: string, label: string, tag: string}>
     */
    public static function extract(mixed $rawMarcJson): array
    {
        $marc = null;
        if (is_string($rawMarcJson) && trim($rawMarcJson) !== '') {
            $decoded = json_decode($rawMarcJson, true);
            if (is_array($decoded)) {
                $marc = $decoded;
            }
        } elseif (is_array($rawMarcJson)) {
            $marc = $rawMarcJson;
        }

        if (!is_array($marc) || !isset($marc['fields']) || !is_array($marc['fields'])) {
            return [];
        }

        $links = [];
        $seenUrls = [];

        foreach ($marc['fields'] as $field) {
            if (!is_array($field)) {
                continue;
            }
            foreach ($field as $rawTag => $value) {
                $tag = (string) $rawTag;
                if ($tag !== '850' && $tag !== '856') {
                    continue;
                }

                $candidateUrls = [];
                $labelParts = [];

                if (is_string($value)) {
                    $url = self::normalizeSafeUrl($value);
                    if ($url !== null) {
                        $candidateUrls[] = $url;
                    }
                } elseif (is_array($value) && isset($value['subfields']) && is_array($value['subfields'])) {
                    $subfieldsByCode = [];
                    foreach ($value['subfields'] as $sf) {
                        if (!is_array($sf)) {
                            continue;
                        }
                        foreach ($sf as $code => $sfVal) {
                            $codeStr = strtolower((string) $code);
                            $valStr = trim((string) $sfVal);
                            if ($valStr === '') {
                                continue;
                            }
                            $subfieldsByCode[$codeStr][] = $valStr;
                        }
                    }

                    // Priority URL subfields: $u (standard 856/850 URI), then $a (used in some local 850 records)
                    foreach (['u', 'a'] as $urlCode) {
                        foreach ($subfieldsByCode[$urlCode] ?? [] as $rawVal) {
                            $url = self::normalizeSafeUrl($rawVal);
                            if ($url !== null) {
                                $candidateUrls[] = $url;
                            }
                        }
                    }

                    // Fallback: scan any remaining subfield containing an explicit http(s):// URL
                    if ($candidateUrls === []) {
                        foreach ($subfieldsByCode as $codeStr => $vals) {
                            if ($codeStr === 'u' || $codeStr === 'a') {
                                continue;
                            }
                            foreach ($vals as $rawVal) {
                                $url = self::normalizeSafeUrl($rawVal);
                                if ($url !== null) {
                                    $candidateUrls[] = $url;
                                }
                            }
                        }
                    }

                    // Human-readable link text: $y (link text), $z (public note), $3 (materials specified)
                    foreach (['y', 'z', '3'] as $lblCode) {
                        foreach ($subfieldsByCode[$lblCode] ?? [] as $lblVal) {
                            if (self::normalizeSafeUrl($lblVal) === null) {
                                $labelParts[] = $lblVal;
                            }
                        }
                    }
                }

                $label = $labelParts !== []
                    ? implode(' — ', array_values(array_unique($labelParts)))
                    : 'เปิดอ่าน E-Book / เอกสารออนไลน์';

                foreach ($candidateUrls as $url) {
                    $key = strtolower($url);
                    if (isset($seenUrls[$key])) {
                        continue;
                    }
                    $seenUrls[$key] = true;
                    $links[] = [
                        'url' => $url,
                        'label' => $label,
                        'tag' => $tag,
                    ];
                }
            }
        }

        return $links;
    }

    private static function normalizeSafeUrl(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Extract embedded URL if text wraps it (e.g. "URL: https://...")
        if (preg_match('/https?:\/\/[^\s<>"\']+/i', $trimmed, $m) === 1) {
            $candidate = rtrim($m[0], '.,;:)');
        } elseif (preg_match('/^www\.[^\s<>"\']+$/i', $trimmed) === 1) {
            $candidate = 'https://' . rtrim($trimmed, '.,;:)');
        } else {
            return null;
        }

        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
        $host = (string) parse_url($candidate, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $candidate;
    }
}
