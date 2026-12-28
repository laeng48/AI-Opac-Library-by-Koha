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
        $activeLocale = is_string($locale ?? null)
            ? (\App\Support\I18n::normalizeLocale($locale) ?? \App\Support\I18n::DEFAULT_LOCALE)
            : \App\Support\I18n::DEFAULT_LOCALE;
        $tr = is_callable($t ?? null)
            ? $t
            : static fn (string $k): string => \App\Support\I18n::t($k, $activeLocale);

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

        $marcParsed = \App\Support\MarcFormatter::parse($rawMarcRaw);
        $marcFields = $marcParsed['fields'];
        $marcLeader = $marcParsed['leader'];
        $plainMarcText = \App\Support\MarcFormatter::toPlainMarcText($marcParsed);
        $hasMarcRecord = $marcLeader !== '' || $marcFields !== [] || $rawMarcFormatted !== '';
        ?>
        <div class="row g-4">
            <!-- Left / Main Metadata Column -->
            <div class="col-lg-8">
                <article class="opac-card p-4 mb-4">
                    <?= \App\Support\CoinsMetadata::renderCoinsSpan($book) ?>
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
                                    id="opacOpenCitationModalBtn"
                                    class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                    data-biblio-id="<?= $e((string) $bookId) ?>"
                                >
                                    <i class="bi bi-quote me-1"></i>อ้างอิง (Citation)
                                </button>
                                <button
                                    type="button"
                                    id="opacOpenAddToListBtn"
                                    class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                    data-biblio-id="<?= $e((string) $bookId) ?>"
                                    data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>"
                                >
                                    <i class="bi bi-collection-fill me-1"></i>เพิ่มเข้า Reading List
                                </button>
                                <button
                                    type="button"
                                    id="opacDetailCartBtn"
                                    class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                    data-cart-toggle-id="<?= $e((string) $bookId) ?>"
                                    data-cart-add-label="เพิ่มลงตะกร้า"
                                    data-book-title="<?= $e($book['title'] ?? '') ?>"
                                    data-book-author="<?= $e($book['author'] ?? '') ?>"
                                    data-book-call-number="<?= $e($book['call_number'] ?? '') ?>"
                                    data-book-pub-year="<?= $e((string) ($book['pub_year'] ?? '')) ?>"
                                    data-book-isbn="<?= $e($book['isbn'] ?? '') ?>"
                                >
                                    <i class="bi bi-cart-plus me-1"></i><span data-cart-btn-label>เพิ่มลงตะกร้า</span>
                                </button>
                                <button
                                    type="button"
                                    id="opacOpenQrSlipModalBtn"
                                    class="btn btn-outline-primary btn-sm rounded-pill px-3 opac-kiosk-prominent-btn"
                                    data-bs-toggle="modal"
                                    data-bs-target="#opacQrSlipModal"
                                >
                                    <i class="bi bi-qr-code me-1"></i>ส่งเลขเรียกเข้ามือถือ (QR Slip)
                                </button>
                                <button
                                    type="button"
                                    id="opacBookAskAiBtn"
                                    class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                    data-book-title="<?= $e($book['title'] ?? '') ?>"
                                >
                                    <i class="bi bi-stars me-1"></i>ถาม AI เกี่ยวกับเล่มนี้
                                </button>
                                <?php if ($hasMarcRecord): ?>
                                    <button
                                        type="button"
                                        id="opacOpenMarcModalBtn"
                                        class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                        data-bs-toggle="modal"
                                        data-bs-target="#opacMarc21Modal"
                                    >
                                        <i class="bi bi-code-square me-1"></i><?= $e($tr('marc.button')) ?>
                                    </button>
                                <?php endif; ?>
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

                <!-- User Tags Section -->
                <section id="opacBookTagsSection" class="opac-card p-4 mb-4" data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h2 class="h6 fw-bold mb-0"><i class="bi bi-hash me-1 text-primary"></i>แท็กจากผู้อ่าน (User Tags)</h2>
                            <div class="small text-body-secondary">คลิกแท็กเพื่อค้นหาหนังสือที่เกี่ยวข้อง</div>
                        </div>
                    </div>
                    <div id="opacBookTagsList" class="d-flex flex-wrap gap-2 mb-3" aria-live="polite">
                        <span class="small text-body-secondary">
                            <span class="spinner-border spinner-border-sm text-primary me-1" role="status" aria-hidden="true"></span>กำลังโหลดแท็ก...
                        </span>
                    </div>
                    <?php if ($currentUser !== null): ?>
                        <form id="opacAddTagForm" class="d-flex gap-2" autocomplete="off">
                            <input type="text" id="opacAddTagInput" class="form-control form-control-sm" maxlength="50" placeholder="เพิ่มแท็กใหม่ เช่น AI, เตรียมสอบ, อ่านง่าย..." aria-label="เพิ่มแท็กใหม่" required>
                            <button type="submit" id="opacAddTagBtn" class="btn btn-outline-primary btn-sm text-nowrap fw-semibold">
                                <i class="bi bi-plus-lg me-1"></i>เพิ่มแท็ก
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="small text-body-secondary">
                            <a href="<?= $e($base . '/login?next=' . urlencode('/books/' . $bookId)) ?>">เข้าสู่ระบบ</a> เพื่อเพิ่มแท็กสำหรับหนังสือเล่มนี้
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Reader Reviews Section -->
                <section id="opacBookReviewsSection" class="opac-card p-4 mb-4" data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h2 class="h5 fw-bold mb-0"><i class="bi bi-chat-square-quote me-2 text-primary"></i>รีวิวจากผู้อ่าน (Reader Reviews)</h2>
                            <div id="opacReviewsSummary" class="small text-body-secondary">กำลังโหลดรีวิว...</div>
                        </div>
                    </div>

                    <!-- Member's own review status notice (pending / rejected / approved) -->
                    <div id="opacMyReviewNotice" class="alert small d-none mb-3" role="status"></div>

                    <!-- Approved Reviews List -->
                    <div id="opacReviewsList" class="mb-3" aria-live="polite"></div>

                    <!-- Submit Review Form -->
                    <div class="pt-3 border-top">
                        <?php if ($currentUser !== null): ?>
                            <h3 class="h6 fw-bold mb-2">เขียนรีวิวหนังสือเล่มนี้</h3>
                            <form id="opacReaderReviewForm">
                                <input type="hidden" id="opacReviewRatingValue" value="5">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <span class="small text-body-secondary">คะแนนของคุณ:</span>
                                    <div class="opac-stars-input" id="opacReviewStars" role="radiogroup" aria-label="คะแนนรีวิว">
                                        <?php for ($i = 1; $i <= 5; $i++): ?>
                                            <button type="button" class="opac-star-btn active" data-star="<?= $i ?>" aria-label="<?= $i ?> ดาว">
                                                <i class="bi bi-star-fill"></i>
                                            </button>
                                        <?php endfor; ?>
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <textarea id="opacReviewText" class="form-control form-control-sm" rows="3" maxlength="2000" placeholder="แบ่งปันความประทับใจหรือข้อคิดเห็นเกี่ยวกับหนังสือเล่มนี้ (รีวิวจะเผยแพร่หลังผู้ดูแลระบบตรวจสอบ)..." required></textarea>
                                </div>
                                <button type="submit" id="opacReviewSubmitBtn" class="btn btn-primary btn-sm fw-semibold">
                                    <i class="bi bi-send-check me-1"></i>ส่งรีวิว
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="small text-body-secondary">
                                <a href="<?= $e($base . '/login?next=' . urlencode('/books/' . $bookId)) ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                                    <i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบเพื่อเขียนรีวิว
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Serials Holdings Table (shown automatically when holdings exist) -->
                <section id="opacBookSerialsSection" class="opac-card p-4 mb-4 d-none" aria-live="polite">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <h2 class="h5 fw-bold mb-0"><i class="bi bi-journals me-2 text-primary"></i>รายการวารสารที่ห้องสมุดมีให้บริการ (Serials Holdings)</h2>
                        <a href="<?= $e($base . '/serials') ?>" class="small text-decoration-none">ดูวารสารทั้งหมด <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th>ปีที่ / ฉบับที่</th>
                                    <th>วันที่ออก</th>
                                    <th>ISSN</th>
                                    <th>สาขา</th>
                                    <th>เลขเรียก</th>
                                    <th>สถานะ</th>
                                    <th>หมายเหตุ</th>
                                </tr>
                            </thead>
                            <tbody id="opacBookSerialsTbody"></tbody>
                        </table>
                    </div>
                </section>

                <!-- Virtual Shelf Browser Section -->
                <section id="opacShelfBrowserSection" class="opac-card p-4 mb-4">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <div>
                            <h2 class="h5 fw-bold mb-0"><i class="bi bi-bookshelf me-2 text-primary"></i>ชั้นหนังสือเสมือน (Virtual Shelf Browser)</h2>
                            <div class="small text-body-secondary">หนังสือที่อยู่ใกล้เคียงบนชั้นตามลำดับเลขเรียกหนังสือ (Call Number)</div>
                        </div>
                        <div class="btn-group btn-group-sm" role="group" aria-label="เลื่อนชั้นหนังสือ">
                            <button type="button" id="opacShelfScrollLeft" class="btn btn-outline-secondary" title="เลื่อนซ้าย" aria-label="เลื่อนซ้าย">
                                <i class="bi bi-chevron-left"></i>
                            </button>
                            <button type="button" id="opacShelfScrollRight" class="btn btn-outline-secondary" title="เลื่อนขวา" aria-label="เลื่อนขวา">
                                <i class="bi bi-chevron-right"></i>
                            </button>
                        </div>
                    </div>
                    <div id="opacShelfBrowserStrip" class="opac-shelf-strip" aria-live="polite">
                        <div class="small text-body-secondary py-3">
                            <span class="spinner-border spinner-border-sm text-primary me-1" role="status"></span>กำลังโหลดหนังสือข้างเคียงบนชั้น...
                        </div>
                    </div>
                </section>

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

                <!-- Shelf Map / Floor Guide Card -->
                <div class="opac-card p-4 mb-4" id="opacShelfMapCard">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <h2 class="h6 fw-bold mb-0"><i class="bi bi-geo-alt-fill me-2 text-primary"></i>แผนผังชั้นวางหนังสือ (Shelf Map)</h2>
                        <span id="opacShelfMapFloorBadge" class="badge text-bg-primary d-none"></span>
                    </div>
                    <div id="opacShelfMapContent">
                        <div class="small text-body-secondary d-flex align-items-center gap-2">
                            <span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span>
                            <span>กำลังค้นหาตำแหน่งชั้นวาง...</span>
                        </div>
                    </div>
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

        <?php if ($hasMarcRecord): ?>
            <!-- Koha-Style MARC 21 Record Modal -->
            <div class="modal fade" id="opacMarc21Modal" tabindex="-1" aria-labelledby="opacMarc21ModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-xl modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header align-items-start gap-3">
                            <div class="min-w-0">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="badge text-bg-primary">
                                        <i class="bi bi-code-square me-1"></i><?= $e($tr('marc.button')) ?>
                                    </span>
                                    <h5 class="modal-title fw-bold mb-0" id="opacMarc21ModalLabel">
                                        <?= $e($tr('marc.title')) ?>
                                    </h5>
                                    <?php if ($marcFields !== []): ?>
                                        <span class="badge bg-body-secondary text-body border fw-semibold" style="font-size: 0.72rem;">
                                            <?= $e((string) count($marcFields)) ?> <?= $e($tr('marc.fields_count')) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-body-secondary text-truncate"><?= $e($book['title'] ?? '') ?></div>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $e($tr('common.close')) ?>"></button>
                        </div>

                        <div class="modal-body">
                            <ul class="nav nav-tabs mb-3" id="opacMarcTabList" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button
                                        class="nav-link active"
                                        id="marc-tab-tagged"
                                        data-bs-toggle="tab"
                                        data-bs-target="#marc-pane-tagged"
                                        type="button"
                                        role="tab"
                                        aria-controls="marc-pane-tagged"
                                        aria-selected="true"
                                    >
                                        <i class="bi bi-table me-1"></i><?= $e($tr('marc.tab_tagged')) ?>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button
                                        class="nav-link"
                                        id="marc-tab-plain"
                                        data-bs-toggle="tab"
                                        data-bs-target="#marc-pane-plain"
                                        type="button"
                                        role="tab"
                                        aria-controls="marc-pane-plain"
                                        aria-selected="false"
                                    >
                                        <i class="bi bi-file-earmark-code me-1"></i><?= $e($tr('marc.tab_plain')) ?>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button
                                        class="nav-link"
                                        id="marc-tab-json"
                                        data-bs-toggle="tab"
                                        data-bs-target="#marc-pane-json"
                                        type="button"
                                        role="tab"
                                        aria-controls="marc-pane-json"
                                        aria-selected="false"
                                    >
                                        <i class="bi bi-braces me-1"></i><?= $e($tr('marc.tab_json')) ?>
                                    </button>
                                </li>
                            </ul>

                            <div class="tab-content" id="opacMarcTabContent">
                                <!-- Tab 1: Tagged MARC 21 Table View -->
                                <div class="tab-pane fade show active" id="marc-pane-tagged" role="tabpanel" aria-labelledby="marc-tab-tagged">
                                    <?php if ($marcLeader !== ''): ?>
                                        <div class="opac-marc-leader">
                                            <span class="opac-marc-tag opac-marc-tag-control">LDR</span>
                                            <span class="small fw-semibold text-body-secondary"><?= $e($tr('marc.leader')) ?></span>
                                            <code class="opac-marc-leader-val ms-auto"><?= $e($marcLeader) ?></code>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($marcFields === []): ?>
                                        <div class="small text-body-secondary py-2">
                                            <i class="bi bi-info-circle me-1"></i><?= $e($tr('marc.no_data')) ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                            <div class="input-group input-group-sm" style="max-width: 24rem;">
                                                <span class="input-group-text bg-transparent"><i class="bi bi-search text-body-secondary"></i></span>
                                                <input
                                                    type="search"
                                                    id="opacMarcFilterInput"
                                                    class="form-control"
                                                    placeholder="<?= $e($tr('marc.filter_placeholder')) ?>"
                                                    aria-label="<?= $e($tr('marc.filter_placeholder')) ?>"
                                                    autocomplete="off"
                                                >
                                            </div>
                                            <div id="opacMarcFilterCount" class="small text-body-secondary" data-total="<?= $e((string) count($marcFields)) ?>" data-unit="<?= $e($tr('marc.fields_count')) ?>">
                                                <?= $e((string) count($marcFields)) ?> / <?= $e((string) count($marcFields)) ?> <?= $e($tr('marc.fields_count')) ?>
                                            </div>
                                        </div>

                                        <div class="table-responsive opac-marc-table-wrap">
                                            <table class="table table-sm table-hover align-top opac-marc-table" id="opacMarcTable">
                                                <thead>
                                                    <tr>
                                                        <th scope="col" style="width: 4.5rem;"><?= $e($tr('marc.col_tag')) ?></th>
                                                        <th scope="col" style="width: 15rem;"><?= $e($tr('marc.col_field')) ?></th>
                                                        <th scope="col" style="width: 4rem;"><?= $e($tr('marc.col_ind')) ?></th>
                                                        <th scope="col"><?= $e($tr('marc.col_data')) ?></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($marcFields as $field): ?>
                                                        <?php
                                                        $tag = $field['tag'];
                                                        $isControl = $field['is_control'];
                                                        $isLocal = str_starts_with($tag, '9');
                                                        $tagClass = 'opac-marc-tag'
                                                            . ($isControl ? ' opac-marc-tag-control' : '')
                                                            . (!$isControl && $isLocal ? ' opac-marc-tag-local' : '');
                                                        $primaryLabel = $activeLocale === 'en' ? $field['label_en'] : $field['label_th'];
                                                        $secondaryLabel = $activeLocale === 'en' ? $field['label_th'] : $field['label_en'];

                                                        $searchParts = [$tag, $field['label_th'], $field['label_en']];
                                                        if ($isControl) {
                                                            $searchParts[] = $field['value'];
                                                        } else {
                                                            foreach ($field['subfields'] as $sf) {
                                                                $searchParts[] = '$' . $sf['code'] . ' ' . $sf['value'];
                                                            }
                                                        }
                                                        $searchHaystack = mb_strtolower(implode(' ', $searchParts), 'UTF-8');
                                                        ?>
                                                        <tr class="opac-marc-row" data-marc-search="<?= $e($searchHaystack) ?>">
                                                            <td><span class="<?= $e($tagClass) ?>"><?= $e($tag) ?></span></td>
                                                            <td>
                                                                <div class="opac-marc-field-name"><?= $e($primaryLabel) ?></div>
                                                                <?php if ($secondaryLabel !== $primaryLabel): ?>
                                                                    <div class="opac-marc-field-sub"><?= $e($secondaryLabel) ?></div>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <?php if ($isControl): ?>
                                                                    <span class="text-body-secondary small">—</span>
                                                                <?php else: ?>
                                                                    <span class="opac-marc-ind"><?= $e(\App\Support\MarcFormatter::formatIndicatorForDisplay($field['ind1']) . \App\Support\MarcFormatter::formatIndicatorForDisplay($field['ind2'])) ?></span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <?php if ($isControl): ?>
                                                                    <code class="opac-marc-ctrl-val"><?= $e($field['value']) ?></code>
                                                                <?php else: ?>
                                                                    <div class="opac-marc-subfields">
                                                                        <?php foreach ($field['subfields'] as $sf): ?>
                                                                            <span class="opac-marc-sf-item">
                                                                                <span class="opac-marc-sf-code">$<?= $e($sf['code']) ?></span><?php if ($sf['is_url']): ?><a href="<?= $e(trim($sf['value'])) ?>" target="_blank" rel="noopener noreferrer" class="opac-marc-link"><?= $e($sf['value']) ?> <i class="bi bi-box-arrow-up-right" style="font-size: 0.72rem;"></i></a><?php else: ?><span><?= $e($sf['value']) ?></span><?php endif; ?>
                                                                            </span>
                                                                        <?php endforeach; ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    <tr id="opacMarcNoMatchRow" class="d-none">
                                                        <td colspan="4" class="text-center text-body-secondary small py-4">
                                                            <i class="bi bi-search me-1"></i><?= $e($tr('marc.no_matches')) ?>
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Tab 2: Plain MARC Text -->
                                <div class="tab-pane fade" id="marc-pane-plain" role="tabpanel" aria-labelledby="marc-tab-plain">
                                    <div class="d-flex justify-content-end mb-2">
                                        <button
                                            type="button"
                                            id="opacCopyPlainMarcBtn"
                                            class="btn btn-outline-primary btn-sm"
                                            data-copy-target="opacPlainMarcPre"
                                            data-copied-label="<?= $e($tr('marc.copied')) ?>"
                                        >
                                            <i class="bi bi-clipboard me-1"></i><span><?= $e($tr('marc.copy_plain')) ?></span>
                                        </button>
                                    </div>
                                    <pre id="opacPlainMarcPre" class="opac-marc-pre"><?= $e($plainMarcText !== '' ? $plainMarcText : $tr('marc.no_data')) ?></pre>
                                </div>

                                <!-- Tab 3: Raw JSON -->
                                <div class="tab-pane fade" id="marc-pane-json" role="tabpanel" aria-labelledby="marc-tab-json">
                                    <div class="d-flex justify-content-end mb-2">
                                        <button
                                            type="button"
                                            id="opacCopyRawJsonBtn"
                                            class="btn btn-outline-primary btn-sm"
                                            data-copy-target="opacRawMarcJsonPre"
                                            data-copied-label="<?= $e($tr('marc.copied')) ?>"
                                        >
                                            <i class="bi bi-clipboard me-1"></i><span><?= $e($tr('marc.copy_json')) ?></span>
                                        </button>
                                    </div>
                                    <pre id="opacRawMarcJsonPre" class="opac-marc-pre"><?= $e($rawMarcFormatted !== '' ? $rawMarcFormatted : $tr('marc.no_data')) ?></pre>
                                </div>
                            </div>
                        </div>

                        <div class="modal-footer justify-content-between flex-wrap gap-2">
                            <span class="small text-body-secondary"><?= $e($tr('marc.subtitle')) ?></span>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">
                                <?= $e($tr('common.close')) ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Citation Generator Modal -->
        <div class="modal fade" id="opacCitationModal" tabindex="-1" aria-labelledby="opacCitationModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title fw-bold mb-0" id="opacCitationModalLabel">
                                <i class="bi bi-quote text-primary me-2"></i>สร้างบรรณานุกรม (Citation Generator)
                            </h5>
                            <div class="small text-body-secondary"><?= $e($book['title'] ?? '') ?></div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                    </div>
                    <div class="modal-body">
                        <div id="opacCitationLoading" class="text-center py-4 small text-body-secondary">
                            <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>กำลังสร้างรูปแบบการอ้างอิง...
                        </div>
                        <div id="opacCitationError" class="alert alert-danger small d-none mb-0"></div>
                        <div id="opacCitationTabsWrap" class="d-none">
                            <ul class="nav nav-tabs mb-3" id="opacCitationTabList" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active" id="cit-tab-apa" data-bs-toggle="tab" data-bs-target="#cit-pane-apa" type="button" role="tab" aria-controls="cit-pane-apa" aria-selected="true">APA 7th</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="cit-tab-mla" data-bs-toggle="tab" data-bs-target="#cit-pane-mla" type="button" role="tab" aria-controls="cit-pane-mla" aria-selected="false">MLA 9th</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="cit-tab-chicago" data-bs-toggle="tab" data-bs-target="#cit-pane-chicago" type="button" role="tab" aria-controls="cit-pane-chicago" aria-selected="false">Chicago</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="cit-tab-ieee" data-bs-toggle="tab" data-bs-target="#cit-pane-ieee" type="button" role="tab" aria-controls="cit-pane-ieee" aria-selected="false">IEEE</button>
                                </li>
                            </ul>
                            <div class="tab-content" id="opacCitationTabContent">
                                <?php foreach (['apa' => 'APA 7th', 'mla' => 'MLA 9th', 'chicago' => 'Chicago', 'ieee' => 'IEEE'] as $fmtKey => $fmtLabel): ?>
                                    <div class="tab-pane fade <?= $fmtKey === 'apa' ? 'show active' : '' ?>" id="cit-pane-<?= $e($fmtKey) ?>" role="tabpanel" aria-labelledby="cit-tab-<?= $e($fmtKey) ?>">
                                        <div id="opacCitationText-<?= $e($fmtKey) ?>" class="opac-citation-box mb-3"></div>
                                        <button type="button" class="btn btn-primary btn-sm opac-copy-citation-btn" data-citation-format="<?= $e($fmtKey) ?>">
                                            <i class="bi bi-clipboard-check me-1"></i>คัดลอกรูปแบบ <?= $e($fmtLabel) ?>
                                        </button>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-between flex-wrap gap-2">
                        <div class="d-flex flex-wrap gap-2">
                            <a href="<?= $e($base . '/api/v1/books/' . $bookId . '/citations/export?format=bibtex') ?>" class="btn btn-outline-primary btn-sm" download>
                                <i class="bi bi-download me-1"></i>ดาวน์โหลด BibTeX (.bib)
                            </a>
                            <a href="<?= $e($base . '/api/v1/books/' . $bookId . '/citations/export?format=ris') ?>" class="btn btn-outline-primary btn-sm" download>
                                <i class="bi bi-download me-1"></i>ดาวน์โหลด RIS (.ris)
                            </a>
                        </div>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ปิด</button>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($currentUser !== null): ?>
            <!-- Add to Reading List Modal -->
            <div class="modal fade" id="opacAddToListModal" tabindex="-1" aria-labelledby="opacAddToListModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold" id="opacAddToListModalLabel">
                                <i class="bi bi-collection text-primary me-2"></i>เพิ่มเข้า Reading List
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                        </div>
                        <form id="opacAddToListForm">
                            <div class="modal-body">
                                <div class="small text-body-secondary mb-3">
                                    หนังสือ: <strong class="text-body"><?= $e($book['title'] ?? '') ?></strong>
                                </div>
                                <div class="mb-3">
                                    <label for="opacTargetReadingList" class="form-label small fw-semibold">เลือกรายการอ่านของคุณ</label>
                                    <select id="opacTargetReadingList" class="form-select form-select-sm" required>
                                        <option value="">กำลังโหลดรายการอ่าน...</option>
                                    </select>
                                    <div id="opacNoListsHint" class="form-text d-none">
                                        คุณยังไม่มีรายการอ่าน สามารถสร้างใหม่ได้ที่ด้านล่างหรือที่หน้า <a href="<?= $e($base . '/member/lists') ?>">รายการอ่านของฉัน</a>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label for="opacAddToListNote" class="form-label small fw-semibold">โน้ตสั้นๆ (ไม่บังคับ)</label>
                                    <input type="text" id="opacAddToListNote" class="form-control form-control-sm" maxlength="500" placeholder="เช่น อ่านบทที่ 2 สำหรับรายงานวิชา...">
                                </div>
                                <div class="border-top pt-3">
                                    <div class="small fw-semibold mb-2">หรือสร้างรายการอ่านใหม่ด่วน</div>
                                    <div class="input-group input-group-sm">
                                        <input type="text" id="opacQuickNewListName" class="form-control" maxlength="120" placeholder="ชื่อรายการใหม่ เช่น วิจัยเทอม 1">
                                        <button type="button" id="opacQuickCreateListBtn" class="btn btn-outline-primary">สร้างรายการ</button>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">ยกเลิก</button>
                                <button type="submit" id="opacAddToListSubmitBtn" class="btn btn-primary btn-sm fw-semibold">
                                    <i class="bi bi-plus-circle me-1"></i>เพิ่มลงรายการ
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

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

                // 5. Book Cart Button on Detail Page
                var detailCartBtn = document.getElementById('opacDetailCartBtn');
                if (detailCartBtn) {
                    detailCartBtn.addEventListener('click', function () {
                        if (window.OpacAcademic && typeof window.OpacAcademic.toggleCart === 'function') {
                            window.OpacAcademic.toggleCart({
                                id: parseInt(biblioId, 10),
                                title: detailCartBtn.getAttribute('data-book-title') || '',
                                author: detailCartBtn.getAttribute('data-book-author') || '',
                                call_number: detailCartBtn.getAttribute('data-book-call-number') || '',
                                pub_year: detailCartBtn.getAttribute('data-book-pub-year') || '',
                                isbn: detailCartBtn.getAttribute('data-book-isbn') || ''
                            });
                        }
                    });
                    if (window.OpacAcademic && typeof window.OpacAcademic.syncCartToggleButtons === 'function') {
                        window.OpacAcademic.syncCartToggleButtons();
                    }
                }

                // 6. Citation Generator Modal
                var openCitBtn = document.getElementById('opacOpenCitationModalBtn');
                var citModalEl = document.getElementById('opacCitationModal');
                var citLoading = document.getElementById('opacCitationLoading');
                var citError = document.getElementById('opacCitationError');
                var citTabsWrap = document.getElementById('opacCitationTabsWrap');
                var citationsLoaded = false;
                var cachedCitations = {};

                async function loadBookCitations() {
                    if (citationsLoaded || !biblioId) return;
                    if (citLoading) citLoading.classList.remove('d-none');
                    if (citError) citError.classList.add('d-none');
                    if (citTabsWrap) citTabsWrap.classList.add('d-none');
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/citations', null, { silent: true });
                        var d = (res && res.data) || {};
                        var map = d.citations && typeof d.citations === 'object' ? d.citations : d;
                        cachedCitations = {
                            apa: String(map.apa || map.apa7 || ''),
                            mla: String(map.mla || map.mla9 || ''),
                            chicago: String(map.chicago || ''),
                            ieee: String(map.ieee || '')
                        };
                        ['apa', 'mla', 'chicago', 'ieee'].forEach(function (fmt) {
                            var box = document.getElementById('opacCitationText-' + fmt);
                            if (box) {
                                box.textContent = cachedCitations[fmt] || 'ไม่มีข้อมูลสำหรับรูปแบบนี้';
                            }
                        });
                        citationsLoaded = true;
                        if (citTabsWrap) citTabsWrap.classList.remove('d-none');
                    } catch (err) {
                        if (citError) {
                            citError.textContent = (err && err.message) || 'ไม่สามารถโหลดข้อมูลบรรณานุกรมได้';
                            citError.classList.remove('d-none');
                        }
                    } finally {
                        if (citLoading) citLoading.classList.add('d-none');
                    }
                }

                if (openCitBtn && citModalEl && window.bootstrap) {
                    openCitBtn.addEventListener('click', function () {
                        window.bootstrap.Modal.getOrCreateInstance(citModalEl).show();
                        loadBookCitations();
                    });
                }

                document.querySelectorAll('.opac-copy-citation-btn').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        var fmt = btn.getAttribute('data-citation-format') || 'apa';
                        var boxEl = document.getElementById('opacCitationText-' + fmt);
                        var text = (cachedCitations[fmt] || (boxEl ? boxEl.textContent : '') || '').trim();
                        if (window.OpacAcademic && typeof window.OpacAcademic.copyText === 'function') {
                            window.OpacAcademic.copyText(text, 'คัดลอกบรรณานุกรม (' + fmt.toUpperCase() + ') แล้ว');
                        }
                    });
                });

                // 7. Add to Reading List Modal
                var openListBtn = document.getElementById('opacOpenAddToListBtn');
                var addToListModalEl = document.getElementById('opacAddToListModal');
                var addToListForm = document.getElementById('opacAddToListForm');
                var targetListSelect = document.getElementById('opacTargetReadingList');
                var noListsHint = document.getElementById('opacNoListsHint');
                var addToListNote = document.getElementById('opacAddToListNote');
                var addToListSubmit = document.getElementById('opacAddToListSubmitBtn');
                var quickListInput = document.getElementById('opacQuickNewListName');
                var quickListBtn = document.getElementById('opacQuickCreateListBtn');

                async function loadMemberListsForSelect(selectIdAfter) {
                    if (!targetListSelect) return;
                    targetListSelect.innerHTML = '<option value="">กำลังโหลดรายการอ่าน...</option>';
                    try {
                        var res = await api.get('/api/v1/member/lists', null, { silent: true });
                        var d = (res && res.data) || {};
                        var lists = Array.isArray(d.items) ? d.items : (Array.isArray(d.lists) ? d.lists : (Array.isArray(d) ? d : []));
                        targetListSelect.innerHTML = '';
                        if (lists.length === 0) {
                            targetListSelect.innerHTML = '<option value="">— ยังไม่มีรายการอ่าน —</option>';
                            if (noListsHint) noListsHint.classList.remove('d-none');
                            if (addToListSubmit) addToListSubmit.disabled = true;
                            return;
                        }
                        if (noListsHint) noListsHint.classList.add('d-none');
                        if (addToListSubmit) addToListSubmit.disabled = false;
                        lists.forEach(function (lst) {
                            var opt = document.createElement('option');
                            opt.value = String(lst.id);
                            opt.textContent = lst.name + (lst.item_count !== undefined ? ' (' + lst.item_count + ' เล่ม)' : '');
                            if (selectIdAfter && Number(lst.id) === Number(selectIdAfter)) {
                                opt.selected = true;
                            }
                            targetListSelect.appendChild(opt);
                        });
                    } catch (_) {
                        targetListSelect.innerHTML = '<option value="">ไม่สามารถโหลดรายการอ่านได้</option>';
                    }
                }

                if (openListBtn) {
                    openListBtn.addEventListener('click', function () {
                        if (openListBtn.getAttribute('data-authenticated') !== '1') {
                            api.toast('กรุณาเข้าสู่ระบบสมาชิกก่อนเพิ่มหนังสือเข้า Reading List', 'info');
                            window.location.href = api.url('/login?redirect=' + encodeURIComponent(window.location.pathname));
                            return;
                        }
                        if (addToListModalEl && window.bootstrap) {
                            window.bootstrap.Modal.getOrCreateInstance(addToListModalEl).show();
                            loadMemberListsForSelect(null);
                        }
                    });
                }

                if (quickListBtn && quickListInput) {
                    quickListBtn.addEventListener('click', async function () {
                        var name = quickListInput.value.trim();
                        if (!name) {
                            api.toast('กรุณาระบุชื่อรายการอ่านใหม่', 'warning');
                            return;
                        }
                        quickListBtn.disabled = true;
                        try {
                            var res = await api.post('/api/v1/member/lists', { name: name, description: '', is_public: 0 });
                            var created = (res && res.data && (res.data.list || res.data)) || {};
                            quickListInput.value = '';
                            api.toast('สร้างรายการอ่าน "' + name + '" แล้ว', 'success');
                            await loadMemberListsForSelect(created.id || null);
                        } catch (_) {
                        } finally {
                            quickListBtn.disabled = false;
                        }
                    });
                }

                if (addToListForm) {
                    addToListForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        var listId = targetListSelect ? targetListSelect.value.trim() : '';
                        if (!listId) {
                            api.toast('กรุณาเลือกรายการอ่านก่อน', 'warning');
                            return;
                        }
                        if (addToListSubmit) addToListSubmit.disabled = true;
                        try {
                            await api.post('/api/v1/member/lists/' + encodeURIComponent(listId) + '/items', {
                                biblio_id: parseInt(biblioId, 10),
                                note: addToListNote ? addToListNote.value.trim() : ''
                            });
                            api.toast('เพิ่มหนังสือลงใน Reading List เรียบร้อยแล้ว', 'success');
                            if (addToListNote) addToListNote.value = '';
                            if (addToListModalEl && window.bootstrap) {
                                window.bootstrap.Modal.getOrCreateInstance(addToListModalEl).hide();
                            }
                        } catch (_) {
                        } finally {
                            if (addToListSubmit) addToListSubmit.disabled = false;
                        }
                    });
                }

                // 8. Virtual Shelf Browser
                var shelfStrip = document.getElementById('opacShelfBrowserStrip');
                var shelfLeftBtn = document.getElementById('opacShelfScrollLeft');
                var shelfRightBtn = document.getElementById('opacShelfScrollRight');

                if (shelfLeftBtn && shelfStrip) {
                    shelfLeftBtn.addEventListener('click', function () {
                        shelfStrip.scrollBy({ left: -340, behavior: 'smooth' });
                    });
                }
                if (shelfRightBtn && shelfStrip) {
                    shelfRightBtn.addEventListener('click', function () {
                        shelfStrip.scrollBy({ left: 340, behavior: 'smooth' });
                    });
                }

                async function loadVirtualShelf() {
                    if (!biblioId || !shelfStrip) return;
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/shelf-browse', null, { silent: true });
                        var d = (res && res.data) || {};
                        var shelfItems = [];
                        var prevList = Array.isArray(d.previous) ? d.previous : (Array.isArray(d.prev) ? d.prev : null);
                        if (prevList || Array.isArray(d.next)) {
                            (prevList || []).forEach(function (b) { shelfItems.push(Object.assign({}, b, { _isCurrent: false })); });
                            if (d.current && typeof d.current === 'object') {
                                shelfItems.push(Object.assign({}, d.current, { _isCurrent: true }));
                            }
                            (d.next || []).forEach(function (b) { shelfItems.push(Object.assign({}, b, { _isCurrent: false })); });
                        } else if (Array.isArray(d.items)) {
                            shelfItems = d.items.map(function (b) {
                                return Object.assign({}, b, { _isCurrent: Number(b.id || b.biblio_id) === Number(biblioId) });
                            });
                        }

                        if (shelfItems.length === 0) {
                            shelfStrip.innerHTML = '<div class="small text-body-secondary py-2">ไม่พบรายการหนังสือใกล้เคียงตามเลขเรียกหนังสือ</div>';
                            return;
                        }

                        shelfStrip.innerHTML = '';
                        var currentEl = null;
                        shelfItems.forEach(function (item) {
                            var itemId = Number(item.id || item.biblio_id || 0);
                            var isCur = Boolean(item._isCurrent) || itemId === Number(biblioId);
                            var a = document.createElement('a');
                            a.href = api.url('/books/' + itemId);
                            a.className = 'opac-shelf-item' + (isCur ? ' opac-shelf-item-current' : '');
                            var coverUrl = item.cover_url
                                ? String(item.cover_url)
                                : (itemId > 0 ? api.url('/api/v1/books/' + itemId + '/cover?size=thumb') : '');
                            var callNo = item.call_number ? api.escapeHtml(String(item.call_number)) : '—';
                            var coverMarkup = coverUrl
                                ? '<img src="' + api.escapeHtml(coverUrl) + '" alt="' + api.escapeHtml(item.title || '') + '" class="opac-shelf-cover" loading="lazy" onerror="this.classList.add(\'d-none\');if(this.nextElementSibling)this.nextElementSibling.classList.remove(\'d-none\');">' +
                                  '<div class="opac-shelf-cover-placeholder d-none"><i class="bi bi-book fs-4 mb-1"></i><span style="font-size:0.65rem;">' + callNo + '</span></div>'
                                : '<div class="opac-shelf-cover-placeholder"><i class="bi bi-book fs-4 mb-1"></i><span style="font-size:0.65rem;">' + callNo + '</span></div>';

                            a.innerHTML =
                                coverMarkup +
                                (isCur ? '<span class="badge text-bg-primary mb-1 align-self-start" style="font-size:0.65rem;">เล่มปัจจุบัน</span>' : '') +
                                '<div class="opac-shelf-title">' + api.escapeHtml(item.title || 'ไม่มีชื่อเรื่อง') + '</div>' +
                                '<div class="text-body-secondary text-truncate" style="font-size:0.72rem;">' + api.escapeHtml(item.author || 'ไม่ระบุผู้แต่ง') + '</div>' +
                                '<div class="mt-auto pt-1"><code style="font-size:0.72rem;">' + callNo + '</code></div>';

                            shelfStrip.appendChild(a);
                            if (isCur) currentEl = a;
                        });

                        if (currentEl) {
                            shelfStrip.scrollLeft = Math.max(0, currentEl.offsetLeft - (shelfStrip.clientWidth / 2) + (currentEl.clientWidth / 2));
                        }
                    } catch (_) {
                        shelfStrip.innerHTML = '<div class="small text-body-secondary py-2">ไม่สามารถโหลดชั้นหนังสือเสมือนได้ในขณะนี้</div>';
                    }
                }
                loadVirtualShelf();

                // 9. Serials Holdings Table (only shown if holdings exist)
                var serialsSection = document.getElementById('opacBookSerialsSection');
                var serialsTbody = document.getElementById('opacBookSerialsTbody');

                async function loadBookSerials() {
                    if (!biblioId || !serialsSection || !serialsTbody) return;
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/serials', null, { silent: true });
                        var d = (res && res.data) || {};
                        var rows = Array.isArray(d.items) ? d.items : (Array.isArray(d.holdings) ? d.holdings : (Array.isArray(d) ? d : []));
                        if (rows.length === 0) {
                            serialsSection.classList.add('d-none');
                            return;
                        }
                        var statusMap = {
                            received: { label: 'ได้รับแล้ว', cls: 'text-bg-success' },
                            expected: { label: 'รอรับ', cls: 'text-bg-info' },
                            missing: { label: 'สูญหาย/ขาด', cls: 'text-bg-danger' },
                            bound: { label: 'เย็บเล่มแล้ว', cls: 'text-bg-primary' }
                        };
                        serialsTbody.innerHTML = '';
                        rows.forEach(function (row) {
                            var stKey = String(row.status || 'received').toLowerCase();
                            var stInfo = statusMap[stKey] || { label: stKey, cls: 'text-bg-secondary' };
                            var volIssue = [
                                row.volume ? 'ปีที่ ' + row.volume : '',
                                row.issue ? 'ฉบับที่ ' + row.issue : ''
                            ].filter(Boolean).join(' ') || '—';
                            var tr = document.createElement('tr');
                            tr.innerHTML =
                                '<td class="fw-medium">' + api.escapeHtml(volIssue) + '</td>' +
                                '<td>' + api.escapeHtml(row.pub_date || '—') + '</td>' +
                                '<td>' + api.escapeHtml(row.issn || '—') + '</td>' +
                                '<td>' + api.escapeHtml(row.branch_code || '—') + '</td>' +
                                '<td><code>' + api.escapeHtml(row.call_number || '—') + '</code></td>' +
                                '<td><span class="badge ' + stInfo.cls + '">' + api.escapeHtml(stInfo.label) + '</span></td>' +
                                '<td class="text-body-secondary">' + api.escapeHtml(row.note || '') + '</td>';
                            serialsTbody.appendChild(tr);
                        });
                        serialsSection.classList.remove('d-none');
                    } catch (_) {
                        serialsSection.classList.add('d-none');
                    }
                }
                loadBookSerials();

                // 10. Shelf Map / Floor Guide (GET /api/v1/books/{id}/shelf-map)
                var shelfMapContent = document.getElementById('opacShelfMapContent');
                var shelfMapFloorBadge = document.getElementById('opacShelfMapFloorBadge');
                var activeLocale = (document.documentElement.lang || 'th').toLowerCase() === 'en' ? 'en' : 'th';

                function pickLoc(obj, thKey, enKey, fallbackKey) {
                    if (!obj || typeof obj !== 'object') return '';
                    var p = activeLocale === 'en' ? obj[enKey] : obj[thKey];
                    var s = activeLocale === 'en' ? obj[thKey] : obj[enKey];
                    var f = fallbackKey ? obj[fallbackKey] : '';
                    return String(p || s || f || '').trim();
                }

                function buildFloorPlanSvg(matchedZone, floorZones) {
                    var SVG_NS = 'http://www.w3.org/2000/svg';
                    var svg = document.createElementNS(SVG_NS, 'svg');
                    svg.setAttribute('viewBox', '0 0 360 220');
                    svg.setAttribute('class', 'opac-shelf-map-svg mt-2');
                    svg.setAttribute('role', 'img');
                    svg.setAttribute('aria-label', activeLocale === 'en' ? 'Library floor plan' : 'แผนผังชั้นวางหนังสือ');

                    // Outer room frame
                    var bg = document.createElementNS(SVG_NS, 'rect');
                    bg.setAttribute('x', '10');
                    bg.setAttribute('y', '10');
                    bg.setAttribute('width', '340');
                    bg.setAttribute('height', '200');
                    bg.setAttribute('rx', '10');
                    bg.setAttribute('fill', 'none');
                    bg.setAttribute('stroke', 'currentColor');
                    bg.setAttribute('stroke-opacity', '0.2');
                    bg.setAttribute('stroke-width', '1.5');
                    svg.appendChild(bg);

                    // Subtle grid lines
                    [110, 230].forEach(function (gx) {
                        var line = document.createElementNS(SVG_NS, 'line');
                        line.setAttribute('x1', String(gx));
                        line.setAttribute('y1', '14');
                        line.setAttribute('x2', String(gx));
                        line.setAttribute('y2', '206');
                        line.setAttribute('stroke', 'currentColor');
                        line.setAttribute('stroke-opacity', '0.07');
                        line.setAttribute('stroke-dasharray', '4 4');
                        svg.appendChild(line);
                    });

                    function toCoord(val, maxDim, pad) {
                        var n = Number(val);
                        if (!Number.isFinite(n)) return maxDim / 2;
                        if (n >= 0 && n <= 100) {
                            return pad + (n / 100) * (maxDim - pad * 2);
                        }
                        return Math.max(pad, Math.min(maxDim - pad, n));
                    }

                    var matchedId = matchedZone && matchedZone.id !== undefined ? String(matchedZone.id) : '';
                    var zones = Array.isArray(floorZones) && floorZones.length > 0 ? floorZones : (matchedZone ? [matchedZone] : []);

                    zones.forEach(function (z) {
                        var zx = toCoord(z.map_x, 360, 34);
                        var zy = toCoord(z.map_y, 220, 30);
                        var isMatched = (matchedId !== '' && String(z.id) === matchedId) ||
                            (matchedZone && z === matchedZone);

                        var rect = document.createElementNS(SVG_NS, 'rect');
                        rect.setAttribute('x', String(zx - 32));
                        rect.setAttribute('y', String(zy - 18));
                        rect.setAttribute('width', '64');
                        rect.setAttribute('height', '36');
                        rect.setAttribute('rx', '6');
                        rect.setAttribute('fill', isMatched ? '#1d4ed8' : '#64748b');
                        rect.setAttribute('fill-opacity', isMatched ? '0.22' : '0.12');
                        rect.setAttribute('stroke', isMatched ? '#1d4ed8' : '#64748b');
                        rect.setAttribute('stroke-width', isMatched ? '2' : '1');
                        svg.appendChild(rect);

                        var label = document.createElementNS(SVG_NS, 'text');
                        label.setAttribute('x', String(zx));
                        label.setAttribute('y', String(zy + 28));
                        label.setAttribute('text-anchor', 'middle');
                        label.setAttribute('font-size', '9.5');
                        label.setAttribute('font-weight', isMatched ? '700' : '500');
                        label.setAttribute('fill', 'currentColor');
                        var zLabel = pickLoc(z, 'zone_name_th', 'zone_name_en', 'zone_code');
                        label.textContent = zLabel.length > 18 ? zLabel.slice(0, 17) + '…' : zLabel;
                        svg.appendChild(label);

                        if (isMatched) {
                            var pulse = document.createElementNS(SVG_NS, 'circle');
                            pulse.setAttribute('cx', String(zx));
                            pulse.setAttribute('cy', String(zy));
                            pulse.setAttribute('r', '7');
                            pulse.setAttribute('fill', 'none');
                            pulse.setAttribute('stroke', '#dc2626');
                            pulse.setAttribute('stroke-width', '2.5');
                            pulse.setAttribute('class', 'opac-map-pulse-ring');
                            svg.appendChild(pulse);

                            var dot = document.createElementNS(SVG_NS, 'circle');
                            dot.setAttribute('cx', String(zx));
                            dot.setAttribute('cy', String(zy));
                            dot.setAttribute('r', '5.5');
                            dot.setAttribute('fill', '#dc2626');
                            dot.setAttribute('stroke', '#ffffff');
                            dot.setAttribute('stroke-width', '1.8');
                            svg.appendChild(dot);
                        }
                    });

                    return svg;
                }

                async function loadShelfMap() {
                    if (!biblioId || !shelfMapContent) return;
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/shelf-map', null, { silent: true });
                        var d = (res && res.data) || {};
                        var zone = d.matched_zone || d.zone || (d.zone_name_th || d.zone_name_en ? d : null);
                        var kohaItemMaps = Array.isArray(d.koha_item_maps) ? d.koha_item_maps : [];
                        var rawZones = Array.isArray(d.all_zones)
                            ? d.all_zones
                            : (Array.isArray(d.floor_zones) ? d.floor_zones : (Array.isArray(d.zones) ? d.zones : []));
                        var floorZones = (zone && zone.floor_number !== undefined && zone.floor_number !== null)
                            ? rawZones.filter(function (z) { return Number(z.floor_number) === Number(zone.floor_number); })
                            : rawZones;

                        if (!zone && kohaItemMaps.length === 0) {
                            shelfMapContent.innerHTML = '<div class="small text-body-secondary">ไม่พบข้อมูลแผนผังชั้นวางสำหรับเลขเรียกหนังสือนี้</div>';
                            return;
                        }

                        var floorNum = zone && zone.floor_number !== undefined && zone.floor_number !== null ? String(zone.floor_number) : '';
                        if (shelfMapFloorBadge && floorNum !== '') {
                            shelfMapFloorBadge.textContent = (activeLocale === 'en' ? 'Floor ' : 'ชั้น ') + floorNum;
                            shelfMapFloorBadge.classList.remove('d-none');
                        }

                        var headerHtml = '';
                        if (zone) {
                            var zoneName = pickLoc(zone, 'zone_name_th', 'zone_name_en', 'zone_code');
                            var zoneDesc = pickLoc(zone, 'description_th', 'description_en', 'description');
                            var callRange = zone.call_number_range
                                ? String(zone.call_number_range)
                                : ((zone.call_number_start || zone.call_prefix_start || '') +
                                    ((zone.call_number_end || zone.call_prefix_end) ? ' – ' + (zone.call_number_end || zone.call_prefix_end) : ''));

                            headerHtml =
                                '<div class="fw-semibold small mb-1">' + api.escapeHtml(zoneName || 'โซนหนังสือ') + '</div>' +
                                (callRange ? '<div class="small text-body-secondary mb-1">ช่วงเลขเรียก: <code>' + api.escapeHtml(callRange) + '</code></div>' : '') +
                                (zoneDesc ? '<div class="small text-body-secondary mb-2">' + api.escapeHtml(zoneDesc) + '</div>' : '');
                        }

                        shelfMapContent.innerHTML = headerHtml;

                        if (kohaItemMaps.length > 0) {
                            var activeIdx = 0;
                            var kohaWrap = document.createElement('div');
                            kohaWrap.className = 'mb-2';

                            var renderKohaMap = function (idx) {
                                var m = kohaItemMaps[idx] || kohaItemMaps[0];
                                var imgSrc = api.url(String(m.image_url || ''));
                                var captionParts = [];
                                if (m.library_name) captionParts.push(m.library_name);
                                if (m.call_number) captionParts.push(m.call_number);
                                if (m.barcode) captionParts.push('บาร์โค้ด: ' + m.barcode);

                                var tabsHtml = '';
                                if (kohaItemMaps.length > 1) {
                                    tabsHtml = '<div class="d-flex flex-wrap gap-1 mb-2">';
                                    kohaItemMaps.forEach(function (item, i) {
                                        var label = item.library_name || item.barcode || ('Item #' + item.item_id);
                                        tabsHtml += '<button type="button" class="btn btn-xs ' +
                                            (i === idx ? 'btn-primary' : 'btn-outline-secondary') +
                                            ' rounded-pill py-0 px-2" style="font-size:0.72rem;" data-koha-map-idx="' + i + '">' +
                                            api.escapeHtml(String(label)) + '</button>';
                                    });
                                    tabsHtml += '</div>';
                                }

                                kohaWrap.innerHTML =
                                    '<div class="d-flex align-items-center justify-content-between gap-2 mb-2">' +
                                    '<span class="badge text-bg-info text-dark" style="font-size:0.7rem;"><i class="bi bi-image me-1"></i>ภาพแผนผังจาก Koha Item</span>' +
                                    '<a href="' + api.escapeHtml(imgSrc) + '" target="_blank" rel="noopener noreferrer" class="small text-decoration-none"><i class="bi bi-arrows-fullscreen me-1"></i>ขยายเต็มจอ</a>' +
                                    '</div>' +
                                    tabsHtml +
                                    '<div class="border rounded-3 overflow-hidden bg-white text-center mb-1" style="cursor: zoom-in;">' +
                                    '<img src="' + api.escapeHtml(imgSrc) + '" alt="แผนผังชั้นวางจาก Koha Item" class="img-fluid" style="max-height: 260px; object-fit: contain;" data-koha-map-zoom="' + api.escapeHtml(imgSrc) + '">' +
                                    '</div>' +
                                    (captionParts.length ? '<div class="text-body-secondary" style="font-size:0.74rem;">' + api.escapeHtml(captionParts.join(' · ')) + '</div>' : '');

                                kohaWrap.querySelectorAll('[data-koha-map-idx]').forEach(function (btn) {
                                    btn.addEventListener('click', function () {
                                        activeIdx = Number(btn.getAttribute('data-koha-map-idx') || 0);
                                        renderKohaMap(activeIdx);
                                    });
                                });

                                var zoomImg = kohaWrap.querySelector('[data-koha-map-zoom]');
                                if (zoomImg) {
                                    zoomImg.addEventListener('click', function () {
                                        var zoomModalEl = document.getElementById('opacShelfMapZoomModal');
                                        var zoomTarget = document.getElementById('opacShelfMapZoomImg');
                                        if (zoomModalEl && zoomTarget && window.bootstrap && window.bootstrap.Modal) {
                                            zoomTarget.src = imgSrc;
                                            window.bootstrap.Modal.getOrCreateInstance(zoomModalEl).show();
                                        } else {
                                            window.open(imgSrc, '_blank', 'noopener,noreferrer');
                                        }
                                    });
                                }
                            };

                            renderKohaMap(0);
                            shelfMapContent.appendChild(kohaWrap);

                            if (zone) {
                                var svgToggleWrap = document.createElement('div');
                                svgToggleWrap.className = 'mt-2';
                                var svgToggleBtn = document.createElement('button');
                                svgToggleBtn.type = 'button';
                                svgToggleBtn.className = 'btn btn-outline-secondary btn-sm w-100';
                                svgToggleBtn.innerHTML = '<i class="bi bi-map me-1"></i>แสดงแผนผังโซน SVG เพิ่มเติม';
                                var svgHolder = document.createElement('div');
                                svgHolder.className = 'mt-2 d-none';
                                svgHolder.appendChild(buildFloorPlanSvg(zone, floorZones));
                                svgToggleBtn.addEventListener('click', function () {
                                    var hidden = svgHolder.classList.toggle('d-none');
                                    svgToggleBtn.innerHTML = hidden
                                        ? '<i class="bi bi-map me-1"></i>แสดงแผนผังโซน SVG เพิ่มเติม'
                                        : '<i class="bi bi-chevron-up me-1"></i>ซ่อนแผนผังโซน SVG';
                                });
                                svgToggleWrap.appendChild(svgToggleBtn);
                                svgToggleWrap.appendChild(svgHolder);
                                shelfMapContent.appendChild(svgToggleWrap);
                            }
                        } else if (zone) {
                            shelfMapContent.appendChild(buildFloorPlanSvg(zone, floorZones));
                        }
                    } catch (_) {
                        shelfMapContent.innerHTML = '<div class="small text-body-secondary">ไม่สามารถโหลดแผนผังชั้นวางได้ในขณะนี้</div>';
                    }
                }
                loadShelfMap();

                // 11. User Tags (GET/POST/DELETE /api/v1/books/{id}/tags)
                var tagsSection = document.getElementById('opacBookTagsSection');
                var tagsListEl = document.getElementById('opacBookTagsList');
                var addTagForm = document.getElementById('opacAddTagForm');
                var addTagInput = document.getElementById('opacAddTagInput');
                var addTagBtn = document.getElementById('opacAddTagBtn');

                async function loadBookTags() {
                    if (!biblioId || !tagsListEl) return;
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/tags', null, { silent: true });
                        var d = (res && res.data) || {};
                        var items = Array.isArray(d.items) ? d.items : (Array.isArray(d.tags) ? d.tags : (Array.isArray(d) ? d : []));

                        if (items.length === 0) {
                            tagsListEl.innerHTML = '<span class="small text-body-secondary">ยังไม่มีแท็กจากผู้อ่าน เป็นคนแรกที่ติดแท็กให้หนังสือเล่มนี้!</span>';
                            return;
                        }

                        tagsListEl.innerHTML = '';
                        items.forEach(function (item) {
                            var tagName = String(item.tag || item.name || '').trim();
                            if (!tagName) return;
                            var count = Number(item.count || item.tag_count || 1);
                            var isMine = Boolean(item.mine);

                            var chip = document.createElement('span');
                            chip.className = 'opac-tag-chip';

                            var link = document.createElement('a');
                            link.href = api.url('/?q=' + encodeURIComponent(tagName));
                            link.textContent = '#' + tagName + (count > 1 ? ' (' + count + ')' : '');
                            chip.appendChild(link);

                            if (isMine) {
                                var rmBtn = document.createElement('button');
                                rmBtn.type = 'button';
                                rmBtn.className = 'opac-tag-remove-btn';
                                rmBtn.title = 'ลบแท็กของฉัน';
                                rmBtn.setAttribute('aria-label', 'ลบแท็ก ' + tagName);
                                rmBtn.textContent = '×';
                                rmBtn.addEventListener('click', async function () {
                                    rmBtn.disabled = true;
                                    try {
                                        await api.delete(
                                            '/api/v1/books/' + encodeURIComponent(biblioId) + '/tags?tag=' + encodeURIComponent(tagName),
                                            { body: { tag: tagName } }
                                        );
                                        api.toast('ลบแท็ก "' + tagName + '" แล้ว', 'success');
                                        loadBookTags();
                                    } catch (_) {
                                        rmBtn.disabled = false;
                                    }
                                });
                                chip.appendChild(rmBtn);
                            }

                            tagsListEl.appendChild(chip);
                        });
                    } catch (_) {
                        tagsListEl.innerHTML = '<span class="small text-body-secondary">ไม่สามารถโหลดแท็กได้</span>';
                    }
                }

                if (addTagForm && addTagInput) {
                    addTagForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        var tagVal = addTagInput.value.trim();
                        if (!tagVal) return;
                        if (addTagBtn) addTagBtn.disabled = true;
                        try {
                            await api.post('/api/v1/books/' + encodeURIComponent(biblioId) + '/tags', { tag: tagVal });
                            addTagInput.value = '';
                            api.toast('เพิ่มแท็กเรียบร้อยแล้ว', 'success');
                            loadBookTags();
                        } catch (_) {
                        } finally {
                            if (addTagBtn) addTagBtn.disabled = false;
                        }
                    });
                }
                loadBookTags();

                // 12. Reader Reviews (GET/POST /api/v1/books/{id}/reviews)
                var reviewsSummaryEl = document.getElementById('opacReviewsSummary');
                var myReviewNoticeEl = document.getElementById('opacMyReviewNotice');
                var reviewsListEl = document.getElementById('opacReviewsList');
                var reviewForm = document.getElementById('opacReaderReviewForm');
                var reviewStarsWrap = document.getElementById('opacReviewStars');
                var reviewRatingVal = document.getElementById('opacReviewRatingValue');
                var reviewTextEl = document.getElementById('opacReviewText');
                var reviewSubmitBtn = document.getElementById('opacReviewSubmitBtn');

                function renderStarsHtml(rating) {
                    var n = Math.max(0, Math.min(5, Math.round(Number(rating) || 0)));
                    var out = '';
                    for (var i = 1; i <= 5; i++) {
                        out += '<i class="bi ' + (i <= n ? 'bi-star-fill text-warning' : 'bi-star text-body-secondary') + '"></i>';
                    }
                    return out;
                }

                if (reviewStarsWrap && reviewRatingVal) {
                    reviewStarsWrap.querySelectorAll('.opac-star-btn').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            var val = parseInt(btn.getAttribute('data-star') || '5', 10);
                            reviewRatingVal.value = String(val);
                            reviewStarsWrap.querySelectorAll('.opac-star-btn').forEach(function (b) {
                                b.classList.toggle('active', parseInt(b.getAttribute('data-star') || '0', 10) <= val);
                            });
                        });
                    });
                }

                async function loadBookReviews() {
                    if (!biblioId || !reviewsListEl) return;
                    try {
                        var res = await api.get('/api/v1/books/' + encodeURIComponent(biblioId) + '/reviews', null, { silent: true });
                        var d = (res && res.data) || {};
                        var reviews = Array.isArray(d.reviews) ? d.reviews : (Array.isArray(d.items) ? d.items : []);
                        var myReview = d.my_review || null;
                        var summary = (d.summary && typeof d.summary === 'object') ? d.summary : {};
                        var avg = Number(summary.avg_rating !== undefined ? summary.avg_rating : (d.avg_rating || 0));
                        var total = Number(summary.count !== undefined ? summary.count : (d.total !== undefined ? d.total : reviews.length));

                        if (reviewsSummaryEl) {
                            reviewsSummaryEl.textContent = total > 0
                                ? ('คะแนนเฉลี่ย ' + avg.toFixed(1) + ' / 5 จาก ' + total + ' รีวิวที่เผยแพร่')
                                : 'ยังไม่มีรีวิวที่เผยแพร่สำหรับหนังสือเล่มนี้';
                        }

                        if (myReviewNoticeEl) {
                            if (myReview && typeof myReview === 'object') {
                                var st = String(myReview.status || 'pending').toLowerCase();
                                var stCfg = {
                                    pending: { cls: 'alert-warning', badge: 'text-bg-warning text-dark', label: 'รอตรวจสอบ (Pending)', msg: 'รีวิวของคุณอยู่ระหว่างรอผู้ดูแลระบบตรวจสอบก่อนเผยแพร่' },
                                    rejected: { cls: 'alert-danger', badge: 'text-bg-danger', label: 'ไม่ผ่านการอนุมัติ (Rejected)', msg: 'รีวิวของคุณไม่ผ่านเกณฑ์การเผยแพร่ คุณสามารถแก้ไขและส่งใหม่ได้' },
                                    approved: { cls: 'alert-success', badge: 'text-bg-success', label: 'เผยแพร่แล้ว (Approved)', msg: 'รีวิวของคุณได้รับการอนุมัติและเผยแพร่แล้ว' }
                                }[st] || { cls: 'alert-secondary', badge: 'text-bg-secondary', label: st, msg: '' };

                                myReviewNoticeEl.className = 'alert small mb-3 ' + stCfg.cls;
                                myReviewNoticeEl.innerHTML =
                                    '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">' +
                                        '<strong>รีวิวของคุณ</strong>' +
                                        '<span class="badge ' + stCfg.badge + '">' + api.escapeHtml(stCfg.label) + '</span>' +
                                    '</div>' +
                                    '<div>' + api.escapeHtml(stCfg.msg) + '</div>' +
                                    (myReview.review_text ? '<div class="mt-1 text-body-secondary fst-italic">"' + api.escapeHtml(myReview.review_text) + '"</div>' : '');
                            } else {
                                myReviewNoticeEl.classList.add('d-none');
                            }
                        }

                        if (reviews.length === 0) {
                            reviewsListEl.innerHTML = '<div class="small text-body-secondary py-2">ยังไม่มีรีวิวจากผู้อ่าน เป็นคนแรกที่แบ่งปันความคิดเห็น!</div>';
                            return;
                        }

                        reviewsListEl.innerHTML = '';
                        reviews.forEach(function (rev) {
                            var item = document.createElement('div');
                            item.className = 'opac-review-item';
                            var reviewer = rev.reviewer_name || rev.full_name || rev.username || 'สมาชิกห้องสมุด';
                            var dateStr = rev.created_at ? String(rev.created_at).slice(0, 10) : '';
                            item.innerHTML =
                                '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">' +
                                    '<div class="d-flex align-items-center gap-2">' +
                                        '<span class="fw-semibold small">' + api.escapeHtml(reviewer) + '</span>' +
                                        '<span class="small">' + renderStarsHtml(rev.rating) + '</span>' +
                                    '</div>' +
                                    (dateStr ? '<span class="text-body-secondary" style="font-size:0.75rem;">' + api.escapeHtml(dateStr) + '</span>' : '') +
                                '</div>' +
                                '<p class="small mb-0 text-body" style="white-space: pre-line;">' + api.escapeHtml(rev.review_text || '') + '</p>';
                            reviewsListEl.appendChild(item);
                        });
                    } catch (_) {
                        if (reviewsSummaryEl) reviewsSummaryEl.textContent = 'ไม่สามารถโหลดรีวิวได้ในขณะนี้';
                    }
                }

                if (reviewForm && reviewTextEl) {
                    reviewForm.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        var text = reviewTextEl.value.trim();
                        if (!text) return;
                        if (reviewSubmitBtn) reviewSubmitBtn.disabled = true;
                        try {
                            await api.post('/api/v1/books/' + encodeURIComponent(biblioId) + '/reviews', {
                                rating: parseInt(reviewRatingVal ? reviewRatingVal.value : '5', 10),
                                review_text: text
                            });
                            reviewTextEl.value = '';
                            api.toast('ส่งรีวิวเรียบร้อยแล้ว! รอผู้ดูแลระบบตรวจสอบ', 'success');
                            loadBookReviews();
                        } catch (_) {
                        } finally {
                            if (reviewSubmitBtn) reviewSubmitBtn.disabled = false;
                        }
                    });
                }
                loadBookReviews();

                // 13. MARC 21 Modal: Live Tag/Text Filter & Copy Buttons
                var marcFilterInput = document.getElementById('opacMarcFilterInput');
                var marcTable = document.getElementById('opacMarcTable');
                var marcFilterCount = document.getElementById('opacMarcFilterCount');
                var marcNoMatchRow = document.getElementById('opacMarcNoMatchRow');

                if (marcFilterInput && marcTable) {
                    var marcRows = Array.prototype.slice.call(marcTable.querySelectorAll('tbody tr.opac-marc-row'));
                    var totalMarcCount = marcRows.length;
                    var marcUnit = marcFilterCount ? (marcFilterCount.getAttribute('data-unit') || 'fields') : 'fields';

                    marcFilterInput.addEventListener('input', function () {
                        var query = marcFilterInput.value.trim().toLowerCase();
                        var visible = 0;
                        marcRows.forEach(function (row) {
                            var hay = row.getAttribute('data-marc-search') || '';
                            var match = query === '' || hay.indexOf(query) !== -1;
                            row.classList.toggle('d-none', !match);
                            if (match) visible++;
                        });
                        if (marcFilterCount) {
                            marcFilterCount.textContent = visible + ' / ' + totalMarcCount + ' ' + marcUnit;
                        }
                        if (marcNoMatchRow) {
                            marcNoMatchRow.classList.toggle('d-none', visible > 0);
                        }
                    });
                }

                function bindMarcCopyButton(btnId) {
                    var btn = document.getElementById(btnId);
                    if (!btn) return;
                    btn.addEventListener('click', async function () {
                        var targetId = btn.getAttribute('data-copy-target') || '';
                        var preEl = targetId ? document.getElementById(targetId) : null;
                        if (!preEl) return;
                        var text = preEl.textContent || '';
                        if (!text) return;

                        var copied = false;
                        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                            try {
                                await navigator.clipboard.writeText(text);
                                copied = true;
                            } catch (_) {
                                copied = false;
                            }
                        }
                        if (!copied) {
                            var ta = document.createElement('textarea');
                            ta.value = text;
                            ta.style.position = 'fixed';
                            ta.style.opacity = '0';
                            document.body.appendChild(ta);
                            ta.select();
                            try {
                                copied = document.execCommand('copy');
                            } catch (_) {
                                copied = false;
                            }
                            document.body.removeChild(ta);
                        }

                        if (copied) {
                            var labelSpan = btn.querySelector('span');
                            var origText = labelSpan ? labelSpan.textContent : '';
                            var copiedLabel = btn.getAttribute('data-copied-label') || 'Copied';
                            if (labelSpan) labelSpan.textContent = copiedLabel;
                            btn.classList.remove('btn-outline-primary');
                            btn.classList.add('btn-success');
                            api.toast(copiedLabel, 'success');
                            window.setTimeout(function () {
                                if (labelSpan && origText) labelSpan.textContent = origText;
                                btn.classList.remove('btn-success');
                                btn.classList.add('btn-outline-primary');
                            }, 1600);
                        }
                    });
                }

                bindMarcCopyButton('opacCopyPlainMarcBtn');
                bindMarcCopyButton('opacCopyRawJsonBtn');
            });
        </script>

        <!-- Shelf Map Image Lightbox Modal -->
        <div class="modal fade" id="opacShelfMapZoomModal" tabindex="-1" aria-labelledby="opacShelfMapZoomModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="opacShelfMapZoomModalLabel">
                            <i class="bi bi-geo-alt-fill text-primary me-2"></i>ภาพแผนผังชั้นวางหนังสือ (Koha Item)
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                    </div>
                    <div class="modal-body text-center bg-light">
                        <img id="opacShelfMapZoomImg" src="" alt="แผนผังชั้นวางหนังสือขนาดขยาย" class="img-fluid rounded">
                    </div>
                </div>
            </div>
        </div>

        <!-- QR Call Number Slip Modal -->
        <div class="modal fade" id="opacQrSlipModal" tabindex="-1" aria-labelledby="opacQrSlipModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="opacQrSlipModalLabel">
                            <i class="bi bi-qr-code text-primary me-2"></i>ส่งเลขเรียกหนังสือเข้ามือถือ (QR Slip)
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button>
                    </div>
                    <div class="modal-body text-center">
                        <!-- QR Mode Switcher -->
                        <div class="btn-group btn-group-sm mb-3" role="group" aria-label="เลือกโหมด QR Code">
                            <button type="button" id="opacQrModeUrlBtn" class="btn btn-outline-primary">
                                <i class="bi bi-globe me-1"></i>ลิงก์เว็บ (Web Slip)
                            </button>
                            <button type="button" id="opacQrModeTextBtn" class="btn btn-outline-primary">
                                <i class="bi bi-card-text me-1"></i>ข้อความออฟไลน์ (Offline)
                            </button>
                        </div>

                        <div id="opacQrModeHint" class="small text-body-secondary mb-2">
                            สแกน QR Code ด้วยกล้องมือถือ เพื่อเปิดใบเลขเรียกหนังสือและแผนผังชั้นวาง
                        </div>

                        <div id="opacQrLocalhostWarn" class="alert alert-warning py-2 px-3 small text-start d-none mb-3">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>
                            <strong>ตรวจพบว่าเปิดผ่าน <code>localhost</code>:</strong> มือถือไม่สามารถเปิดลิงก์ <code>localhost</code> ของเครื่องคอมพิวเตอร์ได้ ระบบจึงสลับเป็นโหมด <strong>ข้อความออฟไลน์</strong> ให้โดยอัตโนมัติ (หากต้องการสแกนเปิดหน้าเว็บ ให้เปิดระบบผ่าน IP วงแลน หรือโดเมนจริง)
                        </div>

                        <div
                            id="opacQrCodeBox"
                            class="d-inline-flex align-items-center justify-content-center p-3 bg-white rounded-3 border shadow-sm mb-2"
                            style="min-width: 196px; min-height: 196px;"
                            data-slip-path="<?= $e($base . '/books/' . $bookId . '/slip') ?>"
                            data-book-call-no="<?= $e(!empty($book['call_number']) ? (string) $book['call_number'] : 'ไม่ระบุ') ?>"
                            data-book-title="<?= $e((string) ($book['title'] ?? '')) ?>"
                            data-book-author="<?= $e((string) ($book['author'] ?? '')) ?>"
                        >
                            <div class="spinner-border text-primary" role="status" aria-hidden="true"></div>
                        </div>

                        <div id="opacQrPayloadPreview" class="small text-body-secondary text-break mb-3" style="font-size: 0.72rem;"></div>

                        <div class="p-3 rounded-3 mb-3 text-start" style="background: var(--opac-surface-subtle); border: 1px solid var(--opac-border);">
                            <div class="small text-body-secondary">เลขเรียกหนังสือ (Call Number)</div>
                            <div class="h4 fw-bold font-monospace text-primary mb-1"><?= $e(!empty($book['call_number']) ? $book['call_number'] : 'ไม่ระบุ') ?></div>
                            <div class="fw-semibold small"><?= $e($book['title'] ?? '') ?></div>
                            <?php if (!empty($book['author'])): ?>
                                <div class="small text-body-secondary"><?= $e($book['author']) ?></div>
                            <?php endif; ?>
                        </div>

                        <div class="d-flex flex-wrap justify-content-center gap-2">
                            <a href="<?= $e($base . '/books/' . $bookId . '/slip') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm rounded-pill px-3">
                                <i class="bi bi-printer me-1"></i>เปิด / พิมพ์ใบสลิป
                            </a>
                            <button type="button" id="opacQrCopyLinkBtn" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                                <i class="bi bi-link-45deg me-1"></i>คัดลอกลิงก์สลิป
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js" defer></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                'use strict';
                var modalEl = document.getElementById('opacQrSlipModal');
                var qrBox = document.getElementById('opacQrCodeBox');
                var copyLinkBtn = document.getElementById('opacQrCopyLinkBtn');
                var modeUrlBtn = document.getElementById('opacQrModeUrlBtn');
                var modeTextBtn = document.getElementById('opacQrModeTextBtn');
                var modeHint = document.getElementById('opacQrModeHint');
                var localhostWarn = document.getElementById('opacQrLocalhostWarn');
                var payloadPreview = document.getElementById('opacQrPayloadPreview');
                if (!modalEl || !qrBox) return;

                var slipPath = qrBox.getAttribute('data-slip-path') || '';
                var callNo = qrBox.getAttribute('data-book-call-no') || '';
                var bookTitle = qrBox.getAttribute('data-book-title') || '';
                var bookAuthor = qrBox.getAttribute('data-book-author') || '';

                var host = (window.location.hostname || '').toLowerCase();
                var isLocalhost = host === 'localhost' || host === '127.0.0.1' || host === '::1' || host === '[::1]' || !window.location.origin || window.location.origin === 'null';
                var slipUrl = (!isLocalhost ? window.location.origin : (window.location.protocol + '//' + window.location.host)) + slipPath;
                var offlineText =
                    'Call No: ' + callNo + '\n' +
                    'Title: ' + bookTitle.slice(0, 120) +
                    (bookAuthor ? ('\nAuthor: ' + bookAuthor.slice(0, 80)) : '');

                var activeMode = isLocalhost ? 'text' : 'url';

                function enableUtf8Qr() {
                    if (typeof window.qrcode !== 'function') return;
                    if (window.qrcode.stringToBytesFuncs && typeof window.qrcode.stringToBytesFuncs['UTF-8'] === 'function') {
                        window.qrcode.stringToBytes = window.qrcode.stringToBytesFuncs['UTF-8'];
                    } else if (typeof window.TextEncoder === 'function') {
                        window.qrcode.stringToBytes = function (s) {
                            return Array.from(new window.TextEncoder().encode(s));
                        };
                    }
                }

                function updateModeButtons() {
                    if (modeUrlBtn) {
                        modeUrlBtn.classList.toggle('btn-primary', activeMode === 'url');
                        modeUrlBtn.classList.toggle('btn-outline-primary', activeMode !== 'url');
                    }
                    if (modeTextBtn) {
                        modeTextBtn.classList.toggle('btn-primary', activeMode === 'text');
                        modeTextBtn.classList.toggle('btn-outline-primary', activeMode !== 'text');
                    }
                    if (localhostWarn) {
                        localhostWarn.classList.toggle('d-none', !isLocalhost);
                    }
                    if (modeHint) {
                        modeHint.textContent = activeMode === 'text'
                            ? 'สแกน QR Code ด้วยกล้องมือถือ เพื่อดูเลขเรียกหนังสือและชื่อเรื่องแบบออฟไลน์ทันที (ไม่ต้องต่อเน็ต/เซิร์ฟเวอร์)'
                            : 'สแกน QR Code ด้วยกล้องมือถือ เพื่อเปิดหน้าใบเลขเรียกหนังสือและแผนผังชั้นวาง';
                    }
                }

                function renderQr() {
                    updateModeButtons();
                    var payload = activeMode === 'text' ? offlineText : slipUrl;
                    if (payloadPreview) {
                        payloadPreview.textContent = activeMode === 'url' ? payload : 'โหมดข้อความออฟไลน์ (พร้อมสแกนได้ทุกมือถือ)';
                    }

                    if (typeof window.qrcode === 'function') {
                        try {
                            enableUtf8Qr();
                            var qr = window.qrcode(0, 'M');
                            qr.addData(payload, 'Byte');
                            qr.make();
                            qrBox.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
                            var svg = qrBox.querySelector('svg');
                            if (svg) {
                                svg.style.width = '184px';
                                svg.style.height = '184px';
                                svg.setAttribute('aria-label', 'QR Code Call Number Slip');
                            }
                            return;
                        } catch (_) {}
                    }
                    // Graceful offline fallback
                    qrBox.innerHTML =
                        '<div class="small text-body-secondary p-2">' +
                        '<i class="bi bi-wifi-off fs-3 d-block mb-1"></i>' +
                        'ไม่สามารถโหลดตัวสร้าง QR Code ได้<br>ใช้ปุ่มคัดลอกลิงก์หรือพิมพ์ใบสลิปด้านล่างแทน' +
                        '</div>';
                }

                if (modeUrlBtn) {
                    modeUrlBtn.addEventListener('click', function () {
                        activeMode = 'url';
                        renderQr();
                    });
                }
                if (modeTextBtn) {
                    modeTextBtn.addEventListener('click', function () {
                        activeMode = 'text';
                        renderQr();
                    });
                }

                modalEl.addEventListener('shown.bs.modal', renderQr);

                if (copyLinkBtn) {
                    copyLinkBtn.addEventListener('click', function () {
                        if (window.OpacAcademic && typeof window.OpacAcademic.copyText === 'function') {
                            window.OpacAcademic.copyText(slipUrl, 'คัดลอกลิงก์ใบเลขเรียกหนังสือแล้ว');
                        } else if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(slipUrl).then(function () {
                                if (window.OpacApi) window.OpacApi.toast('คัดลอกลิงก์ใบเลขเรียกหนังสือแล้ว', 'success');
                            }).catch(function () {});
                        }
                    });
                }
            });
        </script>
    <?php endif; ?>
</div>
