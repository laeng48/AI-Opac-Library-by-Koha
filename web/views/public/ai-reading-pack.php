<?php

declare(strict_types=1);

/**
 * AI Reading Pack Generator View (GET /ai-reading-pack)
 * Generates a grounded 3-tier Reading Pack from a research topic or Course Syllabus,
 * with 1-click Save as Shareable Reading List, Add All to Cart, and Batch Citations.
 *
 * @var string $baseUrl
 * @var array<string, mixed>|null $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$currentUser = is_array($user ?? null) ? $user : null;
?>
<section class="py-4 py-lg-5">
    <div class="container" style="max-width: 1040px;">
        <div class="opac-card p-4 p-md-5 mb-4" style="background: var(--opac-hero-bg); color: #f8fafc;">
            <span class="badge rounded-pill bg-light text-primary fw-semibold px-3 py-2 mb-3">
                <i class="bi bi-stars me-1"></i>AI Reading Pack Generator &middot; 100% Real Catalog
            </span>
            <h1 class="h3 fw-bold mb-2">จัดชุดหนังสือจากหัวข้อวิจัย หรือ Course Syllabus ด้วย AI</h1>
            <p class="mb-0 opacity-75">
                พิมพ์หัวข้อโครงงาน/วิทยานิพนธ์ หรือวางเนื้อหาประมวลรายวิชา (Course Syllabus) เพื่อให้ AI วิเคราะห์และคัดเลือกหนังสือที่มีอยู่จริงในห้องสมุด แบ่งระดับจาก <strong>พื้นฐาน → เชิงลึก → งานวิจัยและประยุกต์</strong> พร้อมกดบันทึกเป็น Reading List แชร์ให้นักศึกษาได้ทันที
            </p>
        </div>

        <div class="opac-card p-4 mb-4">
            <form id="opacReadingPackForm" autocomplete="off">
                <div class="mb-3">
                    <label for="opacPackTopic" class="form-label fw-semibold small">หัวข้อวิจัย / ชื่อรายวิชา / โปรเจกต์ <span class="text-danger">*</span></label>
                    <input
                        type="text"
                        id="opacPackTopic"
                        class="form-control"
                        maxlength="300"
                        placeholder="เช่น ปัญญาประดิษฐ์และการเรียนรู้ของเครื่องสำหรับธุรกิจ, การเงินส่วนบุคคล, Data Science..."
                    >
                </div>

                <div class="mb-3">
                    <label for="opacPackSyllabus" class="form-label fw-semibold small">เนื้อหา Course Syllabus หรือขอบเขตงานวิจัย (ไม่บังคับ — ยิ่งละเอียดยิ่งแม่นยำ)</label>
                    <textarea
                        id="opacPackSyllabus"
                        class="form-control"
                        rows="4"
                        maxlength="5000"
                        placeholder="วางคำอธิบายรายวิชา หัวข้อย่อยแต่ละสัปดาห์ หรือประเด็นที่ต้องการค้นคว้า..."
                    ></textarea>
                </div>

                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                    <div class="d-flex align-items-center gap-2">
                        <label for="opacPackMaxBooks" class="small text-body-secondary mb-0">จำนวนหนังสือสูงสุด:</label>
                        <select id="opacPackMaxBooks" class="form-select form-select-sm" style="width: auto;">
                            <option value="6">6 เล่ม</option>
                            <option value="9" selected>9 เล่ม (แนะนำ)</option>
                            <option value="12">12 เล่ม</option>
                        </select>
                    </div>
                    <button type="submit" id="opacPackSubmitBtn" class="btn btn-primary rounded-pill px-4 fw-semibold">
                        <i class="bi bi-magic me-1"></i>สร้างชุดหนังสือด้วย AI
                    </button>
                </div>
            </form>
        </div>

        <!-- Results Workspace -->
        <div id="opacReadingPackResult" class="d-none" data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>" aria-live="polite"></div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var form = document.getElementById('opacReadingPackForm');
    var topicInput = document.getElementById('opacPackTopic');
    var syllabusInput = document.getElementById('opacPackSyllabus');
    var maxSelect = document.getElementById('opacPackMaxBooks');
    var submitBtn = document.getElementById('opacPackSubmitBtn');
    var resultEl = document.getElementById('opacReadingPackResult');
    var isAuthenticated = resultEl && resultEl.getAttribute('data-authenticated') === '1';

    var lastPack = null;

    var LEVEL_BADGES = {
        foundation: { icon: 'bi-1-circle-fill', cls: 'text-bg-success' },
        core: { icon: 'bi-2-circle-fill', cls: 'text-bg-primary' },
        advanced: { icon: 'bi-3-circle-fill', cls: 'text-bg-dark' }
    };

    function renderPack(pack) {
        if (!resultEl) return;
        lastPack = pack;
        resultEl.classList.remove('d-none');

        var tiers = Array.isArray(pack.tiers) ? pack.tiers : [];
        var allIds = Array.isArray(pack.all_biblio_ids) ? pack.all_biblio_ids : [];
        var aiBadge = pack.ai_powered
            ? '<span class="badge text-bg-primary"><i class="bi bi-stars me-1"></i>จัดชุดโดย LLM + คลังหนังสือจริง</span>'
            : '<span class="badge text-bg-secondary"><i class="bi bi-database me-1"></i>จัดชุดจากคลังหนังสือจริง (Catalog Grounded)</span>';

        if (tiers.length === 0 || allIds.length === 0) {
            var sugUrl = api.url('/member/suggestions?title=' + encodeURIComponent(pack.topic || ''));
            resultEl.innerHTML =
                '<div class="opac-card p-5 text-center">' +
                '<i class="bi bi-journal-x display-5 text-body-secondary d-block mb-3"></i>' +
                '<h2 class="h5 fw-bold mb-2">ไม่พบหนังสือในคลังที่ตรงกับหัวข้อนี้</h2>' +
                '<p class="small text-body-secondary mb-3">' + api.escapeHtml(pack.overview || '') + '</p>' +
                '<a href="' + api.escapeHtml(sugUrl) + '" class="btn btn-primary btn-sm rounded-pill px-4">' +
                '<i class="bi bi-bag-plus me-1"></i>เสนอซื้อหนังสือหัวข้อนี้เข้าห้องสมุด</a></div>';
            return;
        }

        var html =
            '<div class="opac-card p-4 mb-4">' +
            '<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3">' +
            '<div>' +
            '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">' + aiBadge +
            '<span class="badge text-bg-light border text-body">ทั้งหมด ' + allIds.length + ' เล่ม</span></div>' +
            '<h2 class="h5 fw-bold mb-1">ชุดหนังสือแนะนำ: ' + api.escapeHtml(pack.topic || '') + '</h2>' +
            '<p class="small text-body-secondary mb-0">' + api.escapeHtml(pack.overview || '') + '</p>' +
            '</div>' +
            '<div class="d-flex flex-wrap gap-2">' +
            (isAuthenticated
                ? '<button type="button" id="opacPackSaveListBtn" class="btn btn-success btn-sm rounded-pill px-3 fw-semibold">' +
                  '<i class="bi bi-collection-fill me-1"></i>บันทึกเป็น Reading List (พร้อมแชร์)</button>'
                : '<a href="' + api.escapeHtml(api.url('/login?next=/ai-reading-pack')) + '" class="btn btn-outline-success btn-sm rounded-pill px-3">' +
                  '<i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบเพื่อบันทึกเป็น Reading List</a>') +
            '<button type="button" id="opacPackAddAllCartBtn" class="btn btn-outline-primary btn-sm rounded-pill px-3">' +
            '<i class="bi bi-cart-plus me-1"></i>เพิ่มทั้งหมดลงตะกร้า</button>' +
            '<button type="button" id="opacPackExportCiteBtn" class="btn btn-outline-secondary btn-sm rounded-pill px-3">' +
            '<i class="bi bi-quote me-1"></i>ส่งออกบรรณานุกรม</button>' +
            '</div></div>' +
            '<div id="opacPackShareBanner" class="alert alert-success small d-none mb-0"></div>' +
            '</div>';

        tiers.forEach(function (tier) {
            var meta = LEVEL_BADGES[tier.level] || LEVEL_BADGES.core;
            var books = Array.isArray(tier.books) ? tier.books : [];
            html +=
                '<div class="opac-card p-4 mb-4">' +
                '<div class="d-flex align-items-center gap-2 mb-1">' +
                '<span class="badge ' + meta.cls + '"><i class="bi ' + meta.icon + ' me-1"></i>' + api.escapeHtml(tier.title || '') + '</span>' +
                '</div>' +
                (tier.description ? '<div class="small text-body-secondary mb-3">' + api.escapeHtml(tier.description) + '</div>' : '') +
                '<div class="row g-3">';

            books.forEach(function (b) {
                var detailUrl = api.url('/books/' + Number(b.id));
                html +=
                    '<div class="col-md-6">' +
                    '<div class="p-3 rounded-3 border h-100 d-flex flex-column">' +
                    '<div class="fw-bold mb-1"><a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none">' +
                    api.escapeHtml(b.title || '') + '</a></div>' +
                    '<div class="small text-body-secondary mb-2">' +
                    api.escapeHtml(b.author || 'ไม่ระบุผู้แต่ง') +
                    (b.pub_year ? ' &middot; ' + api.escapeHtml(String(b.pub_year)) : '') +
                    (b.call_number ? ' &middot; <code>' + api.escapeHtml(b.call_number) + '</code>' : '') +
                    '</div>' +
                    (b.ai_reason ? '<div class="small text-primary mb-2"><i class="bi bi-lightbulb me-1"></i>' + api.escapeHtml(b.ai_reason) + '</div>' : '') +
                    '<div class="mt-auto pt-2 border-top d-flex gap-2">' +
                    '<a href="' + api.escapeHtml(detailUrl) + '" class="btn btn-outline-primary btn-sm rounded-pill px-3">ดูรายละเอียด</a>' +
                    '</div></div></div>';
            });

            html += '</div></div>';
        });

        resultEl.innerHTML = html;

        // Bind Save as Shareable Reading List
        var saveBtn = document.getElementById('opacPackSaveListBtn');
        if (saveBtn) {
            saveBtn.addEventListener('click', async function () {
                saveBtn.disabled = true;
                var orig = saveBtn.innerHTML;
                saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>กำลังบันทึก...';
                try {
                    var listRes = await api.post('/api/v1/member/lists', {
                        name: 'AI Reading Pack: ' + (pack.topic || 'ชุดหนังสือแนะนำ').slice(0, 140),
                        description: pack.overview || '',
                        is_public: true
                    });
                    var listData = (listRes && listRes.data && (listRes.data.list || listRes.data)) || {};
                    var listId = Number(listData.id || 0);
                    var shareToken = String(listData.share_token || '');

                    if (listId > 0) {
                        for (var i = 0; i < tiers.length; i++) {
                            var tBooks = Array.isArray(tiers[i].books) ? tiers[i].books : [];
                            for (var j = 0; j < tBooks.length; j++) {
                                var bk = tBooks[j];
                                try {
                                    await api.post('/api/v1/member/lists/' + listId + '/items', {
                                        biblio_id: Number(bk.id),
                                        note: (tiers[i].title || '') + (bk.ai_reason ? ' — ' + bk.ai_reason : '')
                                    }, { silent: true });
                                } catch (_) {}
                            }
                        }
                    }

                    api.toast('บันทึกชุดหนังสือเป็น Reading List เรียบร้อยแล้ว!', 'success');
                    var banner = document.getElementById('opacPackShareBanner');
                    if (banner && shareToken) {
                        var shareUrl = window.location.origin + api.url('/lists/' + encodeURIComponent(shareToken));
                        banner.innerHTML =
                            '<i class="bi bi-check-circle-fill me-1"></i>บันทึกสำเร็จ! ลิงก์แชร์ให้นักศึกษา: ' +
                            '<a href="' + api.escapeHtml(shareUrl) + '" target="_blank" class="fw-bold">' + api.escapeHtml(shareUrl) + '</a>';
                        banner.classList.remove('d-none');
                    }
                } catch (_) {
                    saveBtn.disabled = false;
                } finally {
                    saveBtn.innerHTML = orig;
                }
            });
        }

        // Bind Add All to Cart
        var addAllBtn = document.getElementById('opacPackAddAllCartBtn');
        if (addAllBtn && window.OpacAcademic) {
            addAllBtn.addEventListener('click', function () {
                var added = 0;
                tiers.forEach(function (t) {
                    (t.books || []).forEach(function (bk) {
                        if (!window.OpacAcademic.hasInCart(Number(bk.id))) {
                            window.OpacAcademic.addToCart({
                                id: Number(bk.id),
                                title: bk.title || '',
                                author: bk.author || '',
                                call_number: bk.call_number || '',
                                pub_year: bk.pub_year || '',
                                isbn: bk.isbn || ''
                            });
                            added++;
                        }
                    });
                });
                api.toast('เพิ่มหนังสือลงตะกร้า ' + added + ' รายการแล้ว', 'success');
            });
        }

        // Bind Batch Export Citations
        var exportBtn = document.getElementById('opacPackExportCiteBtn');
        if (exportBtn && window.OpacAcademic) {
            exportBtn.addEventListener('click', function () {
                window.OpacAcademic.openBatchCitationModal(allIds, 'บรรณานุกรม: ' + (pack.topic || 'AI Reading Pack'));
            });
        }
    }

    if (form) {
        form.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            var topic = topicInput ? topicInput.value.trim() : '';
            var syllabus = syllabusInput ? syllabusInput.value.trim() : '';
            if (!topic && !syllabus) {
                api.toast('กรุณากรอกหัวข้อวิจัย หรือวางเนื้อหา Course Syllabus', 'warning');
                return;
            }

            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>AI กำลังวิเคราะห์และคัดเลือกหนังสือ...';
            }
            if (resultEl) {
                resultEl.classList.remove('d-none');
                resultEl.innerHTML =
                    '<div class="opac-card p-5 text-center text-body-secondary">' +
                    '<div class="spinner-border text-primary mb-3" role="status"></div>' +
                    '<div class="fw-semibold">กำลังค้นหาหนังสือจริงในคลังและจัดลำดับเนื้อหาด้วย AI...</div></div>';
            }

            try {
                var res = await api.post('/api/v1/ai/reading-pack', {
                    topic: topic,
                    syllabus: syllabus,
                    max_books: maxSelect ? Number(maxSelect.value) : 9
                });
                renderPack((res && res.data) || {});
            } catch (err) {
                if (resultEl) {
                    resultEl.innerHTML = '<div class="alert alert-danger small">' + api.escapeHtml((err && err.message) || 'ไม่สามารถสร้างชุดหนังสือได้') + '</div>';
                }
            } finally {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="bi bi-magic me-1"></i>สร้างชุดหนังสือด้วย AI';
                }
            }
        });
    }
});
</script>
