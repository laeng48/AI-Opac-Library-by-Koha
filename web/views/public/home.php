<?php

declare(strict_types=1);

/**
 * Public / Guest OPAC Home View (Search Hero + Full Discovery Hub Showcase)
 *
 * @var string $baseUrl
 * @var array<string, mixed> $initialQuery
 * @var int $totalCatalogCount
 * @var string|null $locale
 * @var callable(string): string|null $t
 * @var callable(mixed): string $e
 */

$base = rtrim((string) ($baseUrl ?? ''), '/');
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
$advField = (string) ($initialQuery['adv_field'] ?? 'all');
$advOp = (string) ($initialQuery['adv_op'] ?? 'AND');
$advQ2 = (string) ($initialQuery['adv_q2'] ?? '');
$advField2 = (string) ($initialQuery['adv_field2'] ?? 'all');
$hasAdvanced = ($advField !== '' && $advField !== 'all') || $advQ2 !== '';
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

                <!-- Main Search Box + Instant Autocomplete (navigates to /search) -->
                <div class="opac-search-shell mt-4">
                    <form id="opacSearchForm" action="<?= $e($base . '/search') ?>" method="get" data-search-redirect="1" class="opac-search-box" role="search" autocomplete="off">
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
                    <a href="<?= $e($base . '/search') ?>" class="btn btn-sm btn-outline-light rounded-pill">
                        <i class="bi bi-collection me-1"></i><?= $e($activeLocale === 'en' ? 'Browse All Books' : 'ดูหนังสือทั้งหมด') ?>
                    </a>
                    <span class="text-white-50 d-none d-sm-inline">|</span>
                    <button type="button" class="btn btn-sm btn-outline-light rounded-pill" data-bs-toggle="offcanvas" data-bs-target="#opacAiChatDrawer" aria-controls="opacAiChatDrawer">
                        <i class="bi bi-stars me-1"></i>แชทถามผู้ช่วยบรรณารักษ์ AI (Strict RAG)
                    </button>
                </div>

                <!-- Advanced Search Collapsible Panel -->
                <div class="collapse <?= $hasAdvanced ? 'show' : '' ?> mt-3" id="opacAdvancedSearchCollapse">
                    <form id="opacAdvancedSearchForm" action="<?= $e($base . '/search') ?>" method="get" data-search-redirect="1" class="opac-adv-panel p-3 p-md-4">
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

<!-- Full-Width Discovery Hub Showcase -->
<section id="opacDiscoveryHubSection" class="container py-4 py-lg-5" aria-label="<?= $e($tr('discovery.title', 'ศูนย์รวมหนังสือใหม่และข่าวห้องสมุด', 'Discovery Hub')) ?>">
    <!-- Loading State -->
    <div id="opacDiscoveryLoading" class="opac-card p-4 text-center small text-body-secondary mb-4">
        <span class="spinner-border spinner-border-sm text-primary me-2" role="status" aria-hidden="true"></span>
        <?= $e($tr('discovery.loading', 'กำลังโหลดข่าวสารและหนังสือแนะนำ...', 'Loading library news and featured books...')) ?>
    </div>

    <!-- 1. Library News & Announcements -->
    <div id="opacDiscoveryNewsWrap" class="opac-card p-3 p-md-4 mb-4 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-megaphone-fill text-primary fs-5"></i>
                <h2 class="h5 fw-bold mb-0"><?= $e($tr('discovery.news', 'ข่าวประชาสัมพันธ์ & กิจกรรมห้องสมุด', 'Library News & Announcements')) ?></h2>
            </div>
        </div>
        <div id="opacDiscoveryNewsList" class="row g-3"></div>
    </div>

    <!-- 2. New Books Auto-Scrolling Showcase -->
    <div id="opacDiscoveryNewArrivalsWrap" class="opac-card p-3 p-md-4 mb-4 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-book-fill text-success me-2"></i><?= $e($tr('discovery.new_arrivals', 'หนังสือมาใหม่ (New Books)', 'New Books')) ?>
                </h2>
                <p class="small text-body-secondary mb-0 mt-1"><?= $e($activeLocale === 'en' ? 'Latest books added to the library catalog' : 'หนังสือที่เพิ่งนำเข้าสู่ห้องสมุดล่าสุด') ?></p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $e($base . '/search?sort=newest') ?>" class="btn btn-link btn-sm text-decoration-none fw-semibold px-2">
                    <?= $e($activeLocale === 'en' ? 'View all' : 'ดูทั้งหมด') ?> <i class="bi bi-arrow-right ms-1"></i>
                </a>
                <div class="btn-group btn-group-sm" role="group" aria-label="Scroll new arrivals">
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewArrivalsStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewArrivalsStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="opacDiscoveryNewArrivalsStrip" class="opac-shelf-strip opac-carousel-strip" data-autoscroll="1" data-autoscroll-speed="0.45"></div>
    </div>

    <!-- 3. New Journals / Serials Auto-Scrolling Showcase -->
    <div id="opacDiscoveryNewJournalsWrap" class="opac-card p-3 p-md-4 mb-4 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-journals text-info me-2"></i><?= $e($tr('discovery.new_journals', 'วารสารมาใหม่ (New Journals & Serials)', 'New Journals & Serials')) ?>
                </h2>
                <p class="small text-body-secondary mb-0 mt-1"><?= $e($activeLocale === 'en' ? 'Latest academic journals, magazines, and serial issues' : 'วารสารวิชาการ นิตยสาร และสิ่งพิมพ์ต่อเนื่องฉบับใหม่ล่าสุด') ?></p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $e($base . '/serials') ?>" class="btn btn-link btn-sm text-decoration-none fw-semibold px-2">
                    <?= $e($activeLocale === 'en' ? 'All journals' : 'ดูวารสารทั้งหมด') ?> <i class="bi bi-arrow-right ms-1"></i>
                </a>
                <div class="btn-group btn-group-sm" role="group" aria-label="Scroll new journals">
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewJournalsStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryNewJournalsStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="opacDiscoveryNewJournalsStrip" class="opac-shelf-strip opac-carousel-strip" data-autoscroll="1" data-autoscroll-speed="0.42"></div>
    </div>

    <!-- 3. Popular Books Auto-Scrolling Showcase -->
    <div id="opacDiscoveryPopularWrap" class="opac-card p-3 p-md-4 mb-4 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-fire text-warning me-2"></i><?= $e($tr('discovery.popular', 'หนังสือยอดนิยม (Popular Books)', 'Popular Books')) ?>
                </h2>
                <p class="small text-body-secondary mb-0 mt-1"><?= $e($activeLocale === 'en' ? 'Most viewed and highest-rated titles by readers' : 'หนังสือที่ได้รับความนิยมและคะแนนรีวิวสูงจากผู้อ่าน') ?></p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $e($base . '/search?sort=rating_desc') ?>" class="btn btn-link btn-sm text-decoration-none fw-semibold px-2">
                    <?= $e($activeLocale === 'en' ? 'View all' : 'ดูทั้งหมด') ?> <i class="bi bi-arrow-right ms-1"></i>
                </a>
                <div class="btn-group btn-group-sm" role="group" aria-label="Scroll popular books">
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryPopularStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryPopularStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="opacDiscoveryPopularStrip" class="opac-shelf-strip opac-carousel-strip" data-autoscroll="1" data-autoscroll-speed="0.40"></div>
    </div>

    <!-- 4. Recommended / Must-Read Books Auto-Scrolling Showcase -->
    <div id="opacDiscoveryRecommendedWrap" class="opac-card p-3 p-md-4 mb-4 d-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">
                    <i class="bi bi-bookmark-star-fill text-primary me-2"></i><?= $e($tr('discovery.recommended', 'หนังสือน่าอ่าน & แนะนำ (Recommended Reads)', 'Recommended Reads')) ?>
                </h2>
                <p class="small text-body-secondary mb-0 mt-1"><?= $e($activeLocale === 'en' ? 'Curated highlights worth exploring next' : 'หนังสือคัดสรรน่าอ่านและทรัพยากรแนะนำสำหรับคุณ') ?></p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $e($base . '/search') ?>" class="btn btn-link btn-sm text-decoration-none fw-semibold px-2">
                    <?= $e($activeLocale === 'en' ? 'Browse catalog' : 'ดูหนังสือทั้งหมด') ?> <i class="bi bi-arrow-right ms-1"></i>
                </a>
                <div class="btn-group btn-group-sm" role="group" aria-label="Scroll recommended books">
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryRecommendedStrip" data-hub-scroll-dir="-1" aria-label="Scroll left">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" data-hub-scroll-target="opacDiscoveryRecommendedStrip" data-hub-scroll-dir="1" aria-label="Scroll right">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="opacDiscoveryRecommendedStrip" class="opac-shelf-strip opac-carousel-strip" data-autoscroll="1" data-autoscroll-speed="0.38"></div>
    </div>

    <div id="opacDiscoveryEmpty" class="opac-card p-4 text-center small text-body-secondary d-none">
        <?= $e($tr('discovery.empty', 'ยังไม่มีข้อมูลข่าวสารหรือหนังสือแนะนำในขณะนี้', 'No announcements or featured books available right now.')) ?>
    </div>
</section>
