<?php

declare(strict_types=1);

/**
 * Member Purchase Suggestion Portal (GET /member/suggestions)
 * Allows patrons to suggest books for library acquisition with ISBN auto-fill & status tracking.
 *
 * @var string $baseUrl
 * @var array<string, mixed> $user
 * @var string $prefillTitle
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$initialTitle = trim((string) ($prefillTitle ?? ''));
?>
<section class="py-4 py-lg-5">
    <div class="container">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h4 fw-bold mb-1">
                    <i class="bi bi-bag-plus-fill text-primary me-2"></i>เสนอซื้อหนังสือเข้าห้องสมุด (Purchase Suggestions)
                </h1>
                <p class="small text-body-secondary mb-0">
                    ค้นหาหนังสือที่ต้องการไม่เจอ? ส่งคำขอเสนอซื้อให้บรรณารักษ์พิจารณาจัดซื้อเข้าคลัง พร้อมติดตามสถานะได้ตลอดเวลา
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= $e($base . '/member/dashboard') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-grid me-1"></i>พอร์ทัลสมาชิก
                </a>
                <a href="<?= $e($base . '/') ?>" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-search me-1"></i>กลับหน้าสืบค้น
                </a>
            </div>
        </div>

        <div class="row g-4">
            <!-- Left: New Suggestion Form -->
            <div class="col-lg-5">
                <div class="opac-card p-4">
                    <h2 class="h6 fw-bold mb-3">
                        <i class="bi bi-pencil-square text-primary me-1"></i>ส่งคำขอเสนอซื้อหนังสือใหม่
                    </h2>

                    <form id="opacSuggestionForm" autocomplete="off">
                        <input type="hidden" id="opacSugSourceQuery" value="<?= $e($initialTitle) ?>">

                        <div class="mb-3">
                            <label for="opacSugIsbn" class="form-label small fw-semibold">ISBN (ไม่บังคับ — ใช้ดึงข้อมูลอัตโนมัติได้)</label>
                            <div class="input-group input-group-sm">
                                <input type="text" id="opacSugIsbn" class="form-control" maxlength="25" placeholder="เช่น 9780262046305">
                                <button type="button" id="opacSugLookupBtn" class="btn btn-outline-primary">
                                    <i class="bi bi-magic me-1"></i>ดึงข้อมูล
                                </button>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="opacSugTitle" class="form-label small fw-semibold">ชื่อหนังสือ / ทรัพยากร <span class="text-danger">*</span></label>
                            <input type="text" id="opacSugTitle" class="form-control form-control-sm" maxlength="500" required value="<?= $e($initialTitle) ?>" placeholder="ระบุชื่อเรื่องที่ต้องการเสนอซื้อ">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-md-7">
                                <label for="opacSugAuthor" class="form-label small fw-semibold">ผู้แต่ง</label>
                                <input type="text" id="opacSugAuthor" class="form-control form-control-sm" maxlength="255" placeholder="ชื่อผู้แต่ง / บรรณาธิการ">
                            </div>
                            <div class="col-md-5">
                                <label for="opacSugYear" class="form-label small fw-semibold">ปีที่พิมพ์</label>
                                <input type="text" id="opacSugYear" class="form-control form-control-sm" maxlength="4" pattern="\d{4}" placeholder="เช่น 2025">
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-md-7">
                                <label for="opacSugPublisher" class="form-label small fw-semibold">สำนักพิมพ์</label>
                                <input type="text" id="opacSugPublisher" class="form-control form-control-sm" maxlength="255" placeholder="ชื่อสำนักพิมพ์">
                            </div>
                            <div class="col-md-5">
                                <label for="opacSugType" class="form-label small fw-semibold">ประเภทสื่อ</label>
                                <select id="opacSugType" class="form-select form-select-sm">
                                    <option value="BOOK">หนังสือเล่ม (Book)</option>
                                    <option value="EBOOK">อีบุ๊ก (E-Book)</option>
                                    <option value="SERIAL">วารสาร (Journal)</option>
                                    <option value="AV">โสตทัศนวัสดุ (AV)</option>
                                    <option value="OTHER">อื่นๆ</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="opacSugReason" class="form-label small fw-semibold">เหตุผลประกอบ / รายวิชาที่ใช้งาน</label>
                            <textarea id="opacSugReason" class="form-control form-control-sm" rows="3" maxlength="2000" placeholder="เช่น ใช้ประกอบการเรียนวิชา CS301 หรือทำวิทยานิพนธ์..."></textarea>
                        </div>

                        <button type="submit" id="opacSugSubmitBtn" class="btn btn-primary btn-sm w-100 rounded-pill py-2 fw-semibold">
                            <i class="bi bi-send-check me-1"></i>ส่งคำขอเสนอซื้อเข้าห้องสมุด
                        </button>
                    </form>
                </div>
            </div>

            <!-- Right: Member's Submitted Suggestions -->
            <div class="col-lg-7">
                <div class="opac-card p-4">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                        <h2 class="h6 fw-bold mb-0">
                            <i class="bi bi-list-check text-primary me-1"></i>ประวัติคำขอเสนอซื้อของฉัน
                        </h2>
                        <button type="button" id="opacSugRefreshBtn" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                            <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรช
                        </button>
                    </div>
                    <div id="opacMemberSuggestionsList" aria-live="polite">
                        <div class="text-center text-body-secondary py-4 small">
                            <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดรายการคำขอ...
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var form = document.getElementById('opacSuggestionForm');
    var isbnInput = document.getElementById('opacSugIsbn');
    var lookupBtn = document.getElementById('opacSugLookupBtn');
    var titleInput = document.getElementById('opacSugTitle');
    var authorInput = document.getElementById('opacSugAuthor');
    var yearInput = document.getElementById('opacSugYear');
    var pubInput = document.getElementById('opacSugPublisher');
    var typeInput = document.getElementById('opacSugType');
    var reasonInput = document.getElementById('opacSugReason');
    var sourceQueryInput = document.getElementById('opacSugSourceQuery');
    var submitBtn = document.getElementById('opacSugSubmitBtn');
    var listEl = document.getElementById('opacMemberSuggestionsList');
    var refreshBtn = document.getElementById('opacSugRefreshBtn');

    var STATUS_META = {
        pending: { label: 'รอพิจารณา', cls: 'text-bg-warning text-dark' },
        reviewing: { label: 'กำลังตรวจสอบ', cls: 'text-bg-info' },
        approved: { label: 'อนุมัติจัดซื้อ', cls: 'text-bg-primary' },
        ordered: { label: 'สั่งซื้อแล้ว', cls: 'text-bg-primary' },
        available: { label: 'มีให้บริการแล้ว', cls: 'text-bg-success' },
        rejected: { label: 'ไม่อนุมัติ', cls: 'text-bg-secondary' }
    };

    if (lookupBtn && isbnInput) {
        lookupBtn.addEventListener('click', async function () {
            var isbn = isbnInput.value.trim();
            if (!isbn) {
                api.toast('กรุณากรอกเลข ISBN ก่อนกดดึงข้อมูล', 'warning');
                return;
            }
            var orig = lookupBtn.innerHTML;
            lookupBtn.disabled = true;
            lookupBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
            try {
                var res = await api.get('/api/v1/suggestions/isbn-lookup', { isbn: isbn }, { silent: true });
                var d = (res && res.data) || {};
                if (d.title && titleInput) titleInput.value = d.title;
                if (d.author && authorInput) authorInput.value = d.author;
                if (d.publisher && pubInput) pubInput.value = d.publisher;
                if (d.pub_year && yearInput) yearInput.value = d.pub_year;
                api.toast('ดึงข้อมูลหนังสือจาก ISBN เรียบร้อยแล้ว', 'success');
            } catch (err) {
                api.toast((err && err.message) || 'ไม่พบข้อมูลสำหรับ ISBN นี้ กรุณากรอกด้วยตนเอง', 'warning');
            } finally {
                lookupBtn.disabled = false;
                lookupBtn.innerHTML = orig;
            }
        });
    }

    async function loadSuggestions() {
        if (!listEl) return;
        try {
            var res = await api.get('/api/v1/member/suggestions', null, { silent: true });
            var items = (res && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
            if (items.length === 0) {
                listEl.innerHTML =
                    '<div class="text-center text-body-secondary py-5 small">' +
                    '<i class="bi bi-inbox fs-2 d-block mb-2"></i>' +
                    'คุณยังไม่เคยส่งคำขอเสนอซื้อหนังสือเข้าห้องสมุด' +
                    '</div>';
                return;
            }

            var html = '<div class="d-flex flex-column gap-3">';
            items.forEach(function (item) {
                var st = STATUS_META[item.status] || { label: item.status || '-', cls: 'text-bg-secondary' };
                var meta = [];
                if (item.author) meta.push(api.escapeHtml(item.author));
                if (item.publisher) meta.push(api.escapeHtml(item.publisher));
                if (item.pub_year) meta.push(api.escapeHtml(String(item.pub_year)));
                if (item.isbn) meta.push('ISBN: ' + api.escapeHtml(item.isbn));

                html +=
                    '<div class="p-3 rounded-3 border">' +
                    '<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-1">' +
                    '<div class="fw-bold">' + api.escapeHtml(item.title || '') + '</div>' +
                    '<span class="badge ' + st.cls + '">' + api.escapeHtml(st.label) + '</span>' +
                    '</div>' +
                    (meta.length ? '<div class="small text-body-secondary mb-1">' + meta.join(' &middot; ') + '</div>' : '') +
                    (item.reason ? '<div class="small mb-1"><strong>เหตุผล:</strong> ' + api.escapeHtml(item.reason) + '</div>' : '') +
                    (item.admin_note ? '<div class="alert alert-light border py-2 px-3 small mb-2 mt-2"><i class="bi bi-chat-left-text text-primary me-1"></i><strong>หมายเหตุจากบรรณารักษ์:</strong> ' + api.escapeHtml(item.admin_note) + '</div>' : '') +
                    '<div class="d-flex align-items-center justify-content-between gap-2 mt-2 pt-2 border-top small text-body-secondary">' +
                    '<span>ส่งเมื่อ ' + api.escapeHtml(String(item.created_at || '').slice(0, 16)) + '</span>' +
                    (item.status === 'pending'
                        ? '<button type="button" class="btn btn-outline-danger btn-sm py-0 px-2 opac-cancel-sug-btn" data-sug-id="' + Number(item.id) + '">ยกเลิกคำขอ</button>'
                        : '') +
                    '</div></div>';
            });
            html += '</div>';
            listEl.innerHTML = html;

            listEl.querySelectorAll('.opac-cancel-sug-btn').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    var id = Number(btn.getAttribute('data-sug-id') || 0);
                    if (!id) return;
                    btn.disabled = true;
                    try {
                        await api.delete('/api/v1/member/suggestions/' + id);
                        api.toast('ยกเลิกคำขอเสนอซื้อเรียบร้อยแล้ว', 'success');
                        loadSuggestions();
                    } catch (_) {
                        btn.disabled = false;
                    }
                });
            });
        } catch (err) {
            listEl.innerHTML = '<div class="alert alert-danger small">' + api.escapeHtml((err && err.message) || 'โหลดรายการไม่สำเร็จ') + '</div>';
        }
    }

    if (form) {
        form.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            if (submitBtn) submitBtn.disabled = true;
            try {
                await api.post('/api/v1/member/suggestions', {
                    title: titleInput ? titleInput.value.trim() : '',
                    author: authorInput ? authorInput.value.trim() : '',
                    isbn: isbnInput ? isbnInput.value.trim() : '',
                    publisher: pubInput ? pubInput.value.trim() : '',
                    pub_year: yearInput ? yearInput.value.trim() : '',
                    item_type: typeInput ? typeInput.value : 'BOOK',
                    reason: reasonInput ? reasonInput.value.trim() : '',
                    source_query: sourceQueryInput ? sourceQueryInput.value.trim() : ''
                });
                api.toast('ส่งคำขอเสนอซื้อหนังสือเรียบร้อยแล้ว!', 'success');
                form.reset();
                loadSuggestions();
            } catch (_) {
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }

    if (refreshBtn) refreshBtn.addEventListener('click', loadSuggestions);
    loadSuggestions();
});
</script>
