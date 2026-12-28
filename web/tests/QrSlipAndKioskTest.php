<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Web\PageController;
use App\Core\Csrf;
use App\Repositories\BiblioRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class QrSlipAndKioskTest extends TestCase
{
    public function testBookSlipRendersCallNumberAndReturns404ForUnknownBook(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(7, [
            'title' => 'Introduction to Algorithms',
            'subtitle' => 'Fourth Edition',
            'author' => 'Thomas H. Cormen',
            'publisher' => 'MIT Press',
            'pub_year' => 2022,
            'isbn' => '978-0262046305',
            'call_number' => 'QA76.6 .I5858 2022',
        ]);

        $controller = new PageController(new Csrf(str_repeat('a', 64)), new BiblioRepository($pdo));

        $okRes = $controller->bookSlip(['params' => ['id' => '7'], 'query' => [], 'cookies' => []]);
        $this->assertSame(200, $okRes->getStatusCode());
        $body = (string) $okRes->getRawBody();
        $this->assertStringContainsString('QA76.6 .I5858 2022', $body);
        $this->assertStringContainsString('Introduction to Algorithms', $body);
        $this->assertStringContainsString('opacSlipCopyCallNoBtn', $body);
        $this->assertStringContainsString('opacSlipPrintBtn', $body);

        $notFoundRes = $controller->bookSlip(['params' => ['id' => '9999'], 'query' => [], 'cookies' => []]);
        $this->assertSame(404, $notFoundRes->getStatusCode());
    }

    public function testKioskPageRendersAndClampsInactivityTimeout(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(7, [
            'title' => 'Introduction to Algorithms',
            'call_number' => 'QA76.6 .I5858 2022',
        ]);

        $controller = new PageController(new Csrf(str_repeat('a', 64)), new BiblioRepository($pdo));

        $res = $controller->kiosk(['query' => ['timeout' => '5'], 'cookies' => []]);
        $this->assertSame(200, $res->getStatusCode());
        $body = (string) $res->getRawBody();
        $this->assertStringContainsString('data-kiosk-page="1"', $body);
        $this->assertStringContainsString('data-kiosk-timeout="30"', $body);
        $this->assertStringContainsString('opacKioskBar', $body);
        $this->assertStringContainsString('kiosk.js', $body);

        $bookRes = $controller->bookDetail(['params' => ['id' => '7'], 'query' => [], 'cookies' => []]);
        $this->assertSame(200, $bookRes->getStatusCode());
        $bookBody = (string) $bookRes->getRawBody();
        $this->assertStringContainsString('opacQrSlipModal', $bookBody);
        $this->assertStringContainsString('/books/7/slip', $bookBody);
    }
}
