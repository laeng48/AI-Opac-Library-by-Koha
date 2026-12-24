<?php

declare(strict_types=1);

/**
 * Public Serials Holdings View
 * Search & browse Serials Holdings (GET /api/v1/serials) with status badges
 * (received / expected / missing / bound).
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div class="container py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-journals text-primary me-2"></i>วารสารและสิ่งพิมพ์ต่อเนื่อง (Serials Holdings)</h1>
            <p class="small text-body-secondary mb-0">
                ตรวจสอบปีที่ ฉบับที่ เลข ISSN และสถานะการรับเข้าวารสารของห้องสมุด
            </p>
        </div>
        <a href="<?= $e($base . '/') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
            <i class="bi bi-search me-1"></i>สืบค้นหนังสือทั่วไป
        </a>
    </div>

    <!-- Filter Form -->
    <form id="opacSerialsFilterForm" class="opac-card p-3 p-md-4 mb-4">
        <div class="row g-2 align-items-end">
            <div class="col-md-5">
                <label for="serialQ" class="form-label small fw-semibold mb-1">คำค้น (ชื่อวารสาร / ISSN / เลขเรียก)</label>
                <input type="search" id="serialQ" name="q" class="form-control form-control-sm" placeholder="พิมพ์ชื่อวารสาร หรือ ISSN เช่น 0125-XXXX">
            </div>
            <div class="col-md-3">
                <label for="serialStatus" class="form-label small fw-semibold mb-1">สถานะฉบับ</label>
                <select id="serialStatus" name="status" class="form-select form-select-sm">
                    <option value="">ทุกสถานะ</option>
                    <option value="received">ได้รับแล้ว (received)</option>
                    <option value="expected">รอรับ (expected)</option>
                    <option value="missing">สูญหาย / ขาด (missing)</option>
                    <option value="bound">เย็บเล่มแล้ว (bound)</option>
                </select>
            </div>
            <div class="col-md-2">
                <label for="serialBranch" class="form-label small fw-semibold mb-1">สาขาห้องสมุด</label>
                <input type="text" id="serialBranch" name="branch" class="form-control form-control-sm" placeholder="เช่น MAIN">
            </div>
            <div class="col-md-2 d-grid">
                <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                    <i class="bi bi-search me-1"></i>ค้นหา
                </button>
            </div>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top small">
            <span id="opacSerialsSummary" class="text-body-secondary">กำลังโหลดรายการวารสาร...</span>
            <button type="button" id="opacSerialsResetBtn" class="btn btn-link btn-sm p-0 text-decoration-none">ล้างตัวกรอง</button>
        </div>
    </form>

    <!-- Serials Holdings Table -->
    <div class="opac-card overflow-hidden">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">ชื่อวารสาร</th>
                        <th>ISSN</th>
                        <th>ปีที่ / ฉบับที่</th>
                        <th>วันที่ออก</th>
                        <th>สาขา</th>
                        <th>เลขเรียก</th>
                        <th>สถานะ</th>
                        <th class="pe-3">หมายเหตุ</th>
                    </tr>
                </thead>
                <tbody id="opacSerialsTbody" aria-live="polite">
                    <tr>
                        <td colspan="8" class="text-center py-4 text-body-secondary">
                            <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดรายการวารสาร...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var form = document.getElementById('opacSerialsFilterForm');
    var resetBtn = document.getElementById('opacSerialsResetBtn');
    var summaryEl = document.getElementById('opacSerialsSummary');
    var tbody = document.getElementById('opacSerialsTbody');

    var statusMap = {
        received: { label: 'ได้รับแล้ว', cls: 'text-bg-success' },
        expected: { label: 'รอรับ', cls: 'text-bg-info' },
        missing: { label: 'สูญหาย/ขาด', cls: 'text-bg-danger' },
        bound: { label: 'เย็บเล่มแล้ว', cls: 'text-bg-primary' }
    };

    async function loadSerials() {
        if (!tbody) return;
        var params = {
            q: (document.getElementById('serialQ').value || '').trim(),
            status: (document.getElementById('serialStatus').value || '').trim(),
            branch: (document.getElementById('serialBranch').value || '').trim()
        };

        tbody.innerHTML =
            '<tr><td colspan="8" class="text-center py-4 text-body-secondary">' +
            '<span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังค้นหารายการวารสาร...</td></tr>';

        try {
            var res = await api.get('/api/v1/serials', params, { silent: true });
            var d = (res && res.data) || {};
            var items = Array.isArray(d.items) ? d.items : (Array.isArray(d.holdings) ? d.holdings : (Array.isArray(d) ? d : []));
            var pagination = d.pagination && typeof d.pagination === 'object' ? d.pagination : {};
            var total = Number(
                pagination.total !== undefined
                    ? pagination.total
                    : (d.total !== undefined ? d.total : items.length)
            );

            if (summaryEl) {
                summaryEl.textContent = 'พบรายการวารสารทั้งหมด ' + total.toLocaleString() + ' ฉบับ';
            }

            if (items.length === 0) {
                tbody.innerHTML =
                    '<tr><td colspan="8" class="text-center py-5 text-body-secondary">' +
                    '<i class="bi bi-journals display-6 d-block mb-2 opacity-50"></i>' +
                    'ไม่พบรายการวารสารที่ตรงกับเงื่อนไข</td></tr>';
                return;
            }

            tbody.innerHTML = '';
            items.forEach(function (row) {
                var biblioId = Number(row.biblio_id || 0);
                var titleText = row.book_title || row.title || ('Biblio #' + biblioId);
                var stKey = String(row.status || 'received').toLowerCase();
                var stInfo = statusMap[stKey] || { label: stKey, cls: 'text-bg-secondary' };
                var volIssue = [
                    row.volume ? 'ปีที่ ' + row.volume : '',
                    row.issue ? 'ฉบับที่ ' + row.issue : ''
                ].filter(Boolean).join(' ') || '—';

                var titleHtml = biblioId > 0
                    ? '<a href="' + api.escapeHtml(api.url('/books/' + biblioId)) + '" class="fw-semibold text-body text-decoration-none">' + api.escapeHtml(titleText) + '</a>'
                    : '<span class="fw-semibold">' + api.escapeHtml(titleText) + '</span>';

                var tr = document.createElement('tr');
                tr.innerHTML =
                    '<td class="ps-3">' + titleHtml + '</td>' +
                    '<td class="text-nowrap">' + api.escapeHtml(row.issn || '—') + '</td>' +
                    '<td class="text-nowrap fw-medium">' + api.escapeHtml(volIssue) + '</td>' +
                    '<td class="text-nowrap">' + api.escapeHtml(row.pub_date || '—') + '</td>' +
                    '<td>' + api.escapeHtml(row.branch_code || '—') + '</td>' +
                    '<td><code>' + api.escapeHtml(row.call_number || '—') + '</code></td>' +
                    '<td><span class="badge ' + stInfo.cls + '">' + api.escapeHtml(stInfo.label) + '</span></td>' +
                    '<td class="pe-3 text-body-secondary">' + api.escapeHtml(row.note || '') + '</td>';
                tbody.appendChild(tr);
            });
        } catch (err) {
            if (summaryEl) summaryEl.textContent = 'ไม่สามารถโหลดรายการวารสารได้';
            tbody.innerHTML =
                '<tr><td colspan="8" class="text-center py-4 text-danger">' +
                api.escapeHtml((err && err.message) || 'เกิดข้อผิดพลาดในการโหลดรายการวารสาร') +
                '</td></tr>';
        }
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            loadSerials();
        });
    }

    if (resetBtn && form) {
        resetBtn.addEventListener('click', function () {
            form.reset();
            loadSerials();
        });
    }

    loadSerials();
});
</script>
