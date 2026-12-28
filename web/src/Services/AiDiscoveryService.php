<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\PurchaseSuggestionRepository;

/**
 * Grounded AI Discovery Service powering:
 * 1. AI Reading Pack Generator (Research Topic / Course Syllabus -> 3-tier curated real catalog list)
 * 2. AI Book Comparator (Structured side-by-side comparison of 2-4 real catalog books)
 * 3. AI Collection Gap Advisor (Clusters Zero-Result Queries + Suggestions for acquisition planning)
 *
 * Uses the configured OpenAI-compatible LLM (Ollama / vLLM / Cloud) when reachable, and
 * falls back deterministically without hallucinating any non-existent books when offline.
 */
class AiDiscoveryService
{
    private readonly string $llmBaseUrl;
    private readonly string $llmApiKey;
    private readonly string $llmModel;
    private readonly int $llmTimeout;

    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly AiClientService $aiClientService,
        private readonly ?AnalyticsRepository $analyticsRepository = null,
        private readonly ?PurchaseSuggestionRepository $suggestionRepository = null,
        ?string $llmBaseUrl = null,
        ?string $llmApiKey = null,
        ?string $llmModel = null,
        ?int $llmTimeout = null
    ) {
        $this->llmBaseUrl = rtrim($llmBaseUrl ?? Env::getString('LLM_BASE_URL', ''), '/');
        $this->llmApiKey = $llmApiKey ?? Env::getString('LLM_API_KEY', '');
        $this->llmModel = $llmModel ?? Env::getString('LLM_MODEL', '');
        $this->llmTimeout = max(3, min(45, $llmTimeout ?? Env::getInt('AI_CHAT_TIMEOUT_SECONDS', 25)));
    }

    /**
     * 1. AI Reading Pack Generator (Topic / Course Syllabus -> Grounded 3-Tier Reading Pack).
     *
     * @return array<string, mixed>
     */
    public function generateReadingPack(string $topic, string $syllabus = '', int $maxBooks = 9, ?int $userId = null): array
    {
        $cleanTopic = trim($topic);
        $cleanSyllabus = trim($syllabus);
        $limit = max(3, min(15, $maxBooks));

        $searchTerms = $this->extractKeywords($cleanTopic . ' ' . $cleanSyllabus);
        $primaryQuery = $cleanTopic !== '' ? $cleanTopic : implode(' ', array_slice($searchTerms, 0, 5));

        // 1. Gather real catalog candidates (MySQL FULLTEXT + Hybrid AI Semantic Search)
        $candidates = [];
        $candidateOrder = [];

        $addRows = static function (array $rows) use (&$candidates, &$candidateOrder): void {
            foreach ($rows as $row) {
                if (!is_array($row) || empty($row['id'])) {
                    continue;
                }
                $bid = (int) $row['id'];
                if (!isset($candidates[$bid])) {
                    $candidates[$bid] = $row;
                    $candidateOrder[] = $bid;
                }
            }
        };

        if ($primaryQuery !== '') {
            $ft = $this->biblioRepository->searchFulltext($primaryQuery, [], 1, 20);
            $addRows($ft['items']);

            // Try Python AI Hybrid Semantic Search for deeper conceptual matches
            $kwCandidates = [];
            foreach ($ft['items'] as $idx => $r) {
                $kwCandidates[] = [
                    'biblio_id' => (int) $r['id'],
                    'score' => (float) ($r['relevance_score'] ?? 1.0),
                    'rank' => $idx + 1,
                ];
            }
            $aiRes = $this->aiClientService->hybridSearch([
                'query' => mb_substr($primaryQuery, 0, 300),
                'user_id' => $userId,
                'keyword_candidates' => $kwCandidates,
                'filters' => [],
                'page' => 1,
                'limit' => 18,
            ]);
            if ($aiRes['ok'] && is_array($aiRes['data']['items'] ?? null)) {
                $aiIds = [];
                foreach ($aiRes['data']['items'] as $aiItem) {
                    if (is_array($aiItem) && !empty($aiItem['biblio_id'])) {
                        $aiIds[] = (int) $aiItem['biblio_id'];
                    }
                }
                if ($aiIds !== []) {
                    $fetched = $this->biblioRepository->findByIds($aiIds);
                    $orderedFetched = [];
                    foreach ($aiIds as $aid) {
                        if (isset($fetched[$aid])) {
                            $orderedFetched[] = $fetched[$aid];
                        }
                    }
                    $addRows($orderedFetched);
                }
            }
        }

        // If syllabus has multiple subtopics and we still have few candidates, search top extracted keywords
        if (count($candidates) < $limit && count($searchTerms) > 1) {
            foreach (array_slice($searchTerms, 0, 5) as $kw) {
                if (count($candidates) >= 18) {
                    break;
                }
                $subRes = $this->biblioRepository->searchFulltext($kw, [], 1, 6);
                $addRows($subRes['items']);
            }
        }

        if ($candidates === []) {
            return [
                'topic' => $primaryQuery,
                'overview' => 'ไม่พบรายการหนังสือในคลังห้องสมุดที่ตรงกับหัวข้อหรือเนื้อหาวิชานี้ คุณสามารถลองปรับคำสำคัญให้กว้างขึ้น หรือส่งคำขอเสนอซื้อหนังสือเข้าห้องสมุดได้',
                'tiers' => [],
                'all_biblio_ids' => [],
                'total_books' => 0,
                'ai_powered' => false,
                'keywords_extracted' => array_slice($searchTerms, 0, 8),
            ];
        }

        $topCandidateIds = array_slice($candidateOrder, 0, min(18, count($candidateOrder)));
        $topCandidates = [];
        foreach ($topCandidateIds as $cid) {
            $topCandidates[$cid] = $candidates[$cid];
        }

        // 2. Ask LLM to organize real catalog books into 3 progressive learning tiers
        $llmPlan = $this->tryLlmReadingPack($primaryQuery, $cleanSyllabus, $topCandidates, $limit);
        if ($llmPlan !== null) {
            return $llmPlan + ['keywords_extracted' => array_slice($searchTerms, 0, 8)];
        }

        // 3. Deterministic Grounded Fallback (always 100% real catalog books)
        return $this->buildDeterministicReadingPack($primaryQuery, $topCandidates, $limit) + [
            'keywords_extracted' => array_slice($searchTerms, 0, 8),
        ];
    }

    /**
     * 2. AI Book Comparator (Side-by-side comparison of 2-4 real catalog books).
     *
     * @param list<int> $biblioIds
     * @return array<string, mixed>
     */
    public function compareBooks(array $biblioIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $biblioIds), static fn (int $id): bool => $id > 0)));
        $uniqueIds = array_slice($uniqueIds, 0, 4);

        $bookMap = $this->biblioRepository->findByIds($uniqueIds);
        $orderedBooks = [];
        foreach ($uniqueIds as $id) {
            if (isset($bookMap[$id])) {
                $orderedBooks[] = $bookMap[$id];
            }
        }

        if (count($orderedBooks) < 2) {
            return [
                'error' => 'NOT_ENOUGH_BOOKS',
                'books' => [],
            ];
        }

        $llmComp = $this->tryLlmCompareBooks($orderedBooks);
        if ($llmComp !== null) {
            return $llmComp;
        }

        return $this->buildDeterministicComparison($orderedBooks);
    }

    /**
     * 3. AI Collection Gap Advisor (Analyzes Zero-Result Queries & Suggestions for Librarians).
     *
     * @return array<string, mixed>
     */
    public function analyzeCollectionGaps(int $limit = 60): array
    {
        $zeroRows = [];
        if ($this->analyticsRepository !== null) {
            $res = $this->analyticsRepository->getZeroResultQueries(0, max(10, min(100, $limit)));
            $zeroRows = $res['items'];
        }

        $pendingSuggestions = [];
        if ($this->suggestionRepository !== null) {
            try {
                $pendingSuggestions = $this->suggestionRepository->listForAdmin('pending', 20);
            } catch (\Throwable) {
                $pendingSuggestions = [];
            }
        }

        if ($zeroRows === [] && $pendingSuggestions === []) {
            return [
                'summary' => 'ยังไม่มีข้อมูลคำค้นหาที่ไม่พบ (Zero-Result Queries) เพียงพอสำหรับวิเคราะห์ช่องว่างคลังหนังสือในขณะนี้',
                'total_zero_queries' => 0,
                'total_searches_missed' => 0,
                'clusters' => [],
                'ai_powered' => false,
            ];
        }

        $totalMissed = 0;
        foreach ($zeroRows as $row) {
            $totalMissed += (int) ($row['frequency'] ?? 1);
        }

        $llmReport = $this->tryLlmCollectionGapReport($zeroRows, $pendingSuggestions, $totalMissed);
        if ($llmReport !== null) {
            return $llmReport;
        }

        return $this->buildDeterministicGapReport($zeroRows, $pendingSuggestions, $totalMissed);
    }

    /**
     * Call OpenAI-compatible Chat Completions endpoint expecting a JSON object response.
     * Protected so unit tests can override cleanly without network calls.
     *
     * @return array<string, mixed>|null
     */
    protected function callLlmJson(string $systemPrompt, string $userPrompt): ?array
    {
        if ($this->llmBaseUrl === '' || $this->llmModel === '' || !extension_loaded('curl')) {
            return null;
        }

        $endpoint = $this->llmBaseUrl . '/chat/completions';
        $payload = json_encode([
            'model' => $this->llmModel,
            'temperature' => 0.2,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (!is_string($payload)) {
            return null;
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->llmApiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->llmApiKey;
        }

        $ch = curl_init($endpoint);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $this->llmTimeout,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($raw) || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $content = is_array($decoded)
            ? (string) ($decoded['choices'][0]['message']['content'] ?? '')
            : '';

        if (trim($content) === '') {
            return null;
        }

        // Strip markdown ```json ... ``` fences if present
        if (preg_match('/```(?:json)?\s*(\{[\s\S]*\})\s*```/u', $content, $m) === 1) {
            $content = $m[1];
        } elseif (preg_match('/(\{[\s\S]*\})/u', $content, $m) === 1) {
            $content = $m[1];
        }

        $parsed = json_decode(trim($content), true);
        return is_array($parsed) ? $parsed : null;
    }

    /**
     * @param array<int, array<string, mixed>> $candidates
     * @return array<string, mixed>|null
     */
    private function tryLlmReadingPack(string $topic, string $syllabus, array $candidates, int $limit): ?array
    {
        $catalogLines = [];
        foreach ($candidates as $bid => $b) {
            $catalogLines[] = sprintf(
                '- id:%d | title:%s | author:%s | year:%s | call:%s | subjects:%s | abstract:%s',
                $bid,
                (string) ($b['title'] ?? ''),
                (string) ($b['author'] ?? ''),
                (string) ($b['pub_year'] ?? ''),
                (string) ($b['call_number'] ?? ''),
                implode(', ', $this->decodeList($b['subjects'] ?? null)),
                mb_substr((string) ($b['abstract'] ?? ''), 0, 140)
            );
        }

        $sysPrompt = 'คุณคือบรรณารักษ์วิชาการ AI ที่จัดชุดหนังสือ (Reading Pack) จากคลังหนังสือจริงเท่านั้น '
            . 'ตอบเป็น JSON เท่านั้นตามโครงสร้าง: {"overview":"สรุปภาพรวมชุดหนังสือ 1-2 ประโยค","tiers":[{"level":"foundation|core|advanced","title":"ชื่อกลุ่ม","description":"คำอธิบายสั้นๆ","items":[{"biblio_id":123,"reason":"เหตุผลที่ควรอ่านเล่มนี้ 1 ประโยค"}]}]} '
            . 'กฎเหล็ก: ใช้เฉพาะ biblio_id ที่มีในรายการด้านล่าง ห้ามแต่งหนังสือเอง และเลือกไม่เกิน ' . $limit . ' เล่มรวมทั้งหมด';

        $userPrompt = "หัวข้อ/รายวิชา: {$topic}\n"
            . ($syllabus !== '' ? ("เนื้อหา Syllabus:\n" . mb_substr($syllabus, 0, 1800) . "\n\n") : "\n")
            . "รายการหนังสือจริงในห้องสมุด:\n" . implode("\n", $catalogLines);

        $json = $this->callLlmJson($sysPrompt, $userPrompt);
        if (!is_array($json) || !is_array($json['tiers'] ?? null)) {
            return null;
        }

        $tiers = [];
        $usedIds = [];

        foreach ($json['tiers'] as $rawTier) {
            if (!is_array($rawTier) || !is_array($rawTier['items'] ?? null)) {
                continue;
            }
            $tierBooks = [];
            foreach ($rawTier['items'] as $item) {
                if (!is_array($item) || empty($item['biblio_id'])) {
                    continue;
                }
                $bid = (int) $item['biblio_id'];
                if (!isset($candidates[$bid]) || isset($usedIds[$bid]) || count($usedIds) >= $limit) {
                    continue;
                }
                $usedIds[$bid] = true;
                $tierBooks[] = $this->formatPackBook($candidates[$bid], (string) ($item['reason'] ?? 'ตรงกับหัวข้อที่ศึกษา'));
            }
            if ($tierBooks !== []) {
                $tiers[] = [
                    'level' => (string) ($rawTier['level'] ?? 'core'),
                    'title' => trim((string) ($rawTier['title'] ?? 'ชุดหนังสือแนะนำ')),
                    'description' => trim((string) ($rawTier['description'] ?? '')),
                    'books' => $tierBooks,
                ];
            }
        }

        if ($tiers === []) {
            return null;
        }

        return [
            'topic' => $topic,
            'overview' => trim((string) ($json['overview'] ?? 'AI คัดเลือกและจัดลำดับหนังสือจริงจากคลังห้องสมุดสำหรับหัวข้อนี้เรียบร้อยแล้ว')),
            'tiers' => $tiers,
            'all_biblio_ids' => array_keys($usedIds),
            'total_books' => count($usedIds),
            'ai_powered' => true,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $candidates
     * @return array<string, mixed>
     */
    private function buildDeterministicReadingPack(string $topic, array $candidates, int $limit): array
    {
        $foundation = [];
        $core = [];
        $advanced = [];

        $selected = array_slice($candidates, 0, $limit, true);
        foreach ($selected as $b) {
            $haystack = mb_strtolower(
                (string) ($b['title'] ?? '') . ' ' . (string) ($b['subtitle'] ?? '') . ' ' . (string) ($b['abstract'] ?? ''),
                'UTF-8'
            );
            if (preg_match('/พื้นฐาน|เบื้องต้น|หลักการ|คู่มือ|intro|fundamental|basic|beginner|primer|101|principle/u', $haystack) === 1) {
                $foundation[] = $this->formatPackBook($b, 'เหมาะสำหรับปูพื้นฐานและทำความเข้าใจแนวคิดหลักก่อนเริ่มเชิงลึก');
            } elseif (preg_match('/วิจัย|ประยุกต์|ขั้นสูง|วิเคราะห์|กรณีศึกษา|advanced|research|applied|case study|deep|modern/u', $haystack) === 1) {
                $advanced[] = $this->formatPackBook($b, 'เหมาะสำหรับศึกษาเชิงประยุกต์ เปรียบเทียบกรณีศึกษา และต่อยอดงานวิจัย');
            } else {
                $core[] = $this->formatPackBook($b, 'เนื้อหาแกนหลักครอบคลุมทฤษฎีและองค์ความรู้สำคัญของหัวข้อนี้');
            }
        }

        // Balance buckets if one bucket got everything
        if ($foundation === [] && count($core) >= 2) {
            $foundation[] = array_shift($core);
        }
        if ($advanced === [] && count($core) >= 2) {
            $advanced[] = array_pop($core);
        }

        $tiers = [];
        if ($foundation !== []) {
            $tiers[] = [
                'level' => 'foundation',
                'title' => 'ระดับ 1: ปูพื้นฐานและแนวคิดหลัก (Foundations)',
                'description' => 'เริ่มต้นทำความเข้าใจภาพรวมและคำศัพท์สำคัญ',
                'books' => $foundation,
            ];
        }
        if ($core !== []) {
            $tiers[] = [
                'level' => 'core',
                'title' => 'ระดับ 2: เนื้อหาแกนหลักและทฤษฎี (Core & Deep Dive)',
                'description' => 'เจาะลึกรายละเอียด หลักการ และวิธีปฏิบัติ',
                'books' => $core,
            ];
        }
        if ($advanced !== []) {
            $tiers[] = [
                'level' => 'advanced',
                'title' => 'ระดับ 3: การประยุกต์ใช้และงานวิจัย (Applied & Research)',
                'description' => 'ต่อยอดสู่โครงงาน วิทยานิพนธ์ และการนำไปใช้งานจริง',
                'books' => $advanced,
            ];
        }

        $allIds = [];
        foreach ($tiers as $t) {
            foreach ($t['books'] as $bk) {
                $allIds[] = (int) $bk['id'];
            }
        }

        return [
            'topic' => $topic,
            'overview' => sprintf(
                'คัดเลือกหนังสือจริงจากคลังห้องสมุดสำหรับหัวข้อ "%s" จำนวน %d เล่ม จัดลำดับจากพื้นฐานสู่การประยุกต์ใช้',
                $topic,
                count($allIds)
            ),
            'tiers' => $tiers,
            'all_biblio_ids' => $allIds,
            'total_books' => count($allIds),
            'ai_powered' => false,
        ];
    }

    /**
     * @param list<array<string, mixed>> $books
     * @return array<string, mixed>|null
     */
    private function tryLlmCompareBooks(array $books): ?array
    {
        $lines = [];
        $byId = [];
        foreach ($books as $b) {
            $bid = (int) $b['id'];
            $byId[$bid] = $b;
            $lines[] = sprintf(
                '- id:%d | title:%s | subtitle:%s | author:%s | year:%s | edition:%s | lang:%s | call:%s | subjects:%s | abstract:%s',
                $bid,
                (string) ($b['title'] ?? ''),
                (string) ($b['subtitle'] ?? ''),
                (string) ($b['author'] ?? ''),
                (string) ($b['pub_year'] ?? ''),
                (string) ($b['edition'] ?? ''),
                (string) ($b['language'] ?? ''),
                (string) ($b['call_number'] ?? ''),
                implode(', ', $this->decodeList($b['subjects'] ?? null)),
                mb_substr((string) ($b['abstract'] ?? ''), 0, 220)
            );
        }

        $sysPrompt = 'คุณคือบรรณารักษ์ AI เปรียบเทียบหนังสือจากข้อมูลจริงเท่านั้น ห้ามแต่งข้อมูลเอง '
            . 'ตอบเป็น JSON เท่านั้น: {"summary":"สรุปความแตกต่างภาพรวม 1-2 ประโยค","recommendation":"คำแนะนำว่าควรเลือกเล่มไหนก่อน","books":[{"biblio_id":1,"difficulty_level":"พื้นฐาน|ระดับกลาง|ขั้นสูง","scope":"ขอบเขตเนื้อหาสั้นกระชับ","recency":"ประเมินความทันสมัยจากปีพิมพ์","strengths":"จุดเด่นของเล่มนี้","best_for":"เหมาะกับใคร"}]}';

        $json = $this->callLlmJson($sysPrompt, "เปรียบเทียบหนังสือต่อไปนี้:\n" . implode("\n", $lines));
        if (!is_array($json) || !is_array($json['books'] ?? null)) {
            return null;
        }

        $compared = [];
        foreach ($json['books'] as $entry) {
            if (!is_array($entry) || empty($entry['biblio_id'])) {
                continue;
            }
            $bid = (int) $entry['biblio_id'];
            if (!isset($byId[$bid])) {
                continue;
            }
            $b = $byId[$bid];
            $compared[] = [
                'id' => $bid,
                'title' => (string) ($b['title'] ?? ''),
                'author' => (string) ($b['author'] ?? 'ไม่ระบุผู้แต่ง'),
                'pub_year' => $b['pub_year'] ?? null,
                'call_number' => (string) ($b['call_number'] ?? ''),
                'language' => (string) ($b['language'] ?? ''),
                'difficulty_level' => trim((string) ($entry['difficulty_level'] ?? 'ระดับกลาง')),
                'scope' => trim((string) ($entry['scope'] ?? '-')),
                'recency' => trim((string) ($entry['recency'] ?? '-')),
                'strengths' => trim((string) ($entry['strengths'] ?? '-')),
                'best_for' => trim((string) ($entry['best_for'] ?? '-')),
            ];
        }

        if (count($compared) < 2) {
            return null;
        }

        return [
            'summary' => trim((string) ($json['summary'] ?? '')),
            'recommendation' => trim((string) ($json['recommendation'] ?? '')),
            'books' => $compared,
            'ai_powered' => true,
        ];
    }

    /**
     * @param list<array<string, mixed>> $books
     * @return array<string, mixed>
     */
    private function buildDeterministicComparison(array $books): array
    {
        $currentYear = (int) date('Y');
        $compared = [];
        $newestTitle = '';
        $newestYear = 0;

        foreach ($books as $b) {
            $title = (string) ($b['title'] ?? '');
            $subjects = $this->decodeList($b['subjects'] ?? null);
            $abstract = trim((string) ($b['abstract'] ?? ''));
            $year = is_numeric($b['pub_year'] ?? null) ? (int) $b['pub_year'] : 0;
            $normalizedYear = $year > 2400 ? ($year - 543) : $year;

            if ($normalizedYear > $newestYear) {
                $newestYear = $normalizedYear;
                $newestTitle = $title;
            }

            $haystack = mb_strtolower($title . ' ' . (string) ($b['subtitle'] ?? '') . ' ' . $abstract, 'UTF-8');
            if (preg_match('/พื้นฐาน|เบื้องต้น|101|intro|basic|fundamental|beginner/u', $haystack) === 1) {
                $difficulty = 'พื้นฐาน (Beginner)';
                $bestFor = 'ผู้เริ่มต้นศึกษาหรือปูพื้นฐานรายวิชา';
            } elseif (preg_match('/ขั้นสูง|วิจัย|ประยุกต์|advanced|research|deep|architecture/u', $haystack) === 1) {
                $difficulty = 'ขั้นสูง (Advanced)';
                $bestFor = 'นักศึกษาชั้นปีสูง ผู้ทำโครงงาน/วิทยานิพนธ์';
            } else {
                $difficulty = 'ระดับกลาง (Intermediate)';
                $bestFor = 'ผู้เรียนทั่วไปที่ต้องการเนื้อหาครบถ้วนเป็นระบบ';
            }

            if ($normalizedYear > 0) {
                $age = max(0, $currentYear - $normalizedYear);
                $recency = $age <= 3
                    ? sprintf('ทันสมัยมาก (พิมพ์ปี %d)', $year)
                    : ($age <= 7 ? sprintf('ค่อนข้างทันสมัย (พิมพ์ปี %d)', $year) : sprintf('เนื้อหาแนวคลาสสิก/อ้างอิง (พิมพ์ปี %d)', $year));
            } else {
                $recency = 'ไม่ระบุปีที่พิมพ์';
            }

            $scope = $subjects !== []
                ? implode(', ', array_slice($subjects, 0, 4))
                : ($abstract !== '' ? mb_substr($abstract, 0, 90) . '…' : 'ครอบคลุมเนื้อหาตามชื่อเรื่อง');

            $strengths = !empty($b['edition'])
                ? 'ฉบับปรับปรุง (' . (string) $b['edition'] . ')'
                : ($abstract !== '' ? 'มีสาระสังเขปชัดเจน' : 'จัดหมวดหมู่ชัดเจนในคลังห้องสมุด');

            $compared[] = [
                'id' => (int) $b['id'],
                'title' => $title,
                'author' => (string) ($b['author'] ?? 'ไม่ระบุผู้แต่ง'),
                'pub_year' => $b['pub_year'] ?? null,
                'call_number' => (string) ($b['call_number'] ?? ''),
                'language' => (string) ($b['language'] ?? ''),
                'difficulty_level' => $difficulty,
                'scope' => $scope,
                'recency' => $recency,
                'strengths' => $strengths,
                'best_for' => $bestFor,
            ];
        }

        $rec = $newestTitle !== ''
            ? sprintf('หากต้องการเนื้อหาที่อัปเดตล่าสุด แนะนำเริ่มจาก "%s" และใช้เล่มอื่นประกอบเพื่อเปรียบเทียบมุมมอง', $newestTitle)
            : 'แนะนำเลือกเล่มระดับพื้นฐานก่อน แล้วค่อยต่อยอดด้วยเล่มเฉพาะทางตามหัวข้อที่สนใจ';

        return [
            'summary' => sprintf('เปรียบเทียบหนังสือจำนวน %d เล่มจากข้อมูลบรรณานุกรมจริงในคลังห้องสมุด', count($compared)),
            'recommendation' => $rec,
            'books' => $compared,
            'ai_powered' => false,
        ];
    }

    /**
     * @param list<array<string, mixed>> $zeroRows
     * @param list<array<string, mixed>> $pendingSuggestions
     * @return array<string, mixed>|null
     */
    private function tryLlmCollectionGapReport(array $zeroRows, array $pendingSuggestions, int $totalMissed): ?array
    {
        $queryLines = [];
        foreach (array_slice($zeroRows, 0, 40) as $r) {
            $queryLines[] = sprintf('- "%s" (ค้นไม่พบ %d ครั้ง)', (string) ($r['query_text'] ?? ''), (int) ($r['frequency'] ?? 1));
        }

        $sugLines = [];
        foreach (array_slice($pendingSuggestions, 0, 15) as $s) {
            $sugLines[] = sprintf('- "%s" (%s)', (string) ($s['title'] ?? ''), (string) ($s['author'] ?? ''));
        }

        $sysPrompt = 'คุณคือที่ปรึกษาฝ่ายจัดซื้อทรัพยากรห้องสมุดมหาวิทยาลัย (Collection Gap Advisor) '
            . 'วิเคราะห์คำค้นหาที่ผู้ใช้หาไม่พบ (Zero-Result Queries) และจัดกลุ่มเป็นหัวข้อเพื่อเสนอแนะการจัดซื้อ '
            . 'ตอบเป็น JSON เท่านั้น: {"summary":"สรุปภาพรวมช่องว่างคลังหนังสือ 2 ประโยค","clusters":[{"theme":"ชื่อกลุ่มหัวข้อที่ขาดแคลน","priority":"high|medium|normal","total_frequency":10,"sample_queries":["คำค้น1","คำค้น2"],"recommendation":"คำแนะนำแนวทาง/ประเภทหนังสือที่ควรจัดซื้อเพิ่ม"}]}';

        $userPrompt = "คำค้นหาที่ผู้ใช้หาไม่พบ:\n" . implode("\n", $queryLines)
            . ($sugLines !== [] ? ("\n\nคำขอเสนอซื้อจากสมาชิกที่รอพิจารณา:\n" . implode("\n", $sugLines)) : '');

        $json = $this->callLlmJson($sysPrompt, $userPrompt);
        if (!is_array($json) || !is_array($json['clusters'] ?? null)) {
            return null;
        }

        $clusters = [];
        foreach ($json['clusters'] as $c) {
            if (!is_array($c) || empty($c['theme'])) {
                continue;
            }
            $prio = strtolower(trim((string) ($c['priority'] ?? 'medium')));
            if (!in_array($prio, ['high', 'medium', 'normal'], true)) {
                $prio = 'medium';
            }
            $clusters[] = [
                'theme' => trim((string) $c['theme']),
                'priority' => $prio,
                'total_frequency' => max(1, (int) ($c['total_frequency'] ?? 1)),
                'sample_queries' => array_values(array_map('strval', is_array($c['sample_queries'] ?? null) ? $c['sample_queries'] : [])),
                'recommendation' => trim((string) ($c['recommendation'] ?? '')),
            ];
        }

        if ($clusters === []) {
            return null;
        }

        return [
            'summary' => trim((string) ($json['summary'] ?? '')),
            'total_zero_queries' => count($zeroRows),
            'total_searches_missed' => $totalMissed,
            'pending_suggestions_count' => count($pendingSuggestions),
            'clusters' => $clusters,
            'ai_powered' => true,
        ];
    }

    /**
     * @param list<array<string, mixed>> $zeroRows
     * @param list<array<string, mixed>> $pendingSuggestions
     * @return array<string, mixed>
     */
    private function buildDeterministicGapReport(array $zeroRows, array $pendingSuggestions, int $totalMissed): array
    {
        $buckets = [];
        foreach ($zeroRows as $row) {
            $q = trim((string) ($row['query_text'] ?? ''));
            $freq = max(1, (int) ($row['frequency'] ?? 1));
            if ($q === '') {
                continue;
            }
            $tokens = $this->extractKeywords($q);
            $key = $tokens[0] ?? mb_strtolower($q, 'UTF-8');

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'theme' => $q,
                    'total_frequency' => 0,
                    'sample_queries' => [],
                ];
            }
            $buckets[$key]['total_frequency'] += $freq;
            if (count($buckets[$key]['sample_queries']) < 5 && !in_array($q, $buckets[$key]['sample_queries'], true)) {
                $buckets[$key]['sample_queries'][] = $q;
            }
        }

        uasort($buckets, static fn (array $a, array $b): int => $b['total_frequency'] <=> $a['total_frequency']);
        $topBuckets = array_slice(array_values($buckets), 0, 8);

        $clusters = [];
        foreach ($topBuckets as $b) {
            $freq = (int) $b['total_frequency'];
            $priority = $freq >= 5 ? 'high' : ($freq >= 2 ? 'medium' : 'normal');
            $clusters[] = [
                'theme' => $b['theme'],
                'priority' => $priority,
                'total_frequency' => $freq,
                'sample_queries' => $b['sample_queries'],
                'recommendation' => sprintf(
                    'ควรพิจารณาจัดซื้อตำราหรืออีบุ๊กฉบับปรับปรุงล่าสุดในหัวข้อ "%s" เพื่อรองรับความต้องการสืบค้น (%d ครั้ง)',
                    $b['theme'],
                    $freq
                ),
            ];
        }

        return [
            'summary' => sprintf(
                'พบคำค้นหาที่ไม่พบหนังสือทั้งหมด %d คำ (รวม %d ครั้ง) และคำขอเสนอซื้อที่รอพิจารณา %d รายการ จัดกลุ่มหัวข้อเร่งด่วนได้ %d กลุ่ม',
                count($zeroRows),
                $totalMissed,
                count($pendingSuggestions),
                count($clusters)
            ),
            'total_zero_queries' => count($zeroRows),
            'total_searches_missed' => $totalMissed,
            'pending_suggestions_count' => count($pendingSuggestions),
            'clusters' => $clusters,
            'ai_powered' => false,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatPackBook(array $row, string $reason): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => (string) ($row['subtitle'] ?? ''),
            'author' => (string) ($row['author'] ?? ''),
            'pub_year' => $row['pub_year'] ?? null,
            'call_number' => (string) ($row['call_number'] ?? ''),
            'isbn' => (string) ($row['isbn'] ?? ''),
            'subjects' => $this->decodeList($row['subjects'] ?? null),
            'ai_reason' => trim($reason),
        ];
    }

    /**
     * @return list<string>
     */
    private function extractKeywords(string $text): array
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean) ?? '';
        $parts = preg_split('/\s+/u', trim($clean)) ?: [];
        $stopwords = [
            'the', 'and', 'for', 'with', 'from', 'that', 'this', 'into', 'about', 'using', 'course', 'syllabus',
            'ของ', 'และ', 'ใน', 'ที่', 'การ', 'ความ', 'เรื่อง', 'วิชา', 'สำหรับ', 'เพื่อ', 'กับ', 'โดย', 'หรือ', 'เป็น',
        ];
        $out = [];
        foreach ($parts as $p) {
            if (mb_strlen($p, 'UTF-8') < 2 || in_array($p, $stopwords, true)) {
                continue;
            }
            if (!in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function decodeList(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => trim($v) !== ''));
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('strval', $decoded), static fn (string $v): bool => trim($v) !== ''));
            }
        }
        return [];
    }
}
