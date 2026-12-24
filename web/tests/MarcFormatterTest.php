<?php

declare(strict_types=1);

namespace Tests;

use App\Support\MarcFormatter;
use PHPUnit\Framework\TestCase;

final class MarcFormatterTest extends TestCase
{
    public function testParseLeaderControlAndDataFieldsWithLabels(): void
    {
        $rawJson = json_encode([
            'leader' => '00714cam a2200205 a 4500',
            'encoding' => 'utf-8',
            'fields' => [
                ['001' => '98765'],
                ['003' => 'TH-CU'],
                ['005' => '20261224083000.0'],
                ['008' => '240101s2024    th a          000 0 tha d'],
                [
                    '020' => [
                        'ind1' => ' ',
                        'ind2' => ' ',
                        'subfields' => [
                            ['a' => '9786161234567'],
                        ],
                    ],
                ],
                [
                    '245' => [
                        'ind1' => '1',
                        'ind2' => '0',
                        'subfields' => [
                            ['a' => 'ปัญญาประดิษฐ์สมัยใหม่ /'],
                            ['b' => 'แนวคิดและการประยุกต์ใช้'],
                            ['c' => 'สมชาย ใจดี'],
                        ],
                    ],
                ],
                [
                    '888' => [
                        'ind1' => ' ',
                        'ind2' => '4',
                        'subfields' => [
                            ['a' => 'Custom field value'],
                        ],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $parsed = MarcFormatter::parse($rawJson);

        $this->assertSame('00714cam a2200205 a 4500', $parsed['leader']);
        $this->assertCount(7, $parsed['fields']);

        // Control field 001
        $f001 = $parsed['fields'][0];
        $this->assertSame('001', $f001['tag']);
        $this->assertTrue($f001['is_control']);
        $this->assertSame('98765', $f001['value']);
        $this->assertSame('Control Number', $f001['label_en']);
        $this->assertStringContainsString('เลขควบคุม', $f001['label_th']);
        $this->assertCount(0, $f001['subfields']);

        // Data field 245
        $f245 = $parsed['fields'][5];
        $this->assertSame('245', $f245['tag']);
        $this->assertFalse($f245['is_control']);
        $this->assertSame('1', $f245['ind1']);
        $this->assertSame('0', $f245['ind2']);
        $this->assertSame('Title Statement', $f245['label_en']);
        $this->assertStringContainsString('ชื่อเรื่อง', $f245['label_th']);
        $this->assertCount(3, $f245['subfields']);
        $this->assertSame('a', $f245['subfields'][0]['code']);
        $this->assertSame('ปัญญาประดิษฐ์สมัยใหม่ /', $f245['subfields'][0]['value']);
        $this->assertFalse($f245['subfields'][0]['is_url']);

        // Unknown tag fallback
        $f888 = $parsed['fields'][6];
        $this->assertSame('888', $f888['tag']);
        $this->assertSame('Field 888', $f888['label_en']);
        $this->assertSame('ฟิลด์ 888', $f888['label_th']);
        $this->assertSame('_', MarcFormatter::formatIndicatorForDisplay($f888['ind1']));
        $this->assertSame('4', MarcFormatter::formatIndicatorForDisplay($f888['ind2']));
    }

    public function testToPlainMarcTextFormatting(): void
    {
        $parsed = MarcFormatter::parse([
            'leader' => '00714cam a2200205 a 4500',
            'fields' => [
                ['001' => '12345'],
                [
                    '020' => [
                        'ind1' => ' ',
                        'ind2' => ' ',
                        'subfields' => [
                            ['a' => '9780134685991'],
                        ],
                    ],
                ],
                [
                    '245' => [
                        'ind1' => '1',
                        'ind2' => '0',
                        'subfields' => [
                            ['a' => 'Effective Java /'],
                            ['c' => 'Joshua Bloch.'],
                        ],
                    ],
                ],
            ],
        ]);

        $plain = MarcFormatter::toPlainMarcText($parsed);

        $this->assertStringContainsString('LDR 00714cam a2200205 a 4500', $plain);
        $this->assertStringContainsString('001    12345', $plain);
        $this->assertStringContainsString('020 __ $a 9780134685991', $plain);
        $this->assertStringContainsString('245 10 $a Effective Java / $c Joshua Bloch.', $plain);
    }

    public function testSubfieldUrlSecurityAllowsOnlyHttpAndHttpsOnDollarU(): void
    {
        $parsed = MarcFormatter::parse([
            'fields' => [
                [
                    '856' => [
                        'ind1' => '4',
                        'ind2' => '0',
                        'subfields' => [
                            ['u' => 'https://library.example.edu/ebooks/ai-2025.pdf'],
                            ['u' => 'http://opac.example.org/doc/42'],
                            ['u' => 'javascript:alert(1)'],
                            ['u' => 'JAVASCRIPT:void(0)'],
                            ['u' => 'data:text/html,<script>alert(1)</script>'],
                            ['u' => 'vbscript:msgbox(1)'],
                            ['u' => 'file:///etc/passwd'],
                            ['z' => 'https://should-not-be-link-on-non-u.example.org'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertCount(1, $parsed['fields']);
        $subfields = $parsed['fields'][0]['subfields'];
        $this->assertCount(8, $subfields);

        $this->assertTrue($subfields[0]['is_url'], 'https:// in $u must be marked as safe URL');
        $this->assertTrue($subfields[1]['is_url'], 'http:// in $u must be marked as safe URL');
        $this->assertFalse($subfields[2]['is_url'], 'javascript: must be rejected');
        $this->assertFalse($subfields[3]['is_url'], 'uppercase JAVASCRIPT: must be rejected');
        $this->assertFalse($subfields[4]['is_url'], 'data: URI must be rejected');
        $this->assertFalse($subfields[5]['is_url'], 'vbscript: URI must be rejected');
        $this->assertFalse($subfields[6]['is_url'], 'file:// URI must be rejected');
        $this->assertFalse($subfields[7]['is_url'], 'Non-$u subfield must not be marked is_url');
    }

    public function testGracefulHandlingOfEmptyMalformedAndOaiVariants(): void
    {
        $empty = MarcFormatter::parse(null);
        $this->assertSame('', $empty['leader']);
        $this->assertCount(0, $empty['fields']);
        $this->assertSame('', MarcFormatter::toPlainMarcText($empty));

        $malformed = MarcFormatter::parse('{not-valid-json');
        $this->assertSame('', $malformed['leader']);
        $this->assertCount(0, $malformed['fields']);

        // OAI-PMH Dublin Core fallback shape: {'oai_identifier': '...', 'fields': {'oai_dc': {...}}}
        $oaiDc = MarcFormatter::parse([
            'oai_identifier' => 'oai:koha:123',
            'fields' => [
                'oai_dc' => [
                    'title' => ['Dublin Core Title'],
                ],
            ],
        ]);
        $this->assertSame('', $oaiDc['leader']);
        $this->assertCount(0, $oaiDc['fields']);
    }
}
