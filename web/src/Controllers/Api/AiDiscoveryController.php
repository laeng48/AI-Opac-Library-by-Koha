<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Services\AiDiscoveryService;

final class AiDiscoveryController
{
    public function __construct(
        private readonly AiDiscoveryService $aiDiscoveryService
    ) {
    }

    /**
     * POST /api/v1/ai/reading-pack
     * Generate a 3-tier grounded Reading Pack from a research topic or course syllabus.
     *
     * @param array<string, mixed> $request
     */
    public function generateReadingPack(array $request): Response
    {
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $topic = trim((string) ($body['topic'] ?? ''));
        $syllabus = trim((string) ($body['syllabus'] ?? ''));
        $maxBooks = isset($body['max_books']) && is_numeric($body['max_books']) ? (int) $body['max_books'] : 9;

        if ($topic === '' && $syllabus === '') {
            return Response::validationError('กรุณาระบุหัวข้อวิจัย/โครงงาน หรือวางเนื้อหา Course Syllabus อย่างน้อย 1 ช่อง', [
                'topic' => 'Topic or syllabus is required',
            ]);
        }

        if (mb_strlen($topic) > 300) {
            return Response::validationError('หัวข้อต้องไม่เกิน 300 ตัวอักษร');
        }
        if (mb_strlen($syllabus) > 5000) {
            return Response::validationError('เนื้อหา Syllabus ต้องไม่เกิน 5,000 ตัวอักษร');
        }

        $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
        $pack = $this->aiDiscoveryService->generateReadingPack($topic, $syllabus, $maxBooks, $userId);

        return Response::success($pack);
    }

    /**
     * POST /api/v1/ai/compare-books
     * Side-by-side AI comparison of 2-4 real catalog books (e.g. from Book Cart).
     *
     * @param array<string, mixed> $request
     */
    public function compareBooks(array $request): Response
    {
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $rawIds = is_array($body['biblio_ids'] ?? null) ? $body['biblio_ids'] : [];

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $rawIds),
            static fn (int $id): bool => $id > 0
        )));

        if (count($ids) < 2) {
            return Response::validationError('กรุณาเลือกหนังสืออย่างน้อย 2 เล่มเพื่อเปรียบเทียบ (สูงสุด 4 เล่ม)', [
                'biblio_ids' => 'At least 2 book IDs required',
            ]);
        }

        if (count($ids) > 4) {
            $ids = array_slice($ids, 0, 4);
        }

        $result = $this->aiDiscoveryService->compareBooks($ids);
        if (($result['error'] ?? null) === 'NOT_ENOUGH_BOOKS') {
            return Response::notFound('ไม่พบข้อมูลหนังสือในฐานข้อมูลอย่างน้อย 2 เล่มสำหรับการเปรียบเทียบ');
        }

        return Response::success($result);
    }

    /**
     * POST /api/v1/admin/analytics/collection-gap-advisor
     * Admin-only AI analysis of Zero-Result Queries & Pending Purchase Suggestions.
     *
     * @param array<string, mixed> $request
     */
    public function collectionGapAdvisor(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null || ($user['role'] ?? '') !== 'admin') {
            return Response::forbidden('ต้องใช้สิทธิ์ผู้ดูแลระบบเท่านั้น');
        }

        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $limit = isset($body['limit']) && is_numeric($body['limit']) ? (int) $body['limit'] : 60;

        $report = $this->aiDiscoveryService->analyzeCollectionGaps($limit);

        return Response::success($report);
    }
}
