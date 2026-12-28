<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\PurchaseSuggestionRepository;

final class PurchaseSuggestionController
{
    public function __construct(
        private readonly PurchaseSuggestionRepository $repository
    ) {
    }

    /**
     * GET /api/v1/member/suggestions
     *
     * @param array<string, mixed> $request
     */
    public function listMemberSuggestions(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบเพื่อดูรายการเสนอซื้อหนังสือของคุณ');
        }

        $items = $this->repository->listByUser((int) $user['id'], 50);

        return Response::success([
            'items' => $items,
            'total' => count($items),
        ]);
    }

    /**
     * POST /api/v1/member/suggestions
     *
     * @param array<string, mixed> $request
     */
    public function createMemberSuggestion(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนเสนอซื้อหนังสือ');
        }

        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $title = trim((string) ($body['title'] ?? ''));
        $author = trim((string) ($body['author'] ?? ''));
        $isbn = trim((string) ($body['isbn'] ?? ''));
        $publisher = trim((string) ($body['publisher'] ?? ''));
        $pubYear = trim((string) ($body['pub_year'] ?? ''));
        $itemType = strtoupper(trim((string) ($body['item_type'] ?? 'BOOK')));
        $reason = trim((string) ($body['reason'] ?? ''));
        $sourceQuery = trim((string) ($body['source_query'] ?? ''));

        $errors = [];
        if ($title === '' || mb_strlen($title) < 2) {
            $errors['title'] = 'กรุณาระบุชื่อหนังสืออย่างน้อย 2 ตัวอักษร';
        } elseif (mb_strlen($title) > 500) {
            $errors['title'] = 'ชื่อหนังสือต้องไม่เกิน 500 ตัวอักษร';
        }

        if ($isbn !== '' && preg_match('/^[0-9Xx\-\s]{8,25}$/', $isbn) !== 1) {
            $errors['isbn'] = 'รูปแบบ ISBN ไม่ถูกต้อง';
        }

        if ($pubYear !== '' && preg_match('/^\d{4}$/', $pubYear) !== 1) {
            $errors['pub_year'] = 'ปีที่พิมพ์ต้องเป็นตัวเลข 4 หลัก (เช่น 2025 หรือ 2568)';
        }

        if (!in_array($itemType, PurchaseSuggestionRepository::VALID_ITEM_TYPES, true)) {
            $itemType = 'BOOK';
        }

        if (mb_strlen($reason) > 2000) {
            $errors['reason'] = 'เหตุผลประกอบต้องไม่เกิน 2,000 ตัวอักษร';
        }

        if ($errors !== []) {
            return Response::validationError('ข้อมูลคำขอเสนอซื้อไม่ครบถ้วนหรือไม่ถูกต้อง', $errors);
        }

        $id = $this->repository->create((int) $user['id'], [
            'title' => $title,
            'author' => mb_substr($author, 0, 255),
            'isbn' => mb_substr(str_replace(' ', '', $isbn), 0, 32),
            'publisher' => mb_substr($publisher, 0, 255),
            'pub_year' => $pubYear,
            'item_type' => $itemType,
            'reason' => $reason,
            'source_query' => mb_substr($sourceQuery, 0, 255),
        ]);

        $created = $this->repository->findById($id);

        return Response::success([
            'id' => $id,
            'suggestion' => $created,
            'message' => 'ส่งคำขอเสนอซื้อหนังสือเข้าห้องสมุดเรียบร้อยแล้ว',
        ], [], 201);
    }

    /**
     * DELETE /api/v1/member/suggestions/{id}
     *
     * @param array<string, mixed> $request
     */
    public function cancelMemberSuggestion(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนยกเลิกคำขอเสนอซื้อ');
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::validationError('รหัสคำขอไม่ถูกต้อง');
        }

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            return Response::notFound('ไม่พบรายการเสนอซื้อที่ระบุ');
        }

        if ((int) ($existing['user_id'] ?? 0) !== (int) $user['id']) {
            return Response::forbidden('คุณไม่มีสิทธิ์ยกเลิกรายการเสนอซื้อของผู้อื่น');
        }

        if ((string) ($existing['status'] ?? '') !== 'pending') {
            return Response::error(
                'CANNOT_CANCEL',
                'ไม่สามารถยกเลิกได้ เนื่องจากเจ้าหน้าที่กำลังดำเนินการหรือพิจารณาคำขอนี้แล้ว',
                409
            );
        }

        $deleted = $this->repository->cancelByUser($id, (int) $user['id']);
        if (!$deleted) {
            return Response::error('CANCEL_FAILED', 'ไม่สามารถยกเลิกคำขอเสนอซื้อได้', 409);
        }

        return Response::success([
            'cancelled' => true,
            'id' => $id,
            'message' => 'ยกเลิกคำขอเสนอซื้อเรียบร้อยแล้ว',
        ]);
    }

    /**
     * GET /api/v1/suggestions/isbn-lookup?isbn=...
     * Convenience endpoint to auto-fill book metadata from OpenLibrary by ISBN.
     *
     * @param array<string, mixed> $request
     */
    public function lookupIsbn(array $request): Response
    {
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $rawIsbn = trim((string) ($query['isbn'] ?? ''));
        $cleanIsbn = preg_replace('/[^0-9Xx]/', '', $rawIsbn) ?? '';

        if (strlen($cleanIsbn) !== 10 && strlen($cleanIsbn) !== 13) {
            return Response::validationError('กรุณาระบุเลข ISBN 10 หรือ 13 หลักให้ถูกต้อง', [
                'isbn' => 'ISBN must be 10 or 13 digits',
            ]);
        }

        $url = 'https://openlibrary.org/api/books?bibkeys=ISBN:' . rawurlencode($cleanIsbn) . '&format=json&jscmd=data';
        $ch = curl_init($url);
        if ($ch === false) {
            return Response::error('LOOKUP_UNAVAILABLE', 'ไม่สามารถเชื่อมต่อบริการค้นหา ISBN ได้', 502);
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'AI-Library-OPAC/1.1',
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($raw) || $httpCode !== 200) {
            return Response::error('LOOKUP_FAILED', 'ไม่สามารถดึงข้อมูลจาก OpenLibrary ได้ในขณะนี้', 502);
        }

        $decoded = json_decode($raw, true);
        $key = 'ISBN:' . $cleanIsbn;
        if (!is_array($decoded) || !isset($decoded[$key]) || !is_array($decoded[$key])) {
            return Response::notFound('ไม่พบข้อมูลหนังสือสำหรับ ISBN ' . $cleanIsbn . ' (กรุณากรอกข้อมูลด้วยตนเอง)');
        }

        $entry = $decoded[$key];
        $authors = [];
        if (is_array($entry['authors'] ?? null)) {
            foreach ($entry['authors'] as $a) {
                if (is_array($a) && !empty($a['name'])) {
                    $authors[] = trim((string) $a['name']);
                }
            }
        }
        $publishers = [];
        if (is_array($entry['publishers'] ?? null)) {
            foreach ($entry['publishers'] as $p) {
                if (is_array($p) && !empty($p['name'])) {
                    $publishers[] = trim((string) $p['name']);
                }
            }
        }

        $pubYear = '';
        if (!empty($entry['publish_date']) && preg_match('/(\d{4})/', (string) $entry['publish_date'], $m) === 1) {
            $pubYear = $m[1];
        }

        return Response::success([
            'isbn' => $cleanIsbn,
            'title' => trim((string) ($entry['title'] ?? '')),
            'author' => implode(', ', $authors),
            'publisher' => $publishers[0] ?? '',
            'pub_year' => $pubYear,
        ]);
    }

    /**
     * GET /api/v1/admin/suggestions?status=
     *
     * @param array<string, mixed> $request
     */
    public function listAdminSuggestions(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null || ($user['role'] ?? '') !== 'admin') {
            return Response::forbidden('ต้องใช้สิทธิ์ผู้ดูแลระบบเท่านั้น');
        }

        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $status = isset($query['status']) ? strtolower(trim((string) $query['status'])) : '';
        $filterStatus = in_array($status, PurchaseSuggestionRepository::VALID_STATUSES, true) ? $status : null;

        $items = $this->repository->listForAdmin($filterStatus, 200);
        $counts = $this->repository->countByStatus();

        return Response::success([
            'items' => $items,
            'counts' => $counts,
            'total' => count($items),
        ]);
    }

    /**
     * PATCH /api/v1/admin/suggestions/{id}
     *
     * @param array<string, mixed> $request
     */
    public function updateAdminSuggestion(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null || ($user['role'] ?? '') !== 'admin') {
            return Response::forbidden('ต้องใช้สิทธิ์ผู้ดูแลระบบเท่านั้น');
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::validationError('รหัสคำขอไม่ถูกต้อง');
        }

        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $status = strtolower(trim((string) ($body['status'] ?? '')));
        $adminNote = isset($body['admin_note']) ? trim((string) $body['admin_note']) : null;

        if (!in_array($status, PurchaseSuggestionRepository::VALID_STATUSES, true)) {
            return Response::validationError('สถานะที่ระบุไม่ถูกต้อง', [
                'status' => 'Allowed: ' . implode(', ', PurchaseSuggestionRepository::VALID_STATUSES),
            ]);
        }

        $existing = $this->repository->findById($id);
        if ($existing === null) {
            return Response::notFound('ไม่พบรายการเสนอซื้อที่ระบุ');
        }

        $this->repository->updateStatusByAdmin($id, (int) $user['id'], $status, $adminNote);
        $updated = $this->repository->findById($id);

        return Response::success([
            'suggestion' => $updated,
            'message' => 'อัปเดตสถานะคำขอเสนอซื้อเรียบร้อยแล้ว',
        ]);
    }
}
