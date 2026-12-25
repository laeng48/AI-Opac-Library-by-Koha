<?php

declare(strict_types=1);

/**
 * Admin System & AI Models Management View (/admin/system)
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */
?>
<div id="adminPageRoot" data-admin-page="system">
    <!-- Top Header & Refresh -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 fw-bold mb-1">
                    <i class="bi bi-hdd-rack text-primary me-2"></i>System &amp; AI Models Control Panel
                </h2>
                <p class="small text-body-secondary mb-0">
                    ตรวจสอบเวอร์ชัน Ollama, อัปเดต/สลับโมเดล AI แบบทำงานเบื้องหลัง และควบคุมการรีสตาร์ตบริการเซิร์ฟเวอร์ (Whitelist <code>systemd</code>)
                </p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" id="btnCheckSystemUpdates" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-cloud-check me-1"></i>เช็คอัปเดตล่าสุด
                </button>
                <button type="button" id="btnRefreshSystem" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชสถานะ
                </button>
            </div>
        </div>
    </div>

    <!-- Degraded AI Service Warning Banner -->
    <div id="systemDegradedAlert" class="alert alert-warning d-none mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <span id="systemDegradedText">ไม่สามารถเชื่อมต่อ Python AI Service ได้ในขณะนี้</span>
    </div>

    <!-- Summary KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="small text-body-secondary mb-1">Ollama Engine Version</div>
                <div class="d-flex align-items-center justify-content-between gap-2">
                    <div class="fs-5 fw-bold font-monospace" id="sysOllamaVersion">-</div>
                    <span id="sysOllamaUpdateBadge" class="badge text-bg-secondary">กำลังตรวจ...</span>
                </div>
                <div class="small text-body-secondary mt-1" id="sysOllamaLatestInfo">รุ่นล่าสุดบน GitHub: -</div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="small text-body-secondary mb-1">Active RAG LLM Model</div>
                <div class="fs-6 fw-bold font-monospace text-primary text-truncate" id="sysActiveModel">-</div>
                <div class="small text-body-secondary mt-1" id="sysOllamaEndpoint">-</div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="small text-body-secondary mb-1">Embedding &amp; Vector DB</div>
                <div class="fs-6 fw-bold font-monospace text-truncate" id="sysEmbeddingModel">-</div>
                <div class="small text-body-secondary mt-1">Backend: <span id="sysVectorBackend" class="fw-semibold">-</span></div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="small text-body-secondary mb-1">Server Platform</div>
                <div class="fs-6 fw-bold" id="sysPlatformOs">-</div>
                <div class="small text-body-secondary mt-1" id="sysSystemdMode">-</div>
            </div>
        </div>
    </div>

    <!-- Section 0: WordPress-Style System Update & Database Migration Manager -->
    <div class="opac-card p-4 mb-4" id="systemUpdateManagerCard">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <div>
                <h3 class="h6 fw-bold mb-1">
                    <i class="bi bi-cloud-arrow-down-fill text-primary me-2"></i>จัดการอัปเดตเวอร์ชันระบบ &amp; Database Migration (GitHub Releases)
                </h3>
                <p class="small text-body-secondary mb-0">
                    ตรวจสอบเวอร์ชันล่าสุดจาก GitHub, สำรองข้อมูลอัตโนมัติ, เปิด Maintenance Mode, อัปเดตโค้ด และรัน SQL Migration อัตโนมัติแบบ 1-Click
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" id="btnCheckGithubUpdate" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-github me-1"></i>เช็คอัปเดตจาก GitHub
                </button>
                <button type="button" id="btnRunDbMigrations" class="btn btn-outline-success btn-sm rounded-pill px-3 d-none">
                    <i class="bi bi-database-up me-1"></i>รัน DB Migration (<span id="sysPendingMigBtnCount">0</span>)
                </button>
                <button type="button" id="btnApplySystemUpdate" class="btn btn-primary btn-sm rounded-pill px-3 d-none">
                    <span id="sysUpdateApplySpinner" class="spinner-border spinner-border-sm me-1 d-none" role="status" aria-hidden="true"></span>
                    <i class="bi bi-rocket-takeoff me-1"></i>อัปเดตระบบตอนนี้
                </button>
                <button type="button" id="btnRollbackSystemUpdate" class="btn btn-outline-danger btn-sm rounded-pill px-3 d-none">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Rollback
                </button>
            </div>
        </div>

        <!-- Version & Migration Status Row -->
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="p-3 rounded-3 border bg-body-tertiary h-100">
                    <div class="small text-body-secondary mb-1">เวอร์ชันปัจจุบัน (Installed)</div>
                    <div class="d-flex align-items-center gap-2">
                        <span id="sysAppCurrentVer" class="fs-5 fw-bold font-monospace">-</span>
                        <span id="sysAppUpdateStatusBadge" class="badge text-bg-secondary">กำลังตรวจ...</span>
                    </div>
                    <div id="sysAppRepoMeta" class="small text-body-secondary mt-1 font-monospace">-</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded-3 border bg-body-tertiary h-100">
                    <div class="small text-body-secondary mb-1">เวอร์ชันล่าสุดบน GitHub</div>
                    <div class="d-flex align-items-center gap-2">
                        <span id="sysAppLatestVer" class="fs-5 fw-bold font-monospace">-</span>
                        <a id="sysAppReleaseLink" href="#" target="_blank" rel="noopener" class="small text-decoration-none d-none">
                            ดูบน GitHub <i class="bi bi-box-arrow-up-right"></i>
                        </a>
                    </div>
                    <div id="sysAppCheckedAt" class="small text-body-secondary mt-1">ตรวจล่าสุด: -</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded-3 border bg-body-tertiary h-100">
                    <div class="small text-body-secondary mb-1">สถานะ Database Migration</div>
                    <div class="d-flex align-items-center gap-2">
                        <span id="sysMigrationBadge" class="badge text-bg-secondary">กำลังตรวจ...</span>
                    </div>
                    <div id="sysMigrationSummary" class="small text-body-secondary mt-1">-</div>
                </div>
            </div>
        </div>

        <!-- Release Notes / Changelog Box -->
        <div id="sysReleaseNotesWrap" class="p-3 rounded-3 border mb-3 d-none">
            <div class="small fw-bold mb-1">
                <i class="bi bi-card-checklist text-primary me-1"></i>รายละเอียดการปรับปรุง (Release Notes): <span id="sysReleaseName" class="font-monospace"></span>
            </div>
            <pre id="sysReleaseNotesBody" class="small mb-0 text-body-secondary" style="white-space: pre-wrap; font-family: inherit;"></pre>
        </div>

        <!-- Pre-flight & CLI Fallback Info -->
        <div id="sysPreflightRow" class="d-flex flex-wrap align-items-center gap-2 small mb-3"></div>
        <div id="sysCliFallbackBox" class="alert alert-info py-2 px-3 small mb-3 d-none">
            <i class="bi bi-terminal me-1"></i>
            หากเว็บเซิร์ฟเวอร์ไม่มีสิทธิ์เขียนไฟล์ สามารถอัปเดตผ่าน CLI ได้ด้วยคำสั่ง:
            <code id="sysCliCommandText" class="ms-1">php web/scripts/opac_update_cli.php --apply</code>
        </div>

        <!-- Live Execution Log Output -->
        <div id="sysUpdateLogBox" class="p-3 rounded-3 border bg-dark text-light font-monospace small mb-3 d-none" style="max-height: 220px; overflow-y: auto; white-space: pre-wrap;"></div>

        <!-- Recent Update History -->
        <div id="sysUpdateHistoryWrap" class="d-none">
            <div class="small fw-bold mb-2">ประวัติการอัปเดตระบบล่าสุด</div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>เวอร์ชัน</th>
                            <th>วิธี</th>
                            <th>สถานะ</th>
                            <th>Migrations</th>
                            <th>เวลา</th>
                        </tr>
                    </thead>
                    <tbody id="sysUpdateHistoryBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Section 1: Ollama Models Manager -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <div>
                <h3 class="h6 fw-bold mb-1"><i class="bi bi-stars text-primary me-2"></i>จัดการและอัปเดตโมเดล Ollama</h3>
                <p class="small text-body-secondary mb-0">
                    สั่ง <code>ollama pull</code> เพื่ออัปเดตหรือดาวน์โหลดโมเดลใหม่แบบทำงานเบื้องหลัง พร้อมสลับโมเดลหลักได้ทันที
                </p>
            </div>
            <form id="formPullOllamaModel" class="d-flex gap-2" style="min-width: 280px; max-width: 440px; flex: 1 1 320px;">
                <input
                    type="text"
                    id="inputOllamaModelName"
                    class="form-control form-control-sm font-monospace"
                    placeholder="เช่น qwen2.5:14b-instruct หรือ qwen2.5:7b-instruct"
                    maxlength="128"
                    required
                >
                <button type="submit" id="btnPullOllamaModel" class="btn btn-primary btn-sm text-nowrap px-3">
                    <i class="bi bi-cloud-download me-1"></i>ดึง/อัปเดต
                </button>
            </form>
        </div>

        <!-- Background Pull Progress Box -->
        <div id="ollamaPullProgressBox" class="border rounded-3 p-3 mb-3 bg-body-tertiary d-none">
            <div class="d-flex justify-content-between align-items-center mb-1 small">
                <span class="fw-semibold">
                    <i id="pullJobIcon" class="bi bi-arrow-down-circle-fill text-primary me-1"></i>
                    <span id="pullJobTitleLabel">กำลังดึงโมเดล:</span> <code id="pullJobModel">-</code>
                </span>
                <div class="d-flex align-items-center gap-2">
                    <span id="pullJobPercentText" class="fw-bold font-monospace">0%</span>
                    <button type="button" id="btnClosePullProgress" class="btn-close" style="font-size: 0.65rem;" aria-label="ปิดแถบสถานะ"></button>
                </div>
            </div>
            <div class="progress mb-2" style="height: 10px;">
                <div id="pullJobProgressBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 0%;"></div>
            </div>
            <div class="d-flex justify-content-between small text-body-secondary">
                <span id="pullJobMessage">กำลังเชื่อมต่อ Ollama...</span>
                <span id="pullJobBytes" class="font-monospace"></span>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>ชื่อโมเดล</th>
                        <th>พารามิเตอร์ / Quant</th>
                        <th class="text-end">ขนาดไฟล์</th>
                        <th>Digest</th>
                        <th>อัปเดตล่าสุด</th>
                        <th class="text-end">จัดการ</th>
                    </tr>
                </thead>
                <tbody id="ollamaModelsTableBody">
                    <tr><td colspan="6" class="text-center text-body-secondary py-4">กำลังโหลดรายการโมเดลจาก Ollama...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Section 2: Backend Services Control -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h3 class="h6 fw-bold mb-1"><i class="bi bi-server text-primary me-2"></i>สถานะและควบคุมบริการหลังบ้าน (Systemd Services)</h3>
                <p class="small text-body-secondary mb-0">
                    อนุญาตเฉพาะบริการใน Whitelist ผ่าน <code>/etc/sudoers.d/opac-service-control</code> โดยคำสั่งจะรันเบื้องหลังเพื่อไม่ให้หน้าเว็บหลุดกลางทาง
                </p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>บริการ</th>
                        <th>Systemd Unit</th>
                        <th>สถานะ</th>
                        <th>เริ่มทำงานเมื่อ</th>
                        <th class="text-end">ควบคุม</th>
                    </tr>
                </thead>
                <tbody id="systemServicesTableBody">
                    <tr><td colspan="5" class="text-center text-body-secondary py-4">กำลังตรวจสอบสถานะบริการ...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Section 3: Recent System Audit Log -->
    <div class="opac-card p-4">
        <h3 class="h6 fw-bold mb-3"><i class="bi bi-journal-text text-primary me-2"></i>ประวัติคำสั่งระบบล่าสุด (System Audit Log)</h3>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>เวลา (UTC)</th>
                        <th>ผู้สั่งงาน</th>
                        <th>คำสั่ง</th>
                        <th>เป้าหมาย</th>
                        <th>สถานะ</th>
                        <th>รายละเอียด</th>
                    </tr>
                </thead>
                <tbody id="systemAuditTableBody">
                    <tr><td colspan="6" class="text-center text-body-secondary py-3">ยังไม่มีประวัติคำสั่งระบบ</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
