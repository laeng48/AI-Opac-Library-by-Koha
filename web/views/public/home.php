<?php

declare(strict_types=1);

/**
 * Public / Guest OPAC Search Home View
 *
 * @var string $baseUrl
 * @var array<string, mixed> $initialQuery
 * @var int $totalCatalogCount
 * @var string|null $locale
 * @var callable(string): string|null $t
 * @var callable(mixed): string $e
 */

$activeLocale = strtolower((string) ($locale ?? 'th')) === 'en' ? 'en' : 'th';
$tFn = is_callable($t ?? null) ? $t : static fn (string $k): string => $k;
$tr = static function (string $key, string $fallbackTh, string $fallbackEn) use ($tFn, $activeLocale): string {
    $translated = (string) $tFn($key);
    if ($translated !== '' && $translated !== $key) {
        return $translated;
    }
    return $activeLocale === 'en' ? $fallbackEn : $fallbackTh;
};

$q = (string) ($initialQuery['q'] ?? '');
$yearFrom = (string) ($initialQuery['year_from'] ?? '');
$yearTo = (string) ($initialQuery['year_to'] ?? '');
$lang = (string) ($initialQuery['lang'] ?? '');
$subject = (string) ($initialQuery['subject'] ?? '');
$availableOnly = !empty($initialQuery['available_only']);
$itemType = (string) ($initialQuery['item_type'] ?? '');
$branch = (string) ($initialQuery['branch'] ?? '');
$location = (string) ($initialQuery['location'] ?? '');
$sort = (string) ($initialQuery['sort'] ?? 'relevance');
$advField = (string) ($initialQuery['adv_field'] ?? 'all');
$advOp = (string) ($initialQuery['adv_op'] ?? 'AND');
$advQ2 = (string) ($initialQuery['adv_q2'] ?? '');
$advField2 = (string) ($initialQuery['adv_field2'] ?? 'all');
$hasAdvanced = ($advField !== '' && $advField !== 'all') || $advQ2 !== '';
$hasActiveSearch = $q !== '' || $subject !== '' || $hasAdvanced || $itemType !== '' || $branch !== '' || $location !== '' || $yearFrom !== '' || $yearTo !== '' || $lang !== '' || $availableOnly;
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
                        <h1 class="opac-hero-title h2 h1-md mb-2"><?= $e($tr('hero.title', 'สืบค้นทรัพยากรสารสนเทศห้องสมุด', 'Discover Library Resources')) ?></h1>
                        <p class="opac-hero-subtitle mb-0">
                            <?= $e($tr('hero.subtitle', 'ค้นหาด้วยคำสำคัญ ชื่อเรื่อง ผู้แต่ง หัวเรื่อง หรือพิมพ์คำถามภาษาธรรมชาติได้ทั้งภาษาไทยและภาษาอังกฤษ', 'Search by keyword, title, author, subject, or natural-language questions in Thai and English')) ?>
                            <?php if ($catalogCount > 0): ?>
                                &middot; <?= $e($tr('hero.catalog_prefix', 'ครอบคลุม', 'Covering')) ?> <strong><?= $e(number_format($catalogCount)) ?></strong> <?= $e($tr('hero.catalog_suffix', 'รายการในฐานข้อมูล', 'records in catalog')) ?>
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
                            placeholder="<?= $e($tr('search.placeholder', 'พิมพ์ชื่อหนังสือ, ผู้แต่ง, ISBN, หัวเรื่อง หรือคำถามที่ต้องการค้นหา...', 'Search books, authors, ISBN, subjects, or ask a question...')) ?>"
                            aria-label="<?= $e($tr('search.aria_label', 'คำค้นหาหนังสือ', 'Search catalog')) ?>"
                            aria-autocomplete="list"
                            aria-controls="opacSuggestDropdown"
                            aria-expanded="false"
                        >
                        <button type="submit" id="opacSearchSubmitBtn" class="btn btn-primary opac-search-btn">
                            <i class="bi bi-search me-1"></i><?= $e($tr('search.button', 'ค้นหา', 'Search')) ?>
                        </button>
                    </form>

                    <!-- Instant Autocomplete Dropdown -->
                    <div id="opacSuggestDropdown" class="opac-suggest-dropdown d-none" role="listbox" aria-label="คำแนะนำการค้นหา"></div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2 mt-3 small">
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-light rounded-pill"
                        data-bs-toggle="collapse"
                        data-bs-target="#opacAdvancedSearchCollapse"
                        aria-expanded="<?= $hasAdvanced ? 'true' : 'false' ?>"
                        aria-controls="opacAdvancedSearchCollapse"
                    >
                        <i class="bi bi-sliders2 me-1"></i>ค้นหาขั้นสูง (Boolean / Field)
                    </button>
                    <span class="text-white-50 d-none d-sm-inline">|</span>
                    <button type="button" class="btn btn-sm btn-outline-light rounded-pill" data-bs-toggle="offcanvas" data-bs-target="#opacAiChatDrawer" aria-controls="opacAiChatDrawer">
                        <i class="bi bi-stars me-1"></i>แชทถามผู้ช่วยบรรณารักษ์ AI (Strict RAG)
                    </button>
                </div>

                <!-- Advanced Search Collapsible Panel -->
                <div class="collapse <?= $hasAdvanced ? 'show' : '' ?> mt-3" id="opacAdvancedSearchCollapse">
                    <form id="opacAdvancedSearchForm" class="opac-adv-panel p-3 p-md-4">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <div class="fw-bold small text-body">
                                <i class="bi bi-funnel-fill text-primary me-1"></i>ค้นหาขั้นสูงแบบระบุเขตข้อมูลและตัวดำเนินการตรรกะ (Boolean Search)
                            </div>
                            <button type="button" id="opacAdvClearBtn" class="btn btn-link btn-sm p-0 text-decoration-none">ล้างเงื่อนไขขั้นสูง</button>
                        </div>
                        <div class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label for="advField1" class="form-label small fw-semibold mb-1">เขตข้อมูลคำค้นที่ 1</label>
                                <select id="advField1" name="adv_field" class="form-select form-select-sm">
                                    <option value="all" <?= $advField === 'all' || $advField === '' ? 'selected' : '' ?>>ทุกเขตข้อมูล (All Fields)</option>
                                    <option value="title" <?= $advField === 'title' ? 'selected' : '' ?>>ชื่อเรื่อง (Title)</option>
                                    <option value="author" <?= $advField === 'author' ? 'selected' : '' ?>>ผู้แต่ง (Author)</option>
                                    <option value="subject" <?= $advField === 'subject' ? 'selected' : '' ?>>หัวเรื่อง (Subject)</option>
                                    <option value="isbn" <?= $advField === 'isbn' ? 'selected' : '' ?>>ISBN</option>
                                    <option value="call_number" <?= $advField === 'call_number' ? 'selected' : '' ?>>เลขเรียกหนังสือ (Call No.)</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label for="advOp" class="form-label small fw-semibold mb-1">ตัวเชื่อม</label>
                                <select id="advOp" name="adv_op" class="form-select form-select-sm">
                                    <option value="AND" <?= strtoupper($advOp) === 'AND' ? 'selected' : '' ?>>AND (และ)</option>
                                    <option value="OR" <?= strtoupper($advOp) === 'OR' ? 'selected' : '' ?>>OR (หรือ)</option>
                                    <option value="NOT" <?= strtoupper($advOp) === 'NOT' ? 'selected' : '' ?>>NOT (ยกเว้น)</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="advQ2" class="form-label small fw-semibold mb-1">คำค้นที่ 2</label>
                                <input type="text" id="advQ2" name="adv_q2" class="form-control form-control-sm" value="<?= $e($advQ2) ?>" placeholder="ระบุคำค้นเพิ่มเติม...">
                            </div>
                            <div class="col-md-3">
                                <label for="advField2" class="form-label small fw-semibold mb-1">เขตข้อมูลคำค้นที่ 2</label>
                                <select id="advField2" name="adv_field2" class="form-select form-select-sm">
                                    <option value="all" <?= $advField2 === 'all' || $advField2 === '' ? 'selected' : '' ?>>ทุกเขตข้อมูล (All Fields)</option>
                                    <option value="title" <?= $advField2 === 'title' ? 'selected' : '' ?>>ชื่อเรื่อง (Title)</option>
                                    <option value="author" <?= $advField2 === 'author' ? 'selected' : '' ?>>ผู้แต่ง (Author)</option>
                                    <option value="subject" <?= $advField2 === 'subject' ? 'selected' : '' ?>>หัวเรื่อง (Subject)</option>
                                    <option value="isbn" <?= $advField2 === 'isbn' ? 'selected' : '' ?>>ISBN</option>
                                    <option value="call_number" <?= $advField2 === 'call_number' ? 'selected' : '' ?>>เลขเรียกหนังสือ (Call No.)</option>
                                </select>
                            </div>
                        </div>
                        <div class="mt-3 d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary btn-sm px-3 fw-semibold">
                                <i class="bi bi-search me-1"></i>ค้นหาตามเงื่อนไขขั้นสูง
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Discovery Hub Section (News, New Arrivals & Popular Books) -->
<section id="opacDiscoveryHubSection" class="container pt-4 pb-1" aria-label="<?= $e($tr('discovery.title', 'ศูนย์รวมหนังสือใหม่และข่าวห้องสมุด', 'Discovery Hub')) ?>">
    <div class="opac-card p-3 p-md-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-compass-fill text-primary fs-5"></i>
                <div>
                    <h2 class="h6 fw-bold mb-0"><?= $e($tr('discovery.heading', 'Discovery Hub — ข่าวห้องสมุด หนังสือใหม่ & ยอดนิยม', 'Discovery Hub — Library News, New Arrivals & Popular Books')) ?></h2>
                </div>
            </div>
            <button
                type="button"
                id="opacDiscoveryToggleBtn"
                class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                data-bs-toggle="collapse"
                data-bs-target="#opacDiscoveryHubBody"
                aria-expanded="<?= $hasActiveSearch ? 'false' : 'true' ?>"
                aria-controls="opacDiscoveryHubBody"
            >
                <i class="bi <?= $hasActiveSearch ? 'bi-chevron-down' : 'bi-chevron-up' ?> me-1" id="opacDiscoveryToggleIcon"></i>
                <span id="opacDiscoveryToggleLabel"><?= $e($hasActiveSearch ? $tr('discovery.show', 'แสดง Discovery Hub', 'Show Discovery Hub') : $tr('discovery.hide', 'ย่อส่วนนี้', 'Minimize')) ?></span>
            </button>
        </div>

        <div class="collapse <?= $hasActiveSearch ? '' : 'show' ?> mt-3" id="opacDiscoveryHubBody">
            <!-- Loading State -->
            <div id="opacDiscoveryLoading" class="small text-body-secondary py-2">
                <span class="spinner-border spinner-border-sm text-primary me-1" role="status" aria-hidden="true"></span>
                <?= $e($tr('discovery.loading', 'กำลังโหลดข่าวสารและหนังสือแนะนำ...', 'Loading library news and featured books...')) ?>
            </div>

            <!-- Library News & Announcements -->
            <div id="opacDiscoveryNewsWrap" class="mb-4 d-none">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h3 class="h6 fw-bold mb-0">
                        <i class="bi bi-megaphone-fill text-primary me-1"></i><?= $e($tr('discovery.news', 'ข่าวประชาสัมพันธ์ & กิจกรรมห้องสมุด', 'Library News & Announcements')) ?>
                    </h3>
                </div>
                <div id="opacDiscoveryNewsList" class="row g-3"></div>
            </div>

            <!-- New Arrivals Horizontal Strip -->
            <div id="opacDiscoveryNewArrivalsWrap" class="mb-4 d-none">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <h3 class="h6 fw-bold mb-0">
                        <i class="bi bi-sparkles text-success me-1"></i><?= $e($tr('discovery.new_arrivals', 'หนังสือเข้าใหม่ (New Arrivals)', 'New Arrivals')) ?>
                    </h3>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Scroll new arrivals">
                        <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewArrivalsStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                            <i class="bi bi-chevron-left"></i>
                        </button>
                        <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewArrivalsStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                            <i class="bi bi-chevron-right"></i>
                        </button>
                    </div>
                </div>
                <div id="opacDiscoveryNewArrivalsStrip" class="opac-shelf-strip"></div>
            </div>

            <!-- Popular Books Horizontal Strip -->
            <div id="opacDiscoveryPopularWrap" class="d-none">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <h3 class="h6 fw-bold mb-0">
                        <i class="bi bi-fire text-warning me-1"></i><?= $e($tr('discovery.popular', 'หนังสือยอดนิยม (Popular Books)', 'Popular Books')) ?>
                    </h3>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Scroll popular books">
                        <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryPopularStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                            <i class="bi bi-chevron-left"></i>
                        </button>
                        <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryPopularStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                            <i class="bi bi-chevron-right"></i>
                        </button>
                    </div>
                </div>
                <div id="opacDiscoveryPopularStrip" class="opac-shelf-strip"></div>
            </div>

            <div id="opacDiscoveryEmpty" class="small text-body-secondary py-2 d-none">
                <?= $e($tr('discovery.empty', 'ยังไม่มีข้อมูลข่าวสารหรือหนังสือแนะนำในขณะนี้', 'No announcements or featured books available right now.')) ?>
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
                        <!-- Item Type Filter -->
                        <div class="mb-3">
                            <label for="filterItemType" class="form-label small fw-semibold">ประเภททรัพยากร (Item Type)</label>
                            <select id="filterItemType" name="item_type" class="form-select form-select-sm">
                                <option value="">ทุกประเภท</option>
                                <option value="BOOK" <?= $itemType === 'BOOK' ? 'selected' : '' ?>>หนังสือ (BOOK)</option>
                                <option value="THESIS" <?= $itemType === 'THESIS' ? 'selected' : '' ?>>วิทยานิพนธ์ / งานวิจัย (THESIS)</option>
                                <option value="JOURNAL" <?= $itemType === 'JOURNAL' ? 'selected' : '' ?>>วารสาร (JOURNAL)</option>
                                <option value="EBOOK" <?= $itemType === 'EBOOK' ? 'selected' : '' ?>>E-Book (EBOOK)</option>
                                <option value="AV" <?= $itemType === 'AV' ? 'selected' : '' ?>>โสตทัศนวัสดุ (AV)</option>
                            </select>
                        </div>

                        <!-- Branch Filter -->
                        <div class="mb-3">
                            <label for="filterBranch" class="form-label small fw-semibold">สาขาห้องสมุด (Branch)</label>
                            <input type="text" id="filterBranch" name="branch" class="form-control form-control-sm" placeholder="เช่น MAIN, ENG, MED" value="<?= $e($branch) ?>">
                            <div id="opacBranchFacets" class="d-flex flex-wrap gap-1 mt-2"></div>
                        </div>

                        <!-- Shelving Location Filter -->
                        <div class="mb-3">
                            <label for="filterLocation" class="form-label small fw-semibold">ชั้นวาง / โซน (Shelving Location)</label>
                            <input type="text" id="filterLocation" name="location" class="form-control form-control-sm" placeholder="เช่น ชั้น 2 หนังสือทั่วไป, REF" value="<?= $e($location) ?>">
                            <div id="opacLocationFacets" class="d-flex flex-wrap gap-1 mt-2"></div>
                        </div>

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
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="d-flex align-items-center gap-1">
                        <label for="opacSortSelect" class="small text-body-secondary text-nowrap mb-0">เรียงตาม:</label>
                        <select id="opacSortSelect" name="sort" class="form-select form-select-sm" style="width: auto;">
                            <option value="relevance" <?= $sort === 'relevance' || $sort === '' ? 'selected' : '' ?>>ความสอดคล้องสูงสุด</option>
                            <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>เพิ่มเข้าล่าสุด</option>
                            <option value="year_desc" <?= $sort === 'year_desc' ? 'selected' : '' ?>>ปีที่พิมพ์ (ใหม่ → เก่า)</option>
                            <option value="year_asc" <?= $sort === 'year_asc' ? 'selected' : '' ?>>ปีที่พิมพ์ (เก่า → ใหม่)</option>
                            <option value="title_asc" <?= $sort === 'title_asc' ? 'selected' : '' ?>>ชื่อเรื่อง (A-Z / ก-ฮ)</option>
                            <option value="rating_desc" <?= $sort === 'rating_desc' ? 'selected' : '' ?>>คะแนนรีวิวสูงสุด</option>
                        </select>
                    </div>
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
