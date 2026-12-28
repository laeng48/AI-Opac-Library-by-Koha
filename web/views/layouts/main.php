<?php

declare(strict_types=1);

/**
 * Main Public & Member Layout (Bootstrap 5.3 + Light/Dark Mode + AI Chat Drawer + Notification Bell + PDPA Onboarding)
 *
 * @var string $title
 * @var string $content
 * @var string $csrfToken
 * @var string $baseUrl
 * @var array<string, mixed>|null $user
 * @var string $activeNav
 * @var string|null $locale
 * @var callable(string): string|null $t
 * @var list<string> $extraStyles
 * @var list<string> $extraExternalScripts
 * @var list<string> $extraScripts
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$currentUser = is_array($user ?? null) ? $user : null;
$userRole = $currentUser !== null ? (string) ($currentUser['role'] ?? 'member') : 'guest';
$active = (string) ($activeNav ?? 'home');
$activeLocale = strtolower((string) ($locale ?? 'th')) === 'en' ? 'en' : 'th';
$tFn = is_callable($t ?? null) ? $t : static fn (string $k): string => $k;
$tr = static function (string $key, string $fallbackTh, string $fallbackEn) use ($tFn, $activeLocale): string {
    $translated = (string) $tFn($key);
    if ($translated !== '' && $translated !== $key) {
        return $translated;
    }
    return $activeLocale === 'en' ? $fallbackEn : $fallbackTh;
};
$styles = is_array($extraStyles ?? null) ? $extraStyles : [];
$externalScripts = is_array($extraExternalScripts ?? null) ? $extraExternalScripts : [];
$scripts = is_array($extraScripts ?? null) ? $extraScripts : [];
$headMetaTags = is_array($extraHeadMeta ?? null) ? $extraHeadMeta : [];

$needsOnboarding = $currentUser !== null
    && (empty($currentUser['onboarding_completed']) || empty($currentUser['pdpa_consent_at']));

// Faculty-aware starter interest tags for Cold-Start Onboarding
$starterTags = ['ปัญญาประดิษฐ์ (AI)', 'วิทยาการข้อมูล', 'การวิจัย', 'การบริหารจัดการ', 'เศรษฐศาสตร์', 'นวัตกรรม'];
if ($currentUser !== null && !empty($currentUser['faculty'])) {
    $facultyLower = mb_strtolower((string) $currentUser['faculty']);
    if (str_contains($facultyLower, 'วิศว') || str_contains($facultyLower, 'engineer') || str_contains($facultyLower, 'คอม') || str_contains($facultyLower, 'comput') || str_contains($facultyLower, 'วิทยาการ')) {
        $starterTags = ['ปัญญาประดิษฐ์ (AI)', 'Machine Learning', 'วิศวกรรมซอฟต์แวร์', 'ฐานข้อมูล', 'ความมั่นคงปลอดภัยไซเบอร์', 'IoT'];
    } elseif (str_contains($facultyLower, 'บริหาร') || str_contains($facultyLower, 'business') || str_contains($facultyLower, 'เศรษฐ') || str_contains($facultyLower, 'econ')) {
        $starterTags = ['การตลาดดิจิทัล', 'การเงินและการลงทุน', 'ผู้ประกอบการ', 'กลยุทธ์ธุรกิจ', 'เศรษฐศาสตร์ประยุกต์', 'การวิเคราะห์ข้อมูลธุรกิจ'];
    } elseif (str_contains($facultyLower, 'แพทย์') || str_contains($facultyLower, 'พยาบาล') || str_contains($facultyLower, 'med') || str_contains($facultyLower, 'health') || str_contains($facultyLower, 'เภสัช')) {
        $starterTags = ['สาธารณสุข', 'การแพทย์สมัยใหม่', 'ชีววิทยาการแพทย์', 'เภสัชวิทยา', 'ระบาดวิทยา', 'การพยาบาล'];
    } elseif (str_contains($facultyLower, 'นิติ') || str_contains($facultyLower, 'law') || str_contains($facultyLower, 'รัฐศาสตร์')) {
        $starterTags = ['กฎหมายเทคโนโลยี', 'กฎหมายธุรกิจ', 'รัฐประศาสนศาสตร์', 'นโยบายสาธารณะ', 'สิทธิมนุษยชน', 'กฎหมายระหว่างประเทศ'];
    } elseif (str_contains($facultyLower, 'ครุ') || str_contains($facultyLower, 'ศึกษา') || str_contains($facultyLower, 'educat')) {
        $starterTags = ['เทคโนโลยีการศึกษา', 'การพัฒนาหลักสูตร', 'จิตวิทยาการศึกษา', 'การวิจัยทางการศึกษา', 'การเรียนรู้เชิงรุก'];
    }
}
?>
<!DOCTYPE html>
<html lang="<?= $e($activeLocale) ?>" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e(($title ?? 'AI Library OPAC') . ' | AI Library OPAC') ?></title>
    <meta name="csrf-token" content="<?= $e($csrfToken ?? '') ?>">
    <meta name="app-base-url" content="<?= $e($base) ?>">
    <meta name="description" content="ระบบสืบค้นและแนะนำหนังสือห้องสมุดอัจฉริยะ (Next-Gen AI OPAC)">
    <?php foreach ($headMetaTags as $metaTag): ?>
        <?php if (is_array($metaTag) && !empty($metaTag['name']) && isset($metaTag['content']) && (string) $metaTag['content'] !== ''): ?>
            <meta name="<?= $e($metaTag['name']) ?>" content="<?= $e($metaTag['content']) ?>">
        <?php endif; ?>
    <?php endforeach; ?>

    <!-- Prevent Light/Dark FOUC -->
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('opac_theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-bs-theme', saved);
                } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.setAttribute('data-bs-theme', 'dark');
                }
            } catch (err) {}
        })();
    </script>

    <!-- Google Fonts: IBM Plex Sans Thai & Noto Sans Thai -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&family=Noto+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Bootstrap 5.3 & Bootstrap Icons CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <?php foreach ($styles as $styleUrl): ?>
        <link href="<?= $e($styleUrl) ?>" rel="stylesheet">
    <?php endforeach; ?>

    <!-- Custom Design System -->
    <link href="<?= $e(isset($assetUrl) ? $assetUrl('/assets/css/app.css') : ($base . '/assets/css/app.css')) ?>" rel="stylesheet">
</head>
<body>
    <!-- Kiosk Mode Top Status Bar (shown automatically in Kiosk Mode) -->
    <div id="opacKioskBar" class="opac-kiosk-bar d-none d-print-none" role="region" aria-label="Library Kiosk Mode">
        <div class="container-xl d-flex flex-wrap align-items-center justify-content-between gap-2 py-2">
            <div class="d-flex align-items-center gap-2">
                <span class="badge text-bg-warning text-dark fw-bold"><i class="bi bi-display me-1"></i>KIOSK MODE</span>
                <span class="small fw-medium d-none d-sm-inline">โหมดเครื่องสืบค้นประจำห้องสมุด</span>
                <a href="<?= $e($base . '/kiosk') ?>" class="btn btn-light btn-sm rounded-pill px-3 fw-semibold">
                    <i class="bi bi-house-door me-1"></i>ค้นหาใหม่
                </a>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="small opacity-75">รีเซ็ตอัตโนมัติใน <strong id="opacKioskTimer" class="font-monospace">2:00</strong></span>
                <button type="button" id="opacKioskResetNowBtn" class="btn btn-outline-light btn-sm rounded-pill px-2">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>รีเซ็ต
                </button>
                <button type="button" id="opacKioskExitBtn" class="btn btn-outline-light btn-sm rounded-pill px-2" title="ออกจากโหมด Kiosk">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- Kiosk Inactivity Warning Modal -->
    <div class="modal fade" id="opacKioskWarnModal" data-bs-backdrop="static" tabindex="-1" aria-labelledby="opacKioskWarnModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content text-center">
                <div class="modal-body p-4">
                    <i class="bi bi-hourglass-split display-4 text-warning d-block mb-2"></i>
                    <h5 class="fw-bold mb-2" id="opacKioskWarnModalLabel">คุณยังใช้งานอยู่หรือไม่?</h5>
                    <p class="text-body-secondary mb-3">
                        ระบบจะล้างข้อมูลและกลับสู่หน้าแรกเครื่องสืบค้นอัตโนมัติใน <strong id="opacKioskWarnSeconds" class="fs-5 text-danger">15</strong> วินาที
                    </p>
                    <button type="button" id="opacKioskStayBtn" class="btn btn-primary btn-lg rounded-pill px-5 fw-bold">
                        <i class="bi bi-hand-index-thumb me-1"></i>แตะเพื่อใช้งานต่อ
                    </button>
                </div>
            </div>
        </div>
    </div>
<?php
    $isHomeActive = $active === 'home';
    $isCourseReservesActive = $active === 'course_reserves' || $active === 'course-reserves';
    $isSerialsActive = $active === 'serials';
    $isResourcesActive = $isCourseReservesActive || $isSerialsActive;
    $isListsActive = $active === 'lists' || $active === 'reading_lists';
    $isMyLibraryActive = in_array($active, ['member', 'checkouts', 'holds', 'suggestions', 'lists', 'reading_lists', 'bookmarks', 'interests', 'history'], true);
?>
    <!-- Top Responsive Navigation Bar -->
    <nav class="navbar navbar-expand-lg opac-navbar sticky-top">
        <div class="container-xl">
            <a class="navbar-brand opac-brand" href="<?= $e($base . '/') ?>">
                <span class="opac-brand-icon" aria-hidden="true"><i class="bi bi-book-half"></i></span>
                <span><?= $e($tr('nav.brand', 'AI Library OPAC', 'AI Library OPAC')) ?></span>
            </a>

            <button class="navbar-toggler border-0 shadow-none" type="button" data-bs-toggle="collapse" data-bs-target="#opacMainNav" aria-controls="opacMainNav" aria-expanded="false" aria-label="<?= $e($activeLocale === 'en' ? 'Toggle navigation' : 'สลับเมนูนำทาง') ?>">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="opacMainNav">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0 ms-lg-3 gap-1">
                    <!-- 1. Home / Search -->
                    <li class="nav-item">
                        <a class="nav-link opac-nav-link <?= $isHomeActive ? 'active' : '' ?>" href="<?= $e($base . '/') ?>" <?= $isHomeActive ? 'aria-current="page"' : '' ?>>
                            <i class="bi bi-search"></i><span><?= $e($tr('nav.search', 'สืบค้น', 'Search')) ?></span>
                        </a>
                    </li>

                    <!-- 2. Resources & Services Dropdown -->
                    <li class="nav-item dropdown">
                        <a
                            class="nav-link opac-nav-link dropdown-toggle <?= $isResourcesActive ? 'active' : '' ?>"
                            href="#"
                            id="opacResourcesDropdown"
                            role="button"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                        >
                            <i class="bi bi-grid-3x3-gap"></i><span><?= $e($tr('nav.resources', 'ทรัพยากรและบริการ', 'Resources & Services')) ?></span>
                        </a>
                        <ul class="dropdown-menu opac-dropdown-menu opac-dropdown-menu-wide" aria-labelledby="opacResourcesDropdown">
                            <li>
                                <a class="dropdown-item opac-dropdown-item <?= $isCourseReservesActive ? 'active' : '' ?>" href="<?= $e($base . '/course-reserves') ?>">
                                    <span class="opac-dropdown-icon"><i class="bi bi-mortarboard"></i></span>
                                    <span class="opac-dropdown-text">
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.course_reserves', 'หนังสือสำรองรายวิชา', 'Course Reserves')) ?></span>
                                        <span class="opac-dropdown-sub"><?= $e($tr('nav.course_reserves_desc', 'รายชื่อหนังสือประกอบการเรียนแต่ละวิชา', 'Required & recommended course readings')) ?></span>
                                    </span>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item opac-dropdown-item <?= $isSerialsActive ? 'active' : '' ?>" href="<?= $e($base . '/serials') ?>">
                                    <span class="opac-dropdown-icon"><i class="bi bi-journals"></i></span>
                                    <span class="opac-dropdown-text">
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.serials', 'วารสารห้องสมุด', 'Library Serials')) ?></span>
                                        <span class="opac-dropdown-sub"><?= $e($tr('nav.serials_desc', 'วารสารวิชาการและฉบับล่าสุดในห้องสมุด', 'Academic journals & latest issues')) ?></span>
                                    </span>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item opac-dropdown-item <?= $active === 'kiosk' ? 'active' : '' ?>" href="<?= $e($base . '/kiosk') ?>">
                                    <span class="opac-dropdown-icon"><i class="bi bi-display"></i></span>
                                    <span class="opac-dropdown-text">
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.kiosk', 'โหมดเครื่องสืบค้น (Kiosk)', 'Library Kiosk Mode')) ?></span>
                                        <span class="opac-dropdown-sub"><?= $e($tr('nav.kiosk_desc', 'หน้าจอสำหรับเครื่องสืบค้นในห้องสมุดพร้อมรีเซ็ตอัตโนมัติ', 'Touch-friendly in-library terminal with auto-reset')) ?></span>
                                    </span>
                                </a>
                            </li>
                            <li><hr class="dropdown-divider my-2"></li>
                            <li>
                                <a class="dropdown-item opac-dropdown-item <?= $active === 'ai_reading_pack' ? 'active' : '' ?>" href="<?= $e($base . '/ai-reading-pack') ?>">
                                    <span class="opac-dropdown-icon opac-dropdown-icon-accent"><i class="bi bi-magic"></i></span>
                                    <span class="opac-dropdown-text">
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.ai_reading_pack', 'จัดชุดหนังสือ AI (Reading Pack)', 'AI Reading Pack Generator')) ?></span>
                                        <span class="opac-dropdown-sub"><?= $e($tr('nav.ai_reading_pack_desc', 'สร้างชุดหนังสือจากหัวข้อวิจัยหรือ Course Syllabus', 'Curate catalog books from a research topic or syllabus')) ?></span>
                                    </span>
                                </a>
                            </li>
                            <li>
                                <button
                                    type="button"
                                    class="dropdown-item opac-dropdown-item"
                                    data-bs-toggle="offcanvas"
                                    data-bs-target="#opacAiChatDrawer"
                                    aria-controls="opacAiChatDrawer"
                                >
                                    <span class="opac-dropdown-icon opac-dropdown-icon-accent"><i class="bi bi-stars"></i></span>
                                    <span class="opac-dropdown-text">
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.ai_librarian', 'ผู้ช่วยบรรณารักษ์ AI', 'AI Librarian Assistant')) ?></span>
                                        <span class="opac-dropdown-sub"><?= $e($tr('nav.ai_librarian_desc', 'ถาม-ตอบและค้นหาหนังสือด้วยภาษาธรรมชาติ', 'Ask questions & discover books naturally')) ?></span>
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </li>

                    <!-- 3. My Library Dropdown (Logged-in Users) -->
                    <?php if ($currentUser !== null): ?>
                        <li class="nav-item dropdown">
                            <a
                                class="nav-link opac-nav-link dropdown-toggle <?= $isMyLibraryActive ? 'active' : '' ?>"
                                href="#"
                                id="opacMyLibraryDropdown"
                                role="button"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                            >
                                <i class="bi bi-bookmarks"></i><span><?= $e($tr('nav.my_library', 'ห้องสมุดของฉัน', 'My Library')) ?></span>
                            </a>
                            <ul class="dropdown-menu opac-dropdown-menu opac-dropdown-menu-library" aria-labelledby="opacMyLibraryDropdown">
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'member' ? 'active' : '' ?>" href="<?= $e($base . '/member/dashboard') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-grid-1x2"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.member_dashboard', 'แดชบอร์ดสมาชิก', 'Member Dashboard')) ?></span>
                                    </a>
                                </li>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li class="dropdown-header opac-dropdown-header"><?= $e($tr('nav.group_circulation', 'การยืมและการจอง', 'Loans & Holds')) ?></li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'checkouts' ? 'active' : '' ?>" href="<?= $e($base . '/member/checkouts') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-journal-bookmark-fill"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.checkouts', 'รายการที่กำลังยืม', 'Current Checkouts')) ?></span>
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'holds' ? 'active' : '' ?>" href="<?= $e($base . '/member/holds') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-calendar-check"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.holds', 'รายการจองหนังสือ', 'My Holds')) ?></span>
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'suggestions' ? 'active' : '' ?>" href="<?= $e($base . '/member/suggestions') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-bag-plus"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.suggestions', 'เสนอซื้อหนังสือ', 'Purchase Suggestions')) ?></span>
                                    </a>
                                </li>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li class="dropdown-header opac-dropdown-header"><?= $e($tr('nav.group_collections', 'รายการและประวัติ', 'Lists & History')) ?></li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $isListsActive ? 'active' : '' ?>" href="<?= $e($base . '/member/lists') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-collection"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.reading_lists', 'รายการอ่านของฉัน', 'My Reading Lists')) ?></span>
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'bookmarks' ? 'active' : '' ?>" href="<?= $e($base . '/member/bookmarks') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-bookmark-heart"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.bookmarks', 'หนังสือที่บันทึกไว้', 'Saved Books')) ?></span>
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'interests' ? 'active' : '' ?>" href="<?= $e($base . '/member/interests') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-tags"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.interests', 'หัวข้อที่สนใจ', 'Interests')) ?></span>
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'history' ? 'active' : '' ?>" href="<?= $e($base . '/member/history') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-clock-history"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.history', 'ประวัติการสืบค้น', 'Search History')) ?></span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                    <?php endif; ?>
                </ul>

                <!-- Right Utility Controls -->
                <div class="d-flex align-items-center gap-2 flex-nowrap mt-2 mt-lg-0 opac-nav-utils">
                    <button
                        type="button"
                        class="btn btn-outline-primary btn-sm rounded-pill px-3 text-nowrap d-inline-flex align-items-center gap-1"
                        data-bs-toggle="offcanvas"
                        data-bs-target="#opacAiChatDrawer"
                        aria-controls="opacAiChatDrawer"
                    >
                        <i class="bi bi-stars"></i><span><?= $e($tr('nav.ai_assistant', 'ผู้ช่วย AI', 'AI Assistant')) ?></span>
                    </button>

                    <button
                        type="button"
                        id="opacCartNavBtn"
                        class="btn btn-outline-secondary btn-sm rounded-circle position-relative opac-nav-icon-btn"
                        data-bs-toggle="offcanvas"
                        data-bs-target="#opacBookCartDrawer"
                        aria-controls="opacBookCartDrawer"
                        title="<?= $e($tr('cart.title', 'ตะกร้าหนังสือ (Book Cart)', 'Book Cart')) ?>"
                        aria-label="<?= $e($tr('cart.title', 'ตะกร้าหนังสือ', 'Book Cart')) ?>"
                    >
                        <i class="bi bi-cart3"></i>
                        <span id="opacCartBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary d-none" style="font-size: 0.62rem;">0</span>
                    </button>

                    <?php if ($currentUser !== null): ?>
                        <!-- Member Notification Bell Dropdown -->
                        <div class="dropdown">
                            <button
                                type="button"
                                id="opacNotifBellBtn"
                                class="btn btn-outline-secondary btn-sm rounded-circle position-relative opac-nav-icon-btn"
                                data-bs-toggle="dropdown"
                                data-bs-auto-close="outside"
                                aria-expanded="false"
                                aria-label="<?= $e($activeLocale === 'en' ? 'New book notifications' : 'การแจ้งเตือนหนังสือใหม่') ?>"
                                title="<?= $e($activeLocale === 'en' ? 'New book notifications' : 'การแจ้งเตือนหนังสือใหม่') ?>"
                            >
                                <i class="bi bi-bell-fill"></i>
                                <span id="opacNotifBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none" style="font-size: 0.62rem;">0</span>
                            </button>
                            <div class="dropdown-menu dropdown-menu-end opac-dropdown-menu p-0" style="width: min(340px, 92vw);" aria-labelledby="opacNotifBellBtn">
                                <div class="d-flex align-items-center justify-content-between px-3 py-2 border-bottom">
                                    <span class="fw-semibold small"><i class="bi bi-bell me-1 text-primary"></i><?= $e($activeLocale === 'en' ? 'New Book Alerts' : 'แจ้งเตือนหนังสือใหม่') ?></span>
                                    <button type="button" id="opacNotifMarkAllBtn" class="btn btn-link btn-sm p-0 text-decoration-none small"><?= $e($activeLocale === 'en' ? 'Mark all read' : 'อ่านทั้งหมด') ?></button>
                                </div>
                                <div id="opacNotifList" class="list-group list-group-flush" style="max-height: 20rem; overflow-y: auto;">
                                    <div class="p-3 text-center text-body-secondary small"><?= $e($activeLocale === 'en' ? 'Loading notifications...' : 'กำลังโหลดการแจ้งเตือน...') ?></div>
                                </div>
                                <div class="px-3 py-2 border-top text-center">
                                    <a href="<?= $e($base . '/member/interests') ?>" class="small text-decoration-none"><?= $e($activeLocale === 'en' ? 'Manage alert topics' : 'จัดการหัวข้อแจ้งเตือน') ?></a>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- TH / EN Language Switcher -->
                    <div class="btn-group btn-group-sm opac-locale-group" role="group" id="opacLocaleSwitcher" aria-label="<?= $e($tr('nav.language', 'สลับภาษา', 'Switch language')) ?>">
                        <button type="button" class="btn <?= $activeLocale === 'th' ? 'btn-primary' : 'btn-outline-secondary' ?> px-2" data-set-locale="th" aria-pressed="<?= $activeLocale === 'th' ? 'true' : 'false' ?>">TH</button>
                        <button type="button" class="btn <?= $activeLocale === 'en' ? 'btn-primary' : 'btn-outline-secondary' ?> px-2" data-set-locale="en" aria-pressed="<?= $activeLocale === 'en' ? 'true' : 'false' ?>">EN</button>
                    </div>

                    <button type="button" id="opacThemeToggle" class="btn btn-outline-secondary btn-sm rounded-circle opac-nav-icon-btn" title="<?= $e($tr('nav.theme_toggle', 'สลับโหมดสว่าง/มืด', 'Toggle light/dark mode')) ?>" aria-label="<?= $e($tr('nav.theme_toggle', 'สลับโหมดสว่าง/มืด', 'Toggle light/dark mode')) ?>">
                        <i id="opacThemeIcon" class="bi bi-moon-stars-fill"></i>
                    </button>

                    <?php if ($currentUser !== null): ?>
                        <div class="dropdown">
                            <button
                                class="btn btn-primary btn-sm rounded-pill px-3 dropdown-toggle d-inline-flex align-items-center gap-1 text-nowrap"
                                type="button"
                                id="opacAccountDropdown"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                            >
                                <i class="bi bi-person-circle"></i>
                                <span class="text-truncate" style="max-width: 7.5rem;"><?= $e($currentUser['full_name'] ?? $currentUser['username'] ?? 'Member') ?></span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end opac-dropdown-menu" style="min-width: 15.5rem;" aria-labelledby="opacAccountDropdown">
                                <li class="px-3 py-2 border-bottom mb-1">
                                    <div class="fw-semibold small"><?= $e($currentUser['full_name'] ?? '') ?></div>
                                    <div class="text-body-secondary" style="font-size: 0.78rem;">
                                        <?= $e($currentUser['username'] ?? '') ?>
                                        <span class="badge text-bg-secondary ms-1"><?= $e(strtoupper($userRole)) ?></span>
                                    </div>
                                    <?php if (!empty($currentUser['faculty'])): ?>
                                        <div class="text-body-secondary mt-1" style="font-size: 0.75rem;">
                                            <i class="bi bi-building me-1"></i><?= $e($currentUser['faculty']) ?>
                                        </div>
                                    <?php endif; ?>
                                </li>
                                <li>
                                    <a class="dropdown-item opac-dropdown-item <?= $active === 'member' ? 'active' : '' ?>" href="<?= $e($base . '/member/dashboard') ?>">
                                        <span class="opac-dropdown-icon"><i class="bi bi-grid-1x2"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.member_dashboard', 'แดชบอร์ดสมาชิก', 'Member Dashboard')) ?></span>
                                    </a>
                                </li>
                                <?php if ($userRole === 'admin'): ?>
                                    <li>
                                        <a class="dropdown-item opac-dropdown-item <?= $active === 'admin' ? 'active' : '' ?>" href="<?= $e($base . '/admin/dashboard') ?>">
                                            <span class="opac-dropdown-icon opac-dropdown-icon-accent"><i class="bi bi-shield-lock"></i></span>
                                            <span class="opac-dropdown-title"><?= $e($tr('nav.admin_panel', 'แผงควบคุมผู้ดูแลระบบ', 'Admin Dashboard')) ?></span>
                                        </a>
                                    </li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li>
                                    <button type="button" id="opacLogoutBtn" class="dropdown-item opac-dropdown-item text-danger">
                                        <span class="opac-dropdown-icon opac-dropdown-icon-danger"><i class="bi bi-box-arrow-right"></i></span>
                                        <span class="opac-dropdown-title"><?= $e($tr('nav.logout', 'ออกจากระบบ', 'Sign Out')) ?></span>
                                    </button>
                                </li>
                            </ul>
                        </div>
                    <?php else: ?>
                        <a href="<?= $e($base . '/login') ?>" class="btn btn-primary btn-sm rounded-pill px-3 text-nowrap <?= $active === 'login' ? 'active' : '' ?>">
                            <i class="bi bi-box-arrow-in-right me-1"></i><?= $e($tr('nav.login', 'เข้าสู่ระบบ', 'Sign In')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </nav>

    <!-- Page Content -->
    <main>
        <?= $content ?>
    </main>

    <!-- Footer -->
    <footer class="opac-footer py-4 mt-5">
        <div class="container">
            <div class="row align-items-center gy-2">
                <div class="col-md-7">
                    <div class="fw-semibold text-body">AI-Powered Library Discovery &amp; Recommendation System</div>
                    <div class="small"><?= $e($tr('footer.subtitle', 'ระบบสืบค้นทรัพยากรสารสนเทศอัจฉริยะ (Hybrid Semantic + FULLTEXT Search & Strict Catalog RAG)', 'Intelligent Library Discovery System (Hybrid Semantic + FULLTEXT Search & Strict Catalog RAG)')) ?></div>
                </div>
                <div class="col-md-5 text-md-end small">
                    <span><?= $e($tr('footer.note', 'อ้างอิงเฉพาะฐานข้อมูลบรรณานุกรมห้องสมุดจริง 100%', '100% grounded in verified library catalog records')) ?></span>
                </div>
            </div>
        </div>
    </footer>

    <!-- Floating AI Chat Drawer Trigger -->
    <button type="button" class="btn btn-primary opac-ai-fab" data-bs-toggle="offcanvas" data-bs-target="#opacAiChatDrawer" aria-controls="opacAiChatDrawer">
        <i class="bi bi-stars"></i>
        <span><?= $e($tr('ai.fab', 'ถามผู้ช่วย AI', 'Ask AI Librarian')) ?></span>
    </button>

    <!-- AI Chat Offcanvas Drawer -->
    <div class="offcanvas offcanvas-end opac-ai-drawer" tabindex="-1" id="opacAiChatDrawer" aria-labelledby="opacAiChatDrawerLabel">
        <div class="offcanvas-header border-bottom">
            <div>
                <h5 class="offcanvas-title fw-bold mb-0 d-flex align-items-center gap-2" id="opacAiChatDrawerLabel">
                    <i class="bi bi-stars text-primary"></i>
                    <span>ผู้ช่วยบรรณารักษ์ AI</span>
                </h5>
                <div class="text-body-secondary" style="font-size: 0.78rem;">Strict RAG &middot; อ้างอิงเฉพาะหนังสือในห้องสมุดเท่านั้น</div>
            </div>
            <div class="d-flex align-items-center gap-1">
                <button type="button" id="opacAiChatClearBtn" class="btn btn-sm btn-outline-secondary" title="เริ่มบทสนทนาใหม่">
                    <i class="bi bi-arrow-counterclockwise"></i>
                </button>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="ปิด"></button>
            </div>
        </div>
        <div class="offcanvas-body d-flex flex-column p-0">
            <div id="opacAiChatMessages" class="opac-ai-messages" aria-live="polite">
                <div class="opac-chat-bubble opac-chat-bubble-ai">
                    <div class="fw-semibold mb-1"><i class="bi bi-stars text-primary me-1"></i>สวัสดีครับ มีหนังสือหรือหัวข้ออะไรให้ช่วยค้นหาไหมครับ?</div>
                    <div class="small text-body-secondary mb-2">คำตอบทั้งหมดจะตรวจสอบและอ้างอิงเฉพาะรายการหนังสือที่มีอยู่จริงในฐานข้อมูลห้องสมุด พร้อมลิงก์ดูรายละเอียดและสถานะบนชั้น</div>
                    <div class="d-flex flex-wrap gap-1">
                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" data-ai-prompt="แนะนำหนังสือด้านปัญญาประดิษฐ์และการเรียนรู้ของเครื่อง">AI &amp; Machine Learning</button>
                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" data-ai-prompt="มีหนังสือเกี่ยวกับการบริหารจัดการและการตลาดไหม">การบริหารและการตลาด</button>
                    </div>
                </div>
            </div>

            <form id="opacAiChatForm" class="p-3 border-top bg-body" autocomplete="off">
                <div class="input-group">
                    <input type="text" id="opacAiChatInput" class="form-control" placeholder="พิมพ์คำถาม เช่น หาหนังสือเกี่ยวกับ..." maxlength="500" required>
                    <button type="submit" id="opacAiChatSendBtn" class="btn btn-primary" aria-label="ส่งคำถาม">
                        <i class="bi bi-send-fill"></i>
                    </button>
                    <button type="button" id="opacAiChatStopBtn" class="btn btn-danger d-none" aria-label="หยุดการสร้างคำตอบ">
                        <i class="bi bi-stop-fill"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Book Cart Offcanvas Drawer -->
    <div class="offcanvas offcanvas-end opac-cart-drawer" tabindex="-1" id="opacBookCartDrawer" aria-labelledby="opacBookCartDrawerLabel">
        <div class="offcanvas-header border-bottom">
            <div>
                <h5 class="offcanvas-title fw-bold mb-0 d-flex align-items-center gap-2" id="opacBookCartDrawerLabel">
                    <i class="bi bi-cart3 text-primary"></i>
                    <span><?= $e($tr('cart.title', 'ตะกร้าหนังสือ (Book Cart)', 'Book Cart')) ?></span>
                </h5>
                <div class="text-body-secondary" style="font-size: 0.78rem;">
                    <?= $e($tr('cart.selected_prefix', 'เลือกไว้ทั้งหมด', 'Selected')) ?> <span id="opacCartCountLabel">0</span> <?= $e($tr('cart.selected_suffix', 'รายการ (บันทึกในเบราว์เซอร์)', 'items (saved locally)')) ?>
                </div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="ปิด"></button>
        </div>
        <div class="offcanvas-body d-flex flex-column p-0">
            <div id="opacCartItemsList" class="list-group list-group-flush flex-grow-1 overflow-auto"></div>
            <div id="opacCartDrawerFooter" class="p-3 border-top bg-body d-none">
                <div class="d-grid gap-2">
                    <button type="button" id="opacCartAiCompareBtn" class="btn btn-success btn-sm fw-semibold d-none">
                        <i class="bi bi-layout-split me-1"></i>เปรียบเทียบหนังสือด้วย AI (2–4 เล่ม)
                    </button>
                    <button type="button" id="opacCartExportModalBtn" class="btn btn-primary btn-sm fw-semibold">
                        <i class="bi bi-quote me-1"></i>ส่งออกบรรณานุกรม (APA / MLA / Chicago / IEEE)
                    </button>
                    <div class="btn-group btn-group-sm" role="group" aria-label="ดาวน์โหลดไฟล์บรรณานุกรม">
                        <button type="button" id="opacCartExportBibtexBtn" class="btn btn-outline-primary">
                            <i class="bi bi-download me-1"></i>BibTeX (.bib)
                        </button>
                        <button type="button" id="opacCartExportRisBtn" class="btn btn-outline-primary">
                            <i class="bi bi-download me-1"></i>RIS (.ris)
                        </button>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" id="opacCartPrintBtn" class="btn btn-outline-secondary btn-sm flex-grow-1">
                            <i class="bi bi-printer me-1"></i>พิมพ์รายการ
                        </button>
                        <button type="button" id="opacCartClearBtn" class="btn btn-outline-danger btn-sm">
                            <i class="bi bi-trash me-1"></i>ล้างตะกร้า
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Reusable Batch Citation Export Modal -->
    <div class="modal fade" id="opacAiCompareModal" tabindex="-1" aria-labelledby="opacAiCompareModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="opacAiCompareModalLabel">
                            <i class="bi bi-stars text-primary me-1"></i>เปรียบเทียบหนังสือในตะกร้าด้วย AI (AI Book Comparator)
                        </h5>
                        <div class="small text-body-secondary">วิเคราะห์ความแตกต่าง ระดับความยาก ขอบเขตเนื้อหา และความเหมาะสมจากข้อมูลบรรณานุกรมจริง</div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                </div>
                <div class="modal-body" id="opacAiCompareBody" aria-live="polite">
                    <div class="text-center py-5 text-body-secondary small">
                        <div class="spinner-border text-primary mb-2" role="status"></div>
                        <div>กำลังให้ AI วิเคราะห์เปรียบเทียบหนังสือ...</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ปิด</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Reusable Batch Citation Export Modal -->
    <div class="modal fade" id="opacBatchCitationModal" tabindex="-1" aria-labelledby="opacBatchCitationModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="opacBatchCitationModalLabel">ส่งออกบรรณานุกรมทั้งหมด</h5>
                        <div id="opacBatchCitationCount" class="small text-body-secondary"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                </div>
                <div class="modal-body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div class="d-flex align-items-center gap-2">
                            <label for="opacBatchCitationFormat" class="form-label small fw-semibold mb-0">รูปแบบการอ้างอิง:</label>
                            <select id="opacBatchCitationFormat" class="form-select form-select-sm" style="width: auto;">
                                <option value="apa">APA 7th</option>
                                <option value="mla">MLA 9th</option>
                                <option value="chicago">Chicago</option>
                                <option value="ieee">IEEE</option>
                            </select>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" id="opacBatchCitationCopyBtn" class="btn btn-primary btn-sm">
                                <i class="bi bi-clipboard-check me-1"></i>คัดลอกทั้งหมด
                            </button>
                            <button type="button" id="opacBatchCitationBibBtn" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-download me-1"></i>BibTeX (.bib)
                            </button>
                            <button type="button" id="opacBatchCitationRisBtn" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-download me-1"></i>RIS (.ris)
                            </button>
                        </div>
                    </div>
                    <div id="opacBatchCitationLoading" class="d-none small text-body-secondary mb-2">
                        <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังสร้างรายการบรรณานุกรม...
                    </div>
                    <textarea id="opacBatchCitationOutput" class="form-control font-monospace small" rows="10" readonly aria-label="ผลลัพธ์บรรณานุกรม"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ปิด</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Reusable Star Rating Modal -->
    <div class="modal fade" id="opacRatingModal" tabindex="-1" aria-labelledby="opacRatingModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form id="opacRatingModalForm">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="opacRatingModalLabel">ให้คะแนนความพึงพอใจ</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="opacRatingTarget" value="search_result">
                        <input type="hidden" id="opacRatingBiblioId" value="">
                        <input type="hidden" id="opacRatingSearchLogId" value="">
                        <input type="hidden" id="opacRatingValue" value="5">

                        <div class="text-center mb-3">
                            <div class="small text-body-secondary mb-2">ความแม่นยำและประโยชน์ของผลลัพธ์ (1 - 5 ดาว)</div>
                            <div class="opac-stars-input" id="opacModalStars" role="radiogroup" aria-label="คะแนนดาว">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <button type="button" class="opac-star-btn active" data-star="<?= $i ?>" aria-label="<?= $i ?> ดาว">
                                        <i class="bi bi-star-fill"></i>
                                    </button>
                                <?php endfor; ?>
                            </div>
                        </div>

                        <div class="mb-2">
                            <label for="opacRatingComment" class="form-label small fw-medium">ความคิดเห็นเพิ่มเติม (ไม่บังคับ)</label>
                            <textarea id="opacRatingComment" class="form-control" rows="3" maxlength="500" placeholder="ช่วยแนะนำเพิ่มเติมเพื่อให้ระบบ AI เรียนรู้และค้นหาได้แม่นยำขึ้น..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">ยกเลิก</button>
                        <button type="submit" id="opacRatingSubmitBtn" class="btn btn-primary">
                            <i class="bi bi-send-check me-1"></i>ส่งคะแนน
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($needsOnboarding): ?>
        <!-- PDPA Consent & Cold-Start Onboarding Modal -->
        <div class="modal fade" id="opacOnboardingModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="opacOnboardingModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <form id="opacOnboardingForm">
                        <div class="modal-header border-bottom">
                            <div>
                                <h5 class="modal-title fw-bold" id="opacOnboardingModalLabel">
                                    <i class="bi bi-shield-check text-primary me-2"></i>ยินดีต้อนรับสู่ AI Library OPAC
                                </h5>
                                <div class="small text-body-secondary">ตั้งค่าความยินยอม PDPA และเลือกหัวข้อที่สนใจเพื่อรับคำแนะนำหนังสือเฉพาะคุณ</div>
                            </div>
                        </div>
                        <div class="modal-body">
                            <div class="p-3 rounded-3 mb-4 small" style="background-color: var(--opac-surface-subtle); border: 1px solid var(--opac-border);">
                                <div class="fw-semibold mb-1"><i class="bi bi-lock-fill text-primary me-1"></i>ประกาศคุ้มครองข้อมูลส่วนบุคคล (PDPA)</div>
                                <p class="text-body-secondary mb-2">
                                    ระบบห้องสมุดจะบันทึกประวัติการสืบค้น การเข้าชมหนังสือ การบันทึก และคะแนนประเมินของท่านเพื่อใช้สร้างคำแนะนำหนังสือเฉพาะบุคคลและแจ้งเตือนหนังสือใหม่
                                    ท่านสามารถดูหรือลบประวัติการสืบค้นของตนเองได้ตลอดเวลาที่หน้า <strong>ประวัติการค้นหา</strong> และข้อมูลที่นำไปเทรนโมเดล AI ส่วนกลางจะถูกทำ Anonymization ตัดข้อมูลระบุตัวตนออกทุกครั้ง
                                </p>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="opacPdpaAcceptCheck" required>
                                    <label class="form-check-label fw-semibold" for="opacPdpaAcceptCheck">
                                        ข้าพเจ้ารับทราบและยินยอมให้ประมวลผลข้อมูลเพื่อการสืบค้นและแนะนำหนังสือเฉพาะบุคคล
                                    </label>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold small">
                                    เลือกหัวข้อที่สนใจเริ่มต้น
                                    <?php if (!empty($currentUser['faculty'])): ?>
                                        <span class="text-body-secondary fw-normal">(แนะนำสำหรับคณะ <?= $e($currentUser['faculty']) ?>)</span>
                                    <?php endif; ?>
                                </label>
                                <div id="opacOnboardingChips" class="d-flex flex-wrap gap-2 mb-3">
                                    <?php foreach ($starterTags as $tag): ?>
                                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill opac-onboard-chip" data-keyword="<?= $e($tag) ?>">
                                            <i class="bi bi-plus-lg me-1"></i><?= $e($tag) ?>
                                        </button>
                                    <?php endforeach; ?>
                                </div>

                                <div class="input-group input-group-sm">
                                    <input type="text" id="opacOnboardingCustomInput" class="form-control" maxlength="120" placeholder="เพิ่มคีย์เวิร์ดความสนใจเพิ่มเติม เช่น Python, สถาปัตยกรรม, การแปล...">
                                    <button type="button" id="opacOnboardingAddChipBtn" class="btn btn-outline-secondary">เพิ่มหัวข้อ</button>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" id="opacOnboardingSubmitBtn" class="btn btn-primary fw-semibold px-4">
                                <i class="bi bi-check2-circle me-1"></i>บันทึกและเริ่มใช้งาน
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Bootstrap 5.3 JS Bundle & SweetAlert2 CDN -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <?php foreach ($externalScripts as $extUrl): ?>
        <script src="<?= $e($extUrl) ?>"></script>
    <?php endforeach; ?>

    <!-- Core App JS -->
    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/api.js') : ($base . '/assets/js/api.js')) ?>"></script>
    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/tracker.js') : ($base . '/assets/js/tracker.js')) ?>"></script>
    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/ai-chat.js') : ($base . '/assets/js/ai-chat.js')) ?>"></script>
    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/academic-tools.js') : ($base . '/assets/js/academic-tools.js')) ?>"></script>
    <?php if ($active === 'home'): ?>
        <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/discovery-hub.js') : ($base . '/assets/js/discovery-hub.js')) ?>"></script>
    <?php endif; ?>

    <!-- Reusable Rating Modal, Member Notification Bell & PDPA Onboarding Logic -->
    <script>
        (function () {
            'use strict';
            var api = window.OpacApi;
            var tracker = window.OpacTracker;

            // 1. Reusable Star Rating Modal
            var modalEl = document.getElementById('opacRatingModal');
            var form = document.getElementById('opacRatingModalForm');
            var starsWrap = document.getElementById('opacModalStars');
            var ratingInput = document.getElementById('opacRatingValue');
            var targetInput = document.getElementById('opacRatingTarget');
            var biblioInput = document.getElementById('opacRatingBiblioId');
            var searchLogInput = document.getElementById('opacRatingSearchLogId');
            var commentInput = document.getElementById('opacRatingComment');
            var titleEl = document.getElementById('opacRatingModalLabel');
            var submitBtn = document.getElementById('opacRatingSubmitBtn');

            if (modalEl && form && starsWrap) {
                function paintStars(val) {
                    ratingInput.value = String(val);
                    starsWrap.querySelectorAll('.opac-star-btn').forEach(function (btn) {
                        var s = parseInt(btn.getAttribute('data-star') || '0', 10);
                        btn.classList.toggle('active', s <= val);
                    });
                }

                starsWrap.querySelectorAll('.opac-star-btn').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        paintStars(parseInt(btn.getAttribute('data-star') || '5', 10));
                    });
                });

                window.opacOpenRatingModal = function (opts) {
                    var cfg = opts || {};
                    targetInput.value = cfg.feedback_target || 'search_result';
                    biblioInput.value = cfg.biblio_id ? String(cfg.biblio_id) : '';
                    searchLogInput.value = cfg.search_log_id ? String(cfg.search_log_id) : '';
                    commentInput.value = '';
                    titleEl.textContent = cfg.title || 'ให้คะแนนความพึงพอใจ';
                    paintStars(5);
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                };

                form.addEventListener('submit', async function (e) {
                    e.preventDefault();
                    if (!api) return;
                    submitBtn.disabled = true;
                    try {
                        var payload = {
                            feedback_target: targetInput.value || 'search_result',
                            rating: parseInt(ratingInput.value || '5', 10),
                            comment: commentInput.value.trim() || null
                        };
                        if (biblioInput.value) payload.biblio_id = parseInt(biblioInput.value, 10);
                        if (searchLogInput.value) payload.search_log_id = parseInt(searchLogInput.value, 10);

                        if (tracker && typeof tracker.submitRating === 'function') {
                            await tracker.submitRating(payload);
                        } else {
                            await api.post('/api/v1/ratings', payload);
                        }
                        api.toast('ขอบคุณสำหรับคะแนนประเมิน!', 'success');
                        var instance = bootstrap.Modal.getInstance(modalEl);
                        if (instance) instance.hide();
                    } catch (_) {
                        // Error toast handled by OpacApi
                    } finally {
                        submitBtn.disabled = false;
                    }
                });
            }

            // 2. Member Notification Bell
            var notifList = document.getElementById('opacNotifList');
            var notifBadge = document.getElementById('opacNotifBadge');
            var notifMarkAllBtn = document.getElementById('opacNotifMarkAllBtn');

            async function loadNotifications() {
                if (!api || !notifList) return;
                try {
                    var res = await api.get('/api/v1/member/notifications', null, { silent: true });
                    var d = res.data || {};
                    var items = Array.isArray(d.items) ? d.items : [];
                    var unread = Number(d.unread_count || 0);

                    if (notifBadge) {
                        notifBadge.textContent = unread > 99 ? '99+' : String(unread);
                        notifBadge.classList.toggle('d-none', unread <= 0);
                    }

                    if (items.length === 0) {
                        notifList.innerHTML = '<div class="p-3 text-center text-body-secondary small">ยังไม่มีการแจ้งเตือนหนังสือใหม่</div>';
                        return;
                    }

                    notifList.innerHTML = '';
                    items.slice(0, 10).forEach(function (item) {
                        var isRead = Number(item.is_read || 0) === 1;
                        var a = document.createElement('a');
                        a.href = item.biblio_id ? api.url('/books/' + Number(item.biblio_id)) : '#';
                        a.className = 'list-group-item list-group-item-action py-2 px-3 ' + (isRead ? 'text-body-secondary' : 'fw-medium');
                        a.innerHTML =
                            '<div class="d-flex justify-content-between align-items-start gap-2">' +
                            '<div class="small">' + api.escapeHtml(item.title || 'หนังสือใหม่') + '</div>' +
                            (!isRead ? '<span class="badge bg-primary rounded-pill" style="font-size:0.6rem;">ใหม่</span>' : '') +
                            '</div>' +
                            '<div class="text-body-secondary" style="font-size:0.75rem;">' + api.escapeHtml(item.message || '') + '</div>';

                        a.addEventListener('click', async function (ev) {
                            if (!item.biblio_id) ev.preventDefault();
                            if (!isRead && item.id) {
                                try {
                                    await api.patch('/api/v1/member/notifications', { id: Number(item.id) }, { silent: true });
                                } catch (_) {}
                            }
                        });
                        notifList.appendChild(a);
                    });
                } catch (_) {
                    notifList.innerHTML = '<div class="p-3 text-center text-body-secondary small">ไม่สามารถโหลดการแจ้งเตือนได้</div>';
                }
            }

            if (notifList) {
                loadNotifications();
                if (notifMarkAllBtn) {
                    notifMarkAllBtn.addEventListener('click', async function () {
                        try {
                            await api.patch('/api/v1/member/notifications', { mark_all: true }, { silent: true });
                            loadNotifications();
                            api.toast('ทำเครื่องหมายว่าอ่านแล้วทั้งหมด', 'success');
                        } catch (_) {}
                    });
                }
            }

            // 3. PDPA Consent & Cold-Start Onboarding Modal
            var onboardEl = document.getElementById('opacOnboardingModal');
            var onboardForm = document.getElementById('opacOnboardingForm');
            var chipsWrap = document.getElementById('opacOnboardingChips');
            var customInput = document.getElementById('opacOnboardingCustomInput');
            var addChipBtn = document.getElementById('opacOnboardingAddChipBtn');
            var pdpaCheck = document.getElementById('opacPdpaAcceptCheck');
            var onboardSubmit = document.getElementById('opacOnboardingSubmitBtn');

            if (onboardEl && onboardForm && chipsWrap) {
                var selectedKeywords = new Set();

                function bindChip(btn) {
                    btn.addEventListener('click', function () {
                        var kw = (btn.getAttribute('data-keyword') || '').trim();
                        if (!kw) return;
                        if (selectedKeywords.has(kw)) {
                            selectedKeywords.delete(kw);
                            btn.classList.remove('btn-primary');
                            btn.classList.add('btn-outline-primary');
                        } else {
                            selectedKeywords.add(kw);
                            btn.classList.remove('btn-outline-primary');
                            btn.classList.add('btn-primary');
                        }
                    });
                }

                chipsWrap.querySelectorAll('.opac-onboard-chip').forEach(bindChip);

                if (addChipBtn && customInput) {
                    addChipBtn.addEventListener('click', function () {
                        var val = customInput.value.trim();
                        if (!val) return;
                        customInput.value = '';
                        selectedKeywords.add(val);
                        var btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'btn btn-primary btn-sm rounded-pill opac-onboard-chip';
                        btn.setAttribute('data-keyword', val);
                        btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>' + api.escapeHtml(val);
                        bindChip(btn);
                        chipsWrap.appendChild(btn);
                    });
                }

                onboardForm.addEventListener('submit', async function (e) {
                    e.preventDefault();
                    if (!pdpaCheck || !pdpaCheck.checked) {
                        api.toast('กรุณายอมรับเงื่อนไข PDPA ก่อนเริ่มใช้งาน', 'warning');
                        return;
                    }
                    onboardSubmit.disabled = true;
                    try {
                        await api.post('/api/v1/auth/consent', {
                            accepted: true,
                            keywords: Array.from(selectedKeywords)
                        });
                        api.toast('บันทึกความยินยอมและหัวข้อที่สนใจเรียบร้อยแล้ว!', 'success');
                        var inst = bootstrap.Modal.getInstance(onboardEl);
                        if (inst) inst.hide();
                    } catch (_) {
                        onboardSubmit.disabled = false;
                    }
                });

                bootstrap.Modal.getOrCreateInstance(onboardEl).show();
            }

            // 4. TH / EN Locale Switcher (CSRF-safe POST /api/v1/preferences/locale)
            var localeSwitcher = document.getElementById('opacLocaleSwitcher');
            if (localeSwitcher && api) {
                localeSwitcher.querySelectorAll('[data-set-locale]').forEach(function (btn) {
                    btn.addEventListener('click', async function () {
                        var nextLocale = (btn.getAttribute('data-set-locale') || '').toLowerCase();
                        var currentLocale = (document.documentElement.lang || 'th').toLowerCase();
                        if ((nextLocale !== 'th' && nextLocale !== 'en') || nextLocale === currentLocale) {
                            return;
                        }
                        localeSwitcher.querySelectorAll('[data-set-locale]').forEach(function (b) {
                            b.disabled = true;
                        });
                        try {
                            await api.post('/api/v1/preferences/locale', { locale: nextLocale });
                            window.location.reload();
                        } catch (_) {
                            localeSwitcher.querySelectorAll('[data-set-locale]').forEach(function (b) {
                                b.disabled = false;
                            });
                        }
                    });
                });
            }
        })();
    </script>

    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/kiosk.js') : ($base . '/assets/js/kiosk.js')) ?>"></script>
    <?php foreach ($scripts as $scriptPath): ?>
        <script src="<?= $e(isset($assetUrl) ? $assetUrl($scriptPath) : ($base . $scriptPath)) ?>"></script>
    <?php endforeach; ?>
</body>
</html>
