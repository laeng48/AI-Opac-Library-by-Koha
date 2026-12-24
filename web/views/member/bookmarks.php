<?php

declare(strict_types=1);

/**
 * Member Bookmarks View (Saved Books + Inline Note Editing)
 *
 * @var string $baseUrl
 * @var array<string, mixed> $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div class="container py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-bookmark-heart text-primary me-2"></i>หนังสือที่บันทึกไว้</h1>
            <p class="small text-body-secondary mb-0">
                จัดการรายการหนังสือโปรด พร้อมบันทึกโน้ตส่วนตัวเพื่อใช้อ้างอิงในการเรียนและทำวิจัย
            </p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button" id="opacBookmarksExportBtn" class="btn btn-primary btn-sm rounded-pill px-3 d-none">
                <i class="bi bi-quote me-1"></i>ส่งออกบรรณานุกรมทั้งหมด
            </button>
            <a href="<?= $e($base . '/') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-search me-1"></i>ค้นหาหนังสือเพิ่มเติม
            </a>
        </div>
    </div>

    <div id="opacBookmarksGrid" class="row g-3" aria-live="polite">
        <div class="col-12">
            <div class="opac-card p-4 text-body-secondary small">กำลังโหลดรายการหนังสือที่บันทึก...</div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var grid = document.getElementById('opacBookmarksGrid');
    var exportBtn = document.getElementById('opacBookmarksExportBtn');
    var bookmarkBiblioIds = [];

    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            if (window.OpacAcademic && typeof window.OpacAcademic.openBatchCitationModal === 'function') {
                window.OpacAcademic.openBatchCitationModal(bookmarkBiblioIds, 'ส่งออกบรรณานุกรมจากหนังสือที่บันทึกไว้');
            }
        });
    }

    async function loadBookmarks() {
        if (!grid) return;
        try {
            var res = await api.get('/api/v1/member/bookmarks', null, { silent: true });
            var d = res.data || {};
            var items = Array.isArray(d.items) ? d.items : (Array.isArray(d) ? d : []);
            bookmarkBiblioIds = items
                .map(function (it) { return Number(it.biblio_id || it.id || 0); })
                .filter(function (n) { return n > 0; });
            if (exportBtn) {
                exportBtn.classList.toggle('d-none', bookmarkBiblioIds.length === 0);
            }

            if (items.length === 0) {
                grid.innerHTML =
                    '<div class="col-12"><div class="opac-card p-5 text-center">' +
                    '<i class="bi bi-bookmark display-5 text-body-secondary d-block mb-3"></i>' +
                    '<h2 class="h6 fw-bold mb-2">ยังไม่มีหนังสือที่บันทึกไว้</h2>' +
                    '<p class="small text-body-secondary mb-3">กดปุ่ม "บันทึกหนังสือ" ในหน้ารายละเอียดหนังสือเพื่อเก็บไว้อ่านภายหลัง</p>' +
                    '<a href="' + api.escapeHtml(api.url('/')) + '" class="btn btn-primary btn-sm rounded-pill px-4">ไปหน้าสืบค้น</a>' +
                    '</div></div>';
                return;
            }

            grid.innerHTML = '';
            items.forEach(function (item) {
                var biblioId = Number(item.biblio_id || item.id || 0);
                var detailUrl = api.url('/books/' + biblioId);
                var title = api.escapeHtml(item.title || 'ไม่มีชื่อเรื่อง');
                var author = api.escapeHtml(item.author || 'ไม่ระบุผู้แต่ง');
                var callNo = item.call_number ? api.escapeHtml(item.call_number) : '';
                var pubYear = item.pub_year ? api.escapeHtml(String(item.pub_year)) : '';
                var note = String(item.note || '');

                var col = document.createElement('div');
                col.className = 'col-md-6';
                col.innerHTML =
                    '<article class="opac-card p-4 h-100 d-flex flex-column">' +
                    '<div class="d-flex justify-content-between align-items-start gap-2 mb-1">' +
                    '<h2 class="h6 fw-bold mb-0"><a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none">' + title + '</a></h2>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger opac-remove-bm-btn flex-shrink-0" data-biblio-id="' + biblioId + '" title="นำออกจากรายการบันทึก">' +
                    '<i class="bi bi-trash"></i></button>' +
                    '</div>' +
                    '<div class="small text-body-secondary mb-2">' + author + (pubYear ? ' &middot; ' + pubYear : '') + (callNo ? ' &middot; <code>' + callNo + '</code>' : '') + '</div>' +
                    '<form class="opac-bm-note-form mt-auto pt-2 border-top">' +
                    '<label class="form-label small text-body-secondary mb-1">โน้ตส่วนตัว</label>' +
                    '<div class="input-group input-group-sm">' +
                    '<input type="text" class="form-control opac-bm-note-input" maxlength="500" placeholder="เพิ่มโน้ตสั้นๆ..." value="' + api.escapeHtml(note) + '">' +
                    '<button type="submit" class="btn btn-outline-primary">บันทึกโน้ต</button>' +
                    '</div></form>' +
                    '</article>';

                var noteForm = col.querySelector('.opac-bm-note-form');
                var noteInput = col.querySelector('.opac-bm-note-input');
                if (noteForm && noteInput) {
                    noteForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        var submitBtn = noteForm.querySelector('button[type="submit"]');
                        if (submitBtn) submitBtn.disabled = true;
                        try {
                            await api.post('/api/v1/member/bookmarks', {
                                biblio_id: biblioId,
                                note: noteInput.value.trim()
                            });
                            api.toast('อัปเดตโน้ตเรียบร้อยแล้ว', 'success');
                        } catch (_) {
                        } finally {
                            if (submitBtn) submitBtn.disabled = false;
                        }
                    });
                }

                var removeBtn = col.querySelector('.opac-remove-bm-btn');
                if (removeBtn) {
                    removeBtn.addEventListener('click', async function () {
                        removeBtn.disabled = true;
                        try {
                            await api.delete('/api/v1/member/bookmarks/' + biblioId);
                            api.toast('นำออกจากรายการที่บันทึกแล้ว', 'success');
                            loadBookmarks();
                        } catch (_) {
                            removeBtn.disabled = false;
                        }
                    });
                }

                grid.appendChild(col);
            });
        } catch (err) {
            grid.innerHTML =
                '<div class="col-12"><div class="alert alert-danger small mb-0">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดรายการหนังสือที่บันทึกได้') +
                '</div></div>';
        }
    }

    loadBookmarks();
});
</script>
