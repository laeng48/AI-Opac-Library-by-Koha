<?php

declare(strict_types=1);

/**
 * Admin Zero-Result Queries Report & CSV Export View
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div id="adminPageRoot" data-admin-page="zero-results">
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 fw-bold mb-1"><i class="bi bi-search-heart text-primary me-2"></i>รายงานคำค้นหาที่ไม่พบในห้องสมุด (Zero-Result Queries)</h2>
                <p class="small text-body-secondary mb-0">
                    สรุปคำค้นหาที่ผู้ใช้ต้องการแต่ยังไม่มีรายการหนังสือในฐานข้อมูล เรียงตามความถี่ เพื่อใช้ประกอบการพิจารณาจัดซื้อทรัพยากรสารสนเทศ
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" id="opacRunGapAdvisorBtn" class="btn btn-primary rounded-pill px-4 fw-semibold">
                    <i class="bi bi-stars me-1"></i>AI วิเคราะห์ช่องว่างคลังหนังสือ
                </button>
                <a href="<?= $e($base . '/api/v1/admin/analytics/zero-results?export=csv') ?>" class="btn btn-success rounded-pill px-4 fw-semibold">
                    <i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV สำหรับฝ่ายจัดซื้อ
                </a>
            </div>
        </div>
    </div>

    <!-- AI Collection Gap Advisor Report Panel -->
    <div id="opacGapAdvisorPanel" class="opac-card p-4 mb-4 d-none" aria-live="polite"></div>

    <div class="opac-card p-4">
        <div class="table-responsive">
            <table id="adminZeroResultsTable" class="table table-hover align-middle small w-100">
                <thead>
                    <tr>
                        <th>คำค้นหา (Query)</th>
                        <th class="text-end">จำนวนครั้งที่ค้นหาไม่พบ</th>
                        <th>ค้นหาล่าสุด</th>
                        <th class="text-end">ตรวจสอบใน OPAC</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    var btn = document.getElementById('opacRunGapAdvisorBtn');
    var panel = document.getElementById('opacGapAdvisorPanel');
    if (!api || !btn || !panel) return;

    var PRIO_BADGE = {
        high: { label: 'เร่งด่วนสูง', cls: 'text-bg-danger' },
        medium: { label: 'เร่งด่วนปานกลาง', cls: 'text-bg-warning text-dark' },
        normal: { label: 'ติดตามเพิ่มเติม', cls: 'text-bg-secondary' }
    };

    btn.addEventListener('click', async function () {
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>AI กำลังวิเคราะห์...';
        panel.classList.remove('d-none');
        panel.innerHTML =
            '<div class="text-center py-4 text-body-secondary small">' +
            '<div class="spinner-border text-primary mb-2" role="status"></div>' +
            '<div>กำลังจัดกลุ่มคำค้นหาที่ไม่พบและสรุปคำแนะนำการจัดซื้อสำหรับบรรณารักษ์...</div></div>';

        try {
            var res = await api.post('/api/v1/admin/analytics/collection-gap-advisor', { limit: 60 });
            var d = (res && res.data) || {};
            var clusters = Array.isArray(d.clusters) ? d.clusters : [];

            var html =
                '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">' +
                '<h3 class="h6 fw-bold mb-0"><i class="bi bi-stars text-primary me-1"></i>รายงาน AI Collection Gap Advisor</h3>' +
                '<div class="d-flex gap-2">' +
                '<span class="badge ' + (d.ai_powered ? 'text-bg-primary' : 'text-bg-secondary') + '">' +
                (d.ai_powered ? 'LLM Analysis' : 'Smart Clustering') + '</span>' +
                '<a href="' + api.escapeHtml(api.url('/admin/suggestions')) + '" class="btn btn-outline-primary btn-sm py-0 px-2">ดูคำขอเสนอซื้อสมาชิก</a>' +
                '</div></div>' +
                '<div class="alert alert-light border small mb-3">' + api.escapeHtml(d.summary || '') + '</div>';

            if (clusters.length === 0) {
                html += '<div class="small text-body-secondary">ยังไม่มีกลุ่มคำค้นหาที่เพียงพอสำหรับสร้างคำแนะนำ</div>';
            } else {
                html += '<div class="row g-3">';
                clusters.forEach(function (c) {
                    var pr = PRIO_BADGE[c.priority] || PRIO_BADGE.medium;
                    var samples = Array.isArray(c.sample_queries) ? c.sample_queries : [];
                    html +=
                        '<div class="col-md-6">' +
                        '<div class="p-3 rounded-3 border h-100">' +
                        '<div class="d-flex align-items-center justify-content-between gap-2 mb-2">' +
                        '<div class="fw-bold">' + api.escapeHtml(c.theme || '') + '</div>' +
                        '<span class="badge ' + pr.cls + '">' + pr.label + ' (' + Number(c.total_frequency || 0) + ' ครั้ง)</span>' +
                        '</div>' +
                        (samples.length ? '<div class="d-flex flex-wrap gap-1 mb-2">' + samples.map(function (s) {
                            return '<span class="badge text-bg-light border text-body">' + api.escapeHtml(s) + '</span>';
                        }).join('') + '</div>' : '') +
                        '<div class="small text-body-secondary"><i class="bi bi-cart-check text-success me-1"></i>' +
                        api.escapeHtml(c.recommendation || '') + '</div>' +
                        '</div></div>';
                });
                html += '</div>';
            }

            panel.innerHTML = html;
        } catch (err) {
            panel.innerHTML = '<div class="alert alert-danger small mb-0">' + api.escapeHtml((err && err.message) || 'ไม่สามารถวิเคราะห์ได้ในขณะนี้') + '</div>';
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    });
});
</script>
