<?php

declare(strict_types=1);

/**
 * Member Search History View (DataTables Server-Side + PDPA Self-Service Deletion)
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
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-clock-history text-primary me-2"></i>ประวัติการสืบค้นของฉัน</h1>
            <p class="small text-body-secondary mb-0">
                สิทธิ์ความเป็นส่วนตัวตาม PDPA: คุณสามารถค้นหาซ้ำ ลบประวัติทีละรายการ หรือลบประวัติการค้นหาทั้งหมดได้ด้วยตนเอง
            </p>
        </div>
        <button type="button" id="opacClearAllHistoryBtn" class="btn btn-outline-danger btn-sm rounded-pill px-3">
            <i class="bi bi-trash3 me-1"></i>ลบประวัติทั้งหมด (PDPA)
        </button>
    </div>

    <div class="opac-card p-3 p-md-4">
        <div class="table-responsive">
            <table id="opacHistoryTable" class="table table-hover align-middle w-100 small">
                <thead>
                    <tr>
                        <th>วันเวลา</th>
                        <th>คำค้นหา</th>
                        <th>โหมดการค้นหา</th>
                        <th class="text-end">ผลลัพธ์</th>
                        <th class="text-end">จัดการ</th>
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
    if (!api || !window.jQuery || !window.jQuery.fn.DataTable) return;

    var $ = window.jQuery;
    var clearAllBtn = document.getElementById('opacClearAllHistoryBtn');

    var table = $('#opacHistoryTable').DataTable({
        processing: true,
        serverSide: true,
        ordering: false,
        pageLength: 10,
        language: {
            search: 'ค้นหาในประวัติ:',
            lengthMenu: 'แสดง _MENU_ รายการ',
            info: 'แสดง _START_ ถึง _END_ จากทั้งหมด _TOTAL_ รายการ',
            infoEmpty: 'ยังไม่มีประวัติการสืบค้น',
            zeroRecords: 'ไม่พบประวัติที่ตรงกับคำค้นหา',
            paginate: { previous: 'ก่อนหน้า', next: 'ถัดไป' }
        },
        ajax: function (dtParams, callback) {
            var searchVal = dtParams.search && dtParams.search.value ? dtParams.search.value : '';
            api.get(
                '/api/v1/member/history',
                {
                    draw: dtParams.draw,
                    start: dtParams.start,
                    length: dtParams.length,
                    'search[value]': searchVal
                },
                { silent: true }
            ).then(function (res) {
                var d = res.data || {};
                var rows = Array.isArray(d.data) ? d.data : (Array.isArray(d.items) ? d.items : []);
                var total = Number(d.recordsTotal !== undefined ? d.recordsTotal : (d.total !== undefined ? d.total : rows.length));
                var filtered = Number(d.recordsFiltered !== undefined ? d.recordsFiltered : total);
                callback({
                    draw: Number(d.draw || dtParams.draw || 1),
                    recordsTotal: total,
                    recordsFiltered: filtered,
                    data: rows
                });
            }).catch(function () {
                callback({ draw: dtParams.draw || 1, recordsTotal: 0, recordsFiltered: 0, data: [] });
            });
        },
        columns: [
            {
                data: 'created_at',
                render: function (val) {
                    return '<span class="text-nowrap">' + api.escapeHtml(val || '-') + '</span>';
                }
            },
            {
                data: 'query_text',
                render: function (val) {
                    return '<span class="fw-medium">' + api.escapeHtml(val || '') + '</span>';
                }
            },
            {
                data: 'search_mode',
                render: function (val) {
                    var mode = String(val || 'hybrid');
                    var badge = mode === 'hybrid'
                        ? 'text-bg-success'
                        : (mode === 'rag_chat' ? 'text-bg-primary' : 'text-bg-warning text-dark');
                    return '<span class="badge ' + badge + '">' + api.escapeHtml(mode) + '</span>';
                }
            },
            {
                data: 'result_count',
                className: 'text-end',
                render: function (val) {
                    return api.escapeHtml(String(val !== undefined && val !== null ? val : 0));
                }
            },
            {
                data: null,
                className: 'text-end text-nowrap',
                render: function (row) {
                    var id = Number(row.id || 0);
                    var q = String(row.query_text || '');
                    var repeatUrl = api.url('/?q=' + encodeURIComponent(q));
                    return (
                        '<a href="' + api.escapeHtml(repeatUrl) + '" class="btn btn-sm btn-outline-primary me-1" title="ค้นหาซ้ำ">' +
                        '<i class="bi bi-search"></i> ค้นหาซ้ำ</a>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger opac-del-history-btn" data-id="' + id + '" title="ลบรายการนี้">' +
                        '<i class="bi bi-trash"></i></button>'
                    );
                }
            }
        ]
    });

    $('#opacHistoryTable').on('click', '.opac-del-history-btn', async function () {
        var id = Number($(this).data('id') || 0);
        if (!id) return;
        try {
            await api.delete('/api/v1/member/history/' + id);
            api.toast('ลบรายการประวัติแล้ว', 'success');
            table.ajax.reload(null, false);
        } catch (_) {}
    });

    if (clearAllBtn) {
        clearAllBtn.addEventListener('click', async function () {
            var confirmed = true;
            if (window.Swal && typeof window.Swal.fire === 'function') {
                var result = await window.Swal.fire({
                    icon: 'warning',
                    title: 'ยืนยันการลบประวัติทั้งหมด?',
                    text: 'ประวัติการสืบค้นทั้งหมดของคุณจะถูกลบออกจากบัญชีอย่างถาวร (PDPA)',
                    showCancelButton: true,
                    confirmButtonColor: '#dc2626',
                    confirmButtonText: 'ลบประวัติทั้งหมด',
                    cancelButtonText: 'ยกเลิก'
                });
                confirmed = !!result.isConfirmed;
            }
            if (!confirmed) return;

            clearAllBtn.disabled = true;
            try {
                await api.delete('/api/v1/member/history');
                api.toast('ลบประวัติการสืบค้นทั้งหมดเรียบร้อยแล้ว', 'success');
                table.ajax.reload();
            } catch (_) {
            } finally {
                clearAllBtn.disabled = false;
            }
        });
    }
});
</script>
