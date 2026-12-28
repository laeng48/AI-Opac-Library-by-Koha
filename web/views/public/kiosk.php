<?php

declare(strict_types=1);

/**
 * Library Kiosk Mode Home & Touch-Friendly Search View (GET /kiosk)
 *
 * @var string $baseUrl
 * @var int $totalCatalogCount
 * @var int $kioskTimeoutSeconds
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$catalogCount = max(0, (int) ($totalCatalogCount ?? 0));
$timeoutSec = max(30, min(600, (int) ($kioskTimeoutSeconds ?? 120)));
?>
<section class="opac-kiosk-hero py-5" data-kiosk-page="1" data-kiosk-timeout="<?= $e((string) $timeoutSec) ?>">
    <div class="container" style="max-width: 900px;">
        <div class="text-center mb-4">
            <span class="badge rounded-pill text-bg-primary px-3 py-2 mb-3 fs-6">
                <i class="bi bi-display me-1"></i>โหมดเครื่องสืบค้นประจำห้องสมุด (Library Kiosk)
            </span>
            <h1 class="display-6 fw-bold mb-2">สืบค้นหนังสือและตำแหน่งชั้นวาง</h1>
            <p class="text-body-secondary mb-0">
                พิมพ์ชื่อหนังสือ ผู้แต่ง หัวเรื่อง หรือเลขเรียกหนังสือ — พบหนังสือแล้วสามารถสแกน <strong>QR Code</strong> ส่งเลขเรียกหนังสือเข้ามือถือได้ทันที
            </p>
        </div>

        <form action="<?= $e($base . '/search') ?>" method="get" class="opac-card p-3 p-md-4 shadow-sm mb-4" autocomplete="off">
            <input type="hidden" name="kiosk" value="1">
            <div class="input-group input-group-lg">
                <span class="input-group-text bg-transparent border-end-0 text-primary">
                    <i class="bi bi-search fs-4"></i>
                </span>
                <input
                    type="search"
                    name="q"
                    id="opacKioskSearchInput"
                    class="form-control border-start-0 py-3 fs-5"
                    placeholder="พิมพ์ชื่อเรื่อง ผู้แต่ง ISBN หรือคำสำคัญ..."
                    aria-label="สืบค้นหนังสือ"
                    autofocus
                    required
                >
                <button type="submit" class="btn btn-primary px-4 px-md-5 fw-bold fs-5">
                    <i class="bi bi-search me-1"></i>ค้นหา
                </button>
            </div>

            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 pt-2 border-top">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="small text-body-secondary">คำค้นยอดนิยม:</span>
                    <?php foreach (['ปัญญาประดิษฐ์', 'Python', 'การบริหารจัดการ', 'วิจัย', 'เศรษฐศาสตร์', 'กฎหมาย'] as $chip): ?>
                        <a
                            href="<?= $e($base . '/search?kiosk=1&q=' . rawurlencode($chip)) ?>"
                            class="btn btn-outline-primary btn-sm rounded-pill px-3"
                        ><?= $e($chip) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php if ($catalogCount > 0): ?>
                    <span class="small text-body-secondary">
                        <i class="bi bi-book me-1"></i>ทรัพยากรในคลัง <?= $e(number_format($catalogCount)) ?> รายการ
                    </span>
                <?php endif; ?>
            </div>
        </form>

        <div class="row g-3 text-center">
            <div class="col-md-4">
                <a href="<?= $e($base . '/search?kiosk=1&sort=newest') ?>" class="opac-card p-4 d-block text-decoration-none text-body h-100">
                    <i class="bi bi-stars fs-2 text-primary d-block mb-2"></i>
                    <div class="fw-bold mb-1">หนังสือมาใหม่</div>
                    <div class="small text-body-secondary">ดูทรัพยากรที่เพิ่งเข้าห้องสมุดล่าสุด</div>
                </a>
            </div>
            <div class="col-md-4">
                <a href="<?= $e($base . '/search?kiosk=1&sort=popular') ?>" class="opac-card p-4 d-block text-decoration-none text-body h-100">
                    <i class="bi bi-fire fs-2 text-danger d-block mb-2"></i>
                    <div class="fw-bold mb-1">หนังสือยอดนิยม</div>
                    <div class="small text-body-secondary">เล่มที่ผู้อ่านสืบค้นและสนใจมากที่สุด</div>
                </a>
            </div>
            <div class="col-md-4">
                <a href="<?= $e($base . '/course-reserves?kiosk=1') ?>" class="opac-card p-4 d-block text-decoration-none text-body h-100">
                    <i class="bi bi-mortarboard fs-2 text-success d-block mb-2"></i>
                    <div class="fw-bold mb-1">หนังสือสำรองรายวิชา</div>
                    <div class="small text-body-secondary">ค้นหาตามรหัสวิชาและชื่ออาจารย์</div>
                </a>
            </div>
        </div>
    </div>
</section>
