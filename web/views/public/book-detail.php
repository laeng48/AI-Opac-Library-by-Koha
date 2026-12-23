<?php

declare(strict_types=1);

/**
 * Public Book Detail View
 *
 * @var string $baseUrl
 * @var array<string, mixed>|null $book
 * @var list<array<string, mixed>> $similarBooks
 * @var array<string, mixed>|null $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$currentUser = is_array($user ?? null) ? $user : null;
$similar = is_array($similarBooks ?? null) ? $similarBooks : [];

$decodeList = static function (mixed $raw): array {
    if (is_array($raw)) {
        return array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => trim($v) !== ''));
    }
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('strval', $decoded), static fn (string $v): bool => trim($v) !== ''));
        }
    }
    return [];
};
?>
<div class="container py-4">
    <!-- Breadcrumb -->
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb small mb-0">
            <li class="breadcrumb-item"><a href="<?= $e($base . '/') ?>">หน้าแรกสืบค้น</a></li>
            <li class="breadcrumb-item active" aria-current="page">รายละเอียดบรรณานุกรม</li>
        </ol>
    </nav>

    <?php if (!is_array($book)): ?>
        <div class="opac-card p-5 text-center">
            <i class="bi bi-journal-x display-4 text-body-secondary mb-3 d-block"></i>
            <h1 class="h4 fw-bold mb-2">ไม่พบรายการหนังสือที่ระบุ</h1>
            <p class="text-body-secondary mb-4">รายการบรรณานุกรมนี้อาจถูกลบหรือยังไม่ได้เผยแพร่ในฐานข้อมูลห้องสมุด</p>
            <a href="<?= $e($base . '/') ?>" class="btn btn-primary rounded-pill px-4">
                <i class="bi bi-arrow-left me-1"></i>กลับไปหน้าสืบค้น
            </a>
        </div>
    <?php else: ?>
        <?php
        $bookId = (int) ($book['id'] ?? 0);
        $additionalAuthors = $decodeList($book['additional_authors'] ?? null);
        $subjects = $decodeList($book['subjects'] ?? null);
        $avgRating = (float) ($book['avg_rating'] ?? 0.0);
        $ratingCount = (int) ($book['rating_count'] ?? 0);
        $ebookLinks = \App\Support\MarcLinkExtractor::extract($book['raw_marc_json'] ?? null);
        $isEbook = $ebookLinks !== [];

        $rawMarcFormatted = '';
        $rawMarcRaw = $book['raw_marc_json'] ?? null;
        if (is_string($rawMarcRaw) && trim($rawMarcRaw) !== '') {
            $decodedMarc = json_decode($rawMarcRaw, true);
            $rawMarcFormatted = is_array($decodedMarc)
                ? (string) json_encode($decodedMarc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : $rawMarcRaw;
        } elseif (is_array($rawMarcRaw)) {
            $rawMarcFormatted = (string) json_encode($rawMarcRaw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        ?>
        <div class="row g-4">
            <!-- Left / Main Metadata Column -->
            <div class="col-lg-8">
                <article class="opac-card p-4 mb-4">
                    <div class="row g-4">
                        <div class="col-sm-4 col-md-3 d-flex justify-content-center justify-content-sm-start">
                            <?php
                            $resolvedCoverUrl = !empty($book['cover_url'])
                                ? (string) $book['cover_url']
                                : (($bookId > 0 && (!empty($book['ils_biblio_id']) || !empty($book['isbn'])))
                                    ? ($base . '/api/v1/books/' . $bookId . '/cover?size=full')
                                    : '');
                            ?>
                            <?php if ($resolvedCoverUrl !== ''): ?>
                                <img
                                    src="<?= $e($resolvedCoverUrl) ?>"
                                    alt="<?= $e($book['title'] ?? 'ปกหนังสือ') ?>"
                                    class="opac-book-cover-lg"
                                    loading="lazy"
                                    onerror="this.classList.add('d-none');if(this.nextElementSibling)this.nextElementSibling.classList.remove('d-none');"
                                >
                                <div class="opac-book-cover-lg-placeholder d-none">
                                    <i class="bi bi-book fs-1 mb-2"></i>
                                    <div class="small fw-semibold"><?= $e($book['call_number'] ?? 'OPAC') ?></div>
                                </div>
                            <?php else: ?>
                                <div class="opac-book-cover-lg-placeholder">
                                    <i class="bi bi-book fs-1 mb-2"></i>
                                    <div class="small fw-semibold"><?= $e($book['call_number'] ?? 'OPAC') ?></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="col-sm-8 col-md-9">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                <?php if ($isEbook): ?>
                                    <span class="badge text-bg-info"><i class="bi bi-tablet me-1"></i>E-Book / ออนไลน์</span>
                                <?php endif; ?>
                                <?php if (!empty($book['language'])): ?>
                                    <span class="badge text-bg-secondary"><?= $e(strtoupper((string) $book['language'])) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($book['pub_year'])): ?>
                                    <span class="badge text-bg-light border text-body"><?= $e($book['pub_year']) ?></span>
                                <?php endif; ?>
                                <?php if ($ratingCount > 0): ?>
                                    <span class="badge text-bg-warning text-dark">
                                        <i class="bi bi-star-fill me-1"></i><?= $e(number_format($avgRating, 2)) ?> (<?= $e((string) $ratingCount) ?>)
                                    </span>
                                <?php endif; ?>
                            </div>

                            <h1 class="h3 fw-bold mb-1"><?= $e($book['title'] ?? '') ?></h1>
                            <?php if (!empty($book['subtitle'])): ?>
                                <p class="text-body-secondary fs-6 mb-3"><?= $e($book['subtitle']) ?></p>
                            <?php endif; ?>

                            <!-- Action Buttons -->
                            <div class="d-flex flex-wrap gap-2 my-3">
                                <?php if ($isEbook): ?>
                                    <a
                                        href="<?= $e($ebookLinks[0]['url']) ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="btn btn-success btn-sm rounded-pill px-3 fw-semibold"
                                    >
                                        <i class="bi bi-box-arrow-up-right me-1"></i><?= $e($ebookLinks[0]['label']) ?>
                                    </a>
                                <?php endif; ?>
                                <button
                                    type="button"
                                    id="opacBookmarkBtn"
                                    class="btn btn-outline-primary btn-sm rounded-pill px-3"
                                    data-biblio-id="<?= $e((string) $bookId) ?>"
                                    data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>"
                                >
                                    <i class="bi bi-bookmark-plus me-1"></i><span>บันทึกหนังสือ</span>
                                </button>
                                <button
                                    type="button"
                                    id="opacBookAskAiBtn"
                                    class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                    data-book-title="<?= $e($book['title'] ?? '') ?>"
                                >
                                    <i class="bi bi-stars me-1"></i>ถาม AI เกี่ยวกับเล่มนี้
                                </button>
                            </div>

                            <!-- Bibliographic Metadata Table -->
                            <dl class="row small mb-0 gy-2 pt-2 border-top">
                                <?php if (!empty($book['author'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">ผู้แต่งหลัก</dt>
                                    <dd class="col-sm-8 mb-0 fw-medium"><?= $e($book['author']) ?></dd>
                                <?php endif; ?>

                                <?php if ($additionalAuthors !== []): ?>
                                    <dt class="col-sm-4 text-body-secondary">ผู้แต่งร่วม</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e(implode('; ', $additionalAuthors)) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['call_number'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">เลขเรียกหนังสือ (Call No.)</dt>
                                    <dd class="col-sm-8 mb-0"><code class="fs-6"><?= $e($book['call_number']) ?></code></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['isbn'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">ISBN</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['isbn']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['publisher'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">สำนักพิมพ์ / พิมพลักษณ์</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['publisher']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['pub_year'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">ปีที่พิมพ์</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['pub_year']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['edition'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">ครั้งที่พิมพ์ (Edition)</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['edition']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['language'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">ภาษา</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['language']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($book['control_number'])): ?>
                                    <dt class="col-sm-4 text-body-secondary">Control Number</dt>
                                    <dd class="col-sm-8 mb-0"><?= $e($book['control_number']) ?></dd>
                                <?php endif; ?>
                            </dl>
                        </div>
                    </div>

                    <!-- Subjects -->
                    <?php if ($subjects !== []): ?>
                        <div class="mt-4 pt-3 border-top">
                            <h2 class="h6 fw-bold mb-2"><i class="bi bi-tags me-1 text-primary"></i>หัวเรื่อง (Subjects)</h2>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($subjects as $subj): ?>
                                    <a href="<?= $e($base . '/?subject=' . rawurlencode($subj)) ?>" class="opac-subject-badge">
                                        <?= $e($subj) ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Abstract -->
                    <?php if (!empty($book['abstract'])): ?>
                        <div class="mt-4 pt-3 border-top">
                            <h2 class="h6 fw-bold mb-2"><i class="bi bi-file-text me-1 text-primary"></i>สาระสังเขป (Abstract)</h2>
                            <p class="mb-0 text-body-secondary" style="white-space: pre-line;"><?= $e($book['abstract']) ?></p>
                        </div>
                    <?php endif; ?>
                </article>

                <!-- Similar Books Grid -->
                <section class="mb-4">
                    <h2 class="h5 fw-bold mb-3"><i class="bi bi-collection me-2 text-primary"></i>หนังสือที่เกี่ยวข้อง / คล้ายกัน</h2>
                    <?php if ($similar === []): ?>
                        <div class="opac-card p-4 text-body-secondary small">
                            ยังไม่มีรายการหนังสือที่เกี่ยวข้องในหมวดหัวเรื่องเดียวกัน
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($similar as $sim): ?>
                                <div class="col-md-6">
                                    <a href="<?= $e($base . '/books/' . (int) ($sim['id'] ?? 0)) ?>" class="opac-card opac-book-card p-3 d-block h-100 text-decoration-none text-body">
                                        <div class="fw-semibold mb-1"><?= $e($sim['title'] ?? '') ?></div>
                                        <div class="small text-body-secondary">
                                            <?= $e($sim['author'] ?? 'ไม่ระบุผู้แต่ง') ?>
                                            <?php if (!empty($sim['pub_year'])): ?>
                                                &middot; <?= $e($sim['pub_year']) ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($sim['call_number'])): ?>
                                            <div class="small text-primary mt-1"><code><?= $e($sim['call_number']) ?></code></div>
                                        <?php endif; ?>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <!-- Right Column: Real-Time ILS Availability + Star Rating Widget -->
            <div class="col-lg-4">
                <!-- Real-Time ILS Availability & E-Book Access Box -->
                <div class="opac-card p-4 mb-4" id="opacIlsAvailabilityBox" data-biblio-id="<?= $e((string) $bookId) ?>" data-has-ebook="<?= $isEbook ? '1' : '0' ?>">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h2 class="h6 fw-bold mb-0">
                            <i class="bi <?= $isEbook ? 'bi-tablet' : 'bi-building-check' ?> me-2 text-primary"></i><?= $isEbook ? 'การเข้าถึง E-Book &amp; สถานะตัวเล่ม' : 'สถานะหนังสือบนชั้น (Real-time ILS)' ?>
                        </h2>
                        <button type="button" id="opacRefreshIlsBtn" class="btn btn-sm btn-outline-secondary" title="ตรวจสอบสถานะใหม่">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                    </div>

                    <?php if ($isEbook): ?>
                        <div class="border border-info-subtle bg-info-subtle bg-opacity-25 rounded-3 p-3 mb-3">
                            <div class="small fw-bold text-body mb-2">
                                <i class="bi bi-link-45deg text-primary me-1"></i>ลิงก์เข้าถึง E-Book / เอกสารออนไลน์
                            </div>
                            <div class="d-grid gap-2">
                                <?php foreach ($ebookLinks as $link): ?>
                                    <a
                                        href="<?= $e($link['url']) ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="btn btn-success btn-sm fw-semibold text-start d-flex align-items-center justify-content-between gap-2"
                                    >
                                        <span class="text-truncate">
                                            <i class="bi bi-box-arrow-up-right me-1"></i><?= $e($link['label']) ?>
                                        </span>
                                        <span class="badge bg-light text-dark opacity-75" style="font-size: 0.68rem;">MARC <?= $e($link['tag']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div id="opacIlsAvailabilityContent">
                        <div class="d-flex align-items-center gap-2 text-body-secondary small">
                            <div class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></div>
                            <span>กำลังตรวจสอบสถานะการยืม-คืนจากระบบห้องสมุด...</span>
                        </div>
                    </div>

                    <?php if (!empty($book['ils_biblio_id'])): ?>
                        <div id="opacHoldActionWrap" class="mt-3 pt-3 border-top">
                            <?php if ($currentUser !== null): ?>
                                <button type="button" id="opacOpenHoldModalBtn" class="btn btn-primary btn-sm w-100 fw-semibold">
                                    <i class="bi bi-calendar-check me-1"></i>จองหนังสือเล่มนี้ (ส่งเข้า Koha)
                                </button>
                            <?php else: ?>
                                <a href="<?= $e($base . '/login?next=' . urlencode('/books/' . $bookId)) ?>" class="btn btn-outline-primary btn-sm w-100 fw-semibold">
                                    <i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบเพื่อจองหนังสือ (Koha)
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Inline Star Rating Widget -->
                <div class="opac-card p-4">
                    <h2 class="h6 fw-bold mb-2"><i class="bi bi-star-half me-2 text-warning"></i>ให้คะแนนหนังสือ / ความเกี่ยวข้อง</h2>
                    <p class="small text-body-secondary mb-3">คะแนนของคุณช่วยให้ระบบ AI แนะนำหนังสือได้แม่นยำขึ้น</p>
                    <form id="opacBookRatingForm" data-biblio-id="<?= $e((string) $bookId) ?>">
                        <input type="hidden" id="opacBookRatingValue" value="5">
                        <div class="opac-stars-input mb-3" id="opacBookStars" role="radiogroup" aria-label="ให้คะแนนดาว">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button type="button" class="opac-star-btn active" data-star="<?= $i ?>" aria-label="<?= $i ?> ดาว">
                                    <i class="bi bi-star-fill"></i>
                                </button>
                            <?php endfor; ?>
                        </div>
                        <div class="mb-3">
                            <textarea id="opacBookRatingComment" class="form-control form-control-sm" rows="2" maxlength="500" placeholder="ความคิดเห็นเพิ่มเติม (ไม่บังคับ)"></textarea>
                        </div>
                        <button type="submit" id="opacBookRatingSubmit" class="btn btn-primary btn-sm w-100 fw-semibold">
                            <i class="bi bi-check2-circle me-1"></i>ส่งคะแนนประเมิน
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <?php if ($currentUser !== null && !empty($book['ils_biblio_id'])): ?>
            <!-- Koha Hold / Reservation Modal -->
            <div class="modal fade" id="opacKohaHoldModal" tabindex="-1" aria-labelledby="opacKohaHoldModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold" id="opacKohaHoldModalLabel">
                                <i class="bi bi-calendar-check text-primary me-2"></i>จองหนังสือผ่านระบบ Koha
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                        </div>
                        <form id="opacKohaHoldForm">
                            <div class="modal-body">
                                <div class="alert alert-light border small mb-3">
                                    <div class="fw-semibold text-body"><?= $e($book['title'] ?? '') ?></div>
                                    <div class="text-body-secondary mt-1">
                                        Koha Biblio #<?= $e((string) ($book['ils_biblio_id'] ?? '')) ?>
                                        <?php if (!empty($book['call_number'])): ?>
                                            &middot; <code><?= $e($book['call_number']) ?></code>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="opacHoldPickupLibrary" class="form-label small fw-semibold">จุดรับหนังสือ (Pickup Library) <span class="text-danger">*</span></label>
                                    <select id="opacHoldPickupLibrary" class="form-select form-select-sm" required>
                                        <option value="">กำลังโหลดรายชื่อสาขาห้องสมุดจาก Koha...</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label for="opacHoldItemSelect" class="form-label small fw-semibold">รูปแบบการจองตัวเล่ม</label>
                                    <select id="opacHoldItemSelect" class="form-select form-select-sm">
                                        <option value="">เล่มแรกที่ว่าง (ระดับชื่อเรื่อง — แนะนำ)</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label for="opacHoldNotes" class="form-label small fw-semibold">หมายเหตุถึงเจ้าหน้าที่ (ไม่บังคับ)</label>
                                    <textarea id="opacHoldNotes" class="form-control form-control-sm" rows="2" maxlength="500" placeholder="เช่น ต้องการรับภายในสัปดาห์นี้"></textarea>
                                </div>

                                <div id="opacHoldErrorBox" class="alert alert-danger small d-none mb-2"></div>

                                <!-- Inline Koha Account Link Panel (auto-shown when user is not yet linked to Koha) -->
                                <div id="opacHoldLinkPanel" class="border border-warning-subtle rounded p-3 bg-warning-subtle bg-opacity-25 d-none mt-2">
                                    <div class="small fw-bold mb-1">
                                        <i class="bi bi-link-45deg text-primary me-1"></i>ผูกบัญชีสมาชิกห้องสมุด (Koha) เพื่อจองหนังสือ
                                    </div>
                                    <p class="small text-body-secondary mb-2">
                                        กรอกรหัสสมาชิกห้องสมุด (Cardnumber / UserID) เพื่อเชื่อมโยงกับบัญชี LDAP ของคุณก่อนยืนยันการจอง
                                    </p>
                                    <div class="input-group input-group-sm mb-2">
                                        <input type="text" id="opacHoldLinkCard" class="form-control" maxlength="100" placeholder="เช่น 2000003724">
                                        <button type="button" id="opacHoldLinkBtn" class="btn btn-primary fw-semibold">
                                            <i class="bi bi-link-45deg me-1"></i>ผูกบัญชี Koha
                                        </button>
                                    </div>
                                    <div id="opacHoldLinkMsg" class="small text-danger d-none mb-0"></div>
                                </div>
                                <div id="opacHoldLinkedSuccess" class="alert alert-success small d-none mt-2 mb-0"></div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                                <button type="submit" id="opacHoldSubmitBtn" class="btn btn-primary btn-sm fw-semibold">
                                    <i class="bi bi-send-check me-1"></i>ยืนยันการจองส่งเข้า Koha
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                'use strict';
                var api = window.OpacApi;
                if (!api) return;

                // 1. Real-time ILS Availability Fetch
                var ilsBox = document.getElementById('opacIlsAvailabilityBox');
                var ilsContent = document.getElementById('opacIlsAvailabilityContent');
                var refreshBtn = document.getElementById('opacRefreshIlsBtn');
                var biblioId = ilsBox ? ilsBox.getAttribute('data-biblio-id') : '';
                var latestKohaItems = [];

                async function loadAvailability(forceRefresh) {
                    if (!biblioId || !ilsContent) return;
                    ilsContent.innerHTML =
                        '<div class="d-flex align-items-center gap-2 text-body-secondary small">' +
                        '<div class="spinner-border spinner-border-sm text-primary" role="status"></div>' +
                        '<span>กำลังตรวจสอบสถานะล่าสุด...</span></div>';
                    try {
                        var availPath = '/api/v1/books/' + encodeURIComponent(biblioId) + '/availability' + (forceRefresh ? '?refresh=1' : '');
                        var res = await api.get(availPath, null, { silent: true });
                        var d = res.data || {};
                        var avail = Number(d.available_copies || 0);
                        var total = Number(d.total_copies || 0);
                        var adapter = api.escapeHtml(d.adapter || 'ILS');
                        var statusMsg = d.message ? api.escapeHtml(d.message) : '';
                        var cachedAt = d.cached_at ? api.escapeHtml(d.cached_at) : '';
                        var hasEbook = (ilsBox && ilsBox.getAttribute('data-has-ebook') === '1') || Boolean(d.is_ebook);
                        var holdWrap = document.getElementById('opacHoldActionWrap');
                        if (holdWrap) {
                            holdWrap.classList.toggle('d-none', total === 0 && hasEbook);
                        }

                        var badgeClass = avail > 0
                            ? 'text-bg-success'
                            : (total > 0 ? 'text-bg-warning text-dark' : (hasEbook ? 'text-bg-info' : 'text-bg-secondary'));
                        var badgeLabel = avail > 0
                            ? 'ว่างบนชั้น ' + avail + ' / ' + total + ' เล่ม'
                            : (total > 0
                                ? 'ถูกยืมทั้งหมด (0 / ' + total + ' เล่ม)'
                                : (hasEbook ? 'ทรัพยากรอิเล็กทรอนิกส์ (E-Book ออนไลน์)' : 'ไม่พบข้อมูลตัวเล่มใน ILS'));

                        var html = '<div class="mb-2"><span class="badge ' + badgeClass + ' px-3 py-2">' + badgeLabel + '</span></div>';
                        if (total === 0 && hasEbook) {
                            html += '<div class="small text-body-secondary mb-2">รายการนี้เป็นเอกสาร/หนังสืออิเล็กทรอนิกส์ (ไม่มีตัวเล่มบนชั้น) สามารถคลิกลิงก์ด้านบนเพื่อเปิดอ่านได้ทันที</div>';
                        } else if (statusMsg) {
                            html += '<div class="small text-body-secondary mb-2">' + statusMsg + '</div>';
                        }

                        var items = Array.isArray(d.items) ? d.items : [];
                        latestKohaItems = items;
                        populateHoldItemSelect(items);
                        if (items.length > 0) {
                            html += '<div class="list-group list-group-flush small mt-2">';
                            items.forEach(function (item) {
                                var libCode = item.library ? String(item.library) : '';
                                var libNameRaw = item.library_name ? String(item.library_name) : '';
                                var locCode = item.location ? String(item.location) : '';
                                var displayBranch = '';
                                if (libNameRaw && libNameRaw !== libCode) {
                                    displayBranch = libNameRaw + (libCode ? ' (' + libCode + ')' : '');
                                } else {
                                    displayBranch = libCode || locCode || 'ห้องสมุดกลาง';
                                }
                                var extraLoc = (locCode && locCode !== libCode && locCode !== libNameRaw)
                                    ? ' · ชั้น/โซน: ' + api.escapeHtml(locCode)
                                    : '';
                                var callNo = api.escapeHtml(item.call_number || '');
                                var barcode = item.barcode ? api.escapeHtml(item.barcode) : '';
                                var dueDate = item.due_date ? api.escapeHtml(item.due_date) : '';
                                var rawStatus = String(item.status || (item.available ? 'available' : 'checked_out')).toLowerCase();
                                var isAvail = item.available === true || rawStatus === 'available';
                                var statusLabels = {
                                    available: 'ว่างบนชั้น',
                                    checked_out: 'ถูกยืม',
                                    not_for_loan: 'ใช้ในห้องสมุดเท่านั้น',
                                    unavailable: 'ไม่พร้อมให้บริการ'
                                };
                                var st = api.escapeHtml(statusLabels[rawStatus] || rawStatus);
                                var stClass = isAvail ? 'text-success' : 'text-warning';
                                html += '<div class="list-group-item px-0 bg-transparent d-flex justify-content-between align-items-start gap-2">' +
                                    '<div><div class="fw-medium">' + api.escapeHtml(displayBranch) + extraLoc + '</div>' +
                                    (callNo ? '<div class="text-body-secondary"><code>' + callNo + '</code>' + (barcode ? ' &middot; ' + barcode : '') + '</div>' : '') +
                                    (dueDate ? '<div class="text-body-secondary">กำหนดคืน: ' + dueDate + '</div>' : '') +
                                    '</div><span class="fw-semibold text-nowrap ' + stClass + '">' + st + '</span></div>';
                            });
                            html += '</div>';
                        }

                        var cacheLabel = d.cached ? ' (Cached 120s)' : ' (Live)';
                        html += '<div class="text-body-secondary mt-2 pt-2 border-top" style="font-size: 0.75rem;">' +
                            'แหล่งข้อมูล: ' + adapter + cacheLabel + (cachedAt ? ' &middot; อัปเดต: ' + cachedAt : '') + '</div>';
                        ilsContent.innerHTML = html;
                    } catch (err) {
                        ilsContent.innerHTML =
                            '<div class="small text-body-secondary">' +
                            '<i class="bi bi-info-circle me-1"></i>' +
                            api.escapeHtml((err && err.message) || 'ไม่สามารถตรวจสอบสถานะจากระบบ ILS ได้ในขณะนี้') +
                            '</div>';
                    }
                }

                function populateHoldItemSelect(items) {
                    var itemSelect = document.getElementById('opacHoldItemSelect');
                    if (!itemSelect) return;
                    itemSelect.innerHTML = '<option value="">เล่มแรกที่ว่าง (ระดับชื่อเรื่อง — แนะนำ)</option>';
                    items.forEach(function (it) {
                        if (!it || !it.item_id) return;
                        var opt = document.createElement('option');
                        opt.value = String(it.item_id);
                        var label = 'เจาะจงเล่ม: ' + (it.barcode || ('Item #' + it.item_id));
                        if (it.call_number) label += ' (' + it.call_number + ')';
                        if (it.status) label += ' [' + it.status + ']';
                        opt.textContent = label;
                        itemSelect.appendChild(opt);
                    });
                }

                // Koha Hold Modal setup
                var openHoldBtn = document.getElementById('opacOpenHoldModalBtn');
                var holdModalEl = document.getElementById('opacKohaHoldModal');
                var holdForm = document.getElementById('opacKohaHoldForm');
                var holdLibSelect = document.getElementById('opacHoldPickupLibrary');
                var holdErrorBox = document.getElementById('opacHoldErrorBox');
                var holdSubmitBtn = document.getElementById('opacHoldSubmitBtn');
                var holdLinkPanel = document.getElementById('opacHoldLinkPanel');
                var holdLinkCard = document.getElementById('opacHoldLinkCard');
                var holdLinkMsg = document.getElementById('opacHoldLinkMsg');
                var holdLinkBtn = document.getElementById('opacHoldLinkBtn');
                var holdLinkedSuccess = document.getElementById('opacHoldLinkedSuccess');
                var librariesLoaded = false;

                async function checkKohaLinkBeforeHold() {
                    try {
                        var statusRes = await api.get('/api/v1/member/koha-link', null, { silent: true });
                        var d = (statusRes && statusRes.data) || {};
                        if (d.patron && d.patron.patron_id) {
                            if (holdLinkPanel) holdLinkPanel.classList.add('d-none');
                            if (holdSubmitBtn) holdSubmitBtn.disabled = false;
                            if (holdLinkedSuccess) {
                                var pName = [d.patron.firstname || '', d.patron.surname || ''].join(' ').trim();
                                holdLinkedSuccess.innerHTML =
                                    '<i class="bi bi-person-badge me-1"></i>บัญชี Koha: <strong>' +
                                    api.escapeHtml(d.patron.cardnumber || String(d.patron.patron_id)) + '</strong>' +
                                    (pName ? ' (' + api.escapeHtml(pName) + ')' : '');
                                holdLinkedSuccess.classList.remove('d-none');
                            }
                        } else {
                            if (holdLinkedSuccess) holdLinkedSuccess.classList.add('d-none');
                            if (holdLinkPanel) holdLinkPanel.classList.remove('d-none');
                            if (holdSubmitBtn) holdSubmitBtn.disabled = true;
                        }
                    } catch (_) {
                        // Allow normal submit fallback if check fails
                        if (holdSubmitBtn) holdSubmitBtn.disabled = false;
                    }
                }

                if (holdLinkBtn) {
                    holdLinkBtn.addEventListener('click', async function () {
                        if (holdLinkMsg) {
                            holdLinkMsg.classList.add('d-none');
                            holdLinkMsg.textContent = '';
                        }
                        var card = holdLinkCard ? holdLinkCard.value.trim() : '';
                        if (!card) {
                            if (holdLinkMsg) {
                                holdLinkMsg.textContent = 'กรุณาระบุรหัสสมาชิกห้องสมุด (Cardnumber)';
                                holdLinkMsg.classList.remove('d-none');
                            }
                            return;
                        }
                        holdLinkBtn.disabled = true;
                        try {
                            var linkRes = await api.post('/api/v1/member/koha-link', { cardnumber: card }, { silent: true });
                            if (holdLinkPanel) holdLinkPanel.classList.add('d-none');
                            if (holdErrorBox) holdErrorBox.classList.add('d-none');
                            if (holdSubmitBtn) holdSubmitBtn.disabled = false;
                            var ld = (linkRes && linkRes.data) || {};
                            var linkedCard = ld.koha_cardnumber || card;
                            var p = ld.patron || {};
                            var pName = [p.firstname || '', p.surname || ''].join(' ').trim();
                            if (holdLinkedSuccess) {
                                holdLinkedSuccess.innerHTML =
                                    '<i class="bi bi-check-circle me-1"></i>ผูกบัญชี Koha (<strong>' +
                                    api.escapeHtml(linkedCard) + '</strong>' + (pName ? ' — ' + api.escapeHtml(pName) : '') +
                                    ') เรียบร้อยแล้ว กดปุ่ม <strong>"ยืนยันการจองส่งเข้า Koha"</strong> ได้ทันที';
                                holdLinkedSuccess.classList.remove('d-none');
                            }
                        } catch (err) {
                            if (holdLinkMsg) {
                                holdLinkMsg.textContent = (err && err.message) || 'ไม่พบรหัสสมาชิกนี้ในระบบ Koha กรุณาตรวจสอบอีกครั้ง';
                                holdLinkMsg.classList.remove('d-none');
                            }
                        } finally {
                            holdLinkBtn.disabled = false;
                        }
                    });
                }

                async function ensureLibrariesLoaded() {
                    if (librariesLoaded || !holdLibSelect) return;
                    try {
                        var res = await api.get('/api/v1/ils/libraries', null, { silent: true });
                        var libs = (res && res.data && Array.isArray(res.data.items)) ? res.data.items : [];
                        holdLibSelect.innerHTML = '';
                        if (libs.length === 0) {
                            holdLibSelect.innerHTML = '<option value="">ไม่พบรายชื่อสาขาห้องสมุดใน Koha</option>';
                            return;
                        }
                        libs.forEach(function (lib) {
                            var opt = document.createElement('option');
                            opt.value = String(lib.library_id || '');
                            opt.textContent = (lib.name || lib.library_id) + ' (' + lib.library_id + ')';
                            holdLibSelect.appendChild(opt);
                        });
                        librariesLoaded = true;
                    } catch (err) {
                        holdLibSelect.innerHTML = '<option value="">ไม่สามารถโหลดรายชื่อสาขาได้</option>';
                    }
                }

                if (openHoldBtn && holdModalEl && window.bootstrap) {
                    openHoldBtn.addEventListener('click', function () {
                        if (holdErrorBox) {
                            holdErrorBox.classList.add('d-none');
                            holdErrorBox.textContent = '';
                        }
                        if (holdLinkMsg) {
                            holdLinkMsg.classList.add('d-none');
                            holdLinkMsg.textContent = '';
                        }
                        if (holdLinkPanel) holdLinkPanel.classList.add('d-none');
                        if (holdLinkedSuccess) holdLinkedSuccess.classList.add('d-none');
                        populateHoldItemSelect(latestKohaItems);
                        ensureLibrariesLoaded();
                        checkKohaLinkBeforeHold();
                        window.bootstrap.Modal.getOrCreateInstance(holdModalEl).show();
                    });
                }

                if (holdForm) {
                    holdForm.addEventListener('submit', async function (ev) {
                        ev.preventDefault();
                        if (!biblioId) return;
                        if (holdErrorBox) {
                            holdErrorBox.classList.add('d-none');
                            holdErrorBox.textContent = '';
                        }
                        var pickupId = holdLibSelect ? holdLibSelect.value.trim() : '';
                        var itemEl = document.getElementById('opacHoldItemSelect');
                        var notesEl = document.getElementById('opacHoldNotes');
                        if (!pickupId) {
                            if (holdErrorBox) {
                                holdErrorBox.textContent = 'กรุณาเลือกจุดรับหนังสือ';
                                holdErrorBox.classList.remove('d-none');
                            }
                            return;
                        }

                        if (holdSubmitBtn) holdSubmitBtn.disabled = true;
                        try {
                            var payload = {
                                pickup_library_id: pickupId,
                                notes: notesEl ? notesEl.value.trim() : ''
                            };
                            if (itemEl && itemEl.value.trim() !== '') {
                                payload.item_id = parseInt(itemEl.value.trim(), 10);
                            }
                            var res = await api.post('/api/v1/books/' + encodeURIComponent(biblioId) + '/hold', payload, { silent: true });
                            if (holdModalEl && window.bootstrap) {
                                window.bootstrap.Modal.getOrCreateInstance(holdModalEl).hide();
                            }
                            var holdId = res && res.data && res.data.hold ? res.data.hold.hold_id : '';
                            if (window.Swal) {
                                window.Swal.fire({
                                    icon: 'success',
                                    title: 'จองหนังสือสำเร็จ!',
                                    html: 'ส่งคำสั่งจองไปยัง Koha เรียบร้อยแล้ว' + (holdId ? ' (Hold #' + api.escapeHtml(String(holdId)) + ')' : '') +
                                        '<div class="mt-2"><a href="' + api.escapeHtml(api.url('/member/holds')) + '" class="btn btn-sm btn-primary rounded-pill px-3">ดูรายการจองของฉัน</a></div>',
                                    confirmButtonText: 'ตกลง'
                                });
                            } else {
                                api.toast('success', 'ส่งคำสั่งจองไปยัง Koha เรียบร้อยแล้ว');
                            }
                            loadAvailability(true);
                        } catch (err) {
                            if (err && (err.code === 'PATRON_NOT_FOUND' || (err.details && err.details.needs_koha_link)) && holdLinkPanel) {
                                if (holdErrorBox) holdErrorBox.classList.add('d-none');
                                holdLinkPanel.classList.remove('d-none');
                                if (holdSubmitBtn) holdSubmitBtn.disabled = true;
                                if (holdLinkCard) holdLinkCard.focus();
                            } else if (holdErrorBox) {
                                holdErrorBox.textContent = (err && err.message) || 'ไม่สามารถส่งคำสั่งจองไปยัง Koha ได้';
                                holdErrorBox.classList.remove('d-none');
                            }
                        } finally {
                            if (holdSubmitBtn) holdSubmitBtn.disabled = false;
                        }
                    });
                }

                loadAvailability(false);
                if (refreshBtn) {
                    refreshBtn.addEventListener('click', function () {
                        if (window.OpacTracker && biblioId) {
                            window.OpacTracker.track({
                                biblio_id: parseInt(biblioId, 10),
                                event_type: 'check_availability'
                            });
                        }
                        loadAvailability(true);
                    });
                }

                // 2. Bookmark Button
                var bookmarkBtn = document.getElementById('opacBookmarkBtn');
                if (bookmarkBtn) {
                    bookmarkBtn.addEventListener('click', async function () {
                        if (bookmarkBtn.getAttribute('data-authenticated') !== '1') {
                            api.toast('กรุณาเข้าสู่ระบบสมาชิกก่อนบันทึกหนังสือ', 'info');
                            window.location.href = api.url('/login?redirect=' + encodeURIComponent(window.location.pathname));
                            return;
                        }
                        bookmarkBtn.disabled = true;
                        try {
                            await api.post('/api/v1/member/bookmarks', { biblio_id: parseInt(biblioId, 10) });
                            bookmarkBtn.classList.remove('btn-outline-primary');
                            bookmarkBtn.classList.add('btn-primary');
                            bookmarkBtn.innerHTML = '<i class="bi bi-bookmark-check-fill me-1"></i><span>บันทึกแล้ว</span>';
                            api.toast('บันทึกหนังสือเรียบร้อยแล้ว', 'success');
                        } catch (_) {
                            bookmarkBtn.disabled = false;
                        }
                    });
                }

                // 3. Ask AI about this book
                var askAiBtn = document.getElementById('opacBookAskAiBtn');
                if (askAiBtn) {
                    askAiBtn.addEventListener('click', function () {
                        var bookTitle = askAiBtn.getAttribute('data-book-title') || '';
                        var drawerEl = document.getElementById('opacAiChatDrawer');
                        var chatInput = document.getElementById('opacAiChatInput');
                        if (drawerEl && window.bootstrap) {
                            window.bootstrap.Offcanvas.getOrCreateInstance(drawerEl).show();
                        }
                        if (chatInput && bookTitle) {
                            chatInput.value = 'ช่วยสรุปและแนะนำหนังสือที่คล้ายกับ "' + bookTitle + '"';
                            chatInput.focus();
                        }
                    });
                }

                // 4. Inline Star Rating Widget
                var bookRatingForm = document.getElementById('opacBookRatingForm');
                var bookStars = document.getElementById('opacBookStars');
                var bookRatingVal = document.getElementById('opacBookRatingValue');
                var bookRatingComment = document.getElementById('opacBookRatingComment');
                var bookRatingSubmit = document.getElementById('opacBookRatingSubmit');

                if (bookStars && bookRatingVal) {
                    bookStars.querySelectorAll('.opac-star-btn').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            var val = parseInt(btn.getAttribute('data-star') || '5', 10);
                            bookRatingVal.value = String(val);
                            bookStars.querySelectorAll('.opac-star-btn').forEach(function (b) {
                                b.classList.toggle('active', parseInt(b.getAttribute('data-star') || '0', 10) <= val);
                            });
                        });
                    });
                }

                if (bookRatingForm) {
                    bookRatingForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        bookRatingSubmit.disabled = true;
                        try {
                            await api.post('/api/v1/ratings', {
                                feedback_target: 'recommendation',
                                biblio_id: parseInt(biblioId, 10),
                                rating: parseInt(bookRatingVal.value || '5', 10),
                                comment: bookRatingComment.value.trim() || null
                            });
                            api.toast('บันทึกคะแนนประเมินเรียบร้อยแล้ว ขอบคุณครับ!', 'success');
                            bookRatingComment.value = '';
                        } catch (_) {
                            // Handled by OpacApi
                        } finally {
                            bookRatingSubmit.disabled = false;
                        }
                    });
                }
            });
        </script>
    <?php endif; ?>
</div>
