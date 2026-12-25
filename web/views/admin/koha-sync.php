<?php

declare(strict_types=1);

/**
 * Admin Koha Auto-Sync Control Panel (/admin/koha-sync)
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div id="adminPageRoot" data-admin-page="koha-sync">
    <!-- Top Header -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 fw-bold mb-1">
                    <i class="bi bi-arrow-repeat text-primary me-2"></i>Koha Auto-Sync (REST API &amp; OAI-PMH)
                </h2>
                <p class="small text-body-secondary mb-0">
                    ซิงก์ข้อมูลบรรณานุกรมจาก Koha ILS เข้าสู่ AI OPAC อัตโนมัติแบบ Incremental ทั้งผ่าน Koha REST API และ OAI-PMH พร้อมระบบซ่อนรายการที่ถูกลบ/จำหน่ายออก
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= $e($base . '/admin/marc-import') ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-cloud-arrow-up me-1"></i>นำเข้าไฟล์ .mrc
                </a>
                <button type="button" id="btnRefreshKohaSync" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชสถานะ
                </button>
            </div>
        </div>
    </div>

    <!-- Top Status KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">สถานะการเชื่อมต่อ Koha</span>
                    <i class="bi bi-plug-fill text-primary fs-5"></i>
                </div>
                <div id="kpiKohaConfigured" class="fs-6 fw-bold mb-1">
                    <span class="badge text-bg-secondary">กำลังตรวจสอบ...</span>
                </div>
                <div id="kpiAutoSyncState" class="small text-body-secondary">Auto-Sync: -</div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">โหมดซิงก์ปัจจุบัน</span>
                    <i class="bi bi-diagram-3-fill text-info fs-5"></i>
                </div>
                <div id="kpiKohaSyncMode" class="fs-5 fw-bold mb-1">-</div>
                <div id="kpiKohaSyncInterval" class="small text-body-secondary">รอบเวลาซิงก์: -</div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">ซิงก์สำเร็จล่าสุด</span>
                    <i class="bi bi-clock-history text-success fs-5"></i>
                </div>
                <div id="kpiLastSyncAt" class="fs-6 fw-bold mb-1">-</div>
                <div id="kpiLatestRunStatus" class="small text-body-secondary">สถานะรอบล่าสุด: -</div>
            </div>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">สรุปผลรอบล่าสุด</span>
                    <i class="bi bi-bar-chart-line-fill text-warning fs-5"></i>
                </div>
                <div id="kpiLatestSummary" class="fs-6 fw-bold mb-1">-</div>
                <div id="kpiLatestSubSummary" class="small text-body-secondary">เพิ่มใหม่ / อัปเดต / ซ่อนออก</div>
            </div>
        </div>
    </div>

    <!-- Settings & Manual Trigger Row -->
    <div class="row g-4 mb-4">
        <!-- Settings Card -->
        <div class="col-lg-7">
            <div class="opac-card p-4 h-100">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <div>
                        <h3 class="h6 fw-bold mb-1">
                            <i class="bi bi-sliders text-primary me-2"></i>ตั้งค่าการซิงก์อัตโนมัติ (Auto-Sync Settings)
                        </h3>
                        <p class="small text-body-secondary mb-0">กำหนดแหล่งข้อมูล โหมดการดึงข้อมูล และรอบเวลาซิงก์อัตโนมัติ</p>
                    </div>
                </div>

                <form id="kohaSyncSettingsForm" novalidate>
                    <div class="mb-3 p-3 rounded-3 border bg-body-tertiary">
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="kohaSyncEnabled">
                            <label class="form-check-label fw-semibold" for="kohaSyncEnabled">
                                เปิดใช้งานการซิงก์ข้อมูลจาก Koha อัตโนมัติ (Auto-Sync)
                            </label>
                            <div class="form-text mt-1">เมื่อเปิดใช้งาน สคริปต์ Cron จะดึงข้อมูลที่เพิ่มหรือแก้ไขใหม่ตามรอบเวลาที่กำหนด</div>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="kohaSyncMode" class="form-label small fw-semibold">โหมดการซิงก์ (Sync Mode)</label>
                            <select id="kohaSyncMode" class="form-select form-select-sm">
                                <option value="koha_rest">Koha REST API</option>
                                <option value="oai_pmh">OAI-PMH (MARCXML / OAI-DC)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="kohaSyncIntervalHours" class="form-label small fw-semibold">รอบเวลาซิงก์อัตโนมัติ</label>
                            <select id="kohaSyncIntervalHours" class="form-select form-select-sm">
                                <option value="1">ทุก 1 ชั่วโมง</option>
                                <option value="6">ทุก 6 ชั่วโมง</option>
                                <option value="12">ทุก 12 ชั่วโมง</option>
                                <option value="24">ทุก 24 ชั่วโมง (วันละครั้ง)</option>
                            </select>
                        </div>
                    </div>

                    <!-- OAI-PMH Specific Fields -->
                    <div id="kohaOaiFieldsGroup" class="p-3 rounded-3 border mb-3 d-none">
                        <div class="small fw-semibold text-primary mb-2">
                            <i class="bi bi-globe2 me-1"></i>การตั้งค่า OAI-PMH Endpoint
                        </div>
                        <div class="mb-3">
                            <label for="kohaOaiPmhUrl" class="form-label small fw-semibold">OAI-PMH Endpoint URL</label>
                            <input
                                type="url"
                                id="kohaOaiPmhUrl"
                                class="form-control form-control-sm font-monospace"
                                placeholder="https://koha.library.ac.th/cgi-bin/koha/oai.pl"
                                maxlength="500"
                            >
                            <div class="form-text">ระบุ URL ของ Koha OAI-PMH Repository (รองรับเฉพาะ HTTP/HTTPS)</div>
                        </div>
                        <div>
                            <label for="kohaOaiMetadataPrefix" class="form-label small fw-semibold">Metadata Prefix</label>
                            <input
                                type="text"
                                id="kohaOaiMetadataPrefix"
                                class="form-control form-control-sm font-monospace"
                                placeholder="marcxml"
                                value="marcxml"
                                maxlength="64"
                            >
                            <div class="form-text">ค่ามาตรฐานของ Koha คือ <code>marcxml</code> (แนะนำ) หรือ <code>oai_dc</code></div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="kohaAutoSuppressDeleted">
                            <label class="form-check-label small fw-semibold" for="kohaAutoSuppressDeleted">
                                ซ่อนหนังสือที่ถูกลบหรือระงับใน Koha อัตโนมัติ (<code>auto_suppress_deleted</code>)
                            </label>
                            <div class="form-text">ซ่อนรายการที่ถูกจำหน่ายออก (Deleted/Suppressed) จากหน้าสืบค้น OPAC โดยไม่ลบประวัติการยืมหรือการอ้างอิง</div>
                        </div>
                    </div>

                    <div id="kohaSettingsFeedback" class="alert py-2 px-3 small mb-3 d-none" role="status" aria-live="polite"></div>

                    <div class="d-flex align-items-center justify-content-end gap-2">
                        <button type="submit" id="btnSaveKohaSettings" class="btn btn-primary btn-sm rounded-pill px-4">
                            <span id="kohaSaveSpinner" class="spinner-border spinner-border-sm me-1 d-none" role="status" aria-hidden="true"></span>
                            <i class="bi bi-check2-circle me-1"></i>บันทึกการตั้งค่า
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Manual Sync Trigger Card -->
        <div class="col-lg-5">
            <div class="opac-card p-4 h-100 d-flex flex-column">
                <div class="mb-3">
                    <h3 class="h6 fw-bold mb-1">
                        <i class="bi bi-play-circle-fill text-success me-2"></i>สั่งซิงก์ข้อมูลด้วยตนเอง (Manual Sync)
                    </h3>
                    <p class="small text-body-secondary mb-0">
                        รันการซิงก์ทันทีหรือทดสอบแบบ Dry Run โดยไม่แก้ไขข้อมูลในฐานข้อมูล
                    </p>
                </div>

                <form id="kohaManualSyncForm" class="flex-grow-1 d-flex flex-column" novalidate>
                    <div class="mb-3">
                        <label for="kohaRunMode" class="form-label small fw-semibold">โหมดการซิงก์</label>
                        <select id="kohaRunMode" class="form-select form-select-sm">
                            <option value="koha_rest">Koha REST API</option>
                            <option value="oai_pmh">OAI-PMH</option>
                        </select>
                        <div id="kohaManualOaiNotice" class="alert py-2 px-2 mt-2 mb-0 small d-none"></div>
                    </div>

                    <div class="mb-3">
                        <label for="kohaRunSince" class="form-label small fw-semibold">
                            ซิงก์ข้อมูลตั้งแต่เวลา (<code>since</code>, ไม่บังคับ)
                        </label>
                        <input type="datetime-local" id="kohaRunSince" class="form-control form-control-sm">
                        <div class="form-text">หากเว้นว่าง ระบบจะเริ่มซิงก์ต่อจากเวลาซิงก์สำเร็จล่าสุดโดยอัตโนมัติ</div>
                    </div>

                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="kohaRunDryRun">
                            <label class="form-check-label small fw-semibold" for="kohaRunDryRun">
                                Dry Run (ทดสอบโดยไม่แก้ฐานข้อมูล)
                            </label>
                        </div>
                    </div>

                    <button type="submit" id="btnRunKohaSync" class="btn btn-success btn-sm rounded-pill px-4 w-100 mb-3">
                        <span id="kohaRunSpinner" class="spinner-border spinner-border-sm me-1 d-none" role="status" aria-hidden="true"></span>
                        <i class="bi bi-arrow-repeat me-1"></i>ซิงก์ข้อมูลจาก Koha ทันที
                    </button>

                    <!-- Immediate Result Box -->
                    <div id="kohaRunResultBox" class="rounded-3 border p-3 small d-none mt-auto">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold">ผลการซิงก์ล่าสุด</span>
                            <span id="kohaRunResultBadge" class="badge text-bg-secondary">-</span>
                        </div>
                        <div id="kohaRunResultBody"></div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Sync History Table -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h3 class="h6 fw-bold mb-0">
                    <i class="bi bi-clock-history text-primary me-2"></i>ประวัติการซิงก์ข้อมูล (Sync History)
                </h3>
                <div id="kohaRunsMeta" class="small text-body-secondary">กำลังโหลดประวัติการซิงก์...</div>
            </div>
            <button type="button" id="btnRefreshKohaRuns" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรช
            </button>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>โหมด</th>
                        <th>ประเภท</th>
                        <th>สถานะ</th>
                        <th class="text-end">ดึงมา</th>
                        <th class="text-end">เพิ่ม</th>
                        <th class="text-end">อัปเดต</th>
                        <th class="text-end">ซ่อน</th>
                        <th class="text-end">ผิดพลาด</th>
                        <th>เวลาเริ่ม - จบ</th>
                        <th>ข้อผิดพลาด</th>
                    </tr>
                </thead>
                <tbody id="kohaRunsTableBody">
                    <tr>
                        <td colspan="11" class="text-center text-body-secondary py-4">กำลังโหลดข้อมูล...</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div id="kohaRunsPagination" class="d-flex align-items-center justify-content-between mt-3 pt-3 border-top small d-none">
            <span id="kohaRunsPageInfo" class="text-body-secondary"></span>
            <div class="btn-group btn-group-sm" role="group" aria-label="เปลี่ยนหน้าประวัติการซิงก์">
                <button type="button" id="btnKohaRunsPrev" class="btn btn-outline-secondary">ก่อนหน้า</button>
                <button type="button" id="btnKohaRunsNext" class="btn btn-outline-secondary">ถัดไป</button>
            </div>
        </div>
    </div>

    <!-- Cron Setup Helper Card -->
    <div class="opac-card p-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <div>
                <h3 class="h6 fw-bold mb-1">
                    <i class="bi bi-terminal text-primary me-2"></i>คู่มือตั้งค่า Cron Job บนเซิร์ฟเวอร์ (Ubuntu / Linux)
                </h3>
                <p class="small text-body-secondary mb-0">
                    เพิ่มคำสั่งด้านล่างใน <code>crontab -e</code> ของผู้ใช้งานเว็บเซิร์ฟเวอร์เพื่อให้สคริปต์ซิงก์ทำงานอัตโนมัติตามรอบเวลาที่ตั้งค่าไว้
                </p>
            </div>
            <button type="button" id="btnCopyKohaCron" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-clipboard me-1"></i>คัดลอกคำสั่ง
            </button>
        </div>
        <pre id="kohaCronSnippet" class="p-3 rounded-3 border bg-body-tertiary font-monospace small mb-0 overflow-x-auto">0 */6 * * * /opt/opac/scripts/cron-koha-sync.sh &gt;&gt; /var/log/opac-koha-sync.log 2&gt;&amp;1</pre>
    </div>
</div>
