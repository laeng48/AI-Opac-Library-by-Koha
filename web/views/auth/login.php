<?php

declare(strict_types=1);

/**
 * University LDAP Login View
 *
 * @var string $baseUrl
 * @var string $redirectTo
 * @var array<string, mixed>|null $user
 * @var callable(mixed): string $e
 */

$base = rtrim($baseUrl ?? '', '/');
$redirect = (string) ($redirectTo ?? '');
$currentUser = is_array($user ?? null) ? $user : null;
?>
<div class="container py-4">
    <div class="opac-card opac-login-card p-4 p-md-5">
        <div class="text-center mb-4">
            <div class="opac-brand-icon mx-auto mb-3" style="width: 3.25rem; height: 3.25rem; font-size: 1.5rem;">
                <i class="bi bi-shield-lock-fill"></i>
            </div>
            <h1 class="h4 fw-bold mb-1">เข้าสู่ระบบสมาชิกห้องสมุด</h1>
            <p class="small text-body-secondary mb-0">
                รองรับทั้ง <strong>บัญชีสมาชิกห้องสมุด (Koha)</strong> และ <strong>บัญชีมหาวิทยาลัย (LDAP)</strong> — หากเข้าด้วยบัญชี Koha ระบบจะเชื่อมโยงสิทธิ์จองหนังสือให้อัตโนมัติทันที
            </p>
        </div>

        <?php if ($currentUser !== null): ?>
            <div class="alert alert-success small d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-check-circle-fill"></i>
                <div>
                    คุณเข้าสู่ระบบในชื่อ <strong><?= $e($currentUser['full_name'] ?? $currentUser['username'] ?? '') ?></strong> อยู่แล้ว
                </div>
            </div>
            <div class="d-grid gap-2">
                <a href="<?= $e($base . '/') ?>" class="btn btn-primary">ไปหน้าสืบค้นหนังสือ</a>
            </div>
        <?php else: ?>
            <div id="opacLoginError" class="alert alert-danger small d-none" role="alert"></div>

            <form id="opacLoginForm" data-redirect="<?= $e($redirect) ?>" novalidate>
                <div class="mb-3">
                    <label for="loginUsername" class="form-label small fw-semibold">ชื่อผู้ใช้ (LDAP Username หรือ รหัสสมาชิก Koha / Cardnumber)</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input
                            type="text"
                            id="loginUsername"
                            name="username"
                            class="form-control"
                            autocomplete="username"
                            placeholder="เช่น student01 หรือ 2000003724"
                            maxlength="128"
                            required
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label for="loginPassword" class="form-label small fw-semibold">รหัสผ่าน (Password)</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input
                            type="password"
                            id="loginPassword"
                            name="password"
                            class="form-control"
                            autocomplete="current-password"
                            placeholder="รหัสผ่าน LDAP หรือรหัสผ่าน Koha OPAC"
                            required
                        >
                        <button type="button" id="togglePasswordBtn" class="btn btn-outline-secondary" aria-label="แสดงหรือซ่อนรหัสผ่าน">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>

                <!-- Persistent 30-Day Session Notice -->
                <div class="p-3 rounded-3 mb-4 small" style="background-color: var(--opac-surface-subtle); border: 1px solid var(--opac-border);">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-clock-history text-primary mt-1"></i>
                        <div>
                            <div class="fw-semibold">Persistent Session อัตโนมัติ 30 วัน</div>
                            <div class="text-body-secondary">
                                ระบบจะจดจำการเข้าสู่ระบบอย่างปลอดภัยด้วย HttpOnly Cookie (Sliding 30 วัน) เพื่อความสะดวกในการใช้งานโดยไม่ต้องล็อกอินซ้ำจนกว่าจะกดออกจากระบบ
                            </div>
                        </div>
                    </div>
                </div>

                <div class="d-grid mb-3">
                    <button type="submit" id="opacLoginSubmitBtn" class="btn btn-primary fw-semibold py-2">
                        <span id="opacLoginBtnLabel"><i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบ</span>
                        <span id="opacLoginBtnSpinner" class="spinner-border spinner-border-sm ms-2 d-none" role="status" aria-hidden="true"></span>
                    </button>
                </div>

                <div class="text-center">
                    <a href="<?= $e($base . '/') ?>" class="small text-body-secondary text-decoration-none">
                        <i class="bi bi-arrow-left me-1"></i>ใช้งานต่อในฐานะผู้เยี่ยมชม (Guest)
                    </a>
                </div>
            </form>

            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    'use strict';
                    var api = window.OpacApi;
                    var form = document.getElementById('opacLoginForm');
                    var usernameEl = document.getElementById('loginUsername');
                    var passwordEl = document.getElementById('loginPassword');
                    var toggleBtn = document.getElementById('togglePasswordBtn');
                    var errorBox = document.getElementById('opacLoginError');
                    var submitBtn = document.getElementById('opacLoginSubmitBtn');
                    var spinner = document.getElementById('opacLoginBtnSpinner');

                    if (!api || !form) return;

                    if (toggleBtn && passwordEl) {
                        toggleBtn.addEventListener('click', function () {
                            var isPass = passwordEl.type === 'password';
                            passwordEl.type = isPass ? 'text' : 'password';
                            toggleBtn.innerHTML = isPass ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
                        });
                    }

                    function showError(msg) {
                        errorBox.textContent = msg;
                        errorBox.classList.remove('d-none');
                    }

                    function clearError() {
                        errorBox.textContent = '';
                        errorBox.classList.add('d-none');
                    }

                    form.addEventListener('submit', async function (e) {
                        e.preventDefault();
                        clearError();

                        var username = usernameEl.value.trim();
                        var password = passwordEl.value;

                        if (!username || !password) {
                            showError('กรุณากรอกชื่อผู้ใช้และรหัสผ่านให้ครบถ้วน');
                            return;
                        }

                        submitBtn.disabled = true;
                        spinner.classList.remove('d-none');

                        try {
                            var res = await api.post(
                                '/api/v1/auth/login',
                                { username: username, password: password },
                                { silent: true }
                            );
                            var data = res.data || {};
                            api.toast('เข้าสู่ระบบสำเร็จ ยินดีต้อนรับ!', 'success');

                            var requestedRedirect = (form.getAttribute('data-redirect') || '').trim();
                            var safeRedirect = '';
                            if (requestedRedirect.startsWith('/') && !requestedRedirect.startsWith('//')) {
                                safeRedirect = requestedRedirect;
                            }

                            if (safeRedirect) {
                                window.location.href = safeRedirect;
                            } else if (data.user && data.user.role === 'admin') {
                                window.location.href = api.url('/admin/dashboard');
                            } else {
                                window.location.href = api.url('/');
                            }
                        } catch (err) {
                            showError((err && err.message) || 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง');
                            submitBtn.disabled = false;
                            spinner.classList.add('d-none');
                        }
                    });
                });
            </script>
        <?php endif; ?>
    </div>
</div>
