<?php

declare(strict_types=1);

/**
 * Public Course Reserves View
 * Search & filter Course Reserves (GET /api/v1/course-reserves)
 * by course code, course name, instructor, department, semester.
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div class="container py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-mortarboard text-primary me-2"></i>หนังสือสำรองรายวิชา (Course Reserves)</h1>
            <p class="small text-body-secondary mb-0">
                ค้นหาตำราและหนังสืออ่านประกอบที่อาจารย์ผู้สอนสำรองไว้สำหรับแต่ละรายวิชาและภาคการศึกษา
            </p>
        </div>
        <a href="<?= $e($base . '/') ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
            <i class="bi bi-search me-1"></i>สืบค้นหนังสือทั่วไป
        </a>
    </div>

    <!-- Filter Form -->
    <form id="opacCourseReservesFilterForm" class="opac-card p-3 p-md-4 mb-4">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="crSearchQ" class="form-label small fw-semibold mb-1">คำค้น / ชื่อวิชา</label>
                <input type="search" id="crSearchQ" name="q" class="form-control form-control-sm" placeholder="ชื่อวิชา, ชื่อหนังสือ...">
            </div>
            <div class="col-md-2">
                <label for="crCourseCode" class="form-label small fw-semibold mb-1">รหัสวิชา</label>
                <input type="text" id="crCourseCode" name="course_code" class="form-control form-control-sm" placeholder="เช่น CS101">
            </div>
            <div class="col-md-2">
                <label for="crInstructor" class="form-label small fw-semibold mb-1">อาจารย์ผู้สอน</label>
                <input type="text" id="crInstructor" name="instructor" class="form-control form-control-sm" placeholder="ชื่ออาจารย์">
            </div>
            <div class="col-md-2">
                <label for="crDepartment" class="form-label small fw-semibold mb-1">ภาควิชา / คณะ</label>
                <input type="text" id="crDepartment" name="department" class="form-control form-control-sm" placeholder="เช่น วิศวกรรมศาสตร์">
            </div>
            <div class="col-md-2">
                <label for="crSemester" class="form-label small fw-semibold mb-1">ภาคการศึกษา</label>
                <input type="text" id="crSemester" name="semester" class="form-control form-control-sm" placeholder="เช่น 1/2568">
            </div>
            <div class="col-md-1 d-grid">
                <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                    <i class="bi bi-search"></i>
                </button>
            </div>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top small">
            <span id="opacCrSummary" class="text-body-secondary">กำลังโหลดรายการหนังสือสำรองรายวิชา...</span>
            <button type="button" id="opacCrResetBtn" class="btn btn-link btn-sm p-0 text-decoration-none">ล้างตัวกรอง</button>
        </div>
    </form>

    <!-- Results Container -->
    <div id="opacCourseReservesList" class="row g-3" aria-live="polite">
        <div class="col-12">
            <div class="opac-card p-4 text-center text-body-secondary small">
                <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดข้อมูล...
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var api = window.OpacApi;
    if (!api) return;

    var form = document.getElementById('opacCourseReservesFilterForm');
    var resetBtn = document.getElementById('opacCrResetBtn');
    var summaryEl = document.getElementById('opacCrSummary');
    var listEl = document.getElementById('opacCourseReservesList');

    async function loadCourseReserves() {
        if (!listEl) return;
        var params = {
            q: (document.getElementById('crSearchQ').value || '').trim(),
            course_code: (document.getElementById('crCourseCode').value || '').trim(),
            instructor: (document.getElementById('crInstructor').value || '').trim(),
            department: (document.getElementById('crDepartment').value || '').trim(),
            semester: (document.getElementById('crSemester').value || '').trim()
        };

        listEl.innerHTML =
            '<div class="col-12"><div class="opac-card p-4 text-center text-body-secondary small">' +
            '<span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังค้นหาหนังสือสำรองรายวิชา...</div></div>';

        try {
            var res = await api.get('/api/v1/course-reserves', params, { silent: true });
            var d = (res && res.data) || {};
            var items = Array.isArray(d.items) ? d.items : (Array.isArray(d) ? d : []);
            var pagination = d.pagination && typeof d.pagination === 'object' ? d.pagination : {};
            var total = Number(
                pagination.total !== undefined
                    ? pagination.total
                    : (d.total !== undefined ? d.total : items.length)
            );

            if (summaryEl) {
                summaryEl.textContent = 'พบหนังสือสำรองรายวิชาทั้งหมด ' + total.toLocaleString() + ' รายการ';
            }

            if (items.length === 0) {
                listEl.innerHTML =
                    '<div class="col-12"><div class="opac-card p-5 text-center">' +
                    '<i class="bi bi-mortarboard display-5 text-body-secondary d-block mb-3"></i>' +
                    '<h2 class="h6 fw-bold mb-2">ไม่พบรายการหนังสือสำรองรายวิชาที่ตรงกับเงื่อนไข</h2>' +
                    '<p class="small text-body-secondary mb-0">ลองปรับคำค้นหาหรือกด "ล้างตัวกรอง" เพื่อดูรายการทั้งหมด</p>' +
                    '</div></div>';
                return;
            }

            listEl.innerHTML = '';
            items.forEach(function (item) {
                var biblioId = Number(item.biblio_id || 0);
                var detailUrl = biblioId > 0 ? api.url('/books/' + biblioId) : '#';
                var inCart = biblioId > 0 && window.OpacAcademic && typeof window.OpacAcademic.hasInCart === 'function' && window.OpacAcademic.hasInCart(biblioId);
                var pubYear = item.book_pub_year || item.pub_year || '';
                var callNo = item.book_call_number || item.call_number || '';

                var col = document.createElement('div');
                col.className = 'col-md-6';
                col.innerHTML =
                    '<article class="opac-card opac-book-card p-4 h-100 d-flex flex-column">' +
                    '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">' +
                    (item.course_code ? '<span class="badge text-bg-primary">' + api.escapeHtml(item.course_code) + '</span>' : '') +
                    (item.semester ? '<span class="badge text-bg-light border text-body">ภาค ' + api.escapeHtml(item.semester) + '</span>' : '') +
                    (item.department ? '<span class="badge text-bg-secondary">' + api.escapeHtml(item.department) + '</span>' : '') +
                    '</div>' +
                    '<div class="small fw-semibold text-primary mb-1">' + api.escapeHtml(item.course_name || '') + '</div>' +
                    (item.instructor_name ? '<div class="small text-body-secondary mb-2"><i class="bi bi-person-badge me-1"></i>ผู้สอน: ' + api.escapeHtml(item.instructor_name) + '</div>' : '') +
                    '<div class="pt-2 mt-1 border-top">' +
                    '<h2 class="h6 fw-bold mb-1"><a href="' + api.escapeHtml(detailUrl) + '" class="text-body text-decoration-none">' +
                    api.escapeHtml(item.book_title || item.title || 'ไม่มีชื่อเรื่อง') +
                    '</a></h2>' +
                    '<div class="small text-body-secondary mb-2">' +
                    api.escapeHtml(item.book_author || item.author || 'ไม่ระบุผู้แต่ง') +
                    (pubYear ? ' &middot; ' + api.escapeHtml(String(pubYear)) : '') +
                    (callNo ? ' &middot; <code>' + api.escapeHtml(callNo) + '</code>' : '') +
                    '</div>' +
                    (item.note ? '<div class="small text-body-secondary mb-2"><i class="bi bi-info-circle me-1"></i>' + api.escapeHtml(item.note) + '</div>' : '') +
                    '</div>' +
                    '<div class="mt-auto pt-2 d-flex flex-wrap gap-2">' +
                    (biblioId > 0
                        ? '<a href="' + api.escapeHtml(detailUrl) + '" class="btn btn-sm btn-outline-primary rounded-pill px-3">ดูรายละเอียดหนังสือ</a>' +
                          '<button type="button" class="btn btn-sm ' + (inCart ? 'btn-success' : 'btn-outline-secondary') + ' rounded-pill px-3" data-cart-toggle-id="' + biblioId + '" data-cart-add-label="+ ตะกร้า">' +
                          '<i class="bi ' + (inCart ? 'bi-cart-check-fill' : 'bi-cart-plus') + ' me-1"></i><span data-cart-btn-label>' + (inCart ? 'อยู่ในตะกร้าแล้ว' : '+ ตะกร้า') + '</span></button>'
                        : '') +
                    '</div></article>';

                var cartBtn = col.querySelector('[data-cart-toggle-id]');
                if (cartBtn && biblioId > 0) {
                    cartBtn.addEventListener('click', function () {
                        if (window.OpacAcademic && typeof window.OpacAcademic.toggleCart === 'function') {
                            window.OpacAcademic.toggleCart({
                                id: biblioId,
                                title: item.book_title || item.title || 'ไม่มีชื่อเรื่อง',
                                author: item.book_author || item.author || '',
                                call_number: callNo,
                                pub_year: pubYear
                            });
                        }
                    });
                }

                listEl.appendChild(col);
            });
        } catch (err) {
            if (summaryEl) summaryEl.textContent = 'ไม่สามารถโหลดข้อมูลได้';
            listEl.innerHTML =
                '<div class="col-12"><div class="alert alert-danger small mb-0">' +
                api.escapeHtml((err && err.message) || 'เกิดข้อผิดพลาดในการโหลดหนังสือสำรองรายวิชา') +
                '</div></div>';
        }
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            loadCourseReserves();
        });
    }

    if (resetBtn && form) {
        resetBtn.addEventListener('click', function () {
            form.reset();
            loadCourseReserves();
        });
    }

    loadCourseReserves();
});
</script>
