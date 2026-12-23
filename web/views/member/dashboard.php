<?php

declare(strict_types=1);

/**
 * Member Dashboard View ("AI แนะนำสำหรับคุณ (For You)" + Summary Cards)
 *
 * @var string $baseUrl
 * @var array<string, mixed> $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$fullName = (string) ($user['full_name'] ?? $user['username'] ?? 'สมาชิก');
$faculty = (string) ($user['faculty'] ?? '');
?>
<div class="container py-4">
    <!-- Welcome Header -->
    <div class="opac-card p-4 mb-4">
        <div class="row align-items-center gy-3">
            <div class="col-md-8">
                <div class="small text-primary fw-semibold mb-1">
                    <i class="bi bi-stars me-1"></i>พอร์ทัลสมาชิก AI Library OPAC
                </div>
                <h1 class="h3 fw-bold mb-1">สวัสดี, <?= $e($fullName) ?></h1>
                <p class="small text-body-secondary mb-0">
                    <?php if ($faculty !== ''): ?>
                        <i class="bi bi-building me-1"></i><?= $e($faculty) ?> &middot;
                    <?php endif; ?>
                    ระบบ AI เรียนรู้ความสนใจของคุณอย่างต่อเนื่องเพื่อแนะนำหนังสือที่ตรงใจที่สุด
                </p>
            </div>
            <div class="col-md-4 text-md-end">
                <a href="<?= $e($base . '/') ?>" class="btn btn-primary rounded-pill px-4">
                    <i class="bi bi-search me-1"></i>สืบค้นหนังสือ
                </a>
            </div>
        </div>
    </div>

    <!-- Quick Summary Cards -->
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-lg-3">
            <a href="<?= $e($base . '/member/checkouts') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">หนังสือที่กำลังยืม</span>
                    <i class="bi bi-journal-bookmark-fill text-primary fs-5"></i>
                </div>
                <div class="d-flex align-items-baseline gap-2">
                    <div id="statCheckoutsCount" class="h3 fw-bold mb-0">-</div>
                    <span id="statOverdueBadge" class="badge text-bg-danger d-none">เกินกำหนด 0</span>
                </div>
                <div class="small text-body-secondary mt-1">ดูวันกำหนดคืน &amp; ต่ออายุ (Renew)</div>
            </a>
        </div>
        <div class="col-sm-6 col-lg-3">
            <a href="<?= $e($base . '/member/bookmarks') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">หนังสือที่บันทึก</span>
                    <i class="bi bi-bookmark-heart-fill text-danger fs-5"></i>
                </div>
                <div id="statBookmarksCount" class="h3 fw-bold mb-0">-</div>
                <div class="small text-body-secondary mt-1">จัดการรายการโปรด</div>
            </a>
        </div>
        <div class="col-sm-6 col-lg-3">
            <a href="<?= $e($base . '/member/interests') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">หัวข้อที่สนใจ</span>
                    <i class="bi bi-tags-fill text-success fs-5"></i>
                </div>
                <div id="statInterestsCount" class="h3 fw-bold mb-0">-</div>
                <div class="small text-body-secondary mt-1">ตั้งค่าแจ้งเตือนหนังสือใหม่</div>
            </a>
        </div>
        <div class="col-sm-6 col-lg-3">
            <a href="<?= $e($base . '/member/holds') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">แจ้งเตือน / รายการจอง</span>
                    <i class="bi bi-bell-fill text-warning fs-5"></i>
                </div>
                <div id="statUnreadNotifs" class="h3 fw-bold mb-0">-</div>
                <div class="small text-body-secondary mt-1">ดูรายการจอง Koha &amp; แจ้งเตือน</div>
            </a>
        </div>
    </div>

    <!-- Currently Borrowed Books (Koha Checkouts & Quick Renew) -->
    <section class="mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-journal-bookmark-fill text-primary me-2"></i>หนังสือที่กำลังยืมอยู่ (Koha)
                </h2>
                <div id="opacDashCheckoutsNote" class="small text-body-secondary">กำลังตรวจสอบรายการยืมจากระบบ Koha...</div>
            </div>
            <div class="d-flex gap-2">
                <button type="button" id="opacDashRefreshCheckoutsBtn" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรช
                </button>
                <a href="<?= $e($base . '/member/checkouts') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    จัดการทั้งหมด <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
        <div id="opacDashCheckoutsWrap" class="opac-card p-3">
            <div class="d-flex align-items-center gap-2 text-body-secondary small py-2">
                <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                <span>กำลังโหลดรายการหนังสือที่กำลังยืม...</span>
            </div>
        </div>
    </section>

    <!-- AI For You Recommendations Section -->
    <section>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-stars text-primary me-2"></i>AI แนะนำสำหรับคุณ (For You)
                </h2>
                <div id="opacRecsModeNote" class="small text-body-secondary">กำลังวิเคราะห์ความสนใจของคุณ...</div>
            </div>
            <button type="button" id="opacRefreshRecsBtn" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชคำแนะนำ
            </button>
        </div>

        <!-- Skeleton Loading -->
        <div id="opacActiveInterestsBar" class="d-none mb-3"></div>
        <div id="opacRecsSkeleton" class="row g-3" aria-hidden="true">
            <?php for ($i = 0; $i < 6; $i++): ?>
                <div class="col-md-6 col-lg-4">
                    <div class="opac-card p-3 h-100">
                        <div class="opac-skeleton opac-skeleton-title mb-2"></div>
                        <div class="opac-skeleton opac-skeleton-line" style="width: 60%;"></div>
                        <div class="opac-skeleton opac-skeleton-line mb-0" style="width: 85%;"></div>
                    </div>
                </div>
            <?php endfor; ?>
        </div>

        <!-- Recommendations Grid -->
        <div id="opacMemberRecsGrid" class="row g-3 d-none" aria-live="polite"></div>
    </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var grid = document.getElementById('opacMemberRecsGrid');
    var skeleton = document.getElementById('opacRecsSkeleton');
    var modeNote = document.getElementById('opacRecsModeNote');
    var refreshBtn = document.getElementById('opacRefreshRecsBtn');

    async function loadSummaryStats() {
        try {
            var results = await Promise.allSettled([
                api.get('/api/v1/member/bookmarks', null, { silent: true }),
                api.get('/api/v1/member/interests', null, { silent: true }),
                api.get('/api/v1/member/notifications', null, { silent: true })
            ]);

            if (results[0].status === 'fulfilled') {
                var bmData = results[0].value.data || {};
                var bmList = Array.isArray(bmData.items) ? bmData.items : (Array.isArray(bmData) ? bmData : []);
                document.getElementById('statBookmarksCount').textContent = String(bmData.total !== undefined ? bmData.total : bmList.length);
            }
            if (results[1].status === 'fulfilled') {
                var intData = results[1].value.data || {};
                var intList = Array.isArray(intData.items) ? intData.items : (Array.isArray(intData) ? intData : []);
                document.getElementById('statInterestsCount').textContent = String(intData.total !== undefined ? intData.total : intList.length);
            }
            if (results[2].status === 'fulfilled') {
                var nData = results[2].value.data || {};
                document.getElementById('statUnreadNotifs').textContent = String(nData.unread_count !== undefined ? nData.unread_count : 0);
            }
        } catch (_) {}
    }

    var dashCheckoutsWrap = document.getElementById('opacDashCheckoutsWrap');
    var dashCheckoutsNote = document.getElementById('opacDashCheckoutsNote');
    var dashRefreshCheckoutsBtn = document.getElementById('opacDashRefreshCheckoutsBtn');

    function fmtDueDate(val) {
        return val ? String(val).replace('T', ' ').slice(0, 16) : '-';
    }

    async function quickRenewCheckout(checkoutId, title, btnEl) {
        var ok = true;
        if (window.Swal) {
            var r = await window.Swal.fire({
                icon: 'question',
                title: 'ยืนยันต่ออายุการยืม (Renew)?',
                text: 'ต้องการต่ออายุหนังสือ "' + title + '" ผ่านระบบ Koha หรือไม่?',
                showCancelButton: true,
                confirmButtonText: 'ยืนยันต่ออายุ',
                cancelButtonText: 'ยกเลิก'
            });
            ok = Boolean(r.isConfirmed);
        }
        if (!ok) return;

        var origHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>กำลังต่ออายุ...';
        }
        try {
            var res = await api.post('/api/v1/member/checkouts/' + encodeURIComponent(String(checkoutId)) + '/renew', {}, { silent: true });
            var newDue = res && res.data && res.data.renewal && res.data.renewal.due_date ? fmtDueDate(res.data.renewal.due_date) : '';
            api.toast('ต่ออายุการยืมเรียบร้อยแล้ว' + (newDue ? ' (กำหนดคืนใหม่: ' + newDue + ')' : ''), 'success');
            loadDashboardCheckouts();
        } catch (err) {
            api.toast((err && err.message) || 'ไม่สามารถต่ออายุการยืมได้', 'error');
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = origHtml;
            }
        }
    }

    async function loadDashboardCheckouts() {
        if (!dashCheckoutsWrap) return;
        try {
            var res = await api.get('/api/v1/member/checkouts', null, { silent: true });
            var d = res.data || {};
            var items = Array.isArray(d.items) ? d.items : [];
            var overdueCount = Number(d.overdue_count || 0);

            var statEl = document.getElementById('statCheckoutsCount');
            var overdueEl = document.getElementById('statOverdueBadge');
            if (statEl) statEl.textContent = String(items.length);
            if (overdueEl) {
                if (overdueCount > 0) {
                    overdueEl.textContent = 'เกินกำหนด ' + overdueCount;
                    overdueEl.classList.remove('d-none');
                } else {
                    overdueEl.classList.add('d-none');
                }
            }

            if (!d.patron) {
                if (dashCheckoutsNote) dashCheckoutsNote.textContent = 'ยังไม่ได้เชื่อมโยงบัญชีสมาชิก Koha';
                dashCheckoutsWrap.innerHTML =
                    '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small">' +
                    '<span class="text-body-secondary"><i class="bi bi-link-45deg text-primary me-1"></i>' + api.escapeHtml(d.warning || 'กรุณาผูกบัญชีสมาชิกห้องสมุด (Koha) เพื่อดูรายการที่กำลังยืมและต่ออายุ') + '</span>' +
                    '<a href="' + api.escapeHtml(api.url('/member/checkouts')) + '" class="btn btn-primary btn-sm rounded-pill px-3">ผูกบัญชี Koha</a>' +
                    '</div>';
                return;
            }

            if (dashCheckoutsNote) {
                dashCheckoutsNote.textContent = items.length > 0
                    ? ('กำลังยืมอยู่ ' + items.length + ' เล่ม' + (overdueCount > 0 ? ' (เกินกำหนดคืน ' + overdueCount + ' เล่ม)' : ''))
                    : 'ไม่มีหนังสือที่กำลังยืมอยู่ในขณะนี้';
            }

            if (items.length === 0) {
                dashCheckoutsWrap.innerHTML =
                    '<div class="small text-body-secondary py-1"><i class="bi bi-check-circle text-success me-1"></i>คุณไม่มีรายการหนังสือที่กำลังยืมอยู่ในขณะนี้</div>';
                return;
            }

            var html = '<div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small">' +
                '<thead><tr><th>ชื่อเรื่อง</th><th>กำหนดคืน</th><th>ต่ออายุแล้ว</th><th class="text-end">จัดการ</th></tr></thead><tbody>';

            items.slice(0, 8).forEach(function (it) {
                var cid = Number(it.checkout_id || 0);
                var titleText = String(it.title || 'ไม่ระบุชื่อเรื่อง');
                var titleHtml = it.url
                    ? '<a href="' + api.escapeHtml(api.url(it.url)) + '" class="fw-semibold text-decoration-none">' + api.escapeHtml(titleText) + '</a>'
                    : '<span class="fw-semibold">' + api.escapeHtml(titleText) + '</span>';
                var renewTxt = Number(it.renewals_count || 0) + (it.max_renewals !== null && it.max_renewals !== undefined ? (' / ' + Number(it.max_renewals)) : '') + ' ครั้ง';
                var dueCls = it.is_overdue ? 'text-danger fw-bold' : 'fw-semibold';
                var dueExtra = it.is_overdue ? ' <span class="badge text-bg-danger ms-1">เกินกำหนด</span>' : '';

                var btnHtml = it.allows_renewal === false
                    ? '<button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-2" disabled title="' + api.escapeHtml(it.renewal_block_reason || 'ต่ออายุไม่ได้') + '">ต่ออายุไม่ได้</button>'
                    : '<button type="button" class="btn btn-primary btn-sm rounded-pill px-3 opac-dash-renew-btn" data-checkout-id="' + cid + '" data-title="' + api.escapeHtml(titleText) + '"><i class="bi bi-arrow-repeat me-1"></i>Renew</button>';

                html += '<tr>' +
                    '<td>' + titleHtml + (it.call_number ? ' <code class="ms-1">' + api.escapeHtml(it.call_number) + '</code>' : '') + '</td>' +
                    '<td class="text-nowrap ' + dueCls + '">' + api.escapeHtml(fmtDueDate(it.due_date)) + dueExtra + '</td>' +
                    '<td class="text-nowrap">' + api.escapeHtml(renewTxt) + '</td>' +
                    '<td class="text-end text-nowrap">' + btnHtml + '</td>' +
                    '</tr>';
            });
            html += '</tbody></table></div>';
            dashCheckoutsWrap.innerHTML = html;

            dashCheckoutsWrap.querySelectorAll('.opac-dash-renew-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var cid = Number(btn.getAttribute('data-checkout-id') || 0);
                    var title = btn.getAttribute('data-title') || '';
                    if (cid > 0) quickRenewCheckout(cid, title, btn);
                });
            });
        } catch (err) {
            if (dashCheckoutsNote) dashCheckoutsNote.textContent = 'ไม่สามารถเชื่อมต่อ Koha ได้ชั่วคราว';
            dashCheckoutsWrap.innerHTML =
                '<div class="small text-body-secondary"><i class="bi bi-info-circle me-1"></i>' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถดึงรายการยืมจาก Koha ได้ในขณะนี้') + '</div>';
        }
    }

    if (dashRefreshCheckoutsBtn) {
        dashRefreshCheckoutsBtn.addEventListener('click', loadDashboardCheckouts);
    }
    loadDashboardCheckouts();

    async function loadRecommendations() {
        if (!grid || !skeleton) return;
        skeleton.classList.remove('d-none');
        grid.classList.add('d-none');
        grid.innerHTML = '';

        try {
            var res = await api.get('/api/v1/member/recommendations', { limit: 12 }, { silent: true });
            var data = res.data || {};
            var items = Array.isArray(data.items) ? data.items : (Array.isArray(data.recommendations) ? data.recommendations : []);
            var source = String(data.source || data.strategy || data.mode || '');

            if (data.summary && typeof data.summary === 'object') {
                if (data.summary.bookmarks_count !== undefined) {
                    document.getElementById('statBookmarksCount').textContent = String(data.summary.bookmarks_count);
                }
                if (data.summary.interests_count !== undefined) {
                    document.getElementById('statInterestsCount').textContent = String(data.summary.interests_count);
                }
                if (data.summary.unread_notifications_count !== undefined) {
                    document.getElementById('statUnreadNotifs').textContent = String(data.summary.unread_notifications_count);
                }
            }

            if (modeNote) {
                var newArrCount = Number(data.new_arrivals_count || 0);
                if (newArrCount > 0) {
                    modeNote.textContent = 'พบหนังสือเข้าใหม่ ' + newArrCount + ' เล่มที่ตรงกับหัวข้อที่คุณสนใจ ผสานกับคำแนะนำจาก AI';
                } else if (source.includes('interest')) {
                    modeNote.textContent = 'คัดสรรจากหัวข้อที่คุณสนใจ + User Interest Vector และ LightGBM Re-ranker';
                } else if (source.includes('personalized') || source.includes('vector')) {
                    modeNote.textContent = 'คัดสรรจาก User Interest Vector + LightGBM Re-ranker ของคุณ';
                } else if (source.includes('cold')) {
                    modeNote.textContent = 'คัดสรรจากหัวข้อที่สนใจและคณะของคุณ (Cold-Start AI)';
                } else {
                    modeNote.textContent = 'หนังสือแนะนำยอดนิยมและเกี่ยวข้องกับความสนใจของคุณ';
                }
            }

            var interestsBar = document.getElementById('opacActiveInterestsBar');
            if (interestsBar) {
                var kws = Array.isArray(data.interests) ? data.interests : [];
                if (kws.length > 0) {
                    var chips = kws.map(function (kw) {
                        return '<a href="' + api.escapeHtml(api.url('/?q=' + encodeURIComponent(kw))) + '" class="badge rounded-pill text-bg-primary-subtle text-primary border border-primary-subtle text-decoration-none px-2 py-1">' +
                            '<i class="bi bi-tag-fill me-1"></i>' + api.escapeHtml(kw) + '</a>';
                    }).join(' ');
                    interestsBar.innerHTML =
                        '<div class="d-flex flex-wrap align-items-center gap-2 small">' +
                        '<span class="text-body-secondary fw-semibold">หัวข้อที่สนใจของคุณ:</span> ' + chips +
                        ' <a href="' + api.escapeHtml(api.url('/member/interests')) + '" class="small text-decoration-none ms-1"><i class="bi bi-plus-circle me-1"></i>จัดการหัวข้อ</a>' +
                        '</div>';
                    interestsBar.classList.remove('d-none');
                } else {
                    interestsBar.classList.add('d-none');
                }
            }

            if (items.length === 0) {
                grid.innerHTML =
                    '<div class="col-12"><div class="opac-card p-5 text-center">' +
                    '<i class="bi bi-journal-bookmark display-5 text-body-secondary d-block mb-3"></i>' +
                    '<h3 class="h6 fw-bold mb-2">ยังไม่มีคำแนะนำหนังสือในขณะนี้</h3>' +
                    '<p class="small text-body-secondary mb-3">ลองเพิ่มหัวข้อที่สนใจหรือสืบค้นหนังสือเพื่อให้ AI เรียนรู้ความชอบของคุณ</p>' +
                    '<a href="' + api.escapeHtml(api.url('/member/interests')) + '" class="btn btn-primary btn-sm rounded-pill px-4">เพิ่มหัวข้อที่สนใจ</a>' +
                    '</div></div>';
            } else {
                items.forEach(function (book, index) {
                    var id = Number(book.id || book.biblio_id || 0);
                    var detailUrl = api.url('/books/' + id);
                    var title = api.escapeHtml(book.title || 'ไม่มีชื่อเรื่อง');
                    var author = api.escapeHtml(book.author || 'ไม่ระบุผู้แต่ง');
                    var pubYear = book.pub_year ? api.escapeHtml(String(book.pub_year)) : '';
                    var callNo = book.call_number ? api.escapeHtml(book.call_number) : '';
                    var avgRating = Number(book.avg_rating || 0);
                    var ratingCount = Number(book.rating_count || 0);
                    var isNewArrival = Boolean(book.is_new_arrival);
                    var reasonText = book.recommendation_reason ? String(book.recommendation_reason) : '';

                    var topBadges = '';
                    if (isNewArrival) {
                        topBadges += '<span class="badge text-bg-success"><i class="bi bi-sparkles me-1"></i>หนังสือเข้าใหม่</span> ';
                    }
                    if (pubYear) {
                        topBadges += '<span class="badge text-bg-light border text-body">' + pubYear + '</span>';
                    }

                    var reasonHtml = reasonText
                        ? '<div class="small mb-2 ' + (isNewArrival ? 'text-success fw-medium' : 'text-primary') + '">' +
                          '<i class="bi ' + (isNewArrival ? 'bi-bell-fill' : 'bi-stars') + ' me-1"></i>' +
                          api.escapeHtml(reasonText) + '</div>'
                        : '';

                    var coverSrc = book.cover_url
                        ? String(book.cover_url)
                        : (id > 0 ? api.url('/api/v1/books/' + id + '/cover?size=thumb') : '');
                    var recCoverHtml = coverSrc
                        ? '<img src="' + api.escapeHtml(coverSrc) + '" alt="' + title + '" class="rounded border flex-shrink-0" style="width: 52px; height: 74px; object-fit: cover;" loading="lazy" onerror="this.classList.add(\'d-none\');">'
                        : '';

                    var col = document.createElement('div');
                    col.className = 'col-md-6 col-lg-4';
                    col.innerHTML =
                        '<article class="opac-card opac-book-card p-3 h-100 d-flex flex-column' + (isNewArrival ? ' border-success-subtle' : '') + '">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2 mb-2">' +
                        '<div class="d-flex flex-wrap gap-1">' + topBadges + '</div>' +
                        (ratingCount > 0 ? '<span class="badge text-bg-warning text-dark"><i class="bi bi-star-fill me-1"></i>' + avgRating.toFixed(1) + '</span>' : '') +
                        '</div>' +
                        '<div class="d-flex gap-2 align-items-start mb-2">' +
                        recCoverHtml +
                        '<div class="min-w-0 flex-grow-1">' +
                        '<h3 class="h6 fw-bold mb-1">' +
                        '<a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none" ' +
                        'data-track-biblio-id="' + id + '" data-track-event="rec_click" data-track-rank="' + (index + 1) + '">' +
                        title + '</a></h3>' +
                        '<div class="small text-body-secondary mb-1">' + author + '</div>' +
                        reasonHtml +
                        (callNo ? '<div class="small"><code>' + callNo + '</code></div>' : '') +
                        '</div></div>' +
                        '<div class="mt-auto pt-2 border-top d-flex align-items-center justify-content-between gap-2">' +
                        '<a href="' + api.escapeHtml(detailUrl) + '" class="btn btn-sm btn-outline-primary rounded-pill px-3" ' +
                        'data-track-biblio-id="' + id + '" data-track-event="rec_click" data-track-rank="' + (index + 1) + '">ดูรายละเอียด</a>' +
                        '<button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-2 opac-rate-rec-btn" data-biblio-id="' + id + '" title="ให้คะแนนคำแนะนำ">' +
                        '<i class="bi bi-star"></i></button>' +
                        '</div></article>';

                    var rateBtn = col.querySelector('.opac-rate-rec-btn');
                    if (rateBtn) {
                        rateBtn.addEventListener('click', function () {
                            if (typeof window.opacOpenRatingModal === 'function') {
                                window.opacOpenRatingModal({
                                    feedback_target: 'recommendation',
                                    biblio_id: id,
                                    title: 'ให้คะแนนหนังสือแนะนำ'
                                });
                            }
                        });
                    }
                    grid.appendChild(col);
                });
            }
        } catch (err) {
            grid.innerHTML =
                '<div class="col-12"><div class="alert alert-danger small mb-0">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดคำแนะนำหนังสือได้') +
                '</div></div>';
        } finally {
            skeleton.classList.add('d-none');
            grid.classList.remove('d-none');
        }
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', loadRecommendations);
    }

    loadSummaryStats();
    loadRecommendations();
});
</script>
