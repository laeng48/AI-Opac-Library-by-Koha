<?php

declare(strict_types=1);

/**
 * Public Shared Reading List View (Read-Only)
 * Accepts $shareToken (or resolves from URL) and fetches GET /api/v1/lists/public/{token}
 *
 * @var string $baseUrl
 * @var string|null $shareToken
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$token = trim((string) ($shareToken ?? ''));
?>
<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb small mb-0">
            <li class="breadcrumb-item"><a href="<?= $e($base . '/') ?>">หน้าแรกสืบค้น</a></li>
            <li class="breadcrumb-item active" aria-current="page">รายการอ่านที่แชร์สาธารณะ</li>
        </ol>
    </nav>

    <div id="opacSharedListContainer" data-share-token="<?= $e($token) ?>" aria-live="polite">
        <div class="opac-card p-5 text-center text-body-secondary">
            <div class="spinner-border text-primary mb-3" role="status"></div>
            <div class="small">กำลังโหลดรายการอ่านสาธารณะ...</div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var container = document.getElementById('opacSharedListContainer');
    if (!container) return;

    var token = (container.getAttribute('data-share-token') || '').trim();
    if (!token) {
        var parts = window.location.pathname.replace(/\/+$/, '').split('/');
        token = decodeURIComponent(parts[parts.length - 1] || '').trim();
    }

    if (!token) {
        container.innerHTML =
            '<div class="opac-card p-5 text-center">' +
            '<i class="bi bi-link-45deg display-4 text-body-secondary d-block mb-3"></i>' +
            '<h1 class="h5 fw-bold mb-2">ไม่พบรหัสรายการอ่านที่แชร์</h1>' +
            '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-primary btn-sm rounded-pill px-4 mt-2">กลับหน้าสืบค้น</a>' +
            '</div>';
        return;
    }

    async function loadSharedList() {
        try {
            var res = await api.get('/api/v1/lists/public/' + encodeURIComponent(token), null, { silent: true });
            var d = (res && res.data) || {};
            var list = d.list && typeof d.list === 'object' ? d.list : d;
            var items = Array.isArray(d.items) ? d.items : (Array.isArray(list.items) ? list.items : []);
            var biblioIds = items.map(function (it) { return Number(it.biblio_id || it.id || 0); }).filter(function (n) { return n > 0; });

            var html =
                '<div class="opac-card p-4 mb-4">' +
                '<div class="d-flex flex-wrap align-items-start justify-content-between gap-3">' +
                '<div>' +
                '<span class="badge text-bg-success mb-2"><i class="bi bi-globe me-1"></i>รายการอ่านสาธารณะ</span>' +
                '<h1 class="h3 fw-bold mb-1">' + api.escapeHtml(list.name || 'รายการอ่าน') + '</h1>' +
                (list.description ? '<p class="text-body-secondary mb-2">' + api.escapeHtml(list.description) + '</p>' : '') +
                '<div class="small text-body-secondary">' +
                'จำนวนหนังสือ ' + items.length + ' รายการ' +
                (list.owner_name ? ' &middot; รวบรวมโดย ' + api.escapeHtml(list.owner_name) : '') +
                '</div></div>' +
                '<div class="d-flex flex-wrap gap-2">' +
                (biblioIds.length > 0
                    ? '<button type="button" id="opacSharedListExportBtn" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold">' +
                      '<i class="bi bi-quote me-1"></i>ส่งออกบรรณานุกรมทั้งหมด</button>'
                    : '') +
                '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-outline-primary btn-sm rounded-pill px-3">' +
                '<i class="bi bi-search me-1"></i>สืบค้นเพิ่มเติม</a>' +
                '</div></div></div>';

            if (items.length === 0) {
                html +=
                    '<div class="opac-card p-5 text-center text-body-secondary small">' +
                    'ยังไม่มีรายการหนังสือในรายการอ่านนี้' +
                    '</div>';
                container.innerHTML = html;
                return;
            }

            html += '<div class="row g-3" id="opacSharedListGrid"></div>';
            container.innerHTML = html;

            var exportBtn = document.getElementById('opacSharedListExportBtn');
            if (exportBtn) {
                exportBtn.addEventListener('click', function () {
                    if (window.OpacAcademic && typeof window.OpacAcademic.openBatchCitationModal === 'function') {
                        window.OpacAcademic.openBatchCitationModal(biblioIds, 'ส่งออกบรรณานุกรม: ' + (list.name || 'รายการอ่าน'));
                    }
                });
            }

            var grid = document.getElementById('opacSharedListGrid');
            items.forEach(function (it) {
                var bId = Number(it.biblio_id || it.id || 0);
                var detailUrl = api.url('/books/' + bId);
                var inCart = window.OpacAcademic && typeof window.OpacAcademic.hasInCart === 'function' && window.OpacAcademic.hasInCart(bId);
                var coinsSpanHtml = window.OpacAcademic && typeof window.OpacAcademic.buildCoinsSpanHtml === 'function'
                    ? window.OpacAcademic.buildCoinsSpanHtml(it, window.location.origin + detailUrl)
                    : '';
                var col = document.createElement('div');
                col.className = 'col-md-6';
                col.innerHTML =
                    '<article class="opac-card opac-book-card p-4 h-100 d-flex flex-column">' +
                    coinsSpanHtml +
                    '<h2 class="h6 fw-bold mb-1"><a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none">' +
                    api.escapeHtml(it.title || 'ไม่มีชื่อเรื่อง') +
                    '</a></h2>' +
                    '<div class="small text-body-secondary mb-2">' +
                    api.escapeHtml(it.author || 'ไม่ระบุผู้แต่ง') +
                    (it.pub_year ? ' &middot; ' + api.escapeHtml(String(it.pub_year)) : '') +
                    (it.call_number ? ' &middot; <code>' + api.escapeHtml(it.call_number) + '</code>' : '') +
                    '</div>' +
                    (it.note ? '<div class="small text-primary mb-3"><i class="bi bi-sticky me-1"></i>' + api.escapeHtml(it.note) + '</div>' : '') +
                    '<div class="mt-auto pt-2 border-top d-flex flex-wrap gap-2">' +
                    '<a href="' + api.escapeHtml(detailUrl) + '" class="btn btn-sm btn-outline-primary rounded-pill px-3">ดูรายละเอียด</a>' +
                    '<button type="button" class="btn btn-sm ' + (inCart ? 'btn-success' : 'btn-outline-secondary') + ' rounded-pill px-3" data-cart-toggle-id="' + bId + '" data-cart-add-label="+ ตะกร้า">' +
                    '<i class="bi ' + (inCart ? 'bi-cart-check-fill' : 'bi-cart-plus') + ' me-1"></i><span data-cart-btn-label>' + (inCart ? 'อยู่ในตะกร้าแล้ว' : '+ ตะกร้า') + '</span></button>' +
                    '</div></article>';

                var cartBtn = col.querySelector('[data-cart-toggle-id]');
                if (cartBtn) {
                    cartBtn.addEventListener('click', function () {
                        if (window.OpacAcademic && typeof window.OpacAcademic.toggleCart === 'function') {
                            window.OpacAcademic.toggleCart({
                                id: bId,
                                title: it.title || 'ไม่มีชื่อเรื่อง',
                                author: it.author || '',
                                call_number: it.call_number || '',
                                pub_year: it.pub_year || '',
                                isbn: it.isbn || ''
                            });
                        }
                    });
                }
                grid.appendChild(col);
            });
            if (window.OpacAcademic && typeof window.OpacAcademic.notifyZotero === 'function') {
                window.OpacAcademic.notifyZotero();
            }
        } catch (err) {
            container.innerHTML =
                '<div class="opac-card p-5 text-center">' +
                '<i class="bi bi-shield-lock display-4 text-body-secondary d-block mb-3"></i>' +
                '<h1 class="h5 fw-bold mb-2">ไม่พบรายการอ่านนี้ หรือรายการถูกตั้งเป็นส่วนตัว</h1>' +
                '<p class="small text-body-secondary mb-3">' + api.escapeHtml((err && err.message) || 'ลิงก์อาจไม่ถูกต้องหรือเจ้าของรายการปิดการแชร์สาธารณะแล้ว') + '</p>' +
                '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-primary btn-sm rounded-pill px-4">กลับหน้าสืบค้น</a>' +
                '</div>';
        }
    }

    loadSharedList();
});
</script>
