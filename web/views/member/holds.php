<?php

declare(strict_types=1);

/** @var callable(mixed): string $e */
/** @var string $baseUrl */
/** @var array<string, mixed> $user */

$base = rtrim($baseUrl ?? '', '/');
?>

<section class="py-4 py-lg-5">
    <div class="container">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h4 fw-bold mb-1">
                    <i class="bi bi-calendar-check text-primary me-2"></i>รายการจองหนังสือของฉัน (Koha)
                </h1>
                <p class="small text-body-secondary mb-0">
                    แสดงสถานะการจองแบบ Real-time จากระบบห้องสมุด Koha และสามารถยกเลิกการจองได้ทันที
                </p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" id="opacRefreshHoldsBtn" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชจาก Koha
                </button>
                <a href="<?= $e($base . '/') ?>" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-search me-1"></i>สืบค้นหนังสือเพิ่ม
                </a>
            </div>
        </div>

        <div id="opacHoldsPatronBanner" class="alert alert-light border small d-none mb-3"></div>
        <div id="opacHoldsWarning" class="alert alert-warning small d-none mb-3"></div>

        <!-- Koha Account Link Card (shown automatically when not matched or toggled by member) -->
        <div id="opacKohaLinkCard" class="opac-card p-4 mb-4 d-none">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <h2 class="h6 fw-bold mb-0">
                    <i class="bi bi-link-45deg text-primary me-1"></i>ผูกบัญชีสมาชิกห้องสมุด (Koha)
                </h2>
                <button type="button" id="opacCloseKohaLinkCardBtn" class="btn-close btn-sm d-none" aria-label="ปิด"></button>
            </div>
            <p class="small text-body-secondary mb-3">
                หากบัญชี LDAP ของคุณไม่ตรงกับข้อมูลสมาชิกห้องสมุด กรุณากรอก <strong>รหัสสมาชิกห้องสมุด (Cardnumber / UserID)</strong> เพื่อเชื่อมโยงบัญชีสำหรับจองหนังสือ
            </p>
            <form id="opacMemberKohaLinkForm" class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label for="opacLinkCardnumber" class="form-label small fw-semibold">รหัสสมาชิกห้องสมุด (Cardnumber / UserID) <span class="text-danger">*</span></label>
                    <input type="text" id="opacLinkCardnumber" class="form-control form-control-sm" maxlength="100" required placeholder="เช่น รหัสนักศึกษา / รหัสบัตรสมาชิกห้องสมุด">
                </div>
                <div class="col-md-6 d-flex gap-2">
                    <button type="submit" id="opacLinkSubmitBtn" class="btn btn-primary btn-sm rounded-pill px-4 fw-semibold">
                        <i class="bi bi-link-45deg me-1"></i>ผูกบัญชี Koha
                    </button>
                </div>
                <div class="col-12">
                    <div id="opacLinkErrorBox" class="alert alert-danger small d-none mb-0"></div>
                </div>
            </form>
        </div>

        <div id="opacHoldsContainer">
            <div class="opac-card p-5 text-center text-body-secondary">
                <div class="spinner-border text-primary mb-2" role="status"></div>
                <div class="small">กำลังดึงรายการจองจากระบบ Koha...</div>
            </div>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var container = document.getElementById('opacHoldsContainer');
    var patronBanner = document.getElementById('opacHoldsPatronBanner');
    var warningBox = document.getElementById('opacHoldsWarning');
    var refreshBtn = document.getElementById('opacRefreshHoldsBtn');

    var linkCard = document.getElementById('opacKohaLinkCard');
    var closeLinkCardBtn = document.getElementById('opacCloseKohaLinkCardBtn');
    var linkForm = document.getElementById('opacMemberKohaLinkForm');
    var linkCardInput = document.getElementById('opacLinkCardnumber');
    var linkErrorBox = document.getElementById('opacLinkErrorBox');
    var linkSubmitBtn = document.getElementById('opacLinkSubmitBtn');

    if (closeLinkCardBtn && linkCard) {
        closeLinkCardBtn.addEventListener('click', function () {
            linkCard.classList.add('d-none');
        });
    }

    function statusBadge(status, suspended) {
        if (suspended) {
            return '<span class="badge text-bg-secondary">ระงับชั่วคราว</span>';
        }
        var s = String(status || '').toUpperCase();
        if (s === 'W' || s === 'WAITING') {
            return '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>พร้อมรับที่เคาน์เตอร์</span>';
        }
        if (s === 'T' || s === 'TRANSIT') {
            return '<span class="badge text-bg-info text-dark"><i class="bi bi-truck me-1"></i>กำลังจัดส่งระหว่างสาขา</span>';
        }
        return '<span class="badge text-bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>อยู่ในคิวจอง</span>';
    }

    async function unlinkKoha() {
        var proceed = true;
        if (window.Swal) {
            var r = await window.Swal.fire({
                icon: 'question',
                title: 'ยกเลิกการผูกบัญชี Koha?',
                text: 'คุณสามารถผูกบัญชีสมาชิก Koha ใหม่ได้ตลอดเวลา',
                showCancelButton: true,
                confirmButtonText: 'ยกเลิกการผูกบัญชี',
                cancelButtonText: 'เก็บไว้',
                confirmButtonColor: '#dc3545'
            });
            proceed = Boolean(r.isConfirmed);
        }
        if (!proceed) return;

        try {
            await api.delete('/api/v1/member/koha-link', { silent: true });
            api.toast('ยกเลิกการผูกบัญชี Koha เรียบร้อยแล้ว', 'success');
            loadHolds();
        } catch (err) {
            api.toast((err && err.message) || 'ไม่สามารถยกเลิกการผูกบัญชีได้', 'error');
        }
    }

    if (linkForm) {
        linkForm.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            if (linkErrorBox) {
                linkErrorBox.classList.add('d-none');
                linkErrorBox.textContent = '';
            }
            var card = linkCardInput ? linkCardInput.value.trim() : '';
            if (!card) {
                if (linkErrorBox) {
                    linkErrorBox.textContent = 'กรุณาระบุรหัสสมาชิกห้องสมุด (Cardnumber หรือ UserID)';
                    linkErrorBox.classList.remove('d-none');
                }
                return;
            }

            if (linkSubmitBtn) linkSubmitBtn.disabled = true;
            try {
                await api.post('/api/v1/member/koha-link', { cardnumber: card }, { silent: true });
                api.toast('ผูกบัญชีสมาชิก Koha เรียบร้อยแล้ว', 'success');
                if (linkCard) linkCard.classList.add('d-none');
                loadHolds();
            } catch (err) {
                if (linkErrorBox) {
                    linkErrorBox.textContent = (err && err.message) || 'ไม่สามารถผูกบัญชีสมาชิก Koha ได้';
                    linkErrorBox.classList.remove('d-none');
                }
            } finally {
                if (linkSubmitBtn) linkSubmitBtn.disabled = false;
            }
        });
    }

    async function loadHolds() {
        if (!container) return;
        container.innerHTML =
            '<div class="opac-card p-5 text-center text-body-secondary">' +
            '<div class="spinner-border text-primary mb-2" role="status"></div>' +
            '<div class="small">กำลังดึงรายการจองจากระบบ Koha...</div></div>';
        if (warningBox) warningBox.classList.add('d-none');

        try {
            var res = await api.get('/api/v1/member/holds', null, { silent: true });
            var data = (res && res.data) || {};
            var patron = data.patron || null;
            var isLinked = Boolean(data.linked);
            var items = Array.isArray(data.items) ? data.items : [];

            if (patronBanner) {
                if (patron && patron.patron_id) {
                    var patronName = [patron.firstname || '', patron.surname || ''].join(' ').trim();
                    patronBanner.innerHTML =
                        '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">' +
                        '<div>' +
                        '<i class="bi bi-person-badge text-primary me-2"></i>' +
                        'เชื่อมโยงบัญชี Koha แล้ว: <strong>Card #' + api.escapeHtml(patron.cardnumber || String(patron.patron_id)) + '</strong>' +
                        (patronName ? ' (' + api.escapeHtml(patronName) + ')' : '') +
                        (patron.library_id ? ' &middot; สาขาหลัก: <code>' + api.escapeHtml(patron.library_id) + '</code>' : '') +
                        '</div>' +
                        '<div class="d-flex gap-2">' +
                        '<button type="button" id="opacChangeKohaLinkBtn" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:0.78rem;">เปลี่ยนบัญชี Koha</button>' +
                        (isLinked ? '<button type="button" id="opacUnlinkKohaBtn" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:0.78rem;">ยกเลิกการผูก</button>' : '') +
                        '</div></div>';
                    patronBanner.classList.remove('d-none');

                    var changeBtn = document.getElementById('opacChangeKohaLinkBtn');
                    if (changeBtn && linkCard) {
                        changeBtn.addEventListener('click', function () {
                            if (linkCardInput) linkCardInput.value = patron.cardnumber || '';
                            if (closeLinkCardBtn) closeLinkCardBtn.classList.remove('d-none');
                            linkCard.classList.remove('d-none');
                            if (linkCardInput) linkCardInput.focus();
                        });
                    }
                    var unlinkBtn = document.getElementById('opacUnlinkKohaBtn');
                    if (unlinkBtn) {
                        unlinkBtn.addEventListener('click', unlinkKoha);
                    }
                    if (linkCard) linkCard.classList.add('d-none');
                } else {
                    patronBanner.classList.add('d-none');
                    if (linkCard) {
                        linkCard.classList.remove('d-none');
                        if (closeLinkCardBtn) closeLinkCardBtn.classList.add('d-none');
                    }
                }
            }

            if (data.warning && warningBox) {
                warningBox.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>' + api.escapeHtml(data.warning);
                warningBox.classList.remove('d-none');
            }

            if (items.length === 0) {
                container.innerHTML =
                    '<div class="opac-card p-5 text-center">' +
                    '<i class="bi bi-calendar-x display-5 text-body-secondary d-block mb-3"></i>' +
                    '<h2 class="h6 fw-bold mb-1">ยังไม่มีรายการจองหนังสือใน Koha</h2>' +
                    '<p class="small text-body-secondary mb-3">คุณสามารถค้นหาหนังสือที่ต้องการแล้วกดปุ่ม "จองหนังสือเล่มนี้ (ส่งเข้า Koha)" ในหน้ารายละเอียดหนังสือได้ทันที</p>' +
                    '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-primary btn-sm rounded-pill px-4">ไปหน้าสืบค้นหนังสือ</a></div>';
                return;
            }

            var html = '<div class="d-flex flex-column gap-3">';
            items.forEach(function (h) {
                var titleHtml = h.book_url
                    ? '<a href="' + api.escapeHtml(api.url(h.book_url)) + '" class="fw-bold text-body text-decoration-none">' + api.escapeHtml(h.book_title || '') + '</a>'
                    : '<span class="fw-bold">' + api.escapeHtml(h.book_title || '') + '</span>';

                html += '<div class="opac-card p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-start gap-3">' +
                    '<div class="flex-grow-1 min-w-0">' +
                    '<div class="d-flex flex-wrap align-items-center gap-2 mb-1">' +
                    statusBadge(h.status, h.suspended) +
                    '<span class="badge text-bg-light border text-body">Hold #' + api.escapeHtml(String(h.hold_id || '')) + '</span>' +
                    (h.priority ? '<span class="badge text-bg-light border text-body">คิวที่ ' + api.escapeHtml(String(h.priority)) + '</span>' : '') +
                    '</div>' +
                    '<h2 class="h6 mb-1">' + titleHtml + '</h2>' +
                    '<div class="small text-body-secondary">' +
                    (h.book_author ? '<i class="bi bi-person me-1"></i>' + api.escapeHtml(h.book_author) + ' &middot; ' : '') +
                    (h.book_call_number ? '<code>' + api.escapeHtml(h.book_call_number) + '</code> &middot; ' : '') +
                    '<i class="bi bi-building me-1"></i>จุดรับ: ' + api.escapeHtml(h.pickup_library_name || h.pickup_library_id || '-') +
                    '</div>' +
                    '<div class="small text-body-secondary mt-1">' +
                    (h.hold_date ? 'วันที่จอง: ' + api.escapeHtml(h.hold_date) : '') +
                    (h.expiration_date ? ' &middot; หมดอายุ: ' + api.escapeHtml(h.expiration_date) : '') +
                    (h.notes ? ' &middot; หมายเหตุ: ' + api.escapeHtml(h.notes) : '') +
                    '</div>' +
                    '</div>' +
                    '<div class="d-flex align-items-center gap-2">' +
                    (h.book_url ? '<a href="' + api.escapeHtml(api.url(h.book_url)) + '" class="btn btn-outline-primary btn-sm rounded-pill px-3">ดูหนังสือ</a>' : '') +
                    '<button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3 opac-cancel-hold-btn" data-hold-id="' + api.escapeHtml(String(h.hold_id || '')) + '">' +
                    '<i class="bi bi-x-circle me-1"></i>ยกเลิกการจอง</button>' +
                    '</div></div>';
            });
            html += '</div>';
            container.innerHTML = html;

            container.querySelectorAll('.opac-cancel-hold-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var hid = btn.getAttribute('data-hold-id');
                    if (!hid) return;
                    confirmCancelHold(hid);
                });
            });
        } catch (err) {
            container.innerHTML =
                '<div class="alert alert-danger small mb-0">' +
                '<i class="bi bi-exclamation-octagon me-1"></i>' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถดึงรายการจองจาก Koha ได้') +
                '</div>';
        }
    }

    async function confirmCancelHold(holdId) {
        var proceed = true;
        if (window.Swal) {
            var r = await window.Swal.fire({
                icon: 'warning',
                title: 'ยืนยันยกเลิกการจอง?',
                text: 'ต้องการยกเลิกรายการจอง Hold #' + holdId + ' ในระบบ Koha ใช่หรือไม่',
                showCancelButton: true,
                confirmButtonText: 'ยกเลิกการจอง',
                cancelButtonText: 'เก็บไว้',
                confirmButtonColor: '#dc3545'
            });
            proceed = Boolean(r.isConfirmed);
        }
        if (!proceed) return;

        try {
            await api.delete('/api/v1/member/holds/' + encodeURIComponent(holdId));
            api.toast('success', 'ยกเลิกการจองใน Koha เรียบร้อยแล้ว');
            loadHolds();
        } catch (err) {
            api.toast('error', (err && err.message) || 'ไม่สามารถยกเลิกการจองได้');
        }
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', loadHolds);
    }
    loadHolds();
});
</script>
