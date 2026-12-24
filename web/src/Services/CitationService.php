<?php

declare(strict_types=1);

namespace App\Services;

final class CitationService
{
    /**
     * Generate all citation formats for a single biblio record.
     *
     * @param array<string, mixed> $biblio
     * @return array{
     *     apa: string,
     *     mla: string,
     *     chicago: string,
     *     ieee: string,
     *     bibtex: string,
     *     ris: string
     * }
     */
    public function generateAll(array $biblio): array
    {
        return [
            'apa' => $this->formatApa($biblio),
            'mla' => $this->formatMla($biblio),
            'chicago' => $this->formatChicago($biblio),
            'ieee' => $this->formatIeee($biblio),
            'bibtex' => $this->formatBibtex($biblio),
            'ris' => $this->formatRis($biblio),
        ];
    }

    /**
     * APA 7th Edition citation.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatApa(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);
        $isbn = $this->cleanText($biblio['isbn'] ?? null);

        $isThai = $this->isThaiRecord($biblio, $authors, $title);
        $yearStr = $year !== '' ? $year : ($isThai ? 'ม.ป.ป.' : 'n.d.');

        $parts = [];
        if ($authors !== []) {
            $formattedAuthors = array_map(
                fn (string $a): string => $this->formatAuthorApa($a),
                $authors
            );
            $parts[] = $this->ensurePeriod($this->joinAuthors($formattedAuthors, $isThai ? ' และ ' : ', & ', $isThai ? ', ' : ', '));
            $parts[] = '(' . $yearStr . ').';
            $titlePart = $title;
            if ($edition !== '') {
                $titlePart .= ' (' . $edition . ')';
            }
            $parts[] = $this->ensurePeriod($titlePart);
        } else {
            $titlePart = $title;
            if ($edition !== '') {
                $titlePart .= ' (' . $edition . ')';
            }
            $parts[] = $this->ensurePeriod($titlePart);
            $parts[] = '(' . $yearStr . ').';
        }

        if ($publisher !== '') {
            $parts[] = $this->ensurePeriod($publisher);
        } elseif ($isbn !== '') {
            $parts[] = 'ISBN ' . $isbn . '.';
        }

        return trim(implode(' ', $parts));
    }

    /**
     * MLA 9th Edition citation.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatMla(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);

        $isThai = $this->isThaiRecord($biblio, $authors, $title);
        $parts = [];

        if ($authors !== []) {
            $first = $this->formatAuthorInverted($authors[0]);
            if (count($authors) === 1) {
                $parts[] = $this->ensurePeriod($first);
            } elseif (count($authors) === 2) {
                $second = $this->formatAuthorNatural($authors[1]);
                $conj = $isThai ? ' และ ' : ', and ';
                $parts[] = $this->ensurePeriod($first . $conj . $second);
            } else {
                $parts[] = $this->ensurePeriod($first . ($isThai ? ' และคณะ' : ', et al'));
            }
        }

        $parts[] = $this->ensurePeriod($title);

        $pubSegment = [];
        if ($edition !== '') {
            $pubSegment[] = $edition;
        }
        if ($publisher !== '') {
            $pubSegment[] = $publisher;
        }
        if ($year !== '') {
            $pubSegment[] = $year;
        }

        if ($pubSegment !== []) {
            $parts[] = $this->ensurePeriod(implode(', ', $pubSegment));
        }

        return trim(implode(' ', $parts));
    }

    /**
     * Chicago 17th Edition (Bibliography) citation.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatChicago(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);

        $isThai = $this->isThaiRecord($biblio, $authors, $title);
        $parts = [];

        if ($authors !== []) {
            $formatted = [$this->formatAuthorInverted($authors[0])];
            for ($i = 1, $n = count($authors); $i < $n; $i++) {
                $formatted[] = $this->formatAuthorNatural($authors[$i]);
            }
            $parts[] = $this->ensurePeriod(
                $this->joinAuthors($formatted, $isThai ? ' และ ' : ', and ', ', ')
            );
        }

        $parts[] = $this->ensurePeriod($title);

        if ($edition !== '') {
            $parts[] = $this->ensurePeriod($edition);
        }

        $pubParts = [];
        if ($publisher !== '') {
            $pubParts[] = $publisher;
        }
        if ($year !== '') {
            $pubParts[] = $year;
        }
        if ($pubParts !== []) {
            $parts[] = $this->ensurePeriod(implode(', ', $pubParts));
        }

        return trim(implode(' ', $parts));
    }

    /**
     * IEEE style citation.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatIeee(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);

        $isThai = $this->isThaiRecord($biblio, $authors, $title);
        $segments = [];

        if ($authors !== []) {
            $formatted = array_map(
                fn (string $a): string => $this->formatAuthorIeee($a),
                $authors
            );
            $segments[] = $this->joinAuthors($formatted, $isThai ? ' และ ' : ', and ', ', ');
        }

        $segments[] = $title;

        if ($edition !== '') {
            $segments[] = $edition;
        }
        if ($publisher !== '') {
            $segments[] = $publisher;
        }
        if ($year !== '') {
            $segments[] = $year;
        }

        return $this->ensurePeriod(implode(', ', $segments));
    }

    /**
     * BibTeX (.bib) entry.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatBibtex(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $isbn = $this->cleanText($biblio['isbn'] ?? null);
        $callNumber = $this->cleanText($biblio['call_number'] ?? null);
        $language = $this->cleanText($biblio['language'] ?? null);

        $itemType = strtoupper($this->cleanText($biblio['item_type'] ?? null));
        $entryType = match ($itemType) {
            'SERIAL', 'JOURNAL', 'PERIODICAL' => 'article',
            'THESIS', 'DISSERTATION' => 'phdthesis',
            default => 'book',
        };

        $citeKey = $this->buildBibtexKey($biblio, $authors, $year);
        $fields = [];

        if ($authors !== []) {
            $escapedAuthors = array_map(fn (string $a): string => $this->escapeBibtex($a), $authors);
            $fields['author'] = implode(' and ', $escapedAuthors);
        }
        $fields['title'] = $this->escapeBibtex($title);
        if ($publisher !== '') {
            $fields['publisher'] = $this->escapeBibtex($publisher);
        }
        if ($year !== '') {
            $fields['year'] = $this->escapeBibtex($year);
        }
        if ($edition !== '') {
            $fields['edition'] = $this->escapeBibtex($edition);
        }
        if ($isbn !== '') {
            $fields['isbn'] = $this->escapeBibtex($isbn);
        }
        if ($language !== '') {
            $fields['language'] = $this->escapeBibtex($language);
        }
        if ($callNumber !== '') {
            $fields['note'] = $this->escapeBibtex('Call Number: ' . $callNumber);
        }

        $lines = ['@' . $entryType . '{' . $citeKey . ','];
        $keys = array_keys($fields);
        $lastIdx = count($keys) - 1;
        foreach ($keys as $idx => $key) {
            $comma = $idx < $lastIdx ? ',' : '';
            $lines[] = '  ' . $key . ' = {' . $fields[$key] . '}' . $comma;
        }
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * RIS (.ris) entry.
     *
     * @param array<string, mixed> $biblio
     */
    public function formatRis(array $biblio): string
    {
        $authors = $this->extractAuthors($biblio);
        $title = $this->buildFullTitle($biblio);
        $year = $this->extractYear($biblio);
        $publisher = $this->cleanText($biblio['publisher'] ?? null);
        $edition = $this->cleanText($biblio['edition'] ?? null);
        $isbn = $this->cleanText($biblio['isbn'] ?? null);
        $callNumber = $this->cleanText($biblio['call_number'] ?? null);
        $language = $this->cleanText($biblio['language'] ?? null);
        $abstract = $this->cleanText($biblio['abstract'] ?? null);
        $subjects = $this->extractSubjects($biblio);

        $itemType = strtoupper($this->cleanText($biblio['item_type'] ?? null));
        $risType = match ($itemType) {
            'SERIAL', 'JOURNAL', 'PERIODICAL' => 'JOUR',
            'THESIS', 'DISSERTATION' => 'THES',
            'EBOOK' => 'EBOOK',
            default => 'BOOK',
        };

        $lines = ['TY  - ' . $risType];
        $lines[] = 'TI  - ' . $this->escapeRis($title);

        foreach ($authors as $author) {
            $lines[] = 'AU  - ' . $this->escapeRis($author);
        }
        if ($year !== '') {
            $lines[] = 'PY  - ' . $this->escapeRis($year);
        }
        if ($publisher !== '') {
            $lines[] = 'PB  - ' . $this->escapeRis($publisher);
        }
        if ($edition !== '') {
            $lines[] = 'ET  - ' . $this->escapeRis($edition);
        }
        if ($isbn !== '') {
            $lines[] = 'SN  - ' . $this->escapeRis($isbn);
        }
        if ($callNumber !== '') {
            $lines[] = 'CN  - ' . $this->escapeRis($callNumber);
        }
        if ($language !== '') {
            $lines[] = 'LA  - ' . $this->escapeRis($language);
        }
        if ($abstract !== '') {
            $lines[] = 'AB  - ' . $this->escapeRis($abstract);
        }
        foreach ($subjects as $subject) {
            $lines[] = 'KW  - ' . $this->escapeRis($subject);
        }
        $lines[] = 'ER  - ';

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Export a single biblio in the requested format.
     *
     * @param array<string, mixed> $biblio
     * @return array{content: string, content_type: string, extension: string, filename: string}
     */
    public function exportSingle(array $biblio, string $format): array
    {
        $fmt = strtolower(trim($format));
        $id = (int) ($biblio['id'] ?? 0);
        $prefix = $id > 0 ? ('citation_' . $id) : 'citation';

        return match ($fmt) {
            'ris' => [
                'content' => $this->formatRis($biblio),
                'content_type' => 'application/x-research-info-systems; charset=utf-8',
                'extension' => 'ris',
                'filename' => $prefix . '.ris',
            ],
            'apa' => [
                'content' => $this->formatApa($biblio) . "\n",
                'content_type' => 'text/plain; charset=utf-8',
                'extension' => 'txt',
                'filename' => $prefix . '_apa.txt',
            ],
            'mla' => [
                'content' => $this->formatMla($biblio) . "\n",
                'content_type' => 'text/plain; charset=utf-8',
                'extension' => 'txt',
                'filename' => $prefix . '_mla.txt',
            ],
            'chicago' => [
                'content' => $this->formatChicago($biblio) . "\n",
                'content_type' => 'text/plain; charset=utf-8',
                'extension' => 'txt',
                'filename' => $prefix . '_chicago.txt',
            ],
            'ieee' => [
                'content' => $this->formatIeee($biblio) . "\n",
                'content_type' => 'text/plain; charset=utf-8',
                'extension' => 'txt',
                'filename' => $prefix . '_ieee.txt',
            ],
            default => [
                'content' => $this->formatBibtex($biblio) . "\n",
                'content_type' => 'application/x-bibtex; charset=utf-8',
                'extension' => 'bib',
                'filename' => $prefix . '.bib',
            ],
        };
    }

    /**
     * Export multiple biblios in batch format.
     *
     * @param list<array<string, mixed>> $biblios
     * @return array{content: string, content_type: string, extension: string, filename: string}
     */
    public function exportBatch(array $biblios, string $format): array
    {
        $fmt = strtolower(trim($format));
        $chunks = [];

        foreach ($biblios as $biblio) {
            $chunks[] = match ($fmt) {
                'ris' => rtrim($this->formatRis($biblio), "\r\n"),
                'apa' => $this->formatApa($biblio),
                'mla' => $this->formatMla($biblio),
                'chicago' => $this->formatChicago($biblio),
                'ieee' => $this->formatIeee($biblio),
                default => $this->formatBibtex($biblio),
            };
        }

        if ($fmt === 'ris') {
            return [
                'content' => $chunks !== [] ? (implode("\r\n\r\n", $chunks) . "\r\n") : '',
                'content_type' => 'application/x-research-info-systems; charset=utf-8',
                'extension' => 'ris',
                'filename' => 'citations_batch.ris',
            ];
        }

        if (in_array($fmt, ['apa', 'mla', 'chicago', 'ieee'], true)) {
            return [
                'content' => $chunks !== [] ? (implode("\n\n", $chunks) . "\n") : '',
                'content_type' => 'text/plain; charset=utf-8',
                'extension' => 'txt',
                'filename' => 'citations_' . $fmt . '.txt',
            ];
        }

        return [
            'content' => $chunks !== [] ? (implode("\n\n", $chunks) . "\n") : '',
            'content_type' => 'application/x-bibtex; charset=utf-8',
            'extension' => 'bib',
            'filename' => 'citations_batch.bib',
        ];
    }

    /**
     * @param array<string, mixed> $biblio
     * @return list<string>
     */
    private function extractAuthors(array $biblio): array
    {
        $authors = [];
        $primary = $this->cleanText($biblio['author'] ?? null);
        if ($primary !== '') {
            $authors[] = $this->stripTrailingPunctuation($primary);
        }

        $additional = $biblio['additional_authors'] ?? [];
        if (is_string($additional)) {
            $decoded = json_decode($additional, true);
            $additional = is_array($decoded) ? $decoded : [];
        }
        if (is_array($additional)) {
            foreach ($additional as $entry) {
                if (is_string($entry)) {
                    $clean = $this->stripTrailingPunctuation($this->cleanText($entry));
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
    private function extractSubjects(array $biblio): array
    {
        $raw = $biblio['subjects'] ?? [];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $clean = $this->cleanText($item);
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
    private function buildFullTitle(array $biblio): string
    {
        $title = $this->stripTrailingPunctuation($this->cleanText($biblio['title'] ?? null));
        $subtitle = $this->stripTrailingPunctuation($this->cleanText($biblio['subtitle'] ?? null));

        if ($title === '') {
            return 'Untitled';
        }
        if ($subtitle !== '') {
            return $title . ': ' . $subtitle;
        }
        return $title;
    }

    /**
     * @param array<string, mixed> $biblio
     */
    private function extractYear(array $biblio): string
    {
        $raw = $biblio['pub_year'] ?? null;
        if ($raw === null || $raw === '') {
            return '';
        }
        if (is_int($raw) || is_numeric($raw)) {
            $intYear = (int) $raw;
            return $intYear > 0 ? (string) $intYear : '';
        }
        if (preg_match('/(\d{4})/', (string) $raw, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    private function cleanText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = trim((string) $value);
        return preg_replace('/\s+/u', ' ', $str) ?? '';
    }

    private function stripTrailingPunctuation(string $text): string
    {
        return rtrim($text, " \t\n\r\0\x0B/:;,.");
    }

    private function ensurePeriod(string $text): string
    {
        $trimmed = rtrim($text);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/[.!?]$/u', $trimmed) === 1) {
            return $trimmed;
        }
        return $trimmed . '.';
    }

    private function containsThai(string $text): bool
    {
        return preg_match('/\p{Thai}/u', $text) === 1;
    }

    /**
     * @param array<string, mixed> $biblio
     * @param list<string> $authors
     */
    private function isThaiRecord(array $biblio, array $authors, string $title): bool
    {
        $lang = strtolower($this->cleanText($biblio['language'] ?? null));
        if (in_array($lang, ['th', 'tha', 'thai'], true)) {
            return true;
        }
        if ($this->containsThai($title)) {
            return true;
        }
        foreach ($authors as $a) {
            if ($this->containsThai($a)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Format an author for APA 7th:
     * - Thai names remain in natural order (standard Thai academic convention).
     * - English names are formatted as "Last, F. M.".
     */
    private function formatAuthorApa(string $author): string
    {
        if ($this->containsThai($author)) {
            return $author;
        }

        if (str_contains($author, ',')) {
            [$last, $rest] = array_map('trim', explode(',', $author, 2));
            $initials = $this->extractInitials($rest);
            return $initials !== '' ? ($last . ', ' . $initials) : $last;
        }

        $tokens = preg_split('/\s+/u', trim($author)) ?: [];
        if (count($tokens) <= 1) {
            return $author;
        }
        $last = (string) array_pop($tokens);
        $initials = $this->extractInitials(implode(' ', $tokens));
        return $initials !== '' ? ($last . ', ' . $initials) : $last;
    }

    /**
     * Format an author as "Last, First" (for MLA/Chicago first author).
     * Thai names are kept in natural order.
     */
    private function formatAuthorInverted(string $author): string
    {
        if ($this->containsThai($author) || str_contains($author, ',')) {
            return $author;
        }

        $tokens = preg_split('/\s+/u', trim($author)) ?: [];
        if (count($tokens) <= 1) {
            return $author;
        }
        $last = (string) array_pop($tokens);
        return $last . ', ' . implode(' ', $tokens);
    }

    /**
     * Format an author as "First Last".
     */
    private function formatAuthorNatural(string $author): string
    {
        if ($this->containsThai($author) || !str_contains($author, ',')) {
            return $author;
        }
        [$last, $rest] = array_map('trim', explode(',', $author, 2));
        return $rest !== '' ? ($rest . ' ' . $last) : $last;
    }

    /**
     * Format an author for IEEE ("F. M. Last" for English, natural order for Thai).
     */
    private function formatAuthorIeee(string $author): string
    {
        if ($this->containsThai($author)) {
            return $author;
        }

        if (str_contains($author, ',')) {
            [$last, $rest] = array_map('trim', explode(',', $author, 2));
            $initials = $this->extractInitials($rest);
            return $initials !== '' ? ($initials . ' ' . $last) : $last;
        }

        $tokens = preg_split('/\s+/u', trim($author)) ?: [];
        if (count($tokens) <= 1) {
            return $author;
        }
        $last = (string) array_pop($tokens);
        $initials = $this->extractInitials(implode(' ', $tokens));
        return $initials !== '' ? ($initials . ' ' . $last) : $last;
    }

    private function extractInitials(string $givenNames): string
    {
        $tokens = preg_split('/[\s.-]+/u', trim($givenNames)) ?: [];
        $initials = [];
        foreach ($tokens as $tok) {
            $clean = trim($tok);
            if ($clean === '') {
                continue;
            }
            $initials[] = mb_strtoupper(mb_substr($clean, 0, 1, 'UTF-8'), 'UTF-8') . '.';
        }
        return implode(' ', $initials);
    }

    /**
     * @param list<string> $authors
     */
    private function joinAuthors(array $authors, string $lastSeparator, string $separator): string
    {
        $count = count($authors);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $authors[0];
        }
        if ($count === 2) {
            return $authors[0] . $lastSeparator . $authors[1];
        }
        $last = (string) array_pop($authors);
        return implode($separator, $authors) . $lastSeparator . $last;
    }

    /**
     * @param array<string, mixed> $biblio
     * @param list<string> $authors
     */
    private function buildBibtexKey(array $biblio, array $authors, string $year): string
    {
        $base = 'ref';
        if ($authors !== []) {
            $firstAuthor = $authors[0];
            $ascii = preg_replace('/[^a-zA-Z0-9]+/', '', $firstAuthor) ?? '';
            if ($ascii !== '') {
                $base = strtolower(substr($ascii, 0, 14));
            }
        }
        $id = (int) ($biblio['id'] ?? 0);
        $yearPart = $year !== '' ? $year : 'nd';
        return $base . $yearPart . ($id > 0 ? ('_' . $id) : '');
    }

    private function escapeBibtex(string $value): string
    {
        $singleLine = preg_replace('/[\r\n\t]+/', ' ', $value) ?? $value;
        $singleLine = str_replace('\\', '\\textbackslash{}', $singleLine);
        $replacements = [
            '{' => '\\{',
            '}' => '\\}',
            '%' => '\\%',
            '&' => '\\&',
            '$' => '\\$',
            '#' => '\\#',
            '_' => '\\_',
            '~' => '\\textasciitilde{}',
            '^' => '\\textasciicircum{}',
        ];
        return strtr($singleLine, $replacements);
    }

    private function escapeRis(string $value): string
    {
        $clean = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', $clean) ?? '');
    }
}
