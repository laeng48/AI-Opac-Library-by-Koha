<?php

declare(strict_types=1);

/**
 * Member Checkouts & Online Renewal View (Koha REST API)
 *
 * @var string $baseUrl
 * @var array<string, mixed> $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>

<section class="py-4 py-lg-5">
    <div class="container">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <h1 class="h4 fw-bold mb-1">
                    <i class="bi bi-journal-bookmark-fill text-primary me-2"></i>หนังสือที่กำลังยืมอยู่ &amp; ต่ออายุการยืม (Koha)
                </h1>
                <p class="small text-body-secondary mb-0">
                    ตรวจสอบวันกำหนดคืนและกดต่ออายุการยืม (Renew) ออนไลน์ได้ทันทีแบบ Real-time จากระบบห้องสมุด Koha
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" id="opacRenewAllBtn" class="btn btn-success btn-sm rounded-pill px-3 fw-semibold d-none">
                    <i class="bi bi-arrow-repeat me-1"></i>ต่ออายุทั้งหมด (Renew All)
                </button>
                <button type="button" id="opacRefreshCheckoutsBtn" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชจาก Koha
                </button>
                <a href="<?= $e($base . '/member/holds') ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-calendar-check me-1"></i>รายการจองของฉัน
                </a>
                <a href="<?= $e($base . '/member/dashboard') ?>" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-grid me-1"></i>พอร์ทัลสมาชิก
                </a>
            </div>
        </div>

        <div id="opacCheckoutsPatronBanner" class="alert alert-light border small d-none mb-3"></div>
        <div id="opacCheckoutsWarning" class="alert alert-warning small d-none mb-3"></div>

        <!-- Koha Account Link Card (auto-shown if member is not linked to Koha) -->
        <div id="opacCheckoutsKohaLinkCard" class="opac-card p-4 mb-4 d-none">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <h2 class="h6 fw-bold mb-0">
                    <i class="bi bi-link-45deg text-primary me-1"></i>ผูกบัญชีสมาชิกห้องสมุด (Koha)
                </h2>
                <button type="button" id="opacCloseCheckoutsLinkBtn" class="btn-close btn-sm d-none" aria-label="ปิด"></button>
            </div>
            <p class="small text-body-secondary mb-3">
                กรอก <strong>รหัสสมาชิกห้องสมุด (Cardnumber / UserID)</strong> เพื่อเชื่อมโยงบัญชีสำหรับดูรายการยืมและต่ออายุหนังสือ
            </p>
            <form id="opacCheckoutsKohaLinkForm" class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label for="opacCheckoutsLinkCardInput" class="form-label small fw-semibold">รหัสสมาชิกห้องสมุด (Cardnumber / UserID) <span class="text-danger">*</span></label>
                    <input type="text" id="opacCheckoutsLinkCardInput" class="form-control form-control-sm" maxlength="100" required placeholder="เช่น รหัสนักศึกษา / รหัสบัตรสมาชิกห้องสมุด">
                </div>
                <div class="col-md-6">
                    <button type="submit" id="opacCheckoutsLinkSubmitBtn" class="btn btn-primary btn-sm rounded-pill px-4 fw-semibold">
                        <i class="bi bi-link-45deg me-1"></i>ผูกบัญชี Koha
                    </button>
                </div>
                <div class="col-12">
                    <div id="opacCheckoutsLinkError" class="alert alert-danger small d-none mb-0"></div>
                </div>
            </form>
        </div>

        <div id="opacCheckoutsContainer">
            <div class="opac-card p-5 text-center text-body-secondary">
                <div class="spinner-border text-primary mb-2" role="status"></div>
                <div class="small">กำลังดึงรายการหนังสือที่กำลังยืมจากระบบ Koha...</div>
            </div>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var container = document.getElementById('opacCheckoutsContainer');
    var patronBanner = document.getElementById('opacCheckoutsPatronBanner');
    var warningBox = document.getElementById('opacCheckoutsWarning');
    var refreshBtn = document.getElementById('opacRefreshCheckoutsBtn');
    var renewAllBtn = document.getElementById('opacRenewAllBtn');

    var linkCard = document.getElementById('opacCheckoutsKohaLinkCard');
    var closeLinkBtn = document.getElementById('opacCloseCheckoutsLinkBtn');
    var linkForm = document.getElementById('opacCheckoutsKohaLinkForm');
    var linkInput = document.getElementById('opacCheckoutsLinkCardInput');
    var linkErr = document.getElementById('opacCheckoutsLinkError');
    var linkSubmitBtn = document.getElementById('opacCheckoutsLinkSubmitBtn');

    if (closeLinkBtn && linkCard) {
        closeLinkBtn.addEventListener('click', function () {
            linkCard.classList.add('d-none');
        });
    }

    function fmtDate(val) {
        if (!val) return '-';
        return String(val).replace('T', ' ').slice(0, 16);
    }

    function dueBadge(item) {
        if (item.is_overdue) {
            return '<span class="badge text-bg-danger"><i class="bi bi-exclamation-triangle-fill me-1"></i>เกินกำหนดคืน</span>';
        }
        var days = typeof item.days_until_due === 'number' ? item.days_until_due : null;
        if (days !== null && days <= 2) {
            return '<span class="badge text-bg-warning text-dark"><i class="bi bi-clock-fill me-1"></i>ใกล้ครบกำหนด (' + (days <= 0 ? 'วันนี้' : 'อีก ' + days + ' วัน') + ')</span>';
        }
        return '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>กำลังยืมปกติ</span>';
    }

    if (linkForm) {
        linkForm.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            if (linkErr) {
                linkErr.classList.add('d-none');
                linkErr.textContent = '';
            }
            var card = linkInput ? linkInput.value.trim() : '';
            if (!card) return;
            if (linkSubmitBtn) linkSubmitBtn.disabled = true;
            try {
                await api.post('/api/v1/member/koha-link', { cardnumber: card }, { silent: true });
                api.toast('ผูกบัญชีสมาชิก Koha เรียบร้อยแล้ว', 'success');
                if (linkCard) linkCard.classList.add('d-none');
                loadCheckouts();
            } catch (err) {
                if (linkErr) {
                    linkErr.textContent = (err && err.message) || 'ไม่สามารถผูกบัญชี Koha ได้';
                    linkErr.classList.remove('d-none');
                }
            } finally {
                if (linkSubmitBtn) linkSubmitBtn.disabled = false;
            }
        });
    }

    async function renewItem(checkoutId, title, btnEl) {
        var proceed = true;
        if (window.Swal) {
            var res = await window.Swal.fire({
                icon: 'question',
                title: 'ยืนยันต่ออายุการยืม (Renew)?',
                text: 'ต้องการต่ออายุหนังสือ "' + title + '" ผ่านระบบ Koha หรือไม่?',
                showCancelButton: true,
                confirmButtonText: 'ยืนยันต่ออายุ',
                cancelButtonText: 'ยกเลิก'
            });
            proceed = Boolean(res.isConfirmed);
        }
        if (!proceed) return;

        var origHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>กำลังต่ออายุ...';
        }
        try {
            var r = await api.post('/api/v1/member/checkouts/' + encodeURIComponent(String(checkoutId)) + '/renew', {}, { silent: true });
            var newDue = r && r.data && r.data.renewal && r.data.renewal.due_date ? fmtDate(r.data.renewal.due_date) : '';
            var msg = 'ต่ออายุการยืมเรียบร้อยแล้ว' + (newDue ? ' (กำหนดคืนใหม่: ' + newDue + ')' : '');
            api.toast(msg, 'success');
            loadCheckouts();
        } catch (err) {
            api.toast((err && err.message) || 'ไม่สามารถต่ออายุการยืมได้', 'error');
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = origHtml;
            }
        }
    }

    async function loadCheckouts() {
        if (!container) return;
        container.innerHTML =
            '<div class="opac-card p-5 text-center text-body-secondary">' +
            '<div class="spinner-border text-primary mb-2" role="status"></div>' +
            '<div class="small">กำลังดึงรายการหนังสือที่กำลังยืมจากระบบ Koha...</div></div>';

        try {
            var res = await api.get('/api/v1/member/checkouts', null, { silent: true });
            var d = res.data || {};
            var items = Array.isArray(d.items) ? d.items : [];

            if (patronBanner) {
                if (d.patron) {
                    var fullName = ((d.patron.firstname || '') + ' ' + (d.patron.surname || '')).trim();
                    patronBanner.innerHTML =
                        '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">' +
                        '<div><i class="bi bi-person-badge text-primary me-1"></i>' +
                        'บัญชี Koha: <strong>' + api.escapeHtml(fullName || d.patron.cardnumber || '') + '</strong>' +
                        (d.patron.cardnumber ? ' (รหัสบัตร: <code>' + api.escapeHtml(d.patron.cardnumber) + '</code>)' : '') +
                        ' &middot; กำลังยืมทั้งหมด <strong>' + items.length + '</strong> เล่ม' +
                        (Number(d.overdue_count || 0) > 0 ? ' <span class="badge text-bg-danger ms-1">เกินกำหนด ' + Number(d.overdue_count) + ' เล่ม</span>' : '') +
                        '</div>' +
                        '<button type="button" id="opacToggleLinkCardBtn" class="btn btn-link btn-sm p-0 text-decoration-none">เปลี่ยนรหัสสมาชิก Koha</button>' +
                        '</div>';
                    patronBanner.classList.remove('d-none');
                    var toggleBtn = document.getElementById('opacToggleLinkCardBtn');
                    if (toggleBtn && linkCard) {
                        toggleBtn.addEventListener('click', function () {
                            linkCard.classList.remove('d-none');
                            if (closeLinkBtn) closeLinkBtn.classList.remove('d-none');
                        });
                    }
                } else {
                    patronBanner.classList.add('d-none');
                }
            }

            if (warningBox) {
                if (d.warning) {
                    warningBox.textContent = d.warning;
                    warningBox.classList.remove('d-none');
                } else {
                    warningBox.classList.add('d-none');
                }
            }

            if (linkCard) {
                if (!d.patron) {
                    linkCard.classList.remove('d-none');
                    if (closeLinkBtn) closeLinkBtn.classList.add('d-none');
                } else {
                    linkCard.classList.add('d-none');
                }
            }

            if (items.length === 0) {
                if (renewAllBtn) renewAllBtn.classList.add('d-none');
                container.innerHTML =
                    '<div class="opac-card p-5 text-center">' +
                    '<i class="bi bi-journal-check display-5 text-success d-block mb-2"></i>' +
                    '<h2 class="h6 fw-bold mb-1">ไม่มีหนังสือที่กำลังยืมอยู่ในขณะนี้</h2>' +
                    '<p class="small text-body-secondary mb-3">คุณสามารถสืบค้นและยืมหนังสือใหม่จากระบบ AI OPAC ได้ตลอดเวลา</p>' +
                    '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-primary btn-sm rounded-pill px-4">ไปหน้าสืบค้นหนังสือ</a>' +
                    '</div>';
                return;
            }

            var renewableCount = items.filter(function (it) { return it.allows_renewal !== false; }).length;
            if (renewAllBtn) {
                renewAllBtn.classList.toggle('d-none', renewableCount === 0);
            }

            var html = '<div class="opac-card overflow-hidden"><div class="table-responsive"><table class="table table-hover align-middle mb-0 small">';
            html += '<thead class="table-light"><tr>' +
                '<th>ชื่อเรื่อง / ข้อมูลตัวเล่ม</th>' +
                '<th>วันที่ยืม</th>' +
                '<th>วันกำหนดคืน</th>' +
                '<th>ต่ออายุแล้ว</th>' +
                '<th>สถานะ</th>' +
                '<th class="text-end">จัดการ</th>' +
                '</tr></thead><tbody>';

            items.forEach(function (it) {
                var cid = Number(it.checkout_id || 0);
                var titleText = String(it.title || 'ไม่ระบุชื่อเรื่อง');
                var titleHtml = it.url
                    ? '<a href="' + api.escapeHtml(api.url(it.url)) + '" class="fw-semibold text-decoration-none">' + api.escapeHtml(titleText) + '</a>'
                    : '<span class="fw-semibold">' + api.escapeHtml(titleText) + '</span>';

                var subMeta = [];
                if (it.author) subMeta.push(api.escapeHtml(it.author));
                if (it.call_number) subMeta.push('<code>' + api.escapeHtml(it.call_number) + '</code>');
                if (it.barcode) subMeta.push('บาร์โค้ด: ' + api.escapeHtml(it.barcode));
                if (it.library_name) subMeta.push(api.escapeHtml(it.library_name));

                var renewCountText = Number(it.renewals_count || 0) + (it.max_renewals !== null && it.max_renewals !== undefined ? (' / ' + Number(it.max_renewals)) : '') + ' ครั้ง';

                var actionHtml = '';
                if (it.allows_renewal === false) {
                    var reason = it.renewal_block_reason || 'ไม่สามารถต่ออายุออนไลน์ได้';
                    actionHtml = '<span class="d-inline-block" title="' + api.escapeHtml(reason) + '">' +
                        '<button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" disabled>' +
                        '<i class="bi bi-slash-circle me-1"></i>ต่ออายุไม่ได้</button></span>' +
                        '<div class="text-danger mt-1" style="font-size: 0.72rem; max-width: 180px;">' + api.escapeHtml(reason) + '</div>';
                } else {
                    actionHtml = '<button type="button" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold opac-renew-btn" data-checkout-id="' + cid + '" data-title="' + api.escapeHtml(titleText) + '">' +
                        '<i class="bi bi-arrow-repeat me-1"></i>ต่ออายุ (Renew)</button>';
                }

                html += '<tr class="' + (it.is_overdue ? 'table-danger' : '') + '">' +
                    '<td><div>' + titleHtml + '</div>' + (subMeta.length ? '<div class="text-body-secondary mt-1">' + subMeta.join(' &middot; ') + '</div>' : '') + '</td>' +
                    '<td class="text-nowrap">' + api.escapeHtml(fmtDate(it.checkout_date)) + '</td>' +
                    '<td class="text-nowrap fw-semibold ' + (it.is_overdue ? 'text-danger' : '') + '">' + api.escapeHtml(fmtDate(it.due_date)) + '</td>' +
                    '<td class="text-nowrap">' + api.escapeHtml(renewCountText) + '</td>' +
                    '<td class="text-nowrap">' + dueBadge(it) + '</td>' +
                    '<td class="text-end">' + actionHtml + '</td>' +
                    '</tr>';
            });

            html += '</tbody></table></div></div>';
            container.innerHTML = html;

            container.querySelectorAll('.opac-renew-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var cid = Number(btn.getAttribute('data-checkout-id') || 0);
                    var title = btn.getAttribute('data-title') || '';
                    if (cid > 0) renewItem(cid, title, btn);
                });
            });
        } catch (err) {
            container.innerHTML =
                '<div class="alert alert-danger small">' +
                '<i class="bi bi-exclamation-circle me-1"></i>' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถดึงรายการยืมจากระบบ Koha ได้ในขณะนี้') +
                '</div>';
        }
    }

    if (renewAllBtn) {
        renewAllBtn.addEventListener('click', async function () {
            var proceed = true;
            if (window.Swal) {
                var res = await window.Swal.fire({
                    icon: 'question',
                    title: 'ต่ออายุหนังสือทั้งหมด (Renew All)?',
                    text: 'ระบบจะส่งคำสั่งต่ออายุรายการยืมที่สามารถต่ออายุได้ทั้งหมดไปยัง Koha พร้อมกัน',
                    showCancelButton: true,
                    confirmButtonText: 'ยืนยันต่ออายุทั้งหมด',
                    cancelButtonText: 'ยกเลิก'
                });
                proceed = Boolean(res.isConfirmed);
            }
            if (!proceed) return;

            var origHtml = renewAllBtn.innerHTML;
            renewAllBtn.disabled = true;
            renewAllBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>กำลังต่ออายุทั้งหมด...';
            try {
                var r = await api.post('/api/v1/member/checkouts/renew-all', {}, { silent: true });
                var d = (r && r.data) || {};
                api.toast(d.message || 'ดำเนินการต่ออายุทั้งหมดเรียบร้อยแล้ว', Number(d.renewed_count || 0) > 0 ? 'success' : 'warning');
                loadCheckouts();
            } catch (err) {
                api.toast((err && err.message) || 'ไม่สามารถต่ออายุทั้งหมดได้', 'error');
            } finally {
                renewAllBtn.disabled = false;
                renewAllBtn.innerHTML = origHtml;
            }
        });
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', loadCheckouts);
    }
    loadCheckouts();
});
</script>
