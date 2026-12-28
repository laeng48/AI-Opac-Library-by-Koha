<?php

declare(strict_types=1);

/**
 * Unified Admin Portal Sidebar Layout
 *
 * @var string $title
 * @var string $content
 * @var string $csrfToken
 * @var string $baseUrl
 * @var array<string, mixed>|null $user
 * @var string $activeAdminNav
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$currentUser = is_array($user ?? null) ? $user : [];
$active = (string) ($activeAdminNav ?? 'dashboard');

$adminNavGroups = [
    [
        'id' => 'overview',
        'label' => 'ภาพรวมและวิเคราะห์',
        'items' => [
            ['key' => 'dashboard', 'href' => '/admin/dashboard', 'icon' => 'bi-speedometer2', 'label' => 'Analytics Dashboard'],
            ['key' => 'zero-results', 'href' => '/admin/zero-results', 'icon' => 'bi-search-heart', 'label' => 'Zero-Result Queries'],
        ],
    ],
    [
        'id' => 'catalog',
        'label' => 'ข้อมูลบรรณานุกรม & Koha',
        'items' => [
            ['key' => 'marc-import', 'href' => '/admin/marc-import', 'icon' => 'bi-cloud-arrow-up', 'label' => 'MARC 21 Import (.mrc)'],
            ['key' => 'koha-sync', 'href' => '/admin/koha-sync', 'icon' => 'bi-arrow-repeat', 'label' => 'Koha Auto-Sync'],
        ],
    ],
    [
        'id' => 'community',
        'label' => 'ชุมชนและผู้ใช้',
        'items' => [
            ['key' => 'community', 'href' => '/admin/community', 'icon' => 'bi-chat-square-heart', 'label' => 'ข่าว & รีวิว (Community)'],
            ['key' => 'suggestions', 'href' => '/admin/suggestions', 'icon' => 'bi-bag-check', 'label' => 'คำขอเสนอซื้อหนังสือ'],
            ['key' => 'users', 'href' => '/admin/users', 'icon' => 'bi-people', 'label' => 'จัดการผู้ใช้งาน (RBAC)'],
        ],
    ],
    [
        'id' => 'ai',
        'label' => 'ระบบ AI & อัปเดต',
        'items' => [
            ['key' => 'ai-training', 'href' => '/admin/ai-training', 'icon' => 'bi-cpu', 'label' => 'AI Training & Reranker'],
            ['key' => 'system', 'href' => '/admin/system', 'icon' => 'bi-hdd-rack', 'label' => 'System & AI Models'],
            ['key' => 'updates', 'href' => '/admin/system#systemUpdateManagerCard', 'icon' => 'bi-cloud-arrow-down', 'label' => 'อัปเดตระบบ (Updates)'],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="th" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e(($title ?? 'Admin') . ' | Admin AI OPAC') ?></title>
    <meta name="csrf-token" content="<?= $e($csrfToken ?? '') ?>">
    <meta name="app-base-url" content="<?= $e($base) ?>">
    <meta name="admin-user-id" content="<?= $e((string) ($currentUser['id'] ?? '')) ?>">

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

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&family=Noto+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="<?= $e(isset($assetUrl) ? $assetUrl('/assets/css/app.css') : ($base . '/assets/css/app.css')) ?>" rel="stylesheet">

    <style>
        .opac-admin-shell { display: flex; min-height: 100vh; }
        .opac-admin-sidebar {
            width: 264px;
            flex-shrink: 0;
            background-color: var(--opac-surface);
            border-right: 1px solid var(--opac-border);
        }
        .opac-admin-main { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; }
        .opac-admin-topbar {
            background-color: var(--opac-surface);
            border-bottom: 1px solid var(--opac-border);
            padding: 0.75rem 1.25rem;
        }
        .opac-admin-nav-link {
            display: flex;
            align-items: center;
            gap: 0.65rem;
            padding: 0.6rem 0.9rem;
            border-radius: 0.6rem;
            color: var(--opac-text-muted);
            font-weight: 500;
            font-size: 0.92rem;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .opac-admin-nav-link:hover,
        .opac-admin-nav-link.active {
            background-color: var(--opac-primary-soft);
            color: var(--opac-primary);
            text-decoration: none;
        }
        .opac-dropzone {
            border: 2px dashed var(--opac-border);
            border-radius: var(--opac-radius-lg);
            background-color: var(--opac-surface-subtle);
            padding: 2.25rem 1.25rem;
            text-align: center;
            cursor: pointer;
            transition: border-color 0.15s ease, background-color 0.15s ease;
        }
        .opac-dropzone.dragover {
            border-color: var(--opac-primary);
            background-color: var(--opac-primary-soft);
        }
    </style>
</head>
<body>
    <div class="opac-admin-shell">
        <!-- Desktop Sidebar -->
        <aside class="opac-admin-sidebar d-none d-lg-flex flex-column p-3">
            <a href="<?= $e($base . '/admin/dashboard') ?>" class="opac-brand mb-4 px-2">
                <span class="opac-brand-icon"><i class="bi bi-shield-lock-fill"></i></span>
                <div>
                    <div class="lh-1">AI OPAC Admin</div>
                    <div class="small fw-normal text-body-secondary" style="font-size: 0.72rem;">Intelligence Console</div>
                </div>
            </a>

            <nav class="d-flex flex-column gap-2 flex-grow-1" aria-label="เมนูผู้ดูแลระบบ">
                <?php foreach ($adminNavGroups as $group): ?>
                    <?php $collapseId = 'adminGroupDesktop_' . $group['id']; ?>
                    <div class="opac-admin-nav-group">
                        <button
                            type="button"
                            class="opac-admin-group-toggle"
                            data-bs-toggle="collapse"
                            data-bs-target="#<?= $e($collapseId) ?>"
                            aria-expanded="true"
                            aria-controls="<?= $e($collapseId) ?>"
                        >
                            <span><?= $e($group['label']) ?></span>
                            <i class="bi bi-chevron-down opac-admin-group-chevron" aria-hidden="true"></i>
                        </button>
                        <div class="collapse show" id="<?= $e($collapseId) ?>">
                            <div class="d-flex flex-column gap-1 mt-1">
                                <?php foreach ($group['items'] as $item): ?>
                                    <a class="opac-admin-nav-link <?= $active === $item['key'] ? 'active' : '' ?>" href="<?= $e($base . $item['href']) ?>" <?= $active === $item['key'] ? 'aria-current="page"' : '' ?>>
                                        <i class="bi <?= $e($item['icon']) ?>"></i><span><?= $e($item['label']) ?></span>
                                        <?php if ($item['key'] === 'updates'): ?>
                                            <span class="badge text-bg-danger rounded-pill ms-auto d-none opac-sys-update-nav-badge" style="font-size: 0.68rem;"></span>
                                        <?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </nav>

            <div class="pt-3 border-top">
                <a class="opac-admin-nav-link" href="<?= $e($base . '/') ?>">
                    <i class="bi bi-arrow-left-circle"></i><span>กลับไปหน้า OPAC</span>
                </a>
            </div>
        </aside>

        <!-- Mobile Offcanvas Sidebar -->
        <div class="offcanvas offcanvas-start" tabindex="-1" id="opacAdminMobileSidebar" aria-labelledby="opacAdminMobileSidebarLabel" style="width: 270px;">
            <div class="offcanvas-header border-bottom">
                <h5 class="offcanvas-title fw-bold" id="opacAdminMobileSidebarLabel">AI OPAC Admin</h5>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="ปิด"></button>
            </div>
            <div class="offcanvas-body d-flex flex-column gap-2">
                <?php foreach ($adminNavGroups as $group): ?>
                    <?php $mobileCollapseId = 'adminGroupMobile_' . $group['id']; ?>
                    <div class="opac-admin-nav-group">
                        <button
                            type="button"
                            class="opac-admin-group-toggle"
                            data-bs-toggle="collapse"
                            data-bs-target="#<?= $e($mobileCollapseId) ?>"
                            aria-expanded="true"
                            aria-controls="<?= $e($mobileCollapseId) ?>"
                        >
                            <span><?= $e($group['label']) ?></span>
                            <i class="bi bi-chevron-down opac-admin-group-chevron" aria-hidden="true"></i>
                        </button>
                        <div class="collapse show" id="<?= $e($mobileCollapseId) ?>">
                            <div class="d-flex flex-column gap-1 mt-1">
                                <?php foreach ($group['items'] as $item): ?>
                                    <a class="opac-admin-nav-link <?= $active === $item['key'] ? 'active' : '' ?>" href="<?= $e($base . $item['href']) ?>" <?= $active === $item['key'] ? 'aria-current="page"' : '' ?>>
                                        <i class="bi <?= $e($item['icon']) ?>"></i><span><?= $e($item['label']) ?></span>
                                        <?php if ($item['key'] === 'updates'): ?>
                                            <span class="badge text-bg-danger rounded-pill ms-auto d-none opac-sys-update-nav-badge" style="font-size: 0.68rem;"></span>
                                        <?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <hr class="my-2">
                <a class="opac-admin-nav-link" href="<?= $e($base . '/') ?>">
                    <i class="bi bi-arrow-left-circle"></i><span>กลับไปหน้า OPAC</span>
                </a>
            </div>
        </div>

        <!-- Main Content Area -->
        <div class="opac-admin-main">
            <header class="opac-admin-topbar d-flex align-items-center justify-content-between gap-2 sticky-top">
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#opacAdminMobileSidebar" aria-label="เปิดเมนูผู้ดูแลระบบ">
                        <i class="bi bi-list fs-5"></i>
                    </button>
                    <span class="fw-semibold"><?= $e($title ?? 'Admin Dashboard') ?></span>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <a
                        id="adminTopbarVersionBadge"
                        href="<?= $e($base . '/admin/system#systemUpdateManagerCard') ?>"
                        class="btn btn-outline-secondary btn-sm rounded-pill px-2 py-1 d-none d-md-inline-flex align-items-center gap-1 font-monospace"
                        style="font-size: 0.74rem;"
                        title="ตรวจสอบและอัปเดตเวอร์ชันระบบ"
                    >
                        <i class="bi bi-cloud-check"></i><span id="adminTopbarVersionText">v1.1.0</span>
                    </a>

                    <button type="button" id="opacThemeToggle" class="btn btn-outline-secondary btn-sm rounded-circle" style="width: 2.1rem; height: 2.1rem;" title="สลับโหมดสว่าง/มืด" aria-label="สลับโหมดสว่าง/มืด">
                        <i id="opacThemeIcon" class="bi bi-moon-stars-fill"></i>
                    </button>

                    <span class="small d-none d-sm-inline text-body-secondary">
                        <i class="bi bi-person-badge me-1"></i><?= $e($currentUser['full_name'] ?? $currentUser['username'] ?? 'Admin') ?>
                    </span>

                    <button type="button" id="opacLogoutBtn" class="btn btn-outline-danger btn-sm rounded-pill px-3">
                        <i class="bi bi-box-arrow-right me-1"></i>ออก
                    </button>
                </div>
            </header>

            <main class="p-3 p-md-4 flex-grow-1">
                <!-- WordPress-Style Global Admin Update Notification Banner -->
                <div id="adminGlobalUpdateBanner" class="alert alert-warning d-none align-items-center justify-content-between flex-wrap gap-2 mb-4 shadow-sm" role="alert">
                    <div class="d-flex align-items-center gap-2 small">
                        <i class="bi bi-cloud-arrow-down-fill fs-5 text-warning-emphasis"></i>
                        <span id="adminGlobalUpdateBannerText">พบอัปเดตเวอร์ชันใหม่ของ AI OPAC</span>
                    </div>
                    <a href="<?= $e($base . '/admin/system#systemUpdateManagerCard') ?>" class="btn btn-warning btn-sm rounded-pill fw-semibold px-3">
                        <i class="bi bi-rocket-takeoff me-1"></i>ดูรายละเอียด &amp; อัปเดตตอนนี้
                    </a>
                </div>

                <?= $content ?>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/api.js') : ($base . '/assets/js/api.js')) ?>"></script>
    <script src="<?= $e(isset($assetUrl) ? $assetUrl('/assets/js/admin-dashboard.js') : ($base . '/assets/js/admin-dashboard.js')) ?>"></script>
</body>
</html>
