<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\SearchController;
use App\Repositories\BiblioRepository;
use App\Services\AiClientService;
use App\Support\SmartQueryHelper;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class SmartQueryHelperTest extends TestCase
{
    public function testDetectsAndConvertsThaiEnglishWrongKeyboardLayout(): void
    {
        // "python" typed on Thai Kedmanee keyboard -> "ยัะ้นื"
        $this->assertSame('python', SmartQueryHelper::thaiToEnglishLayout('ยัะ้นื'));
        $fixEn = SmartQueryHelper::detectWrongKeyboardLayout('ยัะ้นื');
        $this->assertNotNull($fixEn);
        $this->assertSame('python', $fixEn['converted']);
        $this->assertSame('th_to_en', $fixEn['direction']);

        // "introduction" typed on Thai Kedmanee keyboard -> "รืะพนกีแะรนื"
        $this->assertSame('introduction', SmartQueryHelper::thaiToEnglishLayout('รืะพนกีแะรนื'));
        $fixIntro = SmartQueryHelper::detectWrongKeyboardLayout('รืะพนกีแะรนื');
        $this->assertNotNull($fixIntro);
        $this->assertSame('introduction', $fixIntro['converted']);

        // "หนังสือ" typed on US QWERTY keyboard -> "หนังสือ" = s (ห) + ท? wait: ห=s, น=o, ั=y, ง=', ส=l, ื=n, อ=v -> "soy'lnv"
        $this->assertSame('หนังสือ', SmartQueryHelper::englishToThaiLayout("soy'lnv"));
        $fixTh = SmartQueryHelper::detectWrongKeyboardLayout("soy'lnv");
        $this->assertNotNull($fixTh);
        $this->assertSame('หนังสือ', $fixTh['converted']);
        $this->assertSame('en_to_th', $fixTh['direction']);

        // Normal Thai and English words must NOT trigger false positives
        $this->assertNull(SmartQueryHelper::detectWrongKeyboardLayout('ปัญญาประดิษฐ์'));
        $this->assertNull(SmartQueryHelper::detectWrongKeyboardLayout('python'));
        $this->assertNull(SmartQueryHelper::detectWrongKeyboardLayout('978-0262046305'));
    }

    public function testTransliterationAndFuzzySuggestions(): void
    {
        $this->assertSame('python', SmartQueryHelper::findTransliteration('ไพธอน'));
        $this->assertSame('marketing', SmartQueryHelper::findTransliteration('มาร์เก็ตติ้ง'));
        $this->assertSame('ไพธอน', SmartQueryHelper::findTransliteration('Python'));

        $fuzzy = SmartQueryHelper::findFuzzySuggestions('pythom', ['Python', 'Physics', 'Algorithms'], 2);
        $this->assertSame(['Python'], $fuzzy);
    }

    public function testSearchControllerAutoAppliesKeyboardLayoutCorrectionAndRespectsExactFlag(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, [
            'title' => 'Python Programming for Data Science',
            'author' => 'Alice Smith',
            'pub_year' => 2025,
        ]);

        // Unreachable AI URL so SearchController uses fast local FULLTEXT path
        $aiClient = new AiClientService('http://127.0.0.1:1', 'test-key', 1, 1);
        $controller = new SearchController(new BiblioRepository($pdo), $aiClient);

        // Wrong layout query "ยัะ้นื" -> auto-corrects to "python" and returns book #10
        $res = $controller->search(['query' => ['q' => 'ยัะ้นื']]);
        $this->assertSame(200, $res->getStatusCode());
        $data = $res->getPayload()['data'];
        $this->assertSame('python', $data['effective_query']);
        $this->assertIsArrayOrNotNull($data['query_correction']);
        $this->assertSame('keyboard_layout', $data['query_correction']['type']);
        $this->assertSame('python', $data['query_correction']['corrected_query']);
        $this->assertTrue(count($data['items']) >= 1);

        // When exact=1, do not auto-correct
        $exactRes = $controller->search(['query' => ['q' => 'ยัะ้นื', 'exact' => '1']]);
        $exactData = $exactRes->getPayload()['data'];
        $this->assertNull($exactData['query_correction']);
        $this->assertSame(0, count($exactData['items']));

        // Suggest endpoint also recovers wrong layout
        $suggestRes = $controller->suggest(['query' => ['q' => 'ยัะ้นื']]);
        $suggestData = $suggestRes->getPayload()['data'];
        $this->assertSame('python', $suggestData['corrected_query']);
        $this->assertTrue(count($suggestData['suggestions']) >= 1);
    }

    private function assertIsArrayOrNotNull(mixed $value): void
    {
        $this->assertTrue(is_array($value), 'Expected array value');
    }
}
