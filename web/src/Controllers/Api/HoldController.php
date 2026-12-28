<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\KohaHoldService;

final class HoldController
{
    public function __construct(
        private readonly KohaHoldService $kohaHoldService,
        private readonly BiblioRepository $biblioRepository,
        private readonly AiClientService $aiClientService,
        private readonly ?UserRepository $userRepository = null
    ) {
    }

    /**
     * GET /api/v1/ils/libraries
     *
     * @param array<string, mixed> $request
     */
    public function listLibraries(array $request): Response
    {
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $refresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true', 'yes'], true);

        $res = $this->kohaHoldService->listLibraries($refresh);
        if (!$res['ok']) {
            return Response::error('ILS_UNAVAILABLE', $res['error'] ?? 'ไม่สามารถดึงรายชื่อสาขาห้องสมุดจาก Koha ได้', 502);
        }

        return Response::success([
            'items' => $res['items'],
        ]);
    }

    /**
     * POST /api/v1/books/{id}/hold
     *
     * @param array<string, mixed> $request
     */
    public function placeHold(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนทำการจองหนังสือ');
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $biblioId = (int) ($params['id'] ?? 0);
        if ($biblioId <= 0) {
            return Response::validationError('รหัสหนังสือไม่ถูกต้อง');
        }

        $book = $this->biblioRepository->findById($biblioId);
        if ($book === null) {
            return Response::notFound('ไม่พบข้อมูลหนังสือรายการนี้');
        }

        $kohaBiblioIdRaw = trim((string) ($book['ils_biblio_id'] ?? ''));
        if ($kohaBiblioIdRaw === '' || !ctype_digit($kohaBiblioIdRaw)) {
            return Response::validationError('หนังสือรายการนี้ยังไม่มีรหัสเชื่อมโยง Koha (Tag 999$c) จึงไม่สามารถส่งคำสั่งจองได้');
        }
        $kohaBiblioId = (int) $kohaBiblioIdRaw;

        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $pickupLibraryId = trim((string) ($body['pickup_library_id'] ?? ''));
        $itemId = isset($body['item_id']) && $body['item_id'] !== '' && $body['item_id'] !== null
            ? (int) $body['item_id']
            : null;
        $notes = isset($body['notes']) && is_string($body['notes']) ? trim($body['notes']) : null;
        $expirationDate = isset($body['expiration_date']) && is_string($body['expiration_date']) ? trim($body['expiration_date']) : null;

        // Resolve member -> Koha patron_id
        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::error(
                'PATRON_NOT_FOUND',
                $patronRes['error'] ?? 'ไม่พบข้อมูลบัญชีสมาชิกของคุณในระบบ Koha กรุณาผูกบัญชีสมาชิกห้องสมุดก่อนจอง',
                422,
                ['needs_koha_link' => true]
            );
        }
        $patron = $patronRes['patron'];
        $patronId = (int) $patron['patron_id'];

        if ($pickupLibraryId === '') {
            $pickupLibraryId = trim((string) ($patron['library_id'] ?? ''));
        }
        if ($pickupLibraryId === '') {
            return Response::validationError('กรุณาเลือกจุดรับหนังสือ (Pickup Library)', [
                'pickup_library_id' => 'pickup_library_id is required',
            ]);
        }

        $holdRes = $this->kohaHoldService->placeHold(
            $patronId,
            $kohaBiblioId,
            $pickupLibraryId,
            $itemId,
            $notes,
            $expirationDate
        );

        if (!$holdRes['ok'] || !is_array($holdRes['hold'])) {
            $httpCode = ($holdRes['status_code'] >= 400 && $holdRes['status_code'] < 500)
                ? $holdRes['status_code']
                : 502;
            return Response::error(
                'KOHA_HOLD_FAILED',
                $this->translateKohaHoldError((string) ($holdRes['error'] ?? 'ไม่สามารถจองหนังสือใน Koha ได้')),
                $httpCode,
                ['koha_error' => $holdRes['error']]
            );
        }

        // Record borrow_click implicit feedback & notify Python AI EMA vector update (non-blocking)
        try {
            $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'user|' . (int) $user['id']));
            $this->biblioRepository->recordInteractionEvent([
                'user_id' => (int) $user['id'],
                'session_hash' => $sessionHash,
                'biblio_id' => $biblioId,
                'event_type' => 'borrow_click',
                'metadata' => [
                    'koha_hold_id' => $holdRes['hold']['hold_id'] ?? null,
                    'pickup_library_id' => $pickupLibraryId,
                    'item_id' => $itemId,
                ],
            ]);
            $this->aiClientService->updateUserVector([
                'user_id' => (int) $user['id'],
                'biblio_id' => $biblioId,
                'event_type' => 'borrow_click',
            ]);
        } catch (\Throwable $e) {
            error_log('[OPAC-HOLD] Post-hold telemetry warning: ' . $e->getMessage());
        }

        return Response::success([
            'hold' => $holdRes['hold'],
            'patron' => [
                'patron_id' => $patronId,
                'cardnumber' => $patron['cardnumber'] ?? '',
            ],
            'book' => [
                'id' => $biblioId,
                'title' => (string) ($book['title'] ?? ''),
                'koha_biblio_id' => $kohaBiblioId,
            ],
            'message' => 'ส่งคำสั่งจองหนังสือไปยังระบบ Koha เรียบร้อยแล้ว',
        ], [], 201);
    }

    /**
     * GET /api/v1/member/holds
     *
     * @param array<string, mixed> $request
     */
    public function listMemberHolds(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบเพื่อดูรายการจองของคุณ');
        }

        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::success([
                'patron' => null,
                'linked' => !empty($user['koha_patron_id']),
                'koha_cardnumber' => $user['koha_cardnumber'] ?? null,
                'items' => [],
                'warning' => $patronRes['error'] ?? 'ไม่พบข้อมูลสมาชิกของคุณในระบบ Koha กรุณาผูกบัญชีสมาชิกห้องสมุด',
            ]);
        }

        $patron = $patronRes['patron'];
        $holdsRes = $this->kohaHoldService->listPatronHolds((int) $patron['patron_id']);
        if (!$holdsRes['ok']) {
            return Response::error('KOHA_HOLDS_UNAVAILABLE', $holdsRes['error'] ?? 'ไม่สามารถดึงรายการจองจาก Koha ได้', 502);
        }

        // Map library_id -> name
        $libMap = [];
        $libsRes = $this->kohaHoldService->listLibraries();
        if ($libsRes['ok']) {
            foreach ($libsRes['items'] as $lib) {
                $libMap[$lib['library_id']] = $lib['name'];
            }
        }

        // Enrich holds with local OPAC book title/url when available
        $kohaIds = [];
        foreach ($holdsRes['items'] as $h) {
            if (!empty($h['koha_biblio_id'])) {
                $kohaIds[] = (string) $h['koha_biblio_id'];
            }
        }
        $localMap = $this->biblioRepository->findByIlsBiblioIds($kohaIds);

        $enriched = [];
        foreach ($holdsRes['items'] as $h) {
            $kbid = isset($h['koha_biblio_id']) ? (string) $h['koha_biblio_id'] : '';
            $localBook = ($kbid !== '' && isset($localMap[$kbid])) ? $localMap[$kbid] : null;
            $libId = (string) ($h['pickup_library_id'] ?? '');
            $enriched[] = array_merge($h, [
                'pickup_library_name' => $libMap[$libId] ?? $libId,
                'opac_biblio_id' => $localBook !== null ? (int) $localBook['id'] : null,
                'book_title' => $localBook !== null ? (string) $localBook['title'] : ('Koha Biblio #' . $kbid),
                'book_author' => $localBook['author'] ?? null,
                'book_call_number' => $localBook['call_number'] ?? null,
                'book_url' => $localBook !== null ? ('/books/' . (int) $localBook['id']) : null,
            ]);
        }

        return Response::success([
            'patron' => [
                'patron_id' => (int) $patron['patron_id'],
                'cardnumber' => (string) ($patron['cardnumber'] ?? ''),
                'library_id' => (string) ($patron['library_id'] ?? ''),
                'firstname' => (string) ($patron['firstname'] ?? ''),
                'surname' => (string) ($patron['surname'] ?? ''),
            ],
            'linked' => !empty($user['koha_patron_id']),
            'koha_cardnumber' => $user['koha_cardnumber'] ?? null,
            'koha_linked_at' => $user['koha_linked_at'] ?? null,
            'items' => $enriched,
        ]);
    }

    /**
     * GET /api/v1/member/checkouts
     * Lists currently borrowed books from Koha with renewal eligibility and local OPAC book links.
     *
     * @param array<string, mixed> $request
     */
    public function listMemberCheckouts(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบเพื่อดูรายการหนังสือที่กำลังยืม');
        }

        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::success([
                'patron' => null,
                'linked' => !empty($user['koha_patron_id']),
                'koha_cardnumber' => $user['koha_cardnumber'] ?? null,
                'items' => [],
                'total' => 0,
                'overdue_count' => 0,
                'warning' => $patronRes['error'] ?? 'ไม่พบข้อมูลสมาชิกของคุณในระบบ Koha กรุณาผูกบัญชีสมาชิกห้องสมุด',
            ]);
        }

        $patron = $patronRes['patron'];
        $checkoutsRes = $this->kohaHoldService->listPatronCheckouts((int) $patron['patron_id']);
        if (!$checkoutsRes['ok']) {
            return Response::error('KOHA_CHECKOUTS_UNAVAILABLE', $checkoutsRes['error'] ?? 'ไม่สามารถดึงรายการยืมจาก Koha ได้', 502);
        }

        // Map library_id -> display name
        $libMap = [];
        $libsRes = $this->kohaHoldService->listLibraries();
        if ($libsRes['ok']) {
            foreach ($libsRes['items'] as $lib) {
                $libMap[$lib['library_id']] = $lib['name'];
            }
        }

        $rawCheckouts = $checkoutsRes['items'];
        $kohaBiblioIds = [];

        // Enrich item metadata (biblio_id, barcode, call_number) and renewal allowance
        foreach ($rawCheckouts as $idx => $c) {
            $itemId = isset($c['item_id']) ? (int) $c['item_id'] : 0;
            if ($itemId > 0 && (empty($c['koha_biblio_id']) || $c['barcode'] === '')) {
                $itemRes = $this->kohaHoldService->getItemById($itemId);
                if ($itemRes['ok'] && is_array($itemRes['item'])) {
                    $it = $itemRes['item'];
                    if (empty($c['koha_biblio_id']) && !empty($it['biblio_id'])) {
                        $rawCheckouts[$idx]['koha_biblio_id'] = (int) $it['biblio_id'];
                    }
                    if ($c['barcode'] === '' && $it['barcode'] !== '') {
                        $rawCheckouts[$idx]['barcode'] = $it['barcode'];
                    }
                    if ($c['call_number'] === '' && $it['call_number'] !== '') {
                        $rawCheckouts[$idx]['call_number'] = $it['call_number'];
                    }
                }
            }

            if (!empty($rawCheckouts[$idx]['koha_biblio_id'])) {
                $kohaBiblioIds[] = (string) $rawCheckouts[$idx]['koha_biblio_id'];
            }

            // Check renewability via Koha API (cap to first 25 checkouts for latency safety)
            $checkoutId = (int) ($c['checkout_id'] ?? 0);
            if ($checkoutId > 0 && $idx < 25) {
                $allowRes = $this->kohaHoldService->getCheckoutRenewalAllowance($checkoutId);
                $rawCheckouts[$idx]['allows_renewal'] = $allowRes['allows_renewal'];
                $rawCheckouts[$idx]['max_renewals'] = $allowRes['max_renewals'];
                $rawCheckouts[$idx]['renewal_block_reason'] = $allowRes['reason'] !== null
                    ? $this->translateKohaRenewError($allowRes['reason'])
                    : null;
            } else {
                $rawCheckouts[$idx]['allows_renewal'] = null;
                $rawCheckouts[$idx]['max_renewals'] = null;
                $rawCheckouts[$idx]['renewal_block_reason'] = null;
            }
        }

        $localBooksByIls = $kohaBiblioIds !== []
            ? $this->biblioRepository->findByIlsBiblioIds($kohaBiblioIds)
            : [];

        $enriched = [];
        $overdueCount = 0;
        foreach ($rawCheckouts as $c) {
            $kohaBid = isset($c['koha_biblio_id']) && $c['koha_biblio_id'] !== null ? (string) $c['koha_biblio_id'] : '';
            $local = ($kohaBid !== '' && isset($localBooksByIls[$kohaBid])) ? $localBooksByIls[$kohaBid] : null;
            $libId = (string) ($c['library_id'] ?? '');
            if (!empty($c['is_overdue'])) {
                $overdueCount++;
            }

            $enriched[] = array_merge($c, [
                'library_name' => $libMap[$libId] ?? $libId,
                'book_id' => $local !== null ? (int) $local['id'] : null,
                'title' => $local !== null
                    ? (string) $local['title']
                    : ($kohaBid !== '' ? ('รายการ Koha #' . $kohaBid) : ('ตัวเล่ม #' . (int) ($c['item_id'] ?? 0))),
                'author' => $local !== null ? ($local['author'] ?? null) : null,
                'call_number' => $c['call_number'] !== '' ? $c['call_number'] : ($local !== null ? ($local['call_number'] ?? '') : ''),
                'url' => $local !== null ? ('/books/' . (int) $local['id']) : null,
            ]);
        }

        return Response::success([
            'patron' => [
                'patron_id' => (int) $patron['patron_id'],
                'cardnumber' => (string) ($patron['cardnumber'] ?? ''),
                'userid' => (string) ($patron['userid'] ?? ''),
                'firstname' => (string) ($patron['firstname'] ?? ''),
                'surname' => (string) ($patron['surname'] ?? ''),
                'library_id' => (string) ($patron['library_id'] ?? ''),
            ],
            'linked' => !empty($user['koha_patron_id']),
            'koha_cardnumber' => $user['koha_cardnumber'] ?? null,
            'items' => $enriched,
            'total' => count($enriched),
            'overdue_count' => $overdueCount,
        ]);
    }

    /**
     * POST /api/v1/member/checkouts/{checkout_id}/renew
     * Renews an active checkout in Koha for the authenticated patron.
     *
     * @param array<string, mixed> $request
     */
    public function renewMemberCheckout(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนทำการต่ออายุการยืม');
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $checkoutId = (int) ($params['checkout_id'] ?? 0);
        if ($checkoutId <= 0) {
            return Response::validationError('รหัสรายการยืมไม่ถูกต้อง');
        }

        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::error('PATRON_NOT_FOUND', 'ไม่พบข้อมูลบัญชีสมาชิกของคุณในระบบ Koha', 422);
        }

        $res = $this->kohaHoldService->renewCheckout($checkoutId, (int) $patronRes['patron']['patron_id']);
        if (!$res['ok']) {
            $httpCode = ($res['status_code'] >= 400 && $res['status_code'] < 500) ? $res['status_code'] : 502;
            return Response::error(
                'KOHA_RENEW_FAILED',
                $this->translateKohaRenewError((string) ($res['error'] ?? 'ไม่สามารถต่ออายุการยืมใน Koha ได้')),
                $httpCode,
                ['koha_error' => $res['error']]
            );
        }

        return Response::success([
            'checkout_id' => $checkoutId,
            'renewal' => $res['renewal'],
            'message' => 'ต่ออายุการยืมหนังสือในระบบ Koha เรียบร้อยแล้ว',
        ]);
    }

    /**
     * POST /api/v1/member/checkouts/renew-all
     * Batch-renews all eligible active checkouts in Koha for the authenticated patron.
     *
     * @param array<string, mixed> $request
     */
    public function renewAllMemberCheckouts(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนทำการต่ออายุการยืม');
        }

        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::error('PATRON_NOT_FOUND', 'ไม่พบข้อมูลบัญชีสมาชิกของคุณในระบบ Koha', 422);
        }

        $patronId = (int) $patronRes['patron']['patron_id'];
        $checkoutsRes = $this->kohaHoldService->listPatronCheckouts($patronId);
        if (!$checkoutsRes['ok']) {
            return Response::error('ILS_UNAVAILABLE', $checkoutsRes['error'] ?? 'ไม่สามารถดึงรายการยืมจาก Koha ได้', 502);
        }

        $items = is_array($checkoutsRes['items'] ?? null) ? $checkoutsRes['items'] : [];
        $renewedCount = 0;
        $failedCount = 0;
        $results = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cid = (int) ($item['checkout_id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $renewRes = $this->kohaHoldService->renewCheckout($cid, $patronId);
            if ($renewRes['ok']) {
                $renewedCount++;
                $results[] = [
                    'checkout_id' => $cid,
                    'renewed' => true,
                    'due_date' => is_array($renewRes['renewal'] ?? null) ? ($renewRes['renewal']['due_date'] ?? null) : null,
                    'error' => null,
                ];
            } else {
                $failedCount++;
                $results[] = [
                    'checkout_id' => $cid,
                    'renewed' => false,
                    'due_date' => null,
                    'error' => $this->translateKohaRenewError((string) ($renewRes['error'] ?? 'ไม่สามารถต่ออายุได้')),
                ];
            }
        }

        return Response::success([
            'total' => count($results),
            'renewed_count' => $renewedCount,
            'failed_count' => $failedCount,
            'results' => $results,
            'message' => sprintf('ต่ออายุสำเร็จ %d รายการ%s', $renewedCount, $failedCount > 0 ? sprintf(' (ไม่สามารถต่ออายุ %d รายการ)', $failedCount) : ''),
        ]);
    }

    private function translateKohaRenewError(string $raw): string
    {
        $lower = strtolower($raw);
        if (str_contains($lower, 'too_many') || (str_contains($lower, 'max') && str_contains($lower, 'renew'))) {
            return 'ต่ออายุครบจำนวนครั้งสูงสุดที่ห้องสมุดกำหนดแล้ว';
        }
        if (str_contains($lower, 'on_reserve') || str_contains($lower, 'hold')) {
            return 'ไม่สามารถต่ออายุได้ เนื่องจากมีสมาชิกท่านอื่นจองหนังสือเล่มนี้อยู่';
        }
        if (str_contains($lower, 'too_soon') || str_contains($lower, 'no_renewal_before')) {
            return 'ยังไม่ถึงช่วงเวลาที่อนุญาตให้ต่ออายุการยืมล่วงหน้า';
        }
        if (str_contains($lower, 'overdue')) {
            return 'ไม่สามารถต่ออายุออนไลน์ได้ เนื่องจากหนังสือเกินกำหนดคืนแล้ว กรุณาติดต่อเคาน์เตอร์ห้องสมุด';
        }
        if (str_contains($lower, 'no_renewal') || str_contains($lower, 'not_renewable') || str_contains($lower, 'auto_too')) {
            return 'ประเภททรัพยากรนี้ไม่อนุญาตให้ต่ออายุออนไลน์';
        }
        if (str_contains($lower, 'restricted') || str_contains($lower, 'debarred') || str_contains($lower, 'debt') || str_contains($lower, 'fine')) {
            return 'บัญชีสมาชิกมีข้อจำกัดหรือค้างชำระค่าปรับ กรุณาติดต่อเคาน์เตอร์ห้องสมุด';
        }
        return $raw !== '' ? $raw : 'ไม่สามารถต่ออายุการยืมได้';
    }

    /**
     * GET /api/v1/member/koha-link
     *
     * @param array<string, mixed> $request
     */
    public function getKohaLinkStatus(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนตรวจสอบการเชื่อมโยงบัญชี Koha');
        }

        $linkedPatronId = isset($user['koha_patron_id']) && $user['koha_patron_id'] !== null
            ? (int) $user['koha_patron_id']
            : null;
        $patronRes = $this->kohaHoldService->resolvePatron($user);
        $patron = ($patronRes['ok'] && is_array($patronRes['patron'])) ? $patronRes['patron'] : null;

        return Response::success([
            'linked' => $linkedPatronId !== null && $linkedPatronId > 0,
            'koha_patron_id' => $linkedPatronId,
            'koha_cardnumber' => $user['koha_cardnumber'] ?? null,
            'koha_linked_at' => $user['koha_linked_at'] ?? null,
            'patron' => $patron !== null ? [
                'patron_id' => (int) $patron['patron_id'],
                'cardnumber' => (string) ($patron['cardnumber'] ?? ''),
                'library_id' => (string) ($patron['library_id'] ?? ''),
                'firstname' => (string) ($patron['firstname'] ?? ''),
                'surname' => (string) ($patron['surname'] ?? ''),
            ] : null,
        ]);
    }

    /**
     * POST /api/v1/member/koha-link
     *
     * @param array<string, mixed> $request
     */
    public function linkKohaAccount(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนผูกบัญชีสมาชิก Koha');
        }
        if ($this->userRepository === null) {
            return Response::serverError('UserRepository is not configured.');
        }

        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $identifier = trim((string) ($body['cardnumber'] ?? $body['identifier'] ?? ''));

        if ($identifier === '' || mb_strlen($identifier) > 100) {
            return Response::validationError('กรุณาระบุรหัสสมาชิกห้องสมุด (Cardnumber หรือ UserID)', [
                'cardnumber' => 'Required (max 100 chars)',
            ]);
        }

        $patronRes = $this->kohaHoldService->findPatronByIdentifier($identifier);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::error(
                'PATRON_NOT_FOUND',
                $patronRes['error'] ?? 'ไม่พบรหัสสมาชิกนี้ในระบบ Koha กรุณาตรวจสอบรหัสบัตรสมาชิกอีกครั้ง',
                422
            );
        }

        $patron = $patronRes['patron'];
        $patronId = (int) $patron['patron_id'];
        $cardnumber = trim((string) ($patron['cardnumber'] ?? ''));
        if ($cardnumber === '') {
            $cardnumber = $identifier;
        }

        // Prevent hijacking a Koha patron already linked to another OPAC user
        $existingOwner = $this->userRepository->findByKohaPatronId($patronId);
        if ($existingOwner !== null && (int) $existingOwner['id'] !== (int) $user['id']) {
            return Response::error(
                'PATRON_ALREADY_LINKED',
                'รหัสสมาชิก Koha นี้ถูกผูกกับบัญชีผู้ใช้อื่นในระบบแล้ว กรุณาติดต่อเจ้าหน้าที่ห้องสมุด',
                409
            );
        }

        $updatedUser = $this->userRepository->linkKohaPatron((int) $user['id'], $patronId, $cardnumber);

        return Response::success([
            'linked' => true,
            'koha_patron_id' => $patronId,
            'koha_cardnumber' => $cardnumber,
            'koha_linked_at' => $updatedUser['koha_linked_at'] ?? gmdate('Y-m-d H:i:s'),
            'patron' => [
                'patron_id' => $patronId,
                'cardnumber' => $cardnumber,
                'library_id' => (string) ($patron['library_id'] ?? ''),
                'firstname' => (string) ($patron['firstname'] ?? ''),
                'surname' => (string) ($patron['surname'] ?? ''),
            ],
            'message' => 'ผูกบัญชีสมาชิกห้องสมุด Koha เรียบร้อยแล้ว',
        ]);
    }

    /**
     * DELETE /api/v1/member/koha-link
     *
     * @param array<string, mixed> $request
     */
    public function unlinkKohaAccount(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนยกเลิกการผูกบัญชี Koha');
        }
        if ($this->userRepository === null) {
            return Response::serverError('UserRepository is not configured.');
        }

        $this->userRepository->unlinkKohaPatron((int) $user['id']);

        return Response::success([
            'linked' => false,
            'message' => 'ยกเลิกการผูกบัญชีสมาชิก Koha เรียบร้อยแล้ว',
        ]);
    }

    /**
     * DELETE /api/v1/member/holds/{hold_id}
     *
     * @param array<string, mixed> $request
     */
    public function cancelMemberHold(array $request): Response
    {
        $user = is_array($request['user'] ?? null) ? $request['user'] : null;
        if ($user === null) {
            return Response::unauthorized('กรุณาเข้าสู่ระบบก่อนยกเลิกการจอง');
        }

        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $holdId = (int) ($params['hold_id'] ?? 0);
        if ($holdId <= 0) {
            return Response::validationError('รหัสรายการจอง (hold_id) ไม่ถูกต้อง');
        }

        $patronRes = $this->kohaHoldService->resolvePatron($user);
        if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
            return Response::error('PATRON_NOT_FOUND', $patronRes['error'] ?? 'ไม่พบข้อมูลสมาชิกของคุณในระบบ Koha', 422);
        }

        $cancelRes = $this->kohaHoldService->cancelHold($holdId, (int) $patronRes['patron']['patron_id']);
        if (!$cancelRes['ok']) {
            $code = ($cancelRes['status_code'] >= 400 && $cancelRes['status_code'] < 500)
                ? $cancelRes['status_code']
                : 502;
            return Response::error('KOHA_CANCEL_FAILED', $cancelRes['error'] ?? 'ไม่สามารถยกเลิกการจองได้', $code);
        }

        return Response::success([
            'cancelled' => true,
            'hold_id' => $holdId,
            'message' => 'ยกเลิกการจองในระบบ Koha เรียบร้อยแล้ว',
        ]);
    }

    private function translateKohaHoldError(string $rawError): string
    {
        $lower = strtolower($rawError);
        if (str_contains($lower, 'already') || str_contains($lower, 'duplicate') || str_contains($lower, 'maxreserves')) {
            return 'ไม่สามารถจองซ้ำหรือเกินโควตาการจองของสมาชิกได้ (' . $rawError . ')';
        }
        if (str_contains($lower, 'not_for_loan') || str_contains($lower, 'not holdable') || str_contains($lower, 'cannot be placed')) {
            return 'หนังสือเล่มนี้ไม่อยู่ในเงื่อนไขที่เปิดให้จองในระบบ Koha (' . $rawError . ')';
        }
        if (str_contains($lower, 'expired') || str_contains($lower, 'restricted') || str_contains($lower, 'debarred')) {
            return 'บัญชีสมาชิกใน Koha หมดอายุหรือถูกระงับสิทธิ์ชั่วคราว (' . $rawError . ')';
        }
        return 'ไม่สามารถส่งคำสั่งจองไปยัง Koha ได้: ' . $rawError;
    }
}
