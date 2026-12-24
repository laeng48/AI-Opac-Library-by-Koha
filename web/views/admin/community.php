<?php

declare(strict_types=1);

/**
 * Admin Community Management View (Review Moderation + Library News Manager)
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */
?>
<div id="adminPageRoot" data-admin-page="community">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
        <div>
            <h1 class="h4 fw-bold mb-1">
                <i class="bi bi-chat-square-heart text-primary me-2"></i>ข่าวประชาสัมพันธ์ &amp; รีวิวผู้อ่าน (Community)
            </h1>
            <div class="small text-body-secondary">อนุมัติรีวิวหนังสือจากสมาชิก และจัดการข่าวสารประกาศบน Discovery Hub</div>
        </div>
        <button type="button" id="btnRefreshCommunity" class="btn btn-outline-primary btn-sm rounded-pill px-3">
            <i class="bi bi-arrow-clockwise me-1"></i>รีเฟรชข้อมูล
        </button>
    </div>

    <!-- Navigation Tabs -->
    <ul class="nav nav-tabs mb-4" id="adminCommunityTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-semibold" id="tab-reviews-btn" data-bs-toggle="tab" data-bs-target="#pane-reviews" type="button" role="tab" aria-controls="pane-reviews" aria-selected="true">
                <i class="bi bi-star-half me-1"></i>ตรวจสอบรีวิวผู้อ่าน (Review Moderation)
                <span id="adminPendingReviewsBadge" class="badge rounded-pill text-bg-warning text-dark ms-1 d-none">0</span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold" id="tab-news-btn" data-bs-toggle="tab" data-bs-target="#pane-news" type="button" role="tab" aria-controls="pane-news" aria-selected="false">
                <i class="bi bi-megaphone me-1"></i>จัดการข่าวห้องสมุด (Library News)
            </button>
        </li>
    </ul>

    <div class="tab-content" id="adminCommunityTabContent">
        <!-- Tab 1: Review Moderation -->
        <div class="tab-pane fade show active" id="pane-reviews" role="tabpanel" aria-labelledby="tab-reviews-btn">
            <div class="opac-card p-3 p-md-4">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <h2 class="h6 fw-bold mb-0">รายการรีวิวหนังสือจากสมาชิก</h2>
                    <div class="d-flex align-items-center gap-2">
                        <label for="adminReviewStatusFilter" class="small text-body-secondary mb-0">สถานะ:</label>
                        <select id="adminReviewStatusFilter" class="form-select form-select-sm" style="width: auto;">
                            <option value="pending" selected>รอตรวจสอบ (Pending)</option>
                            <option value="approved">อนุมัติแล้ว (Approved)</option>
                            <option value="rejected">ไม่อนุมัติ (Rejected)</option>
                            <option value="all">ทั้งหมด (All)</option>
                        </select>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 22%;">หนังสือ</th>
                                <th style="width: 14%;">ผู้รีวิว</th>
                                <th style="width: 10%;">คะแนน</th>
                                <th>ข้อความรีวิว</th>
                                <th style="width: 11%;">สถานะ</th>
                                <th style="width: 11%;">วันที่</th>
                                <th class="text-end" style="width: 15%;">การจัดการ</th>
                            </tr>
                        </thead>
                        <tbody id="adminReviewsTbody">
                            <tr>
                                <td colspan="7" class="text-center text-body-secondary py-4">กำลังโหลดรายการรีวิว...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Tab 2: Library News Manager -->
        <div class="tab-pane fade" id="pane-news" role="tabpanel" aria-labelledby="tab-news-btn">
            <div class="row g-4">
                <!-- Create News Form -->
                <div class="col-lg-5">
                    <div class="opac-card p-3 p-md-4">
                        <h2 class="h6 fw-bold mb-3">
                            <i class="bi bi-plus-circle text-primary me-1"></i>สร้างข่าวประชาสัมพันธ์ใหม่
                        </h2>
                        <form id="adminNewsCreateForm">
                            <div class="mb-3">
                                <label for="newsTitleTh" class="form-label small fw-semibold">หัวข้อข่าว (ภาษาไทย) <span class="text-danger">*</span></label>
                                <input type="text" id="newsTitleTh" name="title_th" class="form-control form-control-sm" maxlength="255" placeholder="เช่น ขยายเวลาเปิดให้บริการห้องสมุดช่วงสอบ" required>
                            </div>
                            <div class="mb-3">
                                <label for="newsTitleEn" class="form-label small fw-semibold">หัวข้อข่าว (English)</label>
                                <input type="text" id="newsTitleEn" name="title_en" class="form-control form-control-sm" maxlength="255" placeholder="e.g., Extended Library Opening Hours for Exams">
                            </div>
                            <div class="mb-3">
                                <label for="newsBodyTh" class="form-label small fw-semibold">เนื้อหาข่าว (ภาษาไทย) <span class="text-danger">*</span></label>
                                <textarea id="newsBodyTh" name="body_th" class="form-control form-control-sm" rows="3" maxlength="3000" placeholder="รายละเอียดประกาศ..." required></textarea>
                            </div>
                            <div class="mb-3">
                                <label for="newsBodyEn" class="form-label small fw-semibold">เนื้อหาข่าว (English)</label>
                                <textarea id="newsBodyEn" name="body_en" class="form-control form-control-sm" rows="3" maxlength="3000" placeholder="Announcement details in English..."></textarea>
                            </div>
                            <div class="mb-3">
                                <label for="newsCategory" class="form-label small fw-semibold">หมวดหมู่</label>
                                <select id="newsCategory" name="category" class="form-select form-select-sm">
                                    <option value="announcement">ประกาศทั่วไป (Announcement)</option>
                                    <option value="event">กิจกรรม / อบรม (Event)</option>
                                    <option value="new_service">บริการใหม่ (New Service)</option>
                                    <option value="maintenance">แจ้งปิดปรับปรุง (Maintenance)</option>
                                </select>
                            </div>
                            <div class="d-flex flex-wrap gap-3 mb-3">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="newsIsPinned" name="is_pinned" value="1">
                                    <label class="form-check-label small" for="newsIsPinned">ปักหมุดด้านบน (Pinned)</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="newsIsPublished" name="is_published" value="1" checked>
                                    <label class="form-check-label small" for="newsIsPublished">เผยแพร่ทันที (Published)</label>
                                </div>
                            </div>
                            <button type="submit" id="adminNewsCreateSubmitBtn" class="btn btn-primary btn-sm w-100 fw-semibold">
                                <i class="bi bi-megaphone-fill me-1"></i>บันทึกข่าวประชาสัมพันธ์
                            </button>
                        </form>
                    </div>
                </div>

                <!-- News List Table -->
                <div class="col-lg-7">
                    <div class="opac-card p-3 p-md-4">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h2 class="h6 fw-bold mb-0">ข่าวสารทั้งหมดในระบบ</h2>
                            <span id="adminNewsCountBadge" class="badge text-bg-secondary">0</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle small mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>หัวข้อข่าว (TH / EN)</th>
                                        <th style="width: 15%;">หมวดหมู่</th>
                                        <th style="width: 16%;">สถานะ</th>
                                        <th class="text-end" style="width: 24%;">จัดการ</th>
                                    </tr>
                                </thead>
                                <tbody id="adminNewsTbody">
                                    <tr>
                                        <td colspan="4" class="text-center text-body-secondary py-4">กำลังโหลดรายการข่าว...</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
