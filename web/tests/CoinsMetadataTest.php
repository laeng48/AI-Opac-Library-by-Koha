<?php

declare(strict_types=1);

namespace Tests;

use App\Support\CoinsMetadata;
use PHPUnit\Framework\TestCase;

final class CoinsMetadataTest extends TestCase
{
    public function testBuildsOpenUrlCoinsAndHeadMetaForBookAndThaiRecords(): void
    {
        $biblio = [
            'id' => 42,
            'title' => 'ปัญญาประดิษฐ์สมัยใหม่ /',
            'subtitle' => 'แนวคิดและการประยุกต์',
            'author' => 'สมชาย ใจดี,',
            'additional_authors' => json_encode(['Jane Doe', 'สมชาย ใจดี']),
            'publisher' => 'สำนักพิมพ์มหาวิทยาลัย',
            'pub_year' => '2025',
            'edition' => 'พิมพ์ครั้งที่ 2',
            'isbn' => '978-616-123-456-7 (pbk.)',
            'language' => 'th',
            'item_type' => 'BOOK',
            'subjects' => json_encode(['Artificial Intelligence', 'Machine Learning']),
        ];

        $coinsTitle = CoinsMetadata::buildCoinsTitle($biblio, 'https://opac.example.edu/books/42');
        $this->assertStringContainsString('url_ver=Z39.88-2004', $coinsTitle);
        $this->assertStringContainsString('rft_val_fmt=' . rawurlencode('info:ofi/fmt:kev:mtx:book'), $coinsTitle);
        $this->assertStringContainsString('rft.genre=book', $coinsTitle);
        $this->assertStringContainsString('rft.btitle=' . rawurlencode('ปัญญาประดิษฐ์สมัยใหม่: แนวคิดและการประยุกต์'), $coinsTitle);
        $this->assertStringContainsString('rft.au=' . rawurlencode('สมชาย ใจดี'), $coinsTitle);
        $this->assertStringContainsString('rft.au=' . rawurlencode('Jane Doe'), $coinsTitle);
        $this->assertStringContainsString('rft.isbn=978-616-123-456-7', $coinsTitle);
        $this->assertStringContainsString('rft.date=2025', $coinsTitle);
        $this->assertStringContainsString('rft_id=' . rawurlencode('https://opac.example.edu/books/42'), $coinsTitle);

        $span = CoinsMetadata::renderCoinsSpan($biblio, 'https://opac.example.edu/books/42');
        $this->assertStringContainsString('<span class="Z3988" title="', $span);
        $this->assertStringContainsString('</span>', $span);

        $metaTags = CoinsMetadata::buildHeadMetaTags($biblio, 'https://opac.example.edu/books/42');
        $names = array_column($metaTags, 'name');
        $this->assertTrue(in_array('citation_title', $names, true));
        $this->assertTrue(in_array('citation_author', $names, true));
        $this->assertTrue(in_array('citation_isbn', $names, true));
        $this->assertTrue(in_array('citation_publication_date', $names, true));
        $this->assertTrue(in_array('citation_abstract_html_url', $names, true));
        $this->assertTrue(in_array('DC.title', $names, true));
        $this->assertTrue(in_array('DC.creator', $names, true));
        $this->assertTrue(in_array('DC.type', $names, true));
    }

    public function testBuildsJournalAndThesisFormatsAndRejectsUnsafeUrls(): void
    {
        $journal = [
            'title' => 'Journal of Library AI',
            'item_type' => 'SERIAL',
            'isbn' => '1234-567X',
            'pub_year' => 2024,
        ];
        $journalCoins = CoinsMetadata::buildCoinsTitle($journal, 'javascript:alert(1)');
        $this->assertStringContainsString('rft.genre=journal', $journalCoins);
        $this->assertStringContainsString('rft.jtitle=' . rawurlencode('Journal of Library AI'), $journalCoins);
        $this->assertStringContainsString('rft.issn=1234-567X', $journalCoins);
        $this->assertStringNotContainsString('javascript', $journalCoins);

        $thesis = [
            'title' => 'Deep Learning for Thai OPAC',
            'item_type' => 'THESIS',
        ];
        $thesisCoins = CoinsMetadata::buildCoinsTitle($thesis);
        $this->assertStringContainsString('rft_val_fmt=' . rawurlencode('info:ofi/fmt:kev:mtx:dissertation'), $thesisCoins);
        $this->assertStringContainsString('rft.title=' . rawurlencode('Deep Learning for Thai OPAC'), $thesisCoins);

        $this->assertSame('', CoinsMetadata::renderCoinsSpan(['title' => '']));
        $this->assertSame([], CoinsMetadata::buildHeadMetaTags(['title' => '']));
    }
}
