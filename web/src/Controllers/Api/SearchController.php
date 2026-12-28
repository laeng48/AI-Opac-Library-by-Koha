<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Services\AiClientService;
use App\Support\MarcLinkExtractor;
use App\Support\SmartQueryHelper;

final class SearchController
{
    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly AiClientService $aiClientService
    ) {
    }

    /**
     * GET /api/v1/search?q=&page=&limit=&year_from=&year_to=&lang=&subject=&available_only=
     * Hybrid search combining MySQL FULLTEXT + Python Qdrant RRF/Re-ranker with automatic graceful fallback.
     *
     * @param array<string, mixed> $request
     */
    public function search(array $request): Response
    {
        $startNs = hrtime(true);

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $q = trim((string) ($query['q'] ?? ''));
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(50, (int) ($query['limit'] ?? 20)));

        $yearFrom = isset($query['year_from']) && $query['year_from'] !== '' && is_numeric($query['year_from'])
            ? (int) $query['year_from']
            : null;
        $yearTo = isset($query['year_to']) && $query['year_to'] !== '' && is_numeric($query['year_to'])
            ? (int) $query['year_to']
            : null;
        $lang = isset($query['lang']) && trim((string) $query['lang']) !== ''
            ? trim((string) $query['lang'])
            : null;
        $subject = isset($query['subject']) && trim((string) $query['subject']) !== ''
            ? trim((string) $query['subject'])
            : null;
        $availableOnly = isset($query['available_only'])
            && in_array(strtolower((string) $query['available_only']), ['1', 'true', 'yes'], true);

        $itemType = isset($query['item_type']) && trim((string) $query['item_type']) !== ''
            ? trim((string) $query['item_type'])
            : null;
        $branch = isset($query['branch']) && trim((string) $query['branch']) !== ''
            ? trim((string) $query['branch'])
            : null;
        $location = isset($query['location']) && trim((string) $query['location']) !== ''
            ? trim((string) $query['location'])
            : null;

        $allowedSorts = ['relevance', 'newest', 'year_desc', 'year_asc', 'title_asc', 'rating_desc'];
        $rawSort = isset($query['sort']) ? strtolower(trim((string) $query['sort'])) : 'relevance';
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'relevance';

        $allowedFields = ['all', 'title', 'author', 'subject', 'isbn', 'call_number'];
        $rawAdvField = isset($query['adv_field']) ? strtolower(trim((string) $query['adv_field'])) : 'all';
        $advField = in_array($rawAdvField, $allowedFields, true) ? $rawAdvField : 'all';

        $allowedOps = ['AND', 'OR', 'NOT'];
        $rawAdvOp = isset($query['adv_op']) ? strtoupper(trim((string) $query['adv_op'])) : 'AND';
        $advOp = in_array($rawAdvOp, $allowedOps, true) ? $rawAdvOp : 'AND';

        $advQ2 = isset($query['adv_q2']) ? trim((string) $query['adv_q2']) : '';
        $rawAdvField2 = isset($query['adv_field2']) ? strtolower(trim((string) $query['adv_field2'])) : 'all';
        $advField2 = in_array($rawAdvField2, $allowedFields, true) ? $rawAdvField2 : 'all';

        $filters = [
            'year_from' => $yearFrom,
            'year_to' => $yearTo,
            'lang' => $lang,
            'subject' => $subject,
            'available_only' => $availableOnly,
            'item_type' => $itemType,
            'branch' => $branch,
            'location' => $location,
            'sort' => $sort,
            'adv_field' => $advField,
            'adv_op' => $advOp,
            'adv_q2' => $advQ2,
            'adv_field2' => $advField2,
        ];

        $isAdvancedSearch = ($advField !== 'all' && $q !== '') || $advQ2 !== '';
        $exactMode = isset($query['exact']) && in_array(strtolower((string) $query['exact']), ['1', 'true', 'yes'], true);

        // 1. Fetch MySQL FULLTEXT / Advanced / faceted keyword candidates
        $useHybridPath = $q !== '' && !$isAdvancedSearch;
        $candidateLimit = $useHybridPath ? max(50, $limit * 2) : $limit;
        $candidatePage = $useHybridPath ? 1 : $page;
        $mysqlResult = $this->biblioRepository->searchFulltext($q, $filters, $candidatePage, $candidateLimit);

        // Smart Typo & Wrong Keyboard Layout Detection (Thai <-> English)
        $queryCorrection = null;
        $didYouMean = [];
        $effectiveQuery = $q;

        if ($useHybridPath && !$exactMode && $mysqlResult['total'] === 0) {
            $layoutFix = SmartQueryHelper::detectWrongKeyboardLayout($q);
            if ($layoutFix !== null) {
                $converted = $layoutFix['converted'];
                $retryResult = $this->biblioRepository->searchFulltext($converted, $filters, $candidatePage, $candidateLimit);
                if ($retryResult['total'] > 0) {
                    $mysqlResult = $retryResult;
                    $effectiveQuery = $converted;
                    $queryCorrection = [
                        'type' => 'keyboard_layout',
                        'direction' => $layoutFix['direction'],
                        'original_query' => $q,
                        'corrected_query' => $converted,
                        'auto_applied' => true,
                        'reason' => $layoutFix['direction'] === 'th_to_en'
                            ? 'ตรวจพบการพิมพ์ภาษาอังกฤษโดยลืมเปลี่ยนแป้นพิมพ์ไทย'
                            : 'ตรวจพบการพิมพ์ภาษาไทยโดยลืมเปลี่ยนแป้นพิมพ์อังกฤษ',
                    ];
                } else {
                    $didYouMean[] = $converted;
                }
            }

            if ($queryCorrection === null) {
                $translit = SmartQueryHelper::findTransliteration($q);
                if ($translit !== null) {
                    $translitResult = $this->biblioRepository->searchFulltext($translit, $filters, $candidatePage, $candidateLimit);
                    if ($translitResult['total'] > 0) {
                        $mysqlResult = $translitResult;
                        $effectiveQuery = $translit;
                        $queryCorrection = [
                            'type' => 'transliteration',
                            'original_query' => $q,
                            'corrected_query' => $translit,
                            'auto_applied' => true,
                            'reason' => 'จับคู่คำทับศัพท์ไทย-อังกฤษอัตโนมัติ',
                        ];
                    } elseif (!in_array($translit, $didYouMean, true)) {
                        $didYouMean[] = $translit;
                    }
                }
            }

            // Fuzzy Levenshtein "Did You Mean?" from catalog titles/authors/subjects when still zero results
            if ($queryCorrection === null && $mysqlResult['total'] === 0) {
                $prefix = mb_substr($q, 0, min(3, mb_strlen($q, 'UTF-8')), 'UTF-8');
                if ($prefix !== '') {
                    $candidateRows = $this->biblioRepository->suggest($prefix, 15);
                    $pool = [];
                    foreach ($candidateRows as $cRow) {
                        foreach ([(string) ($cRow['title'] ?? ''), (string) ($cRow['author'] ?? '')] as $fieldVal) {
                            $words = preg_split('/[\s,:;()\/\-]+/u', trim($fieldVal)) ?: [];
                            foreach ($words as $w) {
                                if (mb_strlen($w, 'UTF-8') >= 3) {
                                    $pool[] = $w;
                                }
                            }
                        }
                    }
                    foreach (SmartQueryHelper::findFuzzySuggestions($q, $pool, 3) as $fuzzyTerm) {
                        if (!in_array($fuzzyTerm, $didYouMean, true)) {
                            $didYouMean[] = $fuzzyTerm;
                        }
                    }
                }
            }
        }

        $searchMode = 'keyword_fallback';
        $normalizedQuery = $effectiveQuery !== '' ? $effectiveQuery : ($advQ2 !== '' ? $advQ2 : null);
        $fallbackReason = null;
        $items = [];
        $total = $mysqlResult['total'];

        // 2. If simple non-empty query, call Python AI Service for Hybrid Search (Qdrant + RRF + Re-ranker)
        if ($useHybridPath) {
            $keywordCandidates = [];
            foreach ($mysqlResult['items'] as $idx => $row) {
                $keywordCandidates[] = [
                    'biblio_id' => (int) $row['id'],
                    'score' => (float) ($row['relevance_score'] ?? 1.0),
                    'rank' => $idx + 1,
                ];
            }

            $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
            $candidateWindow = min(200, max(100, $page * $limit));
            $aiRes = $this->aiClientService->hybridSearch([
                'query' => $effectiveQuery,
                'user_id' => $userId,
                'keyword_candidates' => $keywordCandidates,
                'filters' => $filters,
                'page' => 1,
                'limit' => $candidateWindow,
            ]);

            if ($aiRes['ok'] && is_array($aiRes['data']) && isset($aiRes['data']['items']) && is_array($aiRes['data']['items'])) {
                $aiItems = $aiRes['data']['items'];
                $rankedIds = [];
                $scoreMap = [];
                foreach ($aiItems as $aiItem) {
                    if (!is_array($aiItem) || !isset($aiItem['biblio_id'])) {
                        continue;
                    }
                    $bid = (int) $aiItem['biblio_id'];
                    if ($bid > 0) {
                        $rankedIds[] = $bid;
                        $scoreMap[$bid] = [
                            'rrf_score' => (float) ($aiItem['rrf_score'] ?? 0.0),
                            'semantic_score' => (float) ($aiItem['semantic_score'] ?? 0.0),
                            'keyword_score' => (float) ($aiItem['keyword_score'] ?? 0.0),
                            'final_score' => (float) ($aiItem['final_score'] ?? 0.0),
                        ];
                    }
                }

                $biblioMap = $this->biblioRepository->findByIds($rankedIds);
                foreach ($rankedIds as $bid) {
                    if (!isset($biblioMap[$bid])) {
                        continue;
                    }
                    $row = $biblioMap[$bid];
                    if ($itemType !== null && (string) ($row['item_type'] ?? '') !== $itemType) {
                        continue;
                    }
                    if ($branch !== null && (string) ($row['branch_code'] ?? '') !== $branch) {
                        continue;
                    }
                    if ($location !== null && (string) ($row['shelving_location'] ?? '') !== $location) {
                        continue;
                    }
                    $formatted = $this->formatBiblio($row);
                    $formatted['scores'] = $scoreMap[$bid];
                    $items[] = $formatted;
                }

                $hasExtraFilter = $itemType !== null || $branch !== null || $location !== null;
                $total = $hasExtraFilter
                    ? count($items)
                    : (isset($aiRes['data']['total']) ? (int) $aiRes['data']['total'] : count($items));
                $normalizedQuery = is_string($aiRes['data']['normalized_query'] ?? null)
                    ? $aiRes['data']['normalized_query']
                    : $normalizedQuery;
                $searchMode = 'hybrid';
            } else {
                // Graceful fallback to MySQL FULLTEXT candidates
                $fallbackReason = $aiRes['error'] ?? 'AI service unavailable';
                foreach ($mysqlResult['items'] as $row) {
                    $formatted = $this->formatBiblio($row);
                    $formatted['scores'] = [
                        'rrf_score' => 0.0,
                        'semantic_score' => 0.0,
                        'keyword_score' => (float) ($row['relevance_score'] ?? 0.0),
                        'final_score' => (float) ($row['relevance_score'] ?? 0.0),
                    ];
                    $items[] = $formatted;
                }
            }

            // Attach calibrated Match Score (0-100%) + explainable match reasons for every candidate
            foreach ($items as $idx => $item) {
                $items[$idx] = array_merge($item, $this->computeMatchMetrics($item, $effectiveQuery, (string) $normalizedQuery, $searchMode));
            }

            // Sort according to requested sort parameter
            $this->sortSearchItems($items, $sort);

            // Paginate after global sorting
            $offset = ($page - 1) * $limit;
            $items = array_values(array_slice($items, $offset, $limit));
        } else {
            foreach ($mysqlResult['items'] as $row) {
                $formatted = $this->formatBiblio($row);
                if ($q !== '') {
                    $formatted['scores'] = [
                        'rrf_score' => 0.0,
                        'semantic_score' => 0.0,
                        'keyword_score' => (float) ($row['relevance_score'] ?? 0.0),
                        'final_score' => (float) ($row['relevance_score'] ?? 0.0),
                    ];
                    $formatted = array_merge($formatted, $this->computeMatchMetrics($formatted, $q, (string) ($normalizedQuery ?? $q), 'keyword_fallback'));
                }
                $items[] = $formatted;
            }
        }

        $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
        $topIds = array_values(array_map(static fn (array $item): int => (int) $item['id'], array_slice($items, 0, 10)));

        $searchLogId = null;
        if ($q !== '') {
            $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
            $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'guest|' . (string) ($request['ip'] ?? '127.0.0.1')));
            try {
                $searchLogId = $this->biblioRepository->logSearch([
                    'user_id' => $userId,
                    'session_hash' => $sessionHash,
                    'query_text' => $q,
                    'normalized_query' => $normalizedQuery,
                    'search_mode' => $searchMode,
                    'filters' => $filters,
                    'result_count' => $total,
                    'top_biblio_ids' => $topIds,
                    'response_time_ms' => $elapsedMs,
                ]);
            } catch (\Throwable $e) {
                error_log('[OPAC-SEARCH] Failed to log search: ' . $e->getMessage());
            }
        }

        $meta = [
            'search_mode' => $searchMode,
            'response_time_ms' => $elapsedMs,
            'fallback_used' => $fallbackReason !== null,
        ];
        if ($fallbackReason !== null) {
            $meta['fallback_reason'] = $fallbackReason;
        }

        return Response::success([
            'query' => $q,
            'effective_query' => $effectiveQuery,
            'normalized_query' => $normalizedQuery,
            'query_correction' => $queryCorrection,
            'did_you_mean' => $didYouMean,
            'search_mode' => $searchMode,
            'search_log_id' => $searchLogId,
            'items' => $items,
            'facets' => $mysqlResult['facets'],
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => $limit > 0 ? (int) ceil($total / $limit) : 0,
            ],
        ], $meta);
    }

    /**
     * GET /api/v1/search/suggest?q=
     *
     * @param array<string, mixed> $request
     */
    public function suggest(array $request): Response
    {
        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $q = trim((string) ($query['q'] ?? ''));
        $limit = max(1, min(15, (int) ($query['limit'] ?? 8)));

        if ($q === '' || mb_strlen($q) < 1) {
            return Response::success([
                'query' => $q,
                'suggestions' => [],
            ]);
        }

        $rows = $this->biblioRepository->suggest($q, $limit);
        $correctedQuery = null;
        if ($rows === []) {
            $layoutFix = SmartQueryHelper::detectWrongKeyboardLayout($q);
            $alt = $layoutFix !== null ? $layoutFix['converted'] : SmartQueryHelper::findTransliteration($q);
            if ($alt !== null) {
                $altRows = $this->biblioRepository->suggest($alt, $limit);
                if ($altRows !== []) {
                    $rows = $altRows;
                    $correctedQuery = $alt;
                }
            }
        }

        $suggestions = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'author' => $row['author'],
            'pub_year' => $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'call_number' => $row['call_number'],
            'isbn' => $row['isbn'],
        ], $rows);

        return Response::success([
            'query' => $q,
            'corrected_query' => $correctedQuery,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * POST /api/v1/ai/chat
     * SSE Streaming proxy to Python Strict RAG Chat endpoint with anti-hallucination grounded fallback.
     *
     * @param array<string, mixed> $request
     */
    public function chat(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $message = trim((string) ($body['message'] ?? $body['query'] ?? ''));

        if ($message === '') {
            return Response::validationError('Chat message is required.', ['message' => 'Required']);
        }

        if (mb_strlen($message) > 1000) {
            return Response::validationError('Chat message exceeds maximum length of 1000 characters.');
        }

        $history = is_array($body['history'] ?? null) ? array_slice($body['history'], -6) : [];
        $recentBookIds = [];
        if (is_array($body['recent_book_ids'] ?? null)) {
            foreach ($body['recent_book_ids'] as $rid) {
                $intId = (int) $rid;
                if ($intId > 0 && !in_array($intId, $recentBookIds, true)) {
                    $recentBookIds[] = $intId;
                }
                if (count($recentBookIds) >= 10) {
                    break;
                }
            }
        }
        $currentBookId = isset($body['current_book_id']) && is_numeric($body['current_book_id'])
            ? max(0, (int) $body['current_book_id'])
            : 0;
        $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
        $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'guest|' . (string) ($request['ip'] ?? '127.0.0.1')));

        $aiClient = $this->aiClientService;
        $biblioRepo = $this->biblioRepository;

        // Fast-path: View My Holds intent
        if ($this->isViewHoldsIntent($message)) {
            return Response::stream(function () use ($biblioRepo, $message, $userId, $sessionHash): void {
                $startNs = hrtime(true);
                $reply = $userId !== null
                    ? 'คุณสามารถตรวจสอบสถานะคิวจองหรือยกเลิกการจองแบบ Real-time จากระบบ Koha ได้ที่หน้ารายการจองของฉันด้านล่างครับ'
                    : 'กรุณาเข้าสู่ระบบสมาชิกก่อนเพื่อตรวจสอบรายการจองหนังสือของคุณในระบบ Koha ครับ';

                $this->emitSseEvent('hold_action', [
                    'type' => 'view_holds',
                    'authenticated' => $userId !== null,
                    'holds_url' => '/member/holds',
                ]);
                $this->emitSseEvent('token', ['delta' => $reply]);
                $this->emitSseEvent('done', [
                    'grounded' => true,
                    'action' => 'view_holds',
                    'cited_biblio_ids' => [],
                    'response_text' => $reply,
                ]);
                $this->logChatInteraction($biblioRepo, $userId, $sessionHash, $message, [], $reply, $startNs);
            });
        }

        // Fast-path: Place Hold intent (Human-in-the-Loop confirmation card)
        if ($this->isPlaceHoldIntent($message)) {
            return Response::stream(function () use ($aiClient, $biblioRepo, $message, $recentBookIds, $currentBookId, $userId, $sessionHash): void {
                $startNs = hrtime(true);
                $candidates = $this->resolveHoldCandidateBooks($message, $recentBookIds, $currentBookId, $biblioRepo, $aiClient);
                $citedIds = array_values(array_map(static fn (array $b): int => (int) $b['biblio_id'], $candidates));

                if ($candidates !== []) {
                    $this->emitSseEvent('books', ['books' => $candidates]);
                }

                $holdableBooks = array_values(array_filter($candidates, static fn (array $b): bool => !empty($b['holdable'])));

                if ($holdableBooks !== []) {
                    $this->emitSseEvent('hold_action', [
                        'type' => 'confirm_hold',
                        'authenticated' => $userId !== null,
                        'books' => $holdableBooks,
                    ]);

                    if (count($holdableBooks) === 1) {
                        $b = $holdableBooks[0];
                        $reply = sprintf(
                            "พบหนังสือที่ต้องการจองแล้วครับ: %s [biblio_id:%d]\nกรุณาเลือกจุดรับหนังสือและกดปุ่ม \"ยืนยันการจองเข้า Koha\" ด้านล่างเพื่อส่งคำสั่งจองได้เลยครับ",
                            (string) $b['title'],
                            (int) $b['biblio_id']
                        );
                    } else {
                        $reply = sprintf(
                            "พบหนังสือที่ตรงกับคำสั่งจอง %d รายการครับ กรุณาเลือกเล่มที่ต้องการและจุดรับหนังสือในกล่องยืนยันด้านล่างเพื่อส่งคำสั่งจองเข้า Koha ได้เลยครับ",
                            count($holdableBooks)
                        );
                    }
                } elseif ($candidates !== []) {
                    $b = $candidates[0];
                    $reply = sprintf(
                        "พบหนังสือ %s [biblio_id:%d] แต่รายการนี้ยังไม่มีรหัสเชื่อมโยงกับระบบ Koha (Tag 999\$c) จึงยังไม่สามารถส่งคำสั่งจองออนไลน์ได้ครับ กรุณาติดต่อเคาน์เตอร์บริการห้องสมุด",
                        (string) $b['title'],
                        (int) $b['biblio_id']
                    );
                } else {
                    $reply = "ไม่พบหนังสือที่ตรงกับคำสั่งจองครับ ลองระบุชื่อหนังสือให้ชัดเจนขึ้น หรือพิมพ์ค้นหาหนังสือก่อนแล้วสั่ง \"จองเล่มที่ 1\" ได้เลยครับ";
                }

                $this->emitSseEvent('token', ['delta' => $reply]);
                $this->emitSseEvent('done', [
                    'grounded' => true,
                    'action' => 'confirm_hold',
                    'cited_biblio_ids' => $citedIds,
                    'response_text' => $reply,
                ]);
                $this->logChatInteraction($biblioRepo, $userId, $sessionHash, $message, $citedIds, $reply, $startNs);
            });
        }

        return Response::stream(function () use ($aiClient, $biblioRepo, $message, $history, $userId, $sessionHash): void {
            $startNs = hrtime(true);
            $streamedBuffer = '';
            $receivedAnyChunk = false;

            $result = $aiClient->streamRagChat(
                [
                    'query' => $message,
                    'message' => $message,
                    'user_id' => $userId,
                    'history' => $history,
                ],
                static function (string $chunk) use (&$streamedBuffer, &$receivedAnyChunk): void {
                    $receivedAnyChunk = true;
                    $streamedBuffer .= $chunk;
                    echo $chunk;
                    if (function_exists('flush')) {
                        @flush();
                    }
                }
            );

            $citedIds = [];
            $loggedText = '';

            if (!$result['ok'] && !$receivedAnyChunk) {
                // Grounded database-only fallback when Python AI Service is temporarily unavailable
                $fallback = $biblioRepo->searchFulltext($message, [], 1, 5);
                $groundedBooks = [];
                foreach ($fallback['items'] as $row) {
                    $bid = (int) $row['id'];
                    $citedIds[] = $bid;
                    $groundedBooks[] = [
                        'biblio_id' => $bid,
                        'id' => $bid,
                        'title' => (string) $row['title'],
                        'author' => $row['author'],
                        'call_number' => $row['call_number'],
                        'pub_year' => $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
                        'url' => '/books/' . $bid,
                    ];
                }

                $this->emitSseEvent('books', ['books' => $groundedBooks]);

                if ($groundedBooks === []) {
                    $loggedText = 'ไม่พบรายการหนังสือที่ตรงกับคำถามของคุณในฐานข้อมูลห้องสมุดขณะนี้ (ระบบ AI กำลังพักการทำงานชั่วคราว)';
                } else {
                    $lines = ["ระบบ AI แชทไม่สามารถเชื่อมต่อได้ชั่วคราว แต่พบหนังสือที่เกี่ยวข้องในฐานข้อมูลห้องสมุดดังนี้:"];
                    foreach ($groundedBooks as $b) {
                        $lines[] = sprintf('- %s [biblio_id:%d] (เลขเรียก: %s)', $b['title'], $b['biblio_id'], (string) ($b['call_number'] ?? '-'));
                    }
                    $loggedText = implode("\n", $lines);
                }

                $this->emitSseEvent('token', ['delta' => $loggedText]);
                $this->emitSseEvent('done', [
                    'grounded' => true,
                    'fallback' => true,
                    'cited_biblio_ids' => $citedIds,
                    'response_text' => $loggedText,
                ]);
            } else {
                $loggedText = mb_substr($streamedBuffer, 0, 8000);
                if (preg_match_all('/\[biblio_id:(\d+)\]/', $streamedBuffer, $matches) > 0) {
                    $citedIds = array_values(array_unique(array_map('intval', $matches[1])));
                }
            }

            $this->logChatInteraction($biblioRepo, $userId, $sessionHash, $message, $citedIds, $loggedText, $startNs);
        });
    }

    /**
     * @param list<int> $citedIds
     */
    private function logChatInteraction(
        BiblioRepository $biblioRepo,
        ?int $userId,
        string $sessionHash,
        string $message,
        array $citedIds,
        string $loggedText,
        int $startNs
    ): void {
        $elapsedMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
        try {
            $biblioRepo->logSearch([
                'user_id' => $userId,
                'session_hash' => $sessionHash,
                'query_text' => $message,
                'normalized_query' => $message,
                'search_mode' => 'rag_chat',
                'result_count' => count($citedIds),
                'top_biblio_ids' => $citedIds,
                'ai_response_text' => $loggedText,
                'response_time_ms' => $elapsedMs,
            ]);
        } catch (\Throwable $e) {
            error_log('[OPAC-CHAT] Failed to log RAG chat: ' . $e->getMessage());
        }
    }

    private function isViewHoldsIntent(string $message): bool
    {
        $lower = mb_strtolower(trim($message), 'UTF-8');
        return preg_match('/(ดูรายการจอง|รายการจองของฉัน|เช็คการจอง|เช็กการจอง|สถานะการจอง|my\s+holds?|my\s+reservations?|view\s+(my\s+)?holds?)/u', $lower) === 1;
    }

    private function isPlaceHoldIntent(string $message): bool
    {
        $lower = mb_strtolower(trim($message), 'UTF-8');
        if ($lower === '') {
            return false;
        }
        // Exclude informational, policy, or cancellation questions
        if (preg_match('/(ยังไง|อย่างไร|วิธี|กี่เล่ม|กี่วัน|เงื่อนไข|นโยบาย|ยกเลิก|how\s+to|cancel|policy|limit)/u', $lower) === 1) {
            return false;
        }
        return preg_match('/(^จอง|ช่วยจอง|ขอจอง|ฝากจอง|อยากจอง|ต้องการจอง|จองหนังสือ|จองเล่ม|จองเรื่อง|\b(reserve|place\s+a?\s*hold|hold\s+this\s+book|hold\s+book)\b)/u', $lower) === 1;
    }

    /**
     * Resolve candidate books for a chat hold command using explicit ID, ordinal reference,
     * current book page context, or title/keyword search.
     *
     * @param list<int> $recentBookIds
     * @return list<array<string, mixed>>
     */
    private function resolveHoldCandidateBooks(
        string $message,
        array $recentBookIds,
        int $currentBookId,
        BiblioRepository $biblioRepo,
        AiClientService $aiClient
    ): array {
        $formatCandidate = static function (array $row): array {
            $bid = (int) ($row['id'] ?? 0);
            $ilsId = trim((string) ($row['ils_biblio_id'] ?? ''));
            return [
                'biblio_id' => $bid,
                'id' => $bid,
                'title' => (string) ($row['title'] ?? ''),
                'author' => $row['author'] ?? null,
                'call_number' => $row['call_number'] ?? null,
                'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
                'ils_biblio_id' => $ilsId !== '' ? $ilsId : null,
                'holdable' => ($ilsId !== '' && ctype_digit($ilsId)),
                'url' => '/books/' . $bid,
            ];
        };

        // 1. Explicit #id or biblio_id:id
        if (preg_match('/(?:biblio_id\s*:\s*|#)(\d+)/i', $message, $m) === 1) {
            $explicitId = (int) $m[1];
            if ($explicitId > 0) {
                $row = $biblioRepo->findById($explicitId);
                if ($row !== null) {
                    return [$formatCandidate($row)];
                }
            }
        }

        // 2. Ordinal reference to recently recommended books in chat (e.g. "เล่มที่ 2", "เล่มแรก", "first")
        $ordinalIdx = null;
        if (preg_match('/(เล่มแรก|อันดับแรก|รายการแรก|\bfirst\b)/u', mb_strtolower($message, 'UTF-8')) === 1) {
            $ordinalIdx = 0;
        } elseif (preg_match('/(?:เล่มที่|เล่ม|อันดับที่|อันดับ|รายการที่|book\s*#?)\s*(\d+)/iu', $message, $m) === 1) {
            $num = (int) $m[1];
            if ($num >= 1 && $num <= 10) {
                $ordinalIdx = $num - 1;
            }
        }
        if ($ordinalIdx !== null && isset($recentBookIds[$ordinalIdx])) {
            $row = $biblioRepo->findById($recentBookIds[$ordinalIdx]);
            if ($row !== null) {
                return [$formatCandidate($row)];
            }
        }

        // 3. Deictic reference ("เล่มนี้", "this book")
        if (preg_match('/(เล่มนี้|เรื่องนี้|this\s+book)/iu', $message) === 1) {
            if ($currentBookId > 0) {
                $row = $biblioRepo->findById($currentBookId);
                if ($row !== null) {
                    return [$formatCandidate($row)];
                }
            }
            if ($recentBookIds !== []) {
                $row = $biblioRepo->findById($recentBookIds[0]);
                if ($row !== null) {
                    return [$formatCandidate($row)];
                }
            }
        }

        // 4. Title/keyword search after stripping hold command boilerplate
        $cleaned = preg_replace(
            '/(กรุณา|ช่วย|ขอ|อยาก|ต้องการ|ฝาก|จองหนังสือ|จองเรื่อง|จองเล่ม|จอง|ให้หน่อย|ให้ด้วย|หน่อย|ครับ|ค่ะ|นะ|please|place\s+a?\s*hold\s+on|reserve|this\s+book|book)/iu',
            ' ',
            $message
        ) ?? '';
        $cleaned = trim(preg_replace('/["\'“”‘’\s]+/u', ' ', $cleaned) ?? '');

        if (mb_strlen($cleaned, 'UTF-8') >= 2) {
            $ft = $biblioRepo->searchFulltext($cleaned, [], 1, 5);
            if ($ft['items'] !== []) {
                return array_values(array_map($formatCandidate, $ft['items']));
            }

            // Fallback to Python hybrid search if MySQL FULLTEXT returned nothing
            try {
                $aiRes = $aiClient->hybridSearch(['query' => $cleaned, 'limit' => 5]);
                if ($aiRes['ok'] && is_array($aiRes['data']['items'] ?? null)) {
                    $ids = [];
                    foreach ($aiRes['data']['items'] as $entry) {
                        $id = (int) ($entry['biblio_id'] ?? $entry['id'] ?? 0);
                        if ($id > 0) {
                            $ids[] = $id;
                        }
                    }
                    if ($ids !== []) {
                        $map = $biblioRepo->findByIds($ids);
                        $out = [];
                        foreach ($ids as $id) {
                            if (isset($map[$id])) {
                                $out[] = $formatCandidate($map[$id]);
                            }
                        }
                        if ($out !== []) {
                            return $out;
                        }
                    }
                }
            } catch (\Throwable) {
                // Non-fatal
            }
        }

        // 5. Fallback to recent chat books if user just said "ช่วยจองให้หน่อย"
        if ($recentBookIds !== []) {
            $slice = array_slice($recentBookIds, 0, 3);
            $map = $biblioRepo->findByIds($slice);
            $out = [];
            foreach ($slice as $id) {
                if (isset($map[$id])) {
                    $out[] = $formatCandidate($map[$id]);
                }
            }
            return $out;
        }

        if ($currentBookId > 0) {
            $row = $biblioRepo->findById($currentBookId);
            if ($row !== null) {
                return [$formatCandidate($row)];
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function emitSseEvent(string $event, array $data): void
    {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        if (function_exists('flush')) {
            @flush();
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBiblio(array $row): array
    {
        $subjects = is_string($row['subjects'] ?? null)
            ? json_decode($row['subjects'], true)
            : ($row['subjects'] ?? []);
        $additionalAuthors = is_string($row['additional_authors'] ?? null)
            ? json_decode($row['additional_authors'], true)
            : ($row['additional_authors'] ?? []);
        $ebookLinks = MarcLinkExtractor::extract($row['raw_marc_json'] ?? null);

        return [
            'id' => (int) $row['id'],
            'control_number' => (string) ($row['control_number'] ?? ''),
            'isbn' => $row['isbn'] ?? null,
            'title' => (string) ($row['title'] ?? ''),
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'additional_authors' => is_array($additionalAuthors) ? $additionalAuthors : [],
            'publisher' => $row['publisher'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'edition' => $row['edition'] ?? null,
            'call_number' => $row['call_number'] ?? null,
            'subjects' => is_array($subjects) ? $subjects : [],
            'abstract' => $row['abstract'] ?? null,
            'language' => $row['language'] ?? null,
            'item_type' => $row['item_type'] ?? null,
            'branch_code' => $row['branch_code'] ?? null,
            'shelving_location' => $row['shelving_location'] ?? null,
            'cover_url' => $row['cover_url'] ?? null,
            'is_ebook' => $ebookLinks !== [],
            'ebook_links' => $ebookLinks,
            'popularity_score' => (float) ($row['popularity_score'] ?? 0.0),
            'avg_rating' => (float) ($row['avg_rating'] ?? 0.0),
            'rating_count' => (int) ($row['rating_count'] ?? 0),
            'available_copies' => (int) ($row['available_copies'] ?? 0),
            'total_copies' => (int) ($row['total_copies'] ?? 0),
            'url' => '/books/' . (int) $row['id'],
        ];
    }

    /**
     * Compute calibrated Match Score (15-99%) and human-readable Thai match reasons
     * from 4 real signals: Lexical/Field Match (40%), Semantic Similarity (30%),
     * Hybrid RRF (15%), and Quality/Recency (15%).
     *
     * @param array<string, mixed> $item
     * @return array{
     *     match_percent: int,
     *     match_level: string,
     *     match_reasons: list<string>,
     *     match_breakdown: array{lexical: int, semantic: int, hybrid: int, quality: int}
     * }
     */
    private function computeMatchMetrics(array $item, string $rawQuery, string $normalizedQuery, string $searchMode): array
    {
        $qLower = mb_strtolower(trim($rawQuery), 'UTF-8');
        $titleL = mb_strtolower((string) ($item['title'] ?? ''), 'UTF-8');
        $subtitleL = mb_strtolower((string) ($item['subtitle'] ?? ''), 'UTF-8');
        $authorL = mb_strtolower((string) ($item['author'] ?? ''), 'UTF-8');
        $callL = mb_strtolower((string) ($item['call_number'] ?? ''), 'UTF-8');
        $isbnL = mb_strtolower((string) ($item['isbn'] ?? ''), 'UTF-8');
        $abstractL = mb_strtolower((string) ($item['abstract'] ?? ''), 'UTF-8');
        $subjectsArr = is_array($item['subjects'] ?? null) ? $item['subjects'] : [];
        $subjectsL = mb_strtolower(implode(' ', array_map('strval', $subjectsArr)), 'UTF-8');

        $reasons = [];

        // 1. Lexical & Field Match (0..40 pts)
        $lexical = 0.0;
        if ($qLower !== '') {
            if (($isbnL !== '' && $qLower === $isbnL) || ($callL !== '' && $qLower === $callL)) {
                $lexical = 40.0;
                $reasons[] = 'ตรงเลขเรียก/ISBN เป๊ะ';
            } elseif ($titleL !== '' && $qLower === $titleL) {
                $lexical = 40.0;
                $reasons[] = 'ตรงชื่อเรื่องเป๊ะ';
            } elseif ($titleL !== '' && str_starts_with($titleL, $qLower)) {
                $lexical = 36.0;
                $reasons[] = 'ตรงชื่อเรื่อง';
            } elseif ($titleL !== '' && str_contains($titleL, $qLower)) {
                $lexical = 32.0;
                $reasons[] = 'ตรงชื่อเรื่อง';
            }

            if ($authorL !== '' && str_contains($authorL, $qLower)) {
                $lexical = max($lexical, 30.0) + ($lexical > 0 ? 4.0 : 0.0);
                $reasons[] = 'ตรงผู้แต่ง';
            }
            if ($callL !== '' && $qLower !== $callL && str_contains($callL, $qLower)) {
                $lexical = max($lexical, 32.0);
                $reasons[] = 'ตรงเลขเรียกหนังสือ';
            }
            if ($subjectsL !== '' && str_contains($subjectsL, $qLower)) {
                $lexical = max($lexical, 26.0) + ($lexical > 0 ? 5.0 : 0.0);
                $reasons[] = 'ตรงหัวเรื่อง';
            }
            if ($subtitleL !== '' && str_contains($subtitleL, $qLower)) {
                $lexical = max($lexical, 24.0) + ($lexical > 0 ? 3.0 : 0.0);
            }
            if ($abstractL !== '' && str_contains($abstractL, $qLower)) {
                $lexical = max($lexical, 18.0) + ($lexical > 0 ? 2.0 : 0.0);
                if ($reasons === []) {
                    $reasons[] = 'พบในสาระสังเขป';
                }
            }

            // Multi-word term coverage across normalized/raw tokens
            $rawTerms = preg_split('/\s+/u', trim($normalizedQuery !== '' ? $normalizedQuery : $rawQuery)) ?: [];
            $terms = [];
            foreach ($rawTerms as $t) {
                $tl = mb_strtolower(trim($t), 'UTF-8');
                if (mb_strlen($tl, 'UTF-8') >= 2 && !in_array($tl, $terms, true)) {
                    $terms[] = $tl;
                }
            }
            if (count($terms) > 1) {
                $combined = $titleL . ' ' . $subtitleL . ' ' . $authorL . ' ' . $subjectsL . ' ' . $abstractL;
                $matchedTerms = 0;
                $titleMatched = 0;
                foreach ($terms as $t) {
                    if (str_contains($combined, $t)) {
                        $matchedTerms++;
                        if (str_contains($titleL, $t)) {
                            $titleMatched++;
                        }
                    }
                }
                $coverage = $matchedTerms / count($terms);
                $termPts = $coverage * 28.0 + ($titleMatched / count($terms)) * 8.0;
                $lexical = max($lexical, $termPts);
                if ($matchedTerms === count($terms) && !in_array('ตรงชื่อเรื่องเป๊ะ', $reasons, true)) {
                    $reasons[] = 'ครบทุกคำค้น';
                }
            }
        }
        $lexicalPts = (int) round(min(40.0, max(0.0, $lexical)));

        // 2. Semantic Similarity (0..30 pts) & 3. Hybrid RRF (0..15 pts)
        $scores = is_array($item['scores'] ?? null) ? $item['scores'] : [];
        $semScore = (float) ($scores['semantic_score'] ?? 0.0);
        $rrfScore = (float) ($scores['rrf_score'] ?? 0.0);
        $kwScore = (float) ($scores['keyword_score'] ?? 0.0);

        if ($searchMode === 'hybrid') {
            $semanticPts = (int) round(min(30.0, max(0.0, $semScore * 38.0)));
            // If exact lexical match exists while local hashing embedder gives moderate cosine, calibrate floor
            if ($lexicalPts >= 32 && $semanticPts < 20) {
                $semanticPts = max($semanticPts, 22);
            }
            if ($semScore >= 0.35) {
                $reasons[] = 'ความหมายใกล้เคียง';
            }
            // Theoretical max RRF at rank 1 in both lists (k=60) is 2/61 (~0.0328)
            $hybridPts = (int) round(min(15.0, max(0.0, ($rrfScore / 0.0328) * 15.0)));
        } else {
            // Keyword fallback calibration when AI service is unavailable
            $semanticPts = (int) round(min(30.0, ($lexicalPts / 40.0) * 26.0));
            $hybridPts = (int) round(min(15.0, max(4.0, min($kwScore, 100.0) * 0.15)));
        }

        // 4. Quality & Decision Signals (0..15 pts)
        $avgRating = (float) ($item['avg_rating'] ?? 0.0);
        $ratingCount = (int) ($item['rating_count'] ?? 0);
        $popularity = (float) ($item['popularity_score'] ?? 0.0);
        $pubYear = isset($item['pub_year']) && $item['pub_year'] !== null ? (int) $item['pub_year'] : null;

        $quality = 0.0;
        if ($ratingCount > 0 && $avgRating > 0) {
            $quality += min(6.0, ($avgRating / 5.0) * 6.0);
            if ($avgRating >= 4.0) {
                $reasons[] = 'รีวิวดี';
            }
        } else {
            // Neutral baseline so unrated books aren't harshly penalized
            $quality += 3.0;
        }
        $quality += min(4.0, log(1.0 + max(0.0, $popularity), 2.0));
        if ($pubYear !== null) {
            // Handle both Buddhist Era (25xx) and Common Era (20xx)
            $ceYear = $pubYear > 2400 ? ($pubYear - 543) : $pubYear;
            $age = max(0, (int) gmdate('Y') - $ceYear);
            if ($age <= 3) {
                $quality += 5.0;
                $reasons[] = 'พิมพ์ใหม่';
            } elseif ($age <= 7) {
                $quality += 3.5;
            } elseif ($age <= 15) {
                $quality += 2.0;
            } else {
                $quality += 1.0;
            }
        } else {
            $quality += 2.0;
        }
        $qualityPts = (int) round(min(15.0, max(0.0, $quality)));

        $percent = (int) max(0, min(100, $lexicalPts + $semanticPts + $hybridPts + $qualityPts));
        $level = $percent >= 80 ? 'high' : ($percent >= 60 ? 'medium' : 'low');

        $uniqueReasons = array_values(array_unique($reasons));
        if ($uniqueReasons === []) {
            $uniqueReasons = ['เกี่ยวข้องกับคำค้น'];
        }

        return [
            'match_percent' => $percent,
            'match_level' => $level,
            'match_reasons' => array_slice($uniqueReasons, 0, 4),
            'match_breakdown' => [
                'lexical' => $lexicalPts,
                'semantic' => $semanticPts,
                'hybrid' => $hybridPts,
                'quality' => $qualityPts,
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function sortSearchItems(array &$items, string $sort): void
    {
        usort($items, static function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'newest' => ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0)),
                'year_desc' => (((int) ($b['pub_year'] ?? 0)) <=> ((int) ($a['pub_year'] ?? 0)))
                    ?: (((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0))),
                'year_asc' => (
                    (($a['pub_year'] === null ? 1 : 0) <=> ($b['pub_year'] === null ? 1 : 0))
                    ?: (((int) ($a['pub_year'] ?? 9999)) <=> ((int) ($b['pub_year'] ?? 9999)))
                    ?: (((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0)))
                ),
                'title_asc' => strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''))
                    ?: (((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0))),
                'rating_desc' => (((float) ($b['avg_rating'] ?? 0.0)) <=> ((float) ($a['avg_rating'] ?? 0.0)))
                    ?: (((int) ($b['rating_count'] ?? 0)) <=> ((int) ($a['rating_count'] ?? 0)))
                    ?: (((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0))),
                default => (((int) ($b['match_percent'] ?? 0)) <=> ((int) ($a['match_percent'] ?? 0)))
                    ?: (((float) ($b['scores']['final_score'] ?? 0.0)) <=> ((float) ($a['scores']['final_score'] ?? 0.0)))
                    ?: (((float) ($b['popularity_score'] ?? 0.0)) <=> ((float) ($a['popularity_score'] ?? 0.0)))
                    ?: (((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0))),
            };
        });
    }
}
