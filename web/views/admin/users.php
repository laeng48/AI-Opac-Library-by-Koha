<?php

declare(strict_types=1);

/**
 * Admin User Management & RBAC View (DataTables Server-Side)
 *
 * @var string $baseUrl
 * @var callable(mixed): string $e
 */
?>
<div id="adminPageRoot" data-admin-page="users">
    <div class="opac-card p-4 mb-4">
        <h2 class="h5 fw-bold mb-1"><i class="bi bi-people text-primary me-2"></i>จัดการผู้ใช้งานและสิทธิ์การเข้าถึง (RBAC)</h2>
        <p class="small text-body-secondary mb-0">
            กำหนดสิทธิ์บทบาท (<code>member</code> / <code>admin</code>) และสถานะการใช้งานของสมาชิกที่ซิงค์จาก LDAP มหาวิทยาลัย (ระบบป้องกันไม่ให้ผู้ดูแลระบบปลดสิทธิ์ตนเอง)
        </p>
    </div>

    <div class="opac-card p-4">
        <div class="table-responsive">
            <table id="adminUsersTable" class="table table-hover align-middle small w-100">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>ชื่อ-นามสกุล</th>
                        <th>คณะ / หน่วยงาน</th>
                        <th>ประเภท</th>
                        <th>บัญชี Koha (Cardnumber)</th>
                        <th>บทบาท (Role)</th>
                        <th>สถานะใช้งาน</th>
                        <th>เข้าสู่ระบบล่าสุด</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>
