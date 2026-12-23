<?php

declare(strict_types=1);

/**
 * Admin Intelligence & Analytics Dashboard View
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
?>
<div id="adminPageRoot" data-admin-page="dashboard">
    <!-- Top KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">รายการบรรณานุกรม (MySQL)</span>
                    <i class="bi bi-book text-primary fs-5"></i>
                </div>
                <div id="kpiTotalBiblios" class="h3 fw-bold mb-0">-</div>
                <div id="kpiQdrantVectors" class="small text-body-secondary mt-1">Qdrant Vectors: -</div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">การสืบค้น (7 / 30 วัน)</span>
                    <i class="bi bi-search text-info fs-5"></i>
                </div>
                <div id="kpiSearches7d" class="h3 fw-bold mb-0">-</div>
                <div id="kpiSearches30d" class="small text-body-secondary mt-1">30 วันล่าสุด: -</div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">คะแนน AI Rating เฉลี่ย</span>
                    <i class="bi bi-star-fill text-warning fs-5"></i>
                </div>
                <div id="kpiAvgRating" class="h3 fw-bold mb-0">-</div>
                <div id="kpiZeroRate" class="small text-body-secondary mt-1">Zero-Result Rate: -</div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="opac-card p-3 h-100">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="small text-body-secondary fw-semibold">ความเร็วค้นหาเฉลี่ย</span>
                    <i class="bi bi-lightning-charge-fill text-success fs-5"></i>
                </div>
                <div id="kpiAvgLatency" class="h3 fw-bold mb-0">-</div>
                <div id="kpiTotalUsers" class="small text-body-secondary mt-1">สมาชิกทั้งหมด: -</div>
            </div>
        </div>
    </div>

    <!-- System Health Monitor -->
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 class="h6 fw-bold mb-0"><i class="bi bi-activity text-primary me-2"></i>System Health Monitor</h2>
            <button type="button" id="btnRefreshOverview" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชสถานะ
            </button>
        </div>
        <div id="adminHealthGrid" class="row g-3 small">
            <div class="col-md-3">
                <div class="p-3 rounded-3 border">
                    <div class="text-body-secondary mb-1">MySQL 8 Database</div>
                    <div id="healthMysqlBadge" class="fw-semibold">กำลังตรวจสอบ...</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 rounded-3 border">
                    <div class="text-body-secondary mb-1">Python AI &amp; Qdrant</div>
                    <div id="healthAiBadge" class="fw-semibold">กำลังตรวจสอบ...</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 rounded-3 border">
                    <div class="text-body-secondary mb-1">University LDAP</div>
                    <div id="healthLdapBadge" class="fw-semibold">กำลังตรวจสอบ...</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 rounded-3 border">
                    <div class="text-body-secondary mb-1">ILS Availability Adapter</div>
                    <div id="healthIlsBadge" class="fw-semibold">กำลังตรวจสอบ...</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Charts Row -->
    <div class="row g-4 mb-4">
        <div class="col-lg-7">
            <div class="opac-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-bold mb-0"><i class="bi bi-graph-up-arrow text-primary me-2"></i>AI Intelligence &amp; Accuracy Trend (CTR@5 &amp; Rating)</h2>
                    <a href="<?= $e($base . '/admin/ai-training') ?>" class="small text-decoration-none">ดูประวัติการเทรน &rarr;</a>
                </div>
                <div style="position: relative; height: 280px;">
                    <canvas id="chartAiPerformance"></canvas>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="opac-card p-4 h-100 d-flex flex-column">
                <h2 class="h6 fw-bold mb-3"><i class="bi bi-building text-primary me-2"></i>Faculty Trends &amp; AI Conversion</h2>
                <div style="position: relative; height: 200px;" class="mb-3">
                    <canvas id="chartFacultyTrends"></canvas>
                </div>
                <div class="row g-2 mt-auto pt-3 border-top small text-center">
                    <div class="col-6">
                        <div class="text-body-secondary">AI Rec Click Rate</div>
                        <div id="kpiRecConversion" class="h5 fw-bold text-primary mb-0">-</div>
                    </div>
                    <div class="col-6">
                        <div class="text-body-secondary">Borrow Click Rate</div>
                        <div id="kpiBorrowConversion" class="h5 fw-bold text-success mb-0">-</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
