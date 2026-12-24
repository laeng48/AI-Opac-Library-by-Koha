<?php

declare(strict_types=1);

/**
 * Admin MARC 21 (.mrc) Upload Dropzone & Real-Time Job Monitor
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div id="adminPageRoot" data-admin-page="marc-import">
    <!-- Koha Auto-Sync Banner -->
    <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4 border-0 shadow-sm" role="note">
        <div class="d-flex align-items-center gap-2 small">
            <i class="bi bi-arrow-repeat fs-5 text-primary"></i>
            <div>
                <strong>ต้องการซิงก์ข้อมูลจาก Koha อัตโนมัติ?</strong>
                สามารถตั้งค่าการดึงข้อมูลบรรณานุกรมอัตโนมัติผ่าน Koha REST API หรือ OAI-PMH ได้ที่หน้า Koha Auto-Sync
            </div>
        </div>
        <a href="<?= $e($base . '/admin/koha-sync') ?>" class="btn btn-primary btn-sm rounded-pill px-3 text-nowrap">
            <i class="bi bi-sliders me-1"></i>ตั้งค่า Koha Auto-Sync
        </a>
    </div>

    <!-- AJAX Dropzone Card -->
    <div class="opac-card p-4 mb-4">
        <h2 class="h6 fw-bold mb-1"><i class="bi bi-cloud-arrow-up text-primary me-2"></i>นำเข้าไฟล์บรรณานุกรม MARC 21 (.mrc)</h2>
        <p class="small text-body-secondary mb-3">
            รองรับไฟล์ไบนารี MARC 21 (`.mrc`) ขนาดสูงสุด 100 MB ระบบจะตัดคำภาษาไทย (PyThaiNLP), สร้างเวกเตอร์ BGE-M3 ลง Qdrant และจับคู่แจ้งเตือนสมาชิกให้อัตโนมัติแบบ Background Task
        </p>

        <div id="marcDropzone" class="opac-dropzone" role="button" tabindex="0" aria-label="คลิกหรือลากไฟล์ MARC 21 มาวางที่นี่">
            <i class="bi bi-file-earmark-arrow-up display-5 text-primary d-block mb-2"></i>
            <div class="fw-semibold mb-1">ลากไฟล์ `.mrc` มาวางที่นี่ หรือคลิกเพื่อเลือกไฟล์</div>
            <div class="small text-body-secondary">ISO 2709 Binary MARC 21 &middot; UTF-8 / MARC-8 / TIS-620 (Auto-detected)</div>
            <input type="file" id="marcFileInput" class="d-none" accept=".mrc,application/marc">
        </div>

        <div id="marcUploadProgressWrap" class="mt-3 d-none">
            <div class="d-flex justify-content-between small mb-1">
                <span id="marcUploadFileLabel" class="fw-medium">กำลังอัปโหลด...</span>
                <span id="marcUploadPct">0%</span>
            </div>
            <div class="progress" style="height: 0.65rem;">
                <div id="marcUploadBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
        </div>
    </div>

    <!-- Real-Time Import Jobs Monitor -->
    <div class="opac-card p-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-list-task text-primary me-2"></i>ประวัติและสถานะการนำเข้า (Real-time Polling)</h2>
                <div id="marcPollingStatus" class="small text-body-secondary">กำลังโหลดรายการงานนำเข้า...</div>
            </div>
            <button type="button" id="btnRefreshMarcJobs" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรช
            </button>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>ชื่อไฟล์</th>
                        <th>สถานะ</th>
                        <th class="text-end">ทั้งหมด</th>
                        <th class="text-end">เพิ่มใหม่</th>
                        <th class="text-end">อัปเดต</th>
                        <th class="text-end">ผิดพลาด</th>
                        <th>ผู้อัปโหลด</th>
                        <th>เวลาสร้าง</th>
                    </tr>
                </thead>
                <tbody id="marcJobsTableBody">
                    <tr><td colspan="9" class="text-center text-body-secondary py-4">กำลังโหลดข้อมูล...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
