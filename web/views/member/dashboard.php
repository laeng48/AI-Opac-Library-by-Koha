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
            <a href="<?= $e($base . '/member/bookmarks') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">หนังสือที่บันทึก</span>
                    <i class="bi bi-bookmark-heart-fill text-primary fs-5"></i>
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
            <div class="opac-card p-3 h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">แจ้งเตือนที่ยังไม่อ่าน</span>
                    <i class="bi bi-bell-fill text-warning fs-5"></i>
                </div>
                <div id="statUnreadNotifs" class="h3 fw-bold mb-0">-</div>
                <div class="small text-body-secondary mt-1">ดูได้ที่ไอคอนกระดิ่งด้านบน</div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <a href="<?= $e($base . '/member/history') ?>" class="opac-card opac-book-card p-3 d-block text-decoration-none text-body h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small text-body-secondary fw-semibold">ประวัติการสืบค้น</span>
                    <i class="bi bi-clock-history text-info fs-5"></i>
                </div>
                <div class="h5 fw-bold mb-0 mt-1">PDPA Control</div>
                <div class="small text-body-secondary mt-1">ค้นหาซ้ำหรือลบประวัติได้เอง</div>
            </a>
        </div>
    </div>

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
                if (source.includes('personalized') || source.includes('vector')) {
                    modeNote.textContent = 'คัดสรรจาก User Interest Vector + LightGBM Re-ranker ของคุณ';
                } else if (source.includes('cold') || source.includes('interest')) {
                    modeNote.textContent = 'คัดสรรจากหัวข้อที่สนใจและคณะของคุณ (Cold-Start AI)';
                } else {
                    modeNote.textContent = 'หนังสือแนะนำยอดนิยมและเกี่ยวข้องกับความสนใจของคุณ';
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

                    var col = document.createElement('div');
                    col.className = 'col-md-6 col-lg-4';
                    col.innerHTML =
                        '<article class="opac-card opac-book-card p-3 h-100 d-flex flex-column">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2 mb-2">' +
                        (pubYear ? '<span class="badge text-bg-light border text-body">' + pubYear + '</span>' : '<span></span>') +
                        (ratingCount > 0 ? '<span class="badge text-bg-warning text-dark"><i class="bi bi-star-fill me-1"></i>' + avgRating.toFixed(1) + '</span>' : '') +
                        '</div>' +
                        '<h3 class="h6 fw-bold mb-1">' +
                        '<a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none" ' +
                        'data-track-biblio-id="' + id + '" data-track-event="rec_click" data-track-rank="' + (index + 1) + '">' +
                        title + '</a></h3>' +
                        '<div class="small text-body-secondary mb-2">' + author + '</div>' +
                        (callNo ? '<div class="small mb-3"><code>' + callNo + '</code></div>' : '') +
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
