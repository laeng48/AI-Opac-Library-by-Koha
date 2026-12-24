<?php

declare(strict_types=1);

/**
 * Member Reading Lists View
 * Manage multiple reading lists: create, rename, toggle public/private, copy share link,
 * delete list, view/remove items, and batch export list citations.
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
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-collection text-primary me-2"></i>รายการอ่านของฉัน (Reading Lists)</h1>
            <p class="small text-body-secondary mb-0">
                จัดหมวดหมู่หนังสือสำหรับรายวิชา งานวิจัย หรือหัวข้อที่สนใจ พร้อมแชร์ลิงก์สาธารณะและส่งออกบรรณานุกรม
            </p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#opacCreateListModal">
                <i class="bi bi-plus-lg me-1"></i>สร้างรายการอ่านใหม่
            </button>
            <a href="<?= $e($base . '/') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-search me-1"></i>ค้นหาหนังสือ
            </a>
        </div>
    </div>

    <div class="row g-4">
        <!-- Left Sidebar: Member Lists -->
        <div class="col-lg-4">
            <div class="opac-card p-3">
                <div class="d-flex align-items-center justify-content-between mb-2 px-1">
                    <h2 class="h6 fw-bold mb-0">รายการทั้งหมด</h2>
                    <span id="opacListsTotalBadge" class="badge text-bg-secondary">0</span>
                </div>
                <div id="opacReadingListsSidebar" class="list-group list-group-flush" aria-live="polite">
                    <div class="p-3 text-center text-body-secondary small">
                        <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดรายการอ่าน...
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Main Panel: Active List Details & Items -->
        <div class="col-lg-8">
            <div id="opacActiveListPanel" class="opac-card p-4" aria-live="polite">
                <div class="text-center py-5 text-body-secondary">
                    <i class="bi bi-collection display-5 d-block mb-3 opacity-50"></i>
                    <div class="fw-semibold mb-1">เลือกรายการอ่านจากด้านซ้าย หรือสร้างรายการใหม่</div>
                    <div class="small">คุณสามารถเพิ่มหนังสือเข้าแต่ละรายการได้จากหน้ารายละเอียดหนังสือ</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Create Reading List Modal -->
<div class="modal fade" id="opacCreateListModal" tabindex="-1" aria-labelledby="opacCreateListModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="opacCreateListForm">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="opacCreateListModalLabel">
                        <i class="bi bi-plus-circle text-primary me-2"></i>สร้างรายการอ่านใหม่
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="opacNewListName" class="form-label small fw-semibold">ชื่อรายการอ่าน <span class="text-danger">*</span></label>
                        <input type="text" id="opacNewListName" class="form-control form-control-sm" maxlength="150" required placeholder="เช่น หนังสืออ้างอิงวิทยานิพนธ์, วิชา CS101">
                    </div>
                    <div class="mb-3">
                        <label for="opacNewListDesc" class="form-label small fw-semibold">คำอธิบาย (ไม่บังคับ)</label>
                        <textarea id="opacNewListDesc" class="form-control form-control-sm" rows="2" maxlength="500" placeholder="รายละเอียดเพิ่มเติมเกี่ยวกับรายการนี้..."></textarea>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="opacNewListPublic">
                        <label class="form-check-label small fw-medium" for="opacNewListPublic">เปิดเป็นสาธารณะ (อนุญาตให้ผู้อื่นเปิดดูผ่านลิงก์แชร์)</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                    <button type="submit" id="opacCreateListSubmitBtn" class="btn btn-primary btn-sm fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i>สร้างรายการ
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit / Rename Reading List Modal -->
<div class="modal fade" id="opacEditListModal" tabindex="-1" aria-labelledby="opacEditListModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="opacEditListForm">
                <input type="hidden" id="opacEditListId" value="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="opacEditListModalLabel">
                        <i class="bi bi-pencil-square text-primary me-2"></i>แก้ไขรายการอ่าน
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="opacEditListName" class="form-label small fw-semibold">ชื่อรายการอ่าน <span class="text-danger">*</span></label>
                        <input type="text" id="opacEditListName" class="form-control form-control-sm" maxlength="150" required>
                    </div>
                    <div class="mb-3">
                        <label for="opacEditListDesc" class="form-label small fw-semibold">คำอธิบาย</label>
                        <textarea id="opacEditListDesc" class="form-control form-control-sm" rows="2" maxlength="500"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                    <button type="submit" id="opacEditListSubmitBtn" class="btn btn-primary btn-sm fw-semibold">
                        <i class="bi bi-save me-1"></i>บันทึกการเปลี่ยนแปลง
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var sidebarEl = document.getElementById('opacReadingListsSidebar');
    var totalBadge = document.getElementById('opacListsTotalBadge');
    var panelEl = document.getElementById('opacActiveListPanel');

    var createForm = document.getElementById('opacCreateListForm');
    var createModalEl = document.getElementById('opacCreateListModal');
    var createSubmitBtn = document.getElementById('opacCreateListSubmitBtn');

    var editForm = document.getElementById('opacEditListForm');
    var editModalEl = document.getElementById('opacEditListModal');
    var editSubmitBtn = document.getElementById('opacEditListSubmitBtn');

    var allLists = [];
    var activeListId = null;

    function normalizeListsResponse(res) {
        var d = (res && res.data) || {};
        if (Array.isArray(d.items)) return d.items;
        if (Array.isArray(d.lists)) return d.lists;
        if (Array.isArray(d)) return d;
        return [];
    }

    async function loadLists(preferredId) {
        if (!sidebarEl) return;
        try {
            var res = await api.get('/api/v1/member/lists', { include_items: '1' }, { silent: true });
            allLists = normalizeListsResponse(res);
            if (totalBadge) totalBadge.textContent = String(allLists.length);

            if (allLists.length === 0) {
                activeListId = null;
                sidebarEl.innerHTML =
                    '<div class="p-3 text-center text-body-secondary small">' +
                    'ยังไม่มีรายการอ่าน กดปุ่ม "สร้างรายการอ่านใหม่" เพื่อเริ่มต้น' +
                    '</div>';
                renderEmptyPanel();
                return;
            }

            if (preferredId && allLists.some(function (l) { return Number(l.id) === Number(preferredId); })) {
                activeListId = Number(preferredId);
            } else if (!activeListId || !allLists.some(function (l) { return Number(l.id) === Number(activeListId); })) {
                activeListId = Number(allLists[0].id);
            }

            renderSidebar();
            renderActiveList();
        } catch (err) {
            sidebarEl.innerHTML =
                '<div class="p-3 text-danger small">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดรายการอ่านได้') +
                '</div>';
        }
    }

    function renderEmptyPanel() {
        if (!panelEl) return;
        panelEl.innerHTML =
            '<div class="text-center py-5 text-body-secondary">' +
            '<i class="bi bi-collection display-5 d-block mb-3 opacity-50"></i>' +
            '<h2 class="h6 fw-bold mb-2">ยังไม่มีรายการอ่าน</h2>' +
            '<p class="small mb-3">สร้างรายการอ่านเพื่อรวบรวมหนังสือตามรายวิชาหรือหัวข้อวิจัยของคุณ</p>' +
            '<button type="button" class="btn btn-primary btn-sm rounded-pill px-4" data-bs-toggle="modal" data-bs-target="#opacCreateListModal">' +
            '<i class="bi bi-plus-lg me-1"></i>สร้างรายการอ่านใหม่</button>' +
            '</div>';
    }

    function renderSidebar() {
        if (!sidebarEl) return;
        sidebarEl.innerHTML = '';
        allLists.forEach(function (lst) {
            var id = Number(lst.id);
            var isPublic = Number(lst.is_public || 0) === 1;
            var itemCount = Array.isArray(lst.items) ? lst.items.length : Number(lst.item_count || 0);
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'list-group-item list-group-item-action bg-transparent d-flex justify-content-between align-items-start gap-2 py-3 px-2 rounded-2 border-0 border-bottom ' +
                (id === activeListId ? 'active bg-primary bg-opacity-10 text-body fw-semibold' : '');
            btn.innerHTML =
                '<div class="min-w-0 text-start">' +
                '<div class="text-truncate">' + api.escapeHtml(lst.name || 'ไม่มีชื่อรายการ') + '</div>' +
                '<div class="small text-body-secondary mt-1">' +
                (isPublic
                    ? '<span class="badge text-bg-success" style="font-size:0.65rem;"><i class="bi bi-globe me-1"></i>สาธารณะ</span>'
                    : '<span class="badge text-bg-secondary" style="font-size:0.65rem;"><i class="bi bi-lock me-1"></i>ส่วนตัว</span>') +
                '</div></div>' +
                '<span class="badge text-bg-light border text-body rounded-pill">' + itemCount + '</span>';
            btn.addEventListener('click', function () {
                activeListId = id;
                renderSidebar();
                renderActiveList();
            });
            sidebarEl.appendChild(btn);
        });
    }

    function renderActiveList() {
        if (!panelEl) return;
        var list = allLists.find(function (l) { return Number(l.id) === Number(activeListId); });
        if (!list) {
            renderEmptyPanel();
            return;
        }

        var id = Number(list.id);
        var isPublic = Number(list.is_public || 0) === 1;
        var shareToken = String(list.share_token || '');
        var shareUrl = shareToken ? (window.location.origin + api.url('/lists/' + encodeURIComponent(shareToken))) : '';
        var items = Array.isArray(list.items) ? list.items : [];
        var biblioIds = items.map(function (it) { return Number(it.biblio_id || it.id || 0); }).filter(function (n) { return n > 0; });

        var headerHtml =
            '<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 pb-3 mb-3 border-bottom">' +
            '<div>' +
            '<div class="d-flex flex-wrap align-items-center gap-2 mb-1">' +
            '<h2 class="h5 fw-bold mb-0">' + api.escapeHtml(list.name || '') + '</h2>' +
            (isPublic
                ? '<span class="badge text-bg-success"><i class="bi bi-globe me-1"></i>สาธารณะ</span>'
                : '<span class="badge text-bg-secondary"><i class="bi bi-lock me-1"></i>ส่วนตัว</span>') +
            '</div>' +
            (list.description ? '<p class="small text-body-secondary mb-0">' + api.escapeHtml(list.description) + '</p>' : '') +
            '</div>' +
            '<div class="d-flex flex-wrap gap-2">' +
            (biblioIds.length > 0
                ? '<button type="button" id="opacListExportBtn" class="btn btn-primary btn-sm"><i class="bi bi-quote me-1"></i>ส่งออกบรรณานุกรม</button>'
                : '') +
            '<button type="button" id="opacListRenameBtn" class="btn btn-outline-secondary btn-sm"><i class="bi bi-pencil me-1"></i>แก้ไขชื่อ</button>' +
            '<button type="button" id="opacListDeleteBtn" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1"></i>ลบรายการ</button>' +
            '</div></div>';

        var shareBarHtml =
            '<div class="p-3 rounded-3 mb-4 d-flex flex-wrap align-items-center justify-content-between gap-2" style="background-color: var(--opac-surface-subtle); border: 1px solid var(--opac-border);">' +
            '<div class="form-check form-switch mb-0">' +
            '<input class="form-check-input" type="checkbox" role="switch" id="opacListPublicSwitch" ' + (isPublic ? 'checked' : '') + '>' +
            '<label class="form-check-label small fw-semibold" for="opacListPublicSwitch">แชร์รายการนี้เป็นสาธารณะ (Public Share Link)</label>' +
            '</div>' +
            (isPublic && shareUrl
                ? '<div class="d-flex align-items-center gap-2 flex-grow-1 justify-content-end">' +
                  '<input type="text" id="opacListShareUrlInput" class="form-control form-control-sm" style="max-width: 260px;" readonly value="' + api.escapeHtml(shareUrl) + '">' +
                  '<button type="button" id="opacListCopyShareBtn" class="btn btn-outline-primary btn-sm text-nowrap"><i class="bi bi-link-45deg me-1"></i>คัดลอกลิงก์</button>' +
                  '</div>'
                : '<span class="small text-body-secondary">เปิดสวิตช์เพื่อให้ผู้อื่นเข้าดูรายการนี้ผ่านลิงก์ได้</span>') +
            '</div>';

        var itemsHtml = '';
        if (items.length === 0) {
            itemsHtml =
                '<div class="text-center py-4 text-body-secondary small">' +
                '<i class="bi bi-journal-plus display-6 d-block mb-2 opacity-50"></i>' +
                'ยังไม่มีหนังสือในรายการนี้ ไปที่หน้ารายละเอียดหนังสือแล้วกด <strong>"เพิ่มเข้า Reading List"</strong>' +
                '</div>';
        } else {
            itemsHtml = '<div class="list-group list-group-flush">';
            items.forEach(function (it) {
                var bId = Number(it.biblio_id || it.id || 0);
                var detailUrl = api.url('/books/' + bId);
                itemsHtml +=
                    '<div class="list-group-item bg-transparent px-0 py-3 d-flex justify-content-between align-items-start gap-3">' +
                    '<div class="min-w-0 flex-grow-1">' +
                    '<a href="' + api.escapeHtml(detailUrl) + '" class="fw-semibold text-body text-decoration-none d-block">' +
                    api.escapeHtml(it.title || 'ไม่มีชื่อเรื่อง') +
                    '</a>' +
                    '<div class="small text-body-secondary mt-1">' +
                    api.escapeHtml(it.author || 'ไม่ระบุผู้แต่ง') +
                    (it.pub_year ? ' &middot; ' + api.escapeHtml(String(it.pub_year)) : '') +
                    (it.call_number ? ' &middot; <code>' + api.escapeHtml(it.call_number) + '</code>' : '') +
                    '</div>' +
                    (it.note ? '<div class="small mt-1 text-primary"><i class="bi bi-sticky me-1"></i>' + api.escapeHtml(it.note) + '</div>' : '') +
                    '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger opac-list-remove-item-btn flex-shrink-0" data-biblio-id="' + bId + '" title="นำออกจากรายการนี้">' +
                    '<i class="bi bi-x-lg"></i></button>' +
                    '</div>';
            });
            itemsHtml += '</div>';
        }

        panelEl.innerHTML = headerHtml + shareBarHtml + itemsHtml;

        // Wire Export Citations
        var exportBtn = document.getElementById('opacListExportBtn');
        if (exportBtn) {
            exportBtn.addEventListener('click', function () {
                if (window.OpacAcademic && typeof window.OpacAcademic.openBatchCitationModal === 'function') {
                    window.OpacAcademic.openBatchCitationModal(biblioIds, 'ส่งออกบรรณานุกรม: ' + (list.name || ''));
                }
            });
        }

        // Wire Rename Modal
        var renameBtn = document.getElementById('opacListRenameBtn');
        if (renameBtn && editModalEl && window.bootstrap) {
            renameBtn.addEventListener('click', function () {
                document.getElementById('opacEditListId').value = String(id);
                document.getElementById('opacEditListName').value = String(list.name || '');
                document.getElementById('opacEditListDesc').value = String(list.description || '');
                window.bootstrap.Modal.getOrCreateInstance(editModalEl).show();
            });
        }

        // Wire Toggle Public/Private
        var publicSwitch = document.getElementById('opacListPublicSwitch');
        if (publicSwitch) {
            publicSwitch.addEventListener('change', async function () {
                publicSwitch.disabled = true;
                try {
                    await api.patch('/api/v1/member/lists/' + id, {
                        is_public: publicSwitch.checked ? 1 : 0
                    });
                    api.toast(publicSwitch.checked ? 'เปิดแชร์รายการเป็นสาธารณะแล้ว' : 'เปลี่ยนเป็นรายการส่วนตัวแล้ว', 'success');
                    await loadLists(id);
                } catch (_) {
                    publicSwitch.checked = !publicSwitch.checked;
                    publicSwitch.disabled = false;
                }
            });
        }

        // Wire Copy Share Link
        var copyShareBtn = document.getElementById('opacListCopyShareBtn');
        if (copyShareBtn && shareUrl) {
            copyShareBtn.addEventListener('click', function () {
                if (window.OpacAcademic && typeof window.OpacAcademic.copyText === 'function') {
                    window.OpacAcademic.copyText(shareUrl, 'คัดลอกลิงก์แชร์รายการอ่านแล้ว');
                }
            });
        }

        // Wire Delete List
        var deleteBtn = document.getElementById('opacListDeleteBtn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', async function () {
                var confirmed = true;
                if (window.Swal && typeof window.Swal.fire === 'function') {
                    var res = await window.Swal.fire({
                        icon: 'warning',
                        title: 'ยืนยันการลบรายการอ่าน?',
                        text: 'รายการ "' + (list.name || '') + '" และหนังสือที่จัดกลุ่มไว้ในรายการนี้จะถูกลบออก',
                        showCancelButton: true,
                        confirmButtonText: 'ลบรายการ',
                        cancelButtonText: 'ยกเลิก',
                        confirmButtonColor: '#dc3545'
                    });
                    confirmed = Boolean(res && res.isConfirmed);
                } else {
                    confirmed = window.confirm('ยืนยันการลบรายการอ่าน "' + (list.name || '') + '"?');
                }
                if (!confirmed) return;

                deleteBtn.disabled = true;
                try {
                    await api.delete('/api/v1/member/lists/' + id);
                    api.toast('ลบรายการอ่านเรียบร้อยแล้ว', 'success');
                    await loadLists(null);
                } catch (_) {
                    deleteBtn.disabled = false;
                }
            });
        }

        // Wire Remove Item Buttons
        panelEl.querySelectorAll('.opac-list-remove-item-btn').forEach(function (btn) {
            btn.addEventListener('click', async function () {
                var bId = Number(btn.getAttribute('data-biblio-id') || '0');
                if (!bId) return;
                btn.disabled = true;
                try {
                    await api.delete('/api/v1/member/lists/' + id + '/items/' + bId);
                    api.toast('นำหนังสือออกจากรายการแล้ว', 'success');
                    await loadLists(id);
                } catch (_) {
                    btn.disabled = false;
                }
            });
        });
    }

    // Create List Submit
    if (createForm) {
        createForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            var nameEl = document.getElementById('opacNewListName');
            var descEl = document.getElementById('opacNewListDesc');
            var pubEl = document.getElementById('opacNewListPublic');
            var name = nameEl ? nameEl.value.trim() : '';
            if (!name) return;

            if (createSubmitBtn) createSubmitBtn.disabled = true;
            try {
                var res = await api.post('/api/v1/member/lists', {
                    name: name,
                    description: descEl ? descEl.value.trim() : '',
                    is_public: pubEl && pubEl.checked ? 1 : 0
                });
                var created = (res && res.data && (res.data.list || res.data)) || {};
                api.toast('สร้างรายการอ่านเรียบร้อยแล้ว', 'success');
                createForm.reset();
                if (createModalEl && window.bootstrap) {
                    window.bootstrap.Modal.getOrCreateInstance(createModalEl).hide();
                }
                await loadLists(created.id || null);
            } catch (_) {
            } finally {
                if (createSubmitBtn) createSubmitBtn.disabled = false;
            }
        });
    }

    // Edit List Submit
    if (editForm) {
        editForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            var id = Number(document.getElementById('opacEditListId').value || '0');
            var name = document.getElementById('opacEditListName').value.trim();
            var desc = document.getElementById('opacEditListDesc').value.trim();
            if (!id || !name) return;

            if (editSubmitBtn) editSubmitBtn.disabled = true;
            try {
                await api.patch('/api/v1/member/lists/' + id, {
                    name: name,
                    description: desc
                });
                api.toast('อัปเดตข้อมูลรายการอ่านเรียบร้อยแล้ว', 'success');
                if (editModalEl && window.bootstrap) {
                    window.bootstrap.Modal.getOrCreateInstance(editModalEl).hide();
                }
                await loadLists(id);
            } catch (_) {
            } finally {
                if (editSubmitBtn) editSubmitBtn.disabled = false;
            }
        });
    }

    loadLists(null);
});
</script>
