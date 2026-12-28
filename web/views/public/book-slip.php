<?php

declare(strict_types=1);

/**
 * Mobile-Friendly & Printable Call Number Slip View (GET /books/{id}/slip)
 * Designed to be opened directly from the QR Code scanned on a library PC / Kiosk.
 *
 * @var string $baseUrl
 * @var array<string, mixed>|null $book
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div class="container py-4" style="max-width: 540px;">
    <?php if (!is_array($book)): ?>
        <div class="opac-card p-5 text-center">
            <i class="bi bi-journal-x display-4 text-body-secondary mb-3 d-block"></i>
            <h1 class="h4 fw-bold mb-2">ไม่พบรายการหนังสือที่ระบุ</h1>
            <a href="<?= $e($base . '/') ?>" class="btn btn-primary rounded-pill px-4 mt-2">
                <i class="bi bi-search me-1"></i>กลับหน้าสืบค้น
            </a>
        </div>
    <?php else: ?>
        <?php
        $bookId = (int) ($book['id'] ?? 0);
        $callNumber = trim((string) ($book['call_number'] ?? ''));
        $title = (string) ($book['title'] ?? '');
        $subtitle = trim((string) ($book['subtitle'] ?? ''));
        $author = trim((string) ($book['author'] ?? ''));
        $pubYear = trim((string) ($book['pub_year'] ?? ''));
        $isbn = trim((string) ($book['isbn'] ?? ''));
        $publisher = trim((string) ($book['publisher'] ?? ''));
        ?>
        <article class="opac-card opac-slip-card p-4 shadow-sm" id="opacCallNumberSlip" data-biblio-id="<?= $e((string) $bookId) ?>">
            <div class="d-flex align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                <div class="d-flex align-items-center gap-2">
                    <span class="opac-brand-icon" style="width: 2rem; height: 2rem; font-size: 0.95rem;"><i class="bi bi-book-half"></i></span>
                    <div>
                        <div class="fw-bold small lh-sm">AI Library OPAC</div>
                        <div class="text-body-secondary" style="font-size: 0.72rem;">ใบช่วยค้นหาหนังสือบนชั้น (Call Number Slip)</div>
                    </div>
                </div>
                <span class="badge text-bg-light border text-body-secondary">#<?= $e((string) $bookId) ?></span>
            </div>

            <!-- Prominent Call Number Box -->
            <div class="p-3 rounded-3 text-center mb-3" style="background: var(--opac-primary-soft); border: 2px dashed var(--opac-primary);">
                <div class="small text-body-secondary mb-1">เลขเรียกหนังสือ (Call Number)</div>
                <div id="opacSlipCallNoText" class="h2 fw-bold font-monospace text-primary mb-2 user-select-all" style="letter-spacing: 0.03em;">
                    <?= $e($callNumber !== '' ? $callNumber : 'ไม่ระบุเลขเรียกหนังสือ') ?>
                </div>
                <?php if ($callNumber !== ''): ?>
                    <button type="button" id="opacSlipCopyCallNoBtn" class="btn btn-sm btn-outline-primary rounded-pill px-3 d-print-none">
                        <i class="bi bi-clipboard me-1"></i>คัดลอกเลขเรียกหนังสือ
                    </button>
                <?php endif; ?>
            </div>

            <!-- Book Summary -->
            <h1 class="h5 fw-bold mb-1"><?= $e($title) ?></h1>
            <?php if ($subtitle !== ''): ?>
                <div class="small text-body-secondary mb-2"><?= $e($subtitle) ?></div>
            <?php endif; ?>

            <dl class="row small gy-1 mb-3 pt-2 border-top">
                <?php if ($author !== ''): ?>
                    <dt class="col-4 text-body-secondary">ผู้แต่ง</dt>
                    <dd class="col-8 mb-0 fw-medium"><?= $e($author) ?></dd>
                <?php endif; ?>
                <?php if ($publisher !== '' || $pubYear !== ''): ?>
                    <dt class="col-4 text-body-secondary">สำนักพิมพ์ / ปี</dt>
                    <dd class="col-8 mb-0"><?= $e(trim($publisher . ($publisher !== '' && $pubYear !== '' ? ', ' : '') . $pubYear)) ?></dd>
                <?php endif; ?>
                <?php if ($isbn !== ''): ?>
                    <dt class="col-4 text-body-secondary">ISBN</dt>
                    <dd class="col-8 mb-0"><?= $e($isbn) ?></dd>
                <?php endif; ?>
            </dl>

            <!-- Live Shelf Location & Availability -->
            <div class="p-3 rounded-3 mb-3" style="background: var(--opac-surface-subtle); border: 1px solid var(--opac-border);">
                <div class="small fw-bold mb-2">
                    <i class="bi bi-geo-alt-fill text-primary me-1"></i>ตำแหน่งชั้นวางและสถานะตัวเล่ม
                </div>
                <div id="opacSlipShelfLocation" class="small text-body-secondary mb-2">
                    <span class="spinner-border spinner-border-sm text-primary me-1" role="status" aria-hidden="true"></span>กำลังตรวจสอบตำแหน่งชั้นวาง...
                </div>
                <div id="opacSlipAvailability" class="small text-body-secondary">
                    <span class="spinner-border spinner-border-sm text-primary me-1" role="status" aria-hidden="true"></span>กำลังตรวจสอบสถานะการยืม-คืน...
                </div>
            </div>

            <!-- Action Buttons (hidden when printing) -->
            <div class="d-grid gap-2 d-print-none">
                <div class="d-flex gap-2">
                    <button type="button" id="opacSlipPrintBtn" class="btn btn-primary btn-sm flex-grow-1 fw-semibold">
                        <i class="bi bi-printer me-1"></i>พิมพ์ใบสลิป
                    </button>
                    <a href="<?= $e($base . '/books/' . $bookId) ?>" class="btn btn-outline-primary btn-sm flex-grow-1 fw-semibold">
                        <i class="bi bi-book me-1"></i>ดูรายละเอียดเต็ม
                    </a>
                </div>
                <a href="<?= $e($base . '/') ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-search me-1"></i>สืบค้นหนังสือเล่มอื่น
                </a>
            </div>
        </article>

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                'use strict';
                var api = window.OpacApi;
                var card = document.getElementById('opacCallNumberSlip');
                if (!card) return;
                var bookId = card.getAttribute('data-biblio-id') || '';

                var copyBtn = document.getElementById('opacSlipCopyCallNoBtn');
                var callNoEl = document.getElementById('opacSlipCallNoText');
                if (copyBtn && callNoEl) {
                    copyBtn.addEventListener('click', function () {
                        var text = (callNoEl.textContent || '').trim();
                        if (!text) return;
                        if (window.OpacAcademic && typeof window.OpacAcademic.copyText === 'function') {
                            window.OpacAcademic.copyText(text, 'คัดลอกเลขเรียกหนังสือแล้ว');
                        } else if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(text).then(function () {
                                if (api) api.toast('คัดลอกเลขเรียกหนังสือแล้ว', 'success');
                            }).catch(function () {});
                        }
                    });
                }

                var printBtn = document.getElementById('opacSlipPrintBtn');
                if (printBtn) {
                    printBtn.addEventListener('click', function () {
                        window.print();
                    });
                }

                if (!api || !bookId) return;

                // Load Shelf Map location summary (+ Koha item-level floor map image if available)
                api.get('/api/v1/books/' + encodeURIComponent(bookId) + '/shelf-map', null, { silent: true })
                    .then(function (res) {
                        var locEl = document.getElementById('opacSlipShelfLocation');
                        if (!locEl) return;
                        var d = (res && res.data) || {};
                        var zone = d.matched_zone || d.zone || null;
                        var itemMaps = Array.isArray(d.koha_item_maps) ? d.koha_item_maps : [];
                        var html = '';
                        if (zone && typeof zone === 'object') {
                            var floor = zone.floor_label || (zone.floor_number ? ('ชั้น ' + zone.floor_number) : (zone.floor || ''));
                            var label = zone.zone_name_th || zone.zone_name || zone.label || zone.name || '';
                            var range = zone.call_number_range || '';
                            html +=
                                '<div class="d-flex flex-wrap align-items-center gap-2">' +
                                (floor ? '<span class="badge text-bg-primary">' + api.escapeHtml(String(floor)) + '</span>' : '') +
                                '<span class="fw-semibold text-body">' + api.escapeHtml(String(label || 'ชั้นวางทั่วไป')) + '</span>' +
                                (range ? '<span class="text-body-secondary">(' + api.escapeHtml(String(range)) + ')</span>' : '') +
                                '</div>';
                        } else if (itemMaps.length === 0) {
                            html += 'ติดต่อเคาน์เตอร์บรรณารักษ์เพื่อสอบถามตำแหน่งชั้นวาง';
                        }
                        if (itemMaps.length > 0 && itemMaps[0].image_url) {
                            var imgSrc = api.url(String(itemMaps[0].image_url));
                            html +=
                                '<div class="mt-2 border rounded-2 overflow-hidden bg-white text-center">' +
                                '<img src="' + api.escapeHtml(imgSrc) + '" alt="แผนผังชั้นวางจาก Koha Item" class="img-fluid" style="max-height: 220px; object-fit: contain;">' +
                                '</div>';
                        }
                        locEl.innerHTML = html;
                    })
                    .catch(function () {
                        var locEl = document.getElementById('opacSlipShelfLocation');
                        if (locEl) locEl.textContent = 'ไม่สามารถโหลดข้อมูลชั้นวางได้';
                    });

                // Load Live ILS Availability
                api.get('/api/v1/books/' + encodeURIComponent(bookId) + '/availability', null, { silent: true })
                    .then(function (res) {
                        var avEl = document.getElementById('opacSlipAvailability');
                        if (!avEl) return;
                        var d = (res && res.data) || {};
                        var avail = Number(d.available_copies || 0);
                        var total = Number(d.total_copies || 0);
                        if (avail > 0) {
                            avEl.innerHTML =
                                '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>ว่างบนชั้น ' +
                                avail + (total > 0 ? '/' + total : '') + ' เล่ม</span>';
                        } else if (total > 0) {
                            avEl.innerHTML =
                                '<span class="badge text-bg-warning text-dark"><i class="bi bi-clock-history me-1"></i>ถูกยืมหมด (0/' +
                                total + ' เล่ม)</span>';
                        } else {
                            avEl.innerHTML = '<span class="badge text-bg-secondary">ไม่พบข้อมูลตัวเล่มในระบบ ILS</span>';
                        }
                    })
                    .catch(function () {
                        var avEl = document.getElementById('opacSlipAvailability');
                        if (avEl) avEl.textContent = 'ไม่สามารถตรวจสอบสถานะตัวเล่มได้';
                    });
            });
        </script>
    <?php endif; ?>
</div>
