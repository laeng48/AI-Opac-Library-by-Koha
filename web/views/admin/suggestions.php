<?php

declare(strict_types=1);

/**
 * Admin Purchase Suggestions Queue View (GET /admin/suggestions)
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-1">
            <i class="bi bi-bag-check text-primary me-2"></i>คำขอเสนอซื้อหนังสือ (Purchase Suggestions)
        </h1>
        <p class="small text-body-secondary mb-0">
            พิจารณาอนุมัติคำขอเสนอซื้อหนังสือจากนักศึกษาและอาจารย์ พร้อมบันทึกหมายเหตุแจ้งกลับผู้เสนอซื้อ
        </p>
    </div>
    <button type="button" id="opacAdminSugRefreshBtn" class="btn btn-outline-primary btn-sm rounded-pill px-3">
        <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชรายการ
    </button>
</div>

<!-- Status Filter Pills -->
<div class="d-flex flex-wrap gap-2 mb-4" id="opacAdminSugTabs" role="tablist">
    <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" data-status="">ทั้งหมด</button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="pending">รอพิจารณา <span class="badge text-bg-warning text-dark ms-1" data-cnt="pending">0</span></button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="reviewing">กำลังตรวจสอบ <span class="badge text-bg-info ms-1" data-cnt="reviewing">0</span></button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="approved">อนุมัติแล้ว <span class="badge text-bg-primary ms-1" data-cnt="approved">0</span></button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="ordered">สั่งซื้อแล้ว <span class="badge text-bg-primary ms-1" data-cnt="ordered">0</span></button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="available">มีให้บริการแล้ว <span class="badge text-bg-success ms-1" data-cnt="available">0</span></button>
    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-status="rejected">ไม่อนุมัติ <span class="badge text-bg-secondary ms-1" data-cnt="rejected">0</span></button>
</div>

<div id="opacAdminSugContainer" class="opac-card overflow-hidden">
    <div class="p-5 text-center text-body-secondary small">
        <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดคำขอเสนอซื้อ...
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var container = document.getElementById('opacAdminSugContainer');
    var tabsWrap = document.getElementById('opacAdminSugTabs');
    var refreshBtn = document.getElementById('opacAdminSugRefreshBtn');
    var currentStatus = '';

    var STATUS_OPTIONS = [
        ['pending', 'รอพิจารณา'],
        ['reviewing', 'กำลังตรวจสอบ'],
        ['approved', 'อนุมัติจัดซื้อ'],
        ['ordered', 'สั่งซื้อแล้ว'],
        ['available', 'มีให้บริการแล้ว'],
        ['rejected', 'ไม่อนุมัติ']
    ];

    async function loadAdminSuggestions() {
        if (!container) return;
        try {
            var res = await api.get('/api/v1/admin/suggestions', currentStatus ? { status: currentStatus } : null, { silent: true });
            var d = (res && res.data) || {};
            var items = Array.isArray(d.items) ? d.items : [];
            var counts = d.counts && typeof d.counts === 'object' ? d.counts : {};

            Object.keys(counts).forEach(function (k) {
                var badge = document.querySelector('[data-cnt="' + k + '"]');
                if (badge) badge.textContent = String(counts[k] || 0);
            });

            if (items.length === 0) {
                container.innerHTML = '<div class="p-5 text-center text-body-secondary small">ไม่พบคำขอเสนอซื้อในหมวดหมู่นี้</div>';
                return;
            }

            var html = '<div class="table-responsive"><table class="table table-hover align-middle mb-0 small">';
            html += '<thead class="table-light"><tr>' +
                '<th>หนังสือที่เสนอซื้อ</th>' +
                '<th>ผู้เสนอซื้อ</th>' +
                '<th>เหตุผล</th>' +
                '<th style="min-width: 240px;">อัปเดตสถานะ &amp; หมายเหตุ</th>' +
                '</tr></thead><tbody>';

            items.forEach(function (it) {
                var meta = [];
                if (it.author) meta.push(api.escapeHtml(it.author));
                if (it.publisher) meta.push(api.escapeHtml(it.publisher));
                if (it.pub_year) meta.push(api.escapeHtml(String(it.pub_year)));
                if (it.isbn) meta.push('ISBN: <code>' + api.escapeHtml(it.isbn) + '</code>');

                var opts = STATUS_OPTIONS.map(function (pair) {
                    var sel = pair[0] === it.status ? ' selected' : '';
                    return '<option value="' + pair[0] + '"' + sel + '>' + pair[1] + '</option>';
                }).join('');

                html += '<tr data-row-id="' + Number(it.id) + '">' +
                    '<td>' +
                    '<div class="fw-bold">' + api.escapeHtml(it.title || '') + '</div>' +
                    (meta.length ? '<div class="text-body-secondary">' + meta.join(' &middot; ') + '</div>' : '') +
                    '<div class="text-body-secondary" style="font-size: 0.72rem;">#' + Number(it.id) + ' &middot; ' + api.escapeHtml(String(it.created_at || '').slice(0, 16)) + '</div>' +
                    '</td>' +
                    '<td>' +
                    '<div class="fw-medium">' + api.escapeHtml(it.full_name || it.username || '-') + '</div>' +
                    (it.faculty ? '<div class="text-body-secondary" style="font-size: 0.75rem;">' + api.escapeHtml(it.faculty) + '</div>' : '') +
                    '</td>' +
                    '<td style="max-width: 220px;">' + api.escapeHtml(it.reason || '-') + '</td>' +
                    '<td>' +
                    '<div class="d-flex flex-column gap-1">' +
                    '<select class="form-select form-select-sm opac-admin-sug-status">' + opts + '</select>' +
                    '<input type="text" class="form-control form-control-sm opac-admin-sug-note" maxlength="500" placeholder="หมายเหตุแจ้งกลับสมาชิก..." value="' + api.escapeHtml(it.admin_note || '') + '">' +
                    '<button type="button" class="btn btn-primary btn-sm opac-admin-sug-save" data-id="' + Number(it.id) + '"><i class="bi bi-check2 me-1"></i>บันทึก</button>' +
                    '</div></td></tr>';
            });

            html += '</tbody></table></div>';
            container.innerHTML = html;

            container.querySelectorAll('.opac-admin-sug-save').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    var id = Number(btn.getAttribute('data-id') || 0);
                    var row = btn.closest('tr');
                    if (!id || !row) return;
                    var statusSel = row.querySelector('.opac-admin-sug-status');
                    var noteInput = row.querySelector('.opac-admin-sug-note');
                    btn.disabled = true;
                    try {
                        await api.patch('/api/v1/admin/suggestions/' + id, {
                            status: statusSel ? statusSel.value : 'pending',
                            admin_note: noteInput ? noteInput.value.trim() : ''
                        });
                        api.toast('บันทึกสถานะคำขอ #' + id + ' เรียบร้อยแล้ว', 'success');
                        loadAdminSuggestions();
                    } catch (_) {
                        btn.disabled = false;
                    }
                });
            });
        } catch (err) {
            container.innerHTML = '<div class="p-4 text-danger small">' + api.escapeHtml((err && err.message) || 'โหลดข้อมูลไม่สำเร็จ') + '</div>';
        }
    }

    if (tabsWrap) {
        tabsWrap.querySelectorAll('[data-status]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                currentStatus = btn.getAttribute('data-status') || '';
                tabsWrap.querySelectorAll('[data-status]').forEach(function (b) {
                    b.classList.remove('btn-primary');
                    b.classList.add('btn-outline-secondary');
                });
                btn.classList.remove('btn-outline-secondary');
                btn.classList.add('btn-primary');
                loadAdminSuggestions();
            });
        });
    }

    if (refreshBtn) refreshBtn.addEventListener('click', loadAdminSuggestions);
    loadAdminSuggestions();
});
</script>
