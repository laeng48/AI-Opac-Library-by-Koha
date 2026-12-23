<?php

declare(strict_types=1);

/**
 * Admin Zero-Result Queries Report & CSV Export View
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div id="adminPageRoot" data-admin-page="zero-results">
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 fw-bold mb-1"><i class="bi bi-search-heart text-primary me-2"></i>รายงานคำค้นหาที่ไม่พบในห้องสมุด (Zero-Result Queries)</h2>
                <p class="small text-body-secondary mb-0">
                    สรุปคำค้นหาที่ผู้ใช้ต้องการแต่ยังไม่มีรายการหนังสือในฐานข้อมูล เรียงตามความถี่ เพื่อใช้ประกอบการพิจารณาจัดซื้อทรัพยากรสารสนเทศ
                </p>
            </div>
            <a href="<?= $e($base . '/api/v1/admin/analytics/zero-results?export=csv') ?>" class="btn btn-success rounded-pill px-4 fw-semibold">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV สำหรับฝ่ายจัดซื้อ
            </a>
        </div>
    </div>

    <div class="opac-card p-4">
        <div class="table-responsive">
            <table id="adminZeroResultsTable" class="table table-hover align-middle small w-100">
                <thead>
                    <tr>
                        <th>คำค้นหา (Query)</th>
                        <th class="text-end">จำนวนครั้งที่ค้นหาไม่พบ</th>
                        <th>ค้นหาล่าสุด</th>
                        <th class="text-end">ตรวจสอบใน OPAC</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>
