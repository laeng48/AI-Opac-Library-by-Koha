<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Smart Query Helper for Thai/English OPAC Search:
 * 1. Detects & fixes Thai Kedmanee <-> US QWERTY wrong-keyboard-layout typing
 * 2. Maps common Thai-English academic transliterations
 * 3. Computes fuzzy Levenshtein "Did You Mean?" suggestions against candidate terms
 */
final class SmartQueryHelper
{
    /**
     * US QWERTY -> Thai Kedmanee character map (unshifted + shifted).
     *
     * @var array<string, string>
     */
    private const EN_TO_TH = [
        '1' => 'ๅ', '2' => '/', '3' => '-', '4' => 'ภ', '5' => 'ถ', '6' => 'ุ', '7' => 'ึ', '8' => 'ค', '9' => 'ต', '0' => 'จ', '-' => 'ข', '=' => 'ช',
        'q' => 'ๆ', 'w' => 'ไ', 'e' => 'ำ', 'r' => 'พ', 't' => 'ะ', 'y' => 'ั', 'u' => 'ี', 'i' => 'ร', 'o' => 'น', 'p' => 'ย', '[' => 'บ', ']' => 'ล',
        'a' => 'ฟ', 's' => 'ห', 'd' => 'ก', 'f' => 'ด', 'g' => 'เ', 'h' => '้', 'j' => '่', 'k' => 'า', 'l' => 'ส', ';' => 'ว', '\'' => 'ง',
        'z' => 'ผ', 'x' => 'ป', 'c' => 'แ', 'v' => 'อ', 'b' => 'ิ', 'n' => 'ื', 'm' => 'ท', ',' => 'ม', '.' => 'ใ', '/' => 'ฝ',
        '!' => '+', '@' => '๑', '#' => '๒', '$' => '๓', '%' => '๔', '^' => 'ู', '&' => '฿', '*' => '๕', '(' => '๖', ')' => '๗', '_' => '๘', '+' => '๙',
        'Q' => '๐', 'W' => '"', 'E' => 'ฎ', 'R' => 'ฑ', 'T' => 'ธ', 'Y' => 'ํ', 'U' => '๊', 'I' => 'ณ', 'O' => 'ฯ', 'P' => 'ญ', '{' => 'ฐ', '}' => ',',
        'A' => 'ฤ', 'S' => 'ฆ', 'D' => 'ฏ', 'F' => 'โ', 'G' => 'ฌ', 'H' => '็', 'J' => '๋', 'K' => 'ษ', 'L' => 'ศ', ':' => 'ซ', '"' => '.',
        'Z' => '(', 'X' => ')', 'C' => 'ฉ', 'V' => 'ฮ', 'B' => 'ฺ', 'N' => '์', 'M' => '?', '<' => 'ฒ', '>' => 'ฬ', '?' => 'ฦ',
    ];

    /**
     * Common Thai <-> English academic/library transliteration dictionary.
     *
     * @var array<string, string>
     */
    private const TRANSLITERATIONS = [
        'ไพธอน' => 'python',
        'ไพทอน' => 'python',
        'มาร์เก็ตติ้ง' => 'marketing',
        'มาเก็ตติ้ง' => 'marketing',
        'ดาต้าเบส' => 'database',
        'ดาต้าไซแอนซ์' => 'data science',
        'อัลกอริทึม' => 'algorithm',
        'อัลกอริธึม' => 'algorithm',
        'แมชชีนเลิร์นนิง' => 'machine learning',
        'ดีปเลิร์นนิง' => 'deep learning',
        'เอไอ' => 'artificial intelligence',
        'เน็ตเวิร์ก' => 'network',
        'ไซเบอร์' => 'cybersecurity',
        'ไฟแนนซ์' => 'finance',
        'โลจิสติกส์' => 'logistics',
        'สตาร์ทอัพ' => 'startup',
        'บล็อกเชน' => 'blockchain',
        'จาวาสคริปต์' => 'javascript',
        'ซอฟต์แวร์' => 'software',
        'ฮาร์ดแวร์' => 'hardware',
        'คอมพิวเตอร์' => 'computer',
        'อิเล็กทรอนิกส์' => 'electronics',
        'จิตวิทยา' => 'psychology',
        'เศรษฐศาสตร์' => 'economics',
        'บัญชี' => 'accounting',
        'สถิติ' => 'statistics',
    ];

    /**
     * Convert Thai Kedmanee text typed by mistake into US QWERTY English.
     */
    public static function thaiToEnglishLayout(string $input): string
    {
        $thToEn = array_flip(self::EN_TO_TH);
        $chars = preg_split('//u', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($chars as $ch) {
            $out .= $thToEn[$ch] ?? $ch;
        }
        return $out;
    }

    /**
     * Convert US QWERTY text typed by mistake into Thai Kedmanee.
     */
    public static function englishToThaiLayout(string $input): string
    {
        $chars = preg_split('//u', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($chars as $ch) {
            $out .= self::EN_TO_TH[$ch] ?? $ch;
        }
        return $out;
    }

    /**
     * Detect whether a query was likely typed on the wrong keyboard layout (Thai <-> English).
     *
     * @return array{converted: string, direction: 'th_to_en'|'en_to_th'}|null
     */
    public static function detectWrongKeyboardLayout(string $query): ?array
    {
        $trimmed = trim($query);
        if ($trimmed === '' || mb_strlen($trimmed) < 2) {
            return null;
        }

        // Ignore pure numbers, ISBNs, or call numbers like "QA76.73"
        if (preg_match('/^[0-9\-\s.]+$/', $trimmed) === 1) {
            return null;
        }

        $hasThai = preg_match('/\p{Thai}/u', $trimmed) === 1;
        $hasLatin = preg_match('/[A-Za-z]/', $trimmed) === 1;

        // Case 1: Typed English word while keyboard was in Thai layout (e.g. "ยัะ้นื" -> "python")
        if ($hasThai && !$hasLatin) {
            $converted = self::thaiToEnglishLayout($trimmed);
            if ($converted !== $trimmed && self::looksLikeEnglishWords($converted)) {
                // Only flag if original Thai looks unnatural OR converted English looks cleaner
                if (self::looksLikeGibberishThai($trimmed)) {
                    return [
                        'converted' => $converted,
                        'direction' => 'th_to_en',
                    ];
                }
            }
            return null;
        }

        // Case 2: Typed Thai word while keyboard was in English layout (e.g. "gik" -> "เรา", "lk;k" -> "สาวา", "xypik" -> "ปัยพา")
        if (!$hasThai && $hasLatin) {
            $converted = self::englishToThaiLayout($trimmed);
            if ($converted !== $trimmed && preg_match('/\p{Thai}/u', $converted) === 1) {
                if (self::looksLikeWrongEnglishForThai($trimmed, $converted)) {
                    return [
                        'converted' => $converted,
                        'direction' => 'en_to_th',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Look up a Thai-English transliteration equivalent if available.
     */
    public static function findTransliteration(string $query): ?string
    {
        $lower = mb_strtolower(trim($query), 'UTF-8');
        if ($lower === '') {
            return null;
        }

        if (isset(self::TRANSLITERATIONS[$lower])) {
            return self::TRANSLITERATIONS[$lower];
        }

        // Reverse lookup: English -> Thai
        foreach (self::TRANSLITERATIONS as $th => $en) {
            if ($lower === $en) {
                return $th;
            }
        }

        return null;
    }

    /**
     * Suggest the closest matching candidate terms using Levenshtein edit distance.
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    public static function findFuzzySuggestions(string $query, array $candidates, int $maxResults = 3): array
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');
        $needleLen = mb_strlen($needle, 'UTF-8');
        if ($needle === '' || $needleLen < 3 || $candidates === []) {
            return [];
        }

        // Only run byte-level levenshtein on reasonably short strings (PHP limit is 255 bytes)
        if (strlen($needle) > 200) {
            return [];
        }

        $maxDistance = $needleLen <= 4 ? 1 : ($needleLen <= 8 ? 2 : 3);
        $scored = [];
        $seen = [];

        foreach ($candidates as $rawCandidate) {
            $candidate = trim($rawCandidate);
            if ($candidate === '' || strlen($candidate) > 200) {
                continue;
            }
            $candLower = mb_strtolower($candidate, 'UTF-8');
            if ($candLower === $needle || isset($seen[$candLower])) {
                continue;
            }
            $seen[$candLower] = true;

            $dist = self::mbLevenshtein($needle, $candLower);
            if ($dist > 0 && $dist <= $maxDistance) {
                $scored[] = ['term' => $candidate, 'distance' => $dist];
            }
        }

        usort($scored, static fn (array $a, array $b): int => $a['distance'] <=> $b['distance']);

        return array_values(array_map(
            static fn (array $item): string => $item['term'],
            array_slice($scored, 0, max(1, $maxResults))
        ));
    }

    /**
     * Check if a Thai string contains invalid/unnatural Thai orthography typical of
     * typing English words on a Thai Kedmanee keyboard.
     */
    private static function looksLikeGibberishThai(string $text): bool
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            // Tone marks or combining vowels at the very beginning of a word
            if (preg_match('/^[ัิีึืุู็่้๊๋์ำะ]/u', $word) === 1) {
                return true;
            }
            // Leading vowel (เ แ โ ใ ไ) immediately followed by another vowel or tone mark
            if (preg_match('/[เแโใไ][ัิีึืุู็่้๊๋์ำะา]/u', $word) === 1) {
                return true;
            }
            // Two tone marks or combining vowels consecutively in an impossible sequence
            if (preg_match('/[่้๊๋]{2}|[ัิีึืุู]{2}|[ะา][ัิีึืุู]/u', $word) === 1) {
                return true;
            }
            // Rare standalone symbols mapped from common English keys (e.g. ๅ, ฯ, ฯลฯ, ๆ at start)
            if (preg_match('/^ๆ|ๅ/u', $word) === 1) {
                return true;
            }
            // Sar-a (ะ) followed immediately by combining mark or tone mark (e.g. "ะ้" from "th")
            if (preg_match('/ะ[่้๊๋ัิีึืุู]/u', $word) === 1) {
                return true;
            }
            // High ratio of non-consonant combining marks (e.g., "รืะพนก้แะรนื")
            $combiningCount = preg_match_all('/[ัิีึืุู็่้๊๋์]/u', $word);
            $len = mb_strlen($word, 'UTF-8');
            if ($len >= 4 && $combiningCount >= 2 && ($combiningCount / $len) >= 0.32) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if converted ASCII text looks like valid English word(s).
     */
    private static function looksLikeEnglishWords(string $text): bool
    {
        if (preg_match('/^[A-Za-z0-9\s\-]+$/', $text) !== 1) {
            return false;
        }
        // Must contain at least one English vowel (a, e, i, o, u, y)
        return preg_match('/[aeiouyAEIOUY]/', $text) === 1;
    }

    /**
     * Check if an ASCII string looks like Thai text accidentally typed on an English keyboard.
     */
    private static function looksLikeWrongEnglishForThai(string $ascii, string $thaiConverted): bool
    {
        // Reject if the converted Thai itself looks like gibberish
        if (self::looksLikeGibberishThai($thaiConverted)) {
            return false;
        }

        // Strong indicator: contains Thai-mapped punctuation mixed with letters (e.g. ";", "'", "[", "]", ",", ".", "/")
        if (preg_match('/[;\'\[\],.\/=]/', $ascii) === 1 && preg_match('/[A-Za-z]/', $ascii) === 1) {
            return true;
        }

        // No English vowels at all (e.g. "kdf", "rjk", "l;k") -> very unlikely to be English
        if (preg_match('/[aeiouyAEIOUY]/', $ascii) !== 1 && strlen($ascii) >= 3) {
            return true;
        }

        // Unnatural English consonant clusters like "gik", "rjk", "xk", "dki" (3+ chars with rare clusters)
        if (preg_match('/^[bcdfghjklmnpqrstvwxz]{3,}/i', $ascii) === 1) {
            return true;
        }

        return false;
    }

    /**
     * UTF-8 safe Levenshtein distance for Thai and English strings.
     */
    private static function mbLevenshtein(string $a, string $b): int
    {
        $aChars = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $bChars = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $m = count($aChars);
        $n = count($bChars);

        if ($m === 0) {
            return $n;
        }
        if ($n === 0) {
            return $m;
        }

        $prev = range(0, $n);
        for ($i = 1; $i <= $m; $i++) {
            $curr = [$i];
            for ($j = 1; $j <= $n; $j++) {
                $cost = $aChars[$i - 1] === $bChars[$j - 1] ? 0 : 1;
                $curr[$j] = min(
                    $prev[$j] + 1,
                    $curr[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
            }
            $prev = $curr;
        }

        return $prev[$n];
    }
}
