<?php

declare(strict_types=1);

/**
 * Member Interests & New Arrival Notifications Settings View
 *
 * @var string $baseUrl
 * @var array<string, mixed> $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div class="container py-4">
    <div class="mb-4">
        <h1 class="h4 fw-bold mb-1"><i class="bi bi-tags text-primary me-2"></i>หัวข้อที่สนใจ &amp; แจ้งเตือนหนังสือใหม่</h1>
        <p class="small text-body-secondary mb-0">
            เพิ่มคีย์เวิร์ดหรือสาขาวิชาที่คุณสนใจ ระบบ AI จะใช้คำแนะนำเฉพาะบุคคลและแจ้งเตือนทันทีเมื่อห้องสมุดนำเข้าหนังสือใหม่ที่ตรงกัน
        </p>
    </div>

    <div class="row g-4">
        <!-- Add New Interest Form -->
        <div class="col-lg-4">
            <div class="opac-card p-4">
                <h2 class="h6 fw-bold mb-3">เพิ่มหัวข้อที่สนใจใหม่</h2>
                <form id="opacAddInterestForm">
                    <div class="mb-3">
                        <label for="interestKeywordInput" class="form-label small fw-semibold">คีย์เวิร์ด / หัวข้อ</label>
                        <input
                            type="text"
                            id="interestKeywordInput"
                            class="form-control"
                            maxlength="255"
                            placeholder="เช่น Deep Learning, กฎหมายดิจิทัล, การตลาด"
                            required
                        >
                    </div>
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="interestNotifySwitch" checked>
                            <label class="form-check-label small" for="interestNotifySwitch">แจ้งเตือนเมื่อมีหนังสือใหม่เข้าห้องสมุด</label>
                        </div>
                    </div>
                    <button type="submit" id="opacAddInterestBtn" class="btn btn-primary btn-sm w-100 fw-semibold">
                        <i class="bi bi-plus-circle me-1"></i>เพิ่มหัวข้อที่สนใจ
                    </button>
                </form>
            </div>
        </div>

        <!-- Saved Interests List -->
        <div class="col-lg-8">
            <div class="opac-card p-4">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h2 class="h6 fw-bold mb-0">รายการหัวข้อที่บันทึกไว้</h2>
                    <span id="opacInterestsCountBadge" class="badge text-bg-secondary">0</span>
                </div>
                <div id="opacInterestsList" class="d-flex flex-column gap-2" aria-live="polite">
                    <div class="text-body-secondary small">กำลังโหลดข้อมูล...</div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var form = document.getElementById('opacAddInterestForm');
    var kwInput = document.getElementById('interestKeywordInput');
    var notifySwitch = document.getElementById('interestNotifySwitch');
    var addBtn = document.getElementById('opacAddInterestBtn');
    var listEl = document.getElementById('opacInterestsList');
    var countBadge = document.getElementById('opacInterestsCountBadge');

    async function loadInterests() {
        if (!listEl) return;
        try {
            var res = await api.get('/api/v1/member/interests', null, { silent: true });
            var d = res.data || {};
            var items = Array.isArray(d.items) ? d.items : (Array.isArray(d) ? d : []);
            if (countBadge) countBadge.textContent = String(items.length);

            if (items.length === 0) {
                listEl.innerHTML =
                    '<div class="text-center py-4 text-body-secondary small">' +
                    '<i class="bi bi-tags display-6 d-block mb-2"></i>' +
                    'ยังไม่มีหัวข้อที่สนใจ เพิ่มคีย์เวิร์ดด้านซ้ายเพื่อเริ่มต้น</div>';
                return;
            }

            listEl.innerHTML = '';
            items.forEach(function (item) {
                var id = Number(item.id || 0);
                var kw = String(item.keyword || '');
                var notify = Number(item.notify_new_arrivals !== undefined ? item.notify_new_arrivals : 1) === 1;
                var searchUrl = api.url('/?q=' + encodeURIComponent(kw));

                var row = document.createElement('div');
                row.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2 p-3 rounded-3 border';
                row.innerHTML =
                    '<div>' +
                    '<a href="' + api.escapeHtml(searchUrl) + '" class="fw-semibold text-body text-decoration-none me-2">' +
                    '<i class="bi bi-hash text-primary"></i>' + api.escapeHtml(kw) + '</a>' +
                    (notify
                        ? '<span class="badge text-bg-success-subtle text-success border border-success-subtle"><i class="bi bi-bell-fill me-1"></i>แจ้งเตือนเปิดอยู่</span>'
                        : '<span class="badge text-bg-secondary">ปิดการแจ้งเตือน</span>') +
                    '</div>' +
                    '<div class="d-flex align-items-center gap-2">' +
                    '<a href="' + api.escapeHtml(searchUrl) + '" class="btn btn-sm btn-outline-primary">ค้นหา</a>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger opac-del-interest-btn" data-id="' + id + '" aria-label="ลบหัวข้อ">' +
                    '<i class="bi bi-trash"></i></button>' +
                    '</div>';

                var delBtn = row.querySelector('.opac-del-interest-btn');
                if (delBtn) {
                    delBtn.addEventListener('click', async function () {
                        delBtn.disabled = true;
                        try {
                            await api.delete('/api/v1/member/interests/' + id);
                            api.toast('ลบหัวข้อที่สนใจแล้ว', 'success');
                            loadInterests();
                        } catch (_) {
                            delBtn.disabled = false;
                        }
                    });
                }

                listEl.appendChild(row);
            });
        } catch (err) {
            listEl.innerHTML =
                '<div class="alert alert-danger small mb-0">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดหัวข้อที่สนใจได้') +
                '</div>';
        }
    }

    if (form) {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            var keyword = kwInput.value.trim();
            if (!keyword) return;
            addBtn.disabled = true;
            try {
                await api.post('/api/v1/member/interests', {
                    keyword: keyword,
                    notify_new_arrivals: notifySwitch && notifySwitch.checked ? 1 : 0
                });
                kwInput.value = '';
                api.toast('เพิ่มหัวข้อที่สนใจเรียบร้อยแล้ว', 'success');
                loadInterests();
            } catch (_) {
            } finally {
                addBtn.disabled = false;
            }
        });
    }

    loadInterests();
});
</script>
