<?php

declare(strict_types=1);

/**
 * Public / Guest OPAC Search Home View
 *
 * @var string $baseUrl
 * @var array<string, mixed> $initialQuery
 * @var int $totalCatalogCount
 * @var callable(mixed): string $e
 */

$q = (string) ($initialQuery['q'] ?? '');
$yearFrom = (string) ($initialQuery['year_from'] ?? '');
$yearTo = (string) ($initialQuery['year_to'] ?? '');
$lang = (string) ($initialQuery['lang'] ?? '');
$subject = (string) ($initialQuery['subject'] ?? '');
$availableOnly = !empty($initialQuery['available_only']);
$catalogCount = (int) ($totalCatalogCount ?? 0);
?>
<!-- Search Hero Section -->
<section class="opac-hero">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-xl-10">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <span class="badge rounded-pill text-bg-light text-primary fw-semibold px-3 py-2 mb-2">
                            <i class="bi bi-cpu me-1"></i>Hybrid Semantic AI + MySQL FULLTEXT
                        </span>
                        <h1 class="opac-hero-title h2 h1-md mb-2">สืบค้นทรัพยากรสารสนเทศห้องสมุด</h1>
                        <p class="opac-hero-subtitle mb-0">
                            ค้นหาด้วยคำสำคัญ ชื่อเรื่อง ผู้แต่ง หัวเรื่อง หรือพิมพ์คำถามภาษาธรรมชาติได้ทั้งภาษาไทยและภาษาอังกฤษ
                            <?php if ($catalogCount > 0): ?>
                                &middot; ครอบคลุม <strong><?= $e(number_format($catalogCount)) ?></strong> รายการในฐานข้อมูล
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <!-- Main Search Box + Instant Autocomplete -->
                <div class="opac-search-shell mt-4">
                    <form id="opacSearchForm" class="opac-search-box" role="search" autocomplete="off">
                        <span class="ps-3 text-body-secondary d-none d-sm-inline" aria-hidden="true">
                            <i class="bi bi-search fs-5"></i>
                        </span>
                        <input
                            type="search"
                            id="opacSearchInput"
                            name="q"
                            class="form-control opac-search-input"
                            value="<?= $e($q) ?>"
                            placeholder="พิมพ์ชื่อหนังสือ, ผู้แต่ง, ISBN, หัวเรื่อง หรือคำถามที่ต้องการค้นหา..."
                            aria-label="คำค้นหาหนังสือ"
                            aria-autocomplete="list"
                            aria-controls="opacSuggestDropdown"
                            aria-expanded="false"
                        >
                        <button type="submit" id="opacSearchSubmitBtn" class="btn btn-primary opac-search-btn">
                            <i class="bi bi-search me-1"></i>ค้นหา
                        </button>
                    </form>

                    <!-- Instant Autocomplete Dropdown -->
                    <div id="opacSuggestDropdown" class="opac-suggest-dropdown d-none" role="listbox" aria-label="คำแนะนำการค้นหา"></div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2 mt-3 small">
                    <span class="text-white-50">หรือลองใช้งาน:</span>
                    <button type="button" class="btn btn-sm btn-outline-light rounded-pill" data-bs-toggle="offcanvas" data-bs-target="#opacAiChatDrawer" aria-controls="opacAiChatDrawer">
                        <i class="bi bi-stars me-1"></i>แชทถามผู้ช่วยบรรณารักษ์ AI (Strict RAG)
                    </button>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Faceted Filters + Search Results Workspace -->
<section class="container py-4">
    <div class="row g-4">
        <!-- Mobile Filter Toggle -->
        <div class="col-12 d-lg-none">
            <button class="btn btn-outline-secondary w-100 d-flex align-items-center justify-content-between" type="button" data-bs-toggle="collapse" data-bs-target="#opacFilterCollapse" aria-expanded="false" aria-controls="opacFilterCollapse">
                <span><i class="bi bi-funnel me-2"></i>ตัวกรองการค้นหา (Faceted Filters)</span>
                <i class="bi bi-chevron-down"></i>
            </button>
        </div>

        <!-- Left Sidebar: Faceted Filters -->
        <aside class="col-lg-3">
            <div class="collapse d-lg-block opac-filter-panel" id="opacFilterCollapse">
                <div class="opac-card p-3 p-md-4">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h2 class="h6 fw-bold mb-0"><i class="bi bi-sliders me-2 text-primary"></i>ตัวกรองผลลัพธ์</h2>
                        <button type="button" id="opacFilterResetBtn" class="btn btn-link btn-sm p-0 text-decoration-none">ล้างทั้งหมด</button>
                    </div>

                    <form id="opacFilterForm">
                        <!-- Publication Year Range -->
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">ปีที่พิมพ์ (ค.ศ. / พ.ศ.)</label>
                            <div class="row g-2">
                                <div class="col-6">
                                    <input type="number" id="filterYearFrom" name="year_from" class="form-control form-control-sm" placeholder="ตั้งแต่ปี" min="1800" max="2600" value="<?= $e($yearFrom) ?>">
                                </div>
                                <div class="col-6">
                                    <input type="number" id="filterYearTo" name="year_to" class="form-control form-control-sm" placeholder="ถึงปี" min="1800" max="2600" value="<?= $e($yearTo) ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Language Filter -->
                        <div class="mb-3">
                            <label for="filterLang" class="form-label small fw-semibold">ภาษา</label>
                            <select id="filterLang" name="lang" class="form-select form-select-sm">
                                <option value="">ทุกภาษา</option>
                                <option value="tha" <?= $lang === 'tha' ? 'selected' : '' ?>>ภาษาไทย (tha)</option>
                                <option value="eng" <?= $lang === 'eng' ? 'selected' : '' ?>>English (eng)</option>
                                <option value="jpn" <?= $lang === 'jpn' ? 'selected' : '' ?>>日本語 (jpn)</option>
                                <option value="chi" <?= $lang === 'chi' ? 'selected' : '' ?>>中文 (chi)</option>
                            </select>
                        </div>

                        <!-- Subject Filter -->
                        <div class="mb-3">
                            <label for="filterSubject" class="form-label small fw-semibold">หัวเรื่อง (Subject)</label>
                            <input type="text" id="filterSubject" name="subject" class="form-control form-control-sm" placeholder="เช่น คอมพิวเตอร์, เศรษฐศาสตร์" value="<?= $e($subject) ?>">
                            <div id="opacSubjectFacets" class="d-flex flex-wrap gap-1 mt-2"></div>
                        </div>

                        <!-- Available Only Filter -->
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="filterAvailableOnly" name="available_only" value="1" <?= $availableOnly ? 'checked' : '' ?>>
                                <label class="form-check-label small fw-medium" for="filterAvailableOnly">เฉพาะหนังสือว่างบนชั้น</label>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                            <i class="bi bi-funnel-fill me-1"></i>ใช้ตัวกรอง
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <!-- Right Main Results Column -->
        <div class="col-lg-9">
            <!-- Status & Mode Toolbar -->
            <div id="opacResultsToolbar" class="opac-card p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span id="opacResultSummary" class="fw-semibold small">กำลังเตรียมรายการหนังสือ...</span>
                    <span id="opacSearchModeBadge" class="opac-mode-badge d-none"></span>
                    <span id="opacResponseTime" class="text-body-secondary small d-none"></span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" id="opacRateSearchBtn" class="btn btn-outline-warning btn-sm rounded-pill d-none">
                        <i class="bi bi-star-fill me-1"></i>ให้คะแนนผลลัพธ์
                    </button>
                </div>
            </div>

            <!-- Skeleton Loading Cards -->
            <div id="opacSearchSkeleton" class="d-none" aria-hidden="true">
                <?php for ($s = 0; $s < 4; $s++): ?>
                    <div class="opac-card p-3 p-md-4 mb-3">
                        <div class="d-flex gap-3">
                            <div class="opac-skeleton flex-shrink-0" style="width: 84px; height: 118px; border-radius: 0.55rem;"></div>
                            <div class="flex-grow-1">
                                <div class="opac-skeleton opac-skeleton-title"></div>
                                <div class="opac-skeleton opac-skeleton-line" style="width: 45%;"></div>
                                <div class="opac-skeleton opac-skeleton-line" style="width: 92%;"></div>
                                <div class="opac-skeleton opac-skeleton-line mb-0" style="width: 70%;"></div>
                            </div>
                        </div>
                    </div>
                <?php endfor; ?>
            </div>

            <!-- Search Results List -->
            <div id="opacSearchResults" class="d-flex flex-column gap-3" aria-live="polite"></div>

            <!-- Pagination -->
            <nav id="opacSearchPagination" class="mt-4 d-none" aria-label="การแบ่งหน้าผลลัพธ์การค้นหา"></nav>
        </div>
    </div>
</section>
