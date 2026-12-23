<?php

declare(strict_types=1);

/**
 * Admin AI Model Training & LightGBM Re-ranker Evaluation View
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */
?>
<div id="adminPageRoot" data-admin-page="ai-training">
    <div class="opac-card p-4 mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 fw-bold mb-1"><i class="bi bi-cpu text-primary me-2"></i>Self-Learning LightGBM Re-ranker</h2>
                <p class="small text-body-secondary mb-0">
                    ระบบเรียนรู้จากพฤติกรรมการค้นหาและการให้คะแนน (หลังทำ PDPA Anonymization) เพื่อเทรนโมเดลจัดลำดับใหม่และสลับใช้โมเดลอัตโนมัติเมื่อ NDCG@5 ดีขึ้น
                </p>
            </div>
            <button type="button" id="btnTriggerRetrain" class="btn btn-primary rounded-pill px-4 fw-semibold">
                <i class="bi bi-play-circle-fill me-1"></i>สั่ง Retrain AI ทันที
            </button>
        </div>
    </div>

    <!-- Model Metrics Comparison Chart -->
    <div class="opac-card p-4 mb-4">
        <h3 class="h6 fw-bold mb-3"><i class="bi bi-bar-chart-line text-primary me-2"></i>เปรียบเทียบความแม่นยำโมเดลแต่ละรอบ (NDCG@5, MRR, CTR@5)</h3>
        <div style="position: relative; height: 280px;">
            <canvas id="chartTrainingRuns"></canvas>
        </div>
    </div>

    <!-- Training Runs History Table -->
    <div class="opac-card p-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h3 class="h6 fw-bold mb-0"><i class="bi bi-table text-primary me-2"></i>ประวัติการเทรนโมเดล (`ai_training_runs`)</h3>
            <button type="button" id="btnRefreshTrainingRuns" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรช
            </button>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead>
                    <tr>
                        <th>เวอร์ชันโมเดล</th>
                        <th>ประเภท</th>
                        <th>สถานะ</th>
                        <th class="text-end">จำนวนตัวอย่าง</th>
                        <th class="text-end">NDCG@5</th>
                        <th class="text-end">MRR</th>
                        <th class="text-end">CTR@5</th>
                        <th>เวลาเริ่ม</th>
                        <th>เวลาเสร็จสิ้น</th>
                    </tr>
                </thead>
                <tbody id="trainingRunsTableBody">
                    <tr><td colspan="9" class="text-center text-body-secondary py-4">กำลังโหลดประวัติการเทรน...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
