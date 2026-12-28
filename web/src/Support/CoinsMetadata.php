<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Generates OpenURL 1.0 COinS (<span class="Z3988">) and Highwire Press / Dublin Core
 * <meta> tags so Zotero, Mendeley, EndNote Click, and Google Scholar can detect and
 * import bibliographic records in a single click.
 */
final class CoinsMetadata
{
    /**
     * Build the OpenURL 1.0 KEV ContextObject string for a COinS `title` attribute.
     *
     * @param array<string, mixed> $biblio
     */
    public static function buildCoinsTitle(array $biblio, string $bookUrl = ''): string
    {
        $title = self::buildFullTitle($biblio);
        if ($title === '') {
            return '';
        }

        $itemType = strtoupper(self::cleanText($biblio['item_type'] ?? null));
        $isJournal = in_array($itemType, ['SERIAL', 'JOURNAL', 'PERIODICAL'], true);
        $isThesis = in_array($itemType, ['THESIS', 'DISSERTATION'], true);

        $pairs = [
            ['url_ver', 'Z39.88-2004'],
            ['ctx_ver', 'Z39.88-2004'],
            ['rfr_id', 'info:sid/opac.ai.library'],
        ];

        if ($isJournal) {
            $pairs[] = ['rft_val_fmt', 'info:ofi/fmt:kev:mtx:journal'];
            $pairs[] = ['rft.genre', 'journal'];
            $pairs[] = ['rft.jtitle', $title];
        } elseif ($isThesis) {
            $pairs[] = ['rft_val_fmt', 'info:ofi/fmt:kev:mtx:dissertation'];
            $pairs[] = ['rft.title', $title];
        } else {
            $pairs[] = ['rft_val_fmt', 'info:ofi/fmt:kev:mtx:book'];
            $pairs[] = ['rft.genre', 'book'];
            $pairs[] = ['rft.btitle', $title];
        }

        foreach (self::extractAuthors($biblio) as $author) {
            $pairs[] = ['rft.au', $author];
        }

        $year = self::extractYear($biblio);
        if ($year !== '') {
            $pairs[] = ['rft.date', $year];
        }

        $publisher = self::cleanText($biblio['publisher'] ?? null);
        if ($publisher !== '') {
            $pairs[] = ['rft.pub', $publisher];
        }

        $edition = self::cleanText($biblio['edition'] ?? null);
        if ($edition !== '') {
            $pairs[] = ['rft.edition', $edition];
        }

        $isbn = self::cleanIdentifier($biblio['isbn'] ?? null);
        if ($isbn !== '') {
            $pairs[] = [$isJournal ? 'rft.issn' : 'rft.isbn', $isbn];
        }

        $language = self::cleanText($biblio['language'] ?? null);
        if ($language !== '') {
            $pairs[] = ['rft.language', $language];
        }

        $cleanUrl = trim($bookUrl);
        if ($cleanUrl !== '' && preg_match('/^https?:\/\//i', $cleanUrl) === 1) {
            $pairs[] = ['rft_id', $cleanUrl];
        }

        $encoded = [];
        foreach ($pairs as [$key, $value]) {
            $encoded[] = $key . '=' . rawurlencode($value);
        }

        return implode('&', $encoded);
    }

    /**
     * Render a ready-to-embed COinS `<span class="Z3988" ...></span>` HTML element.
     *
     * @param array<string, mixed> $biblio
     */
    public static function renderCoinsSpan(array $biblio, string $bookUrl = ''): string
    {
        $coinsTitle = self::buildCoinsTitle($biblio, $bookUrl);
        if ($coinsTitle === '') {
            return '';
        }

        $escaped = htmlspecialchars($coinsTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<span class="Z3988" title="' . $escaped . '" aria-hidden="true"></span>';
    }

    /**
     * Build Highwire Press (`citation_*`) and Dublin Core (`DC.*`) `<meta>` tag pairs
     * for `<head>` on individual book detail pages.
     *
     * @param array<string, mixed> $biblio
     * @return list<array{name: string, content: string}>
     */
    public static function buildHeadMetaTags(array $biblio, string $bookUrl = ''): array
    {
        $title = self::buildFullTitle($biblio);
        if ($title === '') {
            return [];
        }

        $authors = self::extractAuthors($biblio);
        $year = self::extractYear($biblio);
        $publisher = self::cleanText($biblio['publisher'] ?? null);
        $isbn = self::cleanIdentifier($biblio['isbn'] ?? null);
        $language = self::cleanText($biblio['language'] ?? null);
        $subjects = self::extractSubjects($biblio);
        $itemType = strtoupper(self::cleanText($biblio['item_type'] ?? null));
        $isJournal = in_array($itemType, ['SERIAL', 'JOURNAL', 'PERIODICAL'], true);
        $isThesis = in_array($itemType, ['THESIS', 'DISSERTATION'], true);
        $cleanUrl = trim($bookUrl);
        $hasValidUrl = $cleanUrl !== '' && preg_match('/^https?:\/\//i', $cleanUrl) === 1;

        $tags = [
            ['name' => 'citation_title', 'content' => $title],
            ['name' => 'DC.title', 'content' => $title],
        ];

        foreach ($authors as $author) {
            $tags[] = ['name' => 'citation_author', 'content' => $author];
            $tags[] = ['name' => 'DC.creator', 'content' => $author];
        }

        if ($year !== '') {
            $tags[] = ['name' => 'citation_publication_date', 'content' => $year];
            $tags[] = ['name' => 'DC.date', 'content' => $year];
        }

        if ($publisher !== '') {
            $tags[] = ['name' => 'citation_publisher', 'content' => $publisher];
            $tags[] = ['name' => 'DC.publisher', 'content' => $publisher];
        }

        if ($isbn !== '') {
            $tags[] = ['name' => $isJournal ? 'citation_issn' : 'citation_isbn', 'content' => $isbn];
            $tags[] = ['name' => 'DC.identifier', 'content' => ($isJournal ? 'ISSN:' : 'ISBN:') . $isbn];
        }

        if ($language !== '') {
            $tags[] = ['name' => 'citation_language', 'content' => $language];
            $tags[] = ['name' => 'DC.language', 'content' => $language];
        }

        if ($subjects !== []) {
            $tags[] = ['name' => 'citation_keywords', 'content' => implode('; ', array_slice($subjects, 0, 10))];
            foreach (array_slice($subjects, 0, 10) as $subject) {
                $tags[] = ['name' => 'DC.subject', 'content' => $subject];
            }
        }

        if ($hasValidUrl) {
            $tags[] = ['name' => 'citation_abstract_html_url', 'content' => $cleanUrl];
            $tags[] = ['name' => 'DC.identifier', 'content' => $cleanUrl];
        }

        $dcType = $isJournal ? 'Periodical' : ($isThesis ? 'Thesis' : 'Book');
        $tags[] = ['name' => 'DC.type', 'content' => $dcType];

        return $tags;
    }

    /**
     * @param array<string, mixed> $biblio
     */
    private static function buildFullTitle(array $biblio): string
    {
        $title = rtrim(self::cleanText($biblio['title'] ?? null), " \t\n\r\0\x0B/:;,.");
        $subtitle = rtrim(self::cleanText($biblio['subtitle'] ?? null), " \t\n\r\0\x0B/:;,.");

        if ($title === '') {
            return '';
        }

        return $subtitle !== '' ? ($title . ': ' . $subtitle) : $title;
    }

    /**
     * @param array<string, mixed> $biblio
     * @return list<string>
     */
    private static function extractAuthors(array $biblio): array
    {
        $authors = [];
        $primary = rtrim(self::cleanText($biblio['author'] ?? null), " \t\n\r\0\x0B/:;,.");
        if ($primary !== '') {
            $authors[] = $primary;
        }

        $additional = $biblio['additional_authors'] ?? [];
        if (is_string($additional) && trim($additional) !== '') {
            $decoded = json_decode($additional, true);
            $additional = is_array($decoded) ? $decoded : [];
        }
        if (is_array($additional)) {
            foreach ($additional as $entry) {
                if (is_string($entry)) {
                    $clean = rtrim(self::cleanText($entry), " \t\n\r\0\x0B/:;,.");
                    if ($clean !== '' && !in_array($clean, $authors, true)) {
                        $authors[] = $clean;
                    }
                }
            }
        }

        return $authors;
    }

    /**
     * @param array<string, mixed> $biblio
     * @return list<string>
     */
    private static function extractSubjects(array $biblio): array
    {
        $raw = $biblio['subjects'] ?? [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $clean = self::cleanText($item);
                if ($clean !== '' && !in_array($clean, $out, true)) {
                    $out[] = $clean;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $biblio
     */
    private static function extractYear(array $biblio): string
    {
        $raw = $biblio['pub_year'] ?? null;
        if ($raw === null || $raw === '') {
            return '';
        }
        if (is_int($raw) || is_numeric($raw)) {
            $year = (int) $raw;
            return $year > 0 ? (string) $year : '';
        }
        if (preg_match('/(\d{4})/', (string) $raw, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    private static function cleanIdentifier(mixed $value): string
    {
        $raw = self::cleanText($value);
        if ($raw === '') {
            return '';
        }
        // Take the first ISBN/ISSN token if multiple or parenthetical notes exist
        if (preg_match('/([0-9Xx\-]{8,20})/', $raw, $matches) === 1) {
            return trim($matches[1], '-');
        }
        return $raw;
    }

    private static function cleanText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = trim((string) $value);
        return preg_replace('/\s+/u', ' ', $str) ?? '';
    }
}
