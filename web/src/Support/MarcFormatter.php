<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Parses and formats MARC-in-JSON records into Koha-style MARC 21 structured fields
 * and plain-text MARC 21 output with Thai/English field labels and strict URL validation.
 */
final class MarcFormatter
{
    /**
     * Comprehensive MARC 21 tag dictionary (Thai & English labels).
     *
     * @var array<string, array{th: string, en: string}>
     */
    private const TAG_LABELS = [
        'LDR' => ['th' => 'ข้อมูลนำระเบียน (Leader)', 'en' => 'Leader'],
        '001' => ['th' => 'เลขควบคุมระเบียน', 'en' => 'Control Number'],
        '003' => ['th' => 'รหัสหน่วยงานเจ้าของเลขควบคุม', 'en' => 'Control Number Identifier'],
        '005' => ['th' => 'วันที่และเวลาแก้ไขล่าสุด', 'en' => 'Date and Time of Latest Transaction'],
        '006' => ['th' => 'ข้อมูลคงที่เพิ่มเติม', 'en' => 'Fixed-Length Data Elements (Additional)'],
        '007' => ['th' => 'ลักษณะทางกายภาพ (รหัสคงที่)', 'en' => 'Physical Description Fixed Field'],
        '008' => ['th' => 'ข้อมูลคงที่ทั่วไป (ปี/ประเทศ/ภาษา)', 'en' => 'Fixed-Length Data Elements'],
        '010' => ['th' => 'เลขควบคุมหอสมุดรัฐสภาอเมริกัน (LCCN)', 'en' => 'Library of Congress Control Number'],
        '020' => ['th' => 'เลขมาตรฐานสากลประจำหนังสือ (ISBN)', 'en' => 'International Standard Book Number (ISBN)'],
        '022' => ['th' => 'เลขมาตรฐานสากลประจำวารสาร (ISSN)', 'en' => 'International Standard Serial Number (ISSN)'],
        '024' => ['th' => 'เลขมาตรฐานอื่น ๆ (DOI/ISMN)', 'en' => 'Other Standard Identifier'],
        '035' => ['th' => 'เลขควบคุมระบบอื่น', 'en' => 'System Control Number'],
        '040' => ['th' => 'แหล่งทำรายการบรรณานุกรม', 'en' => 'Cataloging Source'],
        '041' => ['th' => 'รหัสภาษา', 'en' => 'Language Code'],
        '043' => ['th' => 'รหัสพื้นที่ภูมิศาสตร์', 'en' => 'Geographic Area Code'],
        '050' => ['th' => 'เลขเรียกหนังสือระบบ LC', 'en' => 'Library of Congress Call Number'],
        '060' => ['th' => 'เลขเรียกหนังสือระบบ NLM', 'en' => 'National Library of Medicine Call Number'],
        '080' => ['th' => 'เลขหมู่ระบบ UDC', 'en' => 'Universal Decimal Classification Number'],
        '082' => ['th' => 'เลขหมู่ระบบดิวอี้ (DDC)', 'en' => 'Dewey Decimal Classification Number'],
        '084' => ['th' => 'เลขหมู่ระบบอื่น ๆ', 'en' => 'Other Classification Number'],
        '090' => ['th' => 'เลขเรียกหนังสือท้องถิ่น', 'en' => 'Local Call Number'],
        '100' => ['th' => 'รายการหลัก - ชื่อบุคคล (ผู้แต่งหลัก)', 'en' => 'Main Entry - Personal Name'],
        '110' => ['th' => 'รายการหลัก - นิติบุคคล', 'en' => 'Main Entry - Corporate Name'],
        '111' => ['th' => 'รายการหลัก - ชื่อการประชุม', 'en' => 'Main Entry - Meeting Name'],
        '130' => ['th' => 'รายการหลัก - ชื่อเรื่องแบบฉบับ', 'en' => 'Main Entry - Uniform Title'],
        '210' => ['th' => 'ชื่อเรื่องย่อ', 'en' => 'Abbreviated Title'],
        '222' => ['th' => 'ชื่อเรื่องหลักวารสาร (Key Title)', 'en' => 'Key Title'],
        '240' => ['th' => 'ชื่อเรื่องแบบฉบับ (Uniform Title)', 'en' => 'Uniform Title'],
        '242' => ['th' => 'ชื่อเรื่องแปลโดยหน่วยงานทำรายการ', 'en' => 'Translation of Title by Cataloging Agency'],
        '245' => ['th' => 'ชื่อเรื่องและผู้รับผิดชอบ', 'en' => 'Title Statement'],
        '246' => ['th' => 'ชื่อเรื่องรูปแบบอื่น', 'en' => 'Varying Form of Title'],
        '250' => ['th' => 'ครั้งที่พิมพ์ (Edition)', 'en' => 'Edition Statement'],
        '260' => ['th' => 'พิมพลักษณ์ (สถานที่ สำนักพิมพ์ ปีพิมพ์)', 'en' => 'Publication, Distribution, etc. (Imprint)'],
        '264' => ['th' => 'การผลิต การพิมพ์ การเผยแพร่ และลิขสิทธิ์ (RDA)', 'en' => 'Production, Publication, Distribution, Manufacture, and Copyright Notice'],
        '300' => ['th' => 'บรรณลักษณ์ (จำนวนหน้า ภาพประกอบ ขนาด)', 'en' => 'Physical Description'],
        '310' => ['th' => 'กำหนดออกปัจจุบัน (วารสาร)', 'en' => 'Current Publication Frequency'],
        '336' => ['th' => 'ประเภทเนื้อหา (Content Type)', 'en' => 'Content Type'],
        '337' => ['th' => 'ประเภทสื่อ (Media Type)', 'en' => 'Media Type'],
        '338' => ['th' => 'ประเภทสื่อบันทึก (Carrier Type)', 'en' => 'Carrier Type'],
        '440' => ['th' => 'ชื่อชุด (แบบเดิม)', 'en' => 'Series Statement / Added Entry - Title'],
        '490' => ['th' => 'ชื่อชุด (Series Statement)', 'en' => 'Series Statement'],
        '500' => ['th' => 'หมายเหตุทั่วไป', 'en' => 'General Note'],
        '501' => ['th' => 'หมายเหตุรวมเล่ม (With Note)', 'en' => 'With Note'],
        '502' => ['th' => 'หมายเหตุวิทยานิพนธ์', 'en' => 'Dissertation Note'],
        '504' => ['th' => 'หมายเหตุบรรณานุกรมและดรรชนี', 'en' => 'Bibliography, etc. Note'],
        '505' => ['th' => 'หมายเหตุสารบัญ (Contents)', 'en' => 'Formatted Contents Note'],
        '508' => ['th' => 'หมายเหตุผู้สร้างสรรค์/ทีมผลิต', 'en' => 'Creation/Production Credits Note'],
        '511' => ['th' => 'หมายเหตุผู้แสดง/ผู้บรรยาย', 'en' => 'Participant or Performer Note'],
        '520' => ['th' => 'สาระสังเขป / บทคัดย่อ', 'en' => 'Summary, etc. (Abstract)'],
        '521' => ['th' => 'หมายเหตุกลุ่มผู้อ่านเป้าหมาย', 'en' => 'Target Audience Note'],
        '530' => ['th' => 'หมายเหตุรูปแบบกายภาพเพิ่มเติม', 'en' => 'Additional Physical Form Available Note'],
        '538' => ['th' => 'หมายเหตุรายละเอียดระบบ', 'en' => 'System Details Note'],
        '546' => ['th' => 'หมายเหตุภาษา', 'en' => 'Language Note'],
        '600' => ['th' => 'หัวเรื่อง - ชื่อบุคคล', 'en' => 'Subject Added Entry - Personal Name'],
        '610' => ['th' => 'หัวเรื่อง - นิติบุคคล', 'en' => 'Subject Added Entry - Corporate Name'],
        '611' => ['th' => 'หัวเรื่อง - ชื่อการประชุม', 'en' => 'Subject Added Entry - Meeting Name'],
        '630' => ['th' => 'หัวเรื่อง - ชื่อเรื่องแบบฉบับ', 'en' => 'Subject Added Entry - Uniform Title'],
        '650' => ['th' => 'หัวเรื่อง - เรื่องทั่วไป (Topical)', 'en' => 'Subject Added Entry - Topical Term'],
        '651' => ['th' => 'หัวเรื่อง - ชื่อภูมิศาสตร์', 'en' => 'Subject Added Entry - Geographic Name'],
        '655' => ['th' => 'คำดรรชนี - ประเภท/รูปแบบงาน', 'en' => 'Index Term - Genre/Form'],
        '700' => ['th' => 'รายการเพิ่ม - ชื่อบุคคล (ผู้แต่งร่วม/ผู้แปล)', 'en' => 'Added Entry - Personal Name'],
        '710' => ['th' => 'รายการเพิ่ม - นิติบุคคล', 'en' => 'Added Entry - Corporate Name'],
        '711' => ['th' => 'รายการเพิ่ม - ชื่อการประชุม', 'en' => 'Added Entry - Meeting Name'],
        '730' => ['th' => 'รายการเพิ่ม - ชื่อเรื่องแบบฉบับ', 'en' => 'Added Entry - Uniform Title'],
        '740' => ['th' => 'รายการเพิ่ม - ชื่อเรื่องที่เกี่ยวข้อง', 'en' => 'Added Entry - Uncontrolled Related/Analytical Title'],
        '776' => ['th' => 'รายการรูปแบบกายภาพอื่นที่เกี่ยวข้อง', 'en' => 'Additional Physical Form Entry'],
        '830' => ['th' => 'รายการเพิ่มชื่อชุด - ชื่อเรื่องแบบฉบับ', 'en' => 'Series Added Entry - Uniform Title'],
        '850' => ['th' => 'หน่วยงานที่ถือครอง / แหล่งออนไลน์', 'en' => 'Holding Institution'],
        '852' => ['th' => 'สถานที่จัดเก็บ / เลขเรียกท้องถิ่น', 'en' => 'Location'],
        '856' => ['th' => 'ตำแหน่งและการเข้าถึงอิเล็กทรอนิกส์ (URL)', 'en' => 'Electronic Location and Access'],
        '942' => ['th' => 'ข้อมูลเพิ่มเติมระดับระเบียน (Koha Item Type)', 'en' => 'Added Entry Elements (Koha)'],
        '952' => ['th' => 'ข้อมูลตัวเล่มและสถานที่จัดเก็บ (Koha Holdings)', 'en' => 'Location and Item Information (Koha)'],
        '999' => ['th' => 'เลขระบบ Koha (Biblionumber)', 'en' => 'System Control Numbers (Koha)'],
    ];

    /**
     * Parse MARC-in-JSON (JSON string or decoded array) into structured MARC 21 data.
     *
     * @param mixed $rawMarcJson
     * @return array{
     *     leader: string,
     *     fields: list<array{
     *         tag: string,
     *         label_th: string,
     *         label_en: string,
     *         is_control: bool,
     *         ind1: string,
     *         ind2: string,
     *         value: string,
     *         subfields: list<array{code: string, value: string, is_url: bool}>
     *     }>
     * }
     */
    public static function parse(mixed $rawMarcJson): array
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

        if (!is_array($marc)) {
            return [
                'leader' => '',
                'fields' => [],
            ];
        }

        $leader = isset($marc['leader']) && is_scalar($marc['leader'])
            ? (string) $marc['leader']
            : '';

        $rawFields = $marc['fields'] ?? null;
        if (!is_array($rawFields)) {
            return [
                'leader' => $leader,
                'fields' => [],
            ];
        }

        $fields = [];

        foreach ($rawFields as $entryKey => $entry) {
            // Skip non-MARC fallback maps such as OAI-PMH Dublin Core (`['oai_dc' => ...]`)
            if (!is_int($entryKey) && !is_numeric($entryKey)) {
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }

            foreach ($entry as $rawTag => $fieldBody) {
                $tag = self::normalizeTag((string) $rawTag);
                if ($tag === '') {
                    continue;
                }

                $labels = self::getTagLabels($tag);

                // Control field (001-009 or scalar string value without subfields)
                if (is_scalar($fieldBody) || $fieldBody === null) {
                    $fields[] = [
                        'tag' => $tag,
                        'label_th' => $labels['th'],
                        'label_en' => $labels['en'],
                        'is_control' => true,
                        'ind1' => '',
                        'ind2' => '',
                        'value' => $fieldBody !== null ? (string) $fieldBody : '',
                        'subfields' => [],
                    ];
                    continue;
                }

                if (!is_array($fieldBody)) {
                    continue;
                }

                $ind1 = self::normalizeIndicator($fieldBody['ind1'] ?? ($fieldBody['indicator1'] ?? ' '));
                $ind2 = self::normalizeIndicator($fieldBody['ind2'] ?? ($fieldBody['indicator2'] ?? ' '));
                $subfields = self::parseSubfields($fieldBody['subfields'] ?? []);

                $fields[] = [
                    'tag' => $tag,
                    'label_th' => $labels['th'],
                    'label_en' => $labels['en'],
                    'is_control' => false,
                    'ind1' => $ind1,
                    'ind2' => $ind2,
                    'value' => '',
                    'subfields' => $subfields,
                ];
            }
        }

        return [
            'leader' => $leader,
            'fields' => $fields,
        ];
    }

    /**
     * Format parsed MARC 21 data into classic Koha/MARC 21 plain-text representation.
     *
     * Example:
     *   LDR 00714cam a2200205 a 4500
     *   001    12345
     *   245 10 $a Title / $b subtitle
     *
     * @param array{
     *     leader?: string,
     *     fields?: list<array{
     *         tag: string,
     *         is_control: bool,
     *         ind1: string,
     *         ind2: string,
     *         value: string,
     *         subfields: list<array{code: string, value: string, is_url: bool}>
     *     }>
     * } $parsed
     */
    public static function toPlainMarcText(array $parsed): string
    {
        $lines = [];

        $leader = isset($parsed['leader']) && is_string($parsed['leader']) ? $parsed['leader'] : '';
        if ($leader !== '') {
            $lines[] = 'LDR ' . $leader;
        }

        $fields = is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $tag = (string) ($field['tag'] ?? '');
            if ($tag === '') {
                continue;
            }

            if (!empty($field['is_control'])) {
                $val = (string) ($field['value'] ?? '');
                $lines[] = $tag . '    ' . $val;
                continue;
            }

            $ind1 = self::formatIndicatorForDisplay((string) ($field['ind1'] ?? ' '));
            $ind2 = self::formatIndicatorForDisplay((string) ($field['ind2'] ?? ' '));

            $sfParts = [];
            $subfields = is_array($field['subfields'] ?? null) ? $field['subfields'] : [];
            foreach ($subfields as $sf) {
                if (!is_array($sf)) {
                    continue;
                }
                $code = (string) ($sf['code'] ?? '');
                $val = (string) ($sf['value'] ?? '');
                if ($code !== '') {
                    $sfParts[] = '$' . $code . ' ' . $val;
                }
            }

            $line = $tag . ' ' . $ind1 . $ind2;
            if ($sfParts !== []) {
                $line .= ' ' . implode(' ', $sfParts);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Get Thai & English labels for a MARC 21 tag with fallback for unknown tags.
     *
     * @return array{th: string, en: string}
     */
    public static function getTagLabels(string $tag): array
    {
        $key = strtoupper(trim($tag));
        if (isset(self::TAG_LABELS[$key])) {
            return self::TAG_LABELS[$key];
        }

        return [
            'th' => 'ฟิลด์ ' . $key,
            'en' => 'Field ' . $key,
        ];
    }

    /**
     * Format a single MARC indicator for visual display (`_` for blank/empty).
     */
    public static function formatIndicatorForDisplay(string $ind): string
    {
        if ($ind === '' || $ind === ' ') {
            return '_';
        }
        return substr($ind, 0, 1);
    }

    /**
     * Check whether a subfield value is a safe HTTP(S) URL.
     * Strictly rejects javascript:, data:, vbscript:, file:, and malformed URLs.
     */
    public static function isSafeHttpUrl(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return false;
        }

        if (preg_match('/^https?:\/\/\S+$/i', $trimmed) !== 1) {
            return false;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = (string) parse_url($trimmed, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private static function normalizeTag(string $rawTag): string
    {
        $trimmed = trim($rawTag);
        if ($trimmed === '') {
            return '';
        }
        if (ctype_digit($trimmed) && strlen($trimmed) <= 3) {
            return str_pad($trimmed, 3, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^[0-9A-Za-z]{3}$/', $trimmed) === 1) {
            return strtoupper($trimmed);
        }
        return '';
    }

    private static function normalizeIndicator(mixed $raw): string
    {
        if (!is_scalar($raw)) {
            return ' ';
        }
        $str = (string) $raw;
        if ($str === '') {
            return ' ';
        }
        return substr($str, 0, 1);
    }

    /**
     * @param mixed $rawSubfields
     * @return list<array{code: string, value: string, is_url: bool}>
     */
    private static function parseSubfields(mixed $rawSubfields): array
    {
        if (!is_array($rawSubfields)) {
            return [];
        }

        $result = [];

        foreach ($rawSubfields as $key => $sf) {
            if (is_array($sf)) {
                // Variant: ['code' => 'a', 'value' => '...']
                if (array_key_exists('code', $sf) && array_key_exists('value', $sf) && is_scalar($sf['code'])) {
                    $code = trim((string) $sf['code']);
                    $val = is_scalar($sf['value']) ? (string) $sf['value'] : '';
                    if ($code !== '') {
                        $result[] = [
                            'code' => $code,
                            'value' => $val,
                            'is_url' => strtolower($code) === 'u' && self::isSafeHttpUrl($val),
                        ];
                    }
                    continue;
                }

                // Standard MARC-in-JSON: [['a' => '...'], ['b' => '...']]
                foreach ($sf as $sfCode => $sfVal) {
                    $code = trim((string) $sfCode);
                    if ($code === '') {
                        continue;
                    }
                    $val = is_scalar($sfVal) ? (string) $sfVal : '';
                    $result[] = [
                        'code' => $code,
                        'value' => $val,
                        'is_url' => strtolower($code) === 'u' && self::isSafeHttpUrl($val),
                    ];
                }
            } elseif (is_string($key) && is_scalar($sf)) {
                // Associative variant: ['a' => '...', 'b' => '...']
                $code = trim($key);
                if ($code !== '') {
                    $val = (string) $sf;
                    $result[] = [
                        'code' => $code,
                        'value' => $val,
                        'is_url' => strtolower($code) === 'u' && self::isSafeHttpUrl($val),
                    ];
                }
            }
        }

        return $result;
    }
}
