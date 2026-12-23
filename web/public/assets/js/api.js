/**
 * AI OPAC Core API Client & Shared UI Helpers
 * - Reads base URL from <meta name="app-base-url">
 * - Attaches X-CSRF-Token automatically on state-changing requests
 * - Unwraps standard { success, data, meta, error } JSON envelope
 * - Provides safe HTML escaping & SweetAlert2 toast notifications
 */
(function (window, document) {
    'use strict';

    const baseMeta = document.querySelector('meta[name="app-base-url"]');
    const BASE_URL = baseMeta ? baseMeta.getAttribute('content').replace(/\/+$/, '') : '';

    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '').trim() : '';
    }

    function setCsrfToken(token) {
        if (!token || typeof token !== 'string') {
            return;
        }
        let meta = document.querySelector('meta[name="csrf-token"]');
        if (!meta) {
            meta = document.createElement('meta');
            meta.setAttribute('name', 'csrf-token');
            document.head.appendChild(meta);
        }
        meta.setAttribute('content', token.trim());
    }

    function url(path) {
        const normalized = path.startsWith('/') ? path : '/' + path;
        return BASE_URL + normalized;
    }

    function escapeHtml(value) {
        if (value === null || value === undefined) {
            return '';
        }
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function toast(message, icon) {
        const level = icon || 'info';
        if (window.Swal && typeof window.Swal.fire === 'function') {
            window.Swal.fire({
                toast: true,
                position: 'top-end',
                icon: level,
                title: String(message || ''),
                showConfirmButton: false,
                timer: level === 'error' ? 4500 : 2800,
                timerProgressBar: true,
            });
            return;
        }
        if (level === 'error') {
            console.error('[OPAC]', message);
        } else {
            console.info('[OPAC]', message);
        }
    }

    async function refreshCsrfToken() {
        const res = await fetch(url('/api/v1/csrf'), {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const envelope = await res.json().catch(() => null);
        if (res.ok && envelope && envelope.success && envelope.data && envelope.data.csrf_token) {
            setCsrfToken(envelope.data.csrf_token);
            return envelope.data.csrf_token;
        }
        return '';
    }

    /**
     * Core Fetch wrapper returning the full parsed JSON envelope { success, data, meta, error }.
     * Throws an Error with `.code`, `.status`, `.details` when `!envelope.success` or HTTP error.
     */
    async function request(path, options) {
        const opts = Object.assign({ method: 'GET', silent: false, retryCsrf: true }, options || {});
        const method = String(opts.method || 'GET').toUpperCase();
        const isMutating = !['GET', 'HEAD', 'OPTIONS'].includes(method);

        const headers = Object.assign(
            {
                Accept: 'application/json',
            },
            opts.headers || {}
        );

        let body = opts.body;
        if (body !== undefined && body !== null && !(body instanceof FormData) && typeof body === 'object') {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
        }

        if (isMutating) {
            let csrf = getCsrfToken();
            if (!csrf) {
                csrf = await refreshCsrfToken();
            }
            if (csrf) {
                headers['X-CSRF-Token'] = csrf;
            }
        }

        let response;
        try {
            response = await fetch(url(path), {
                method: method,
                credentials: 'same-origin',
                headers: headers,
                body: body,
                signal: opts.signal,
            });
        } catch (networkErr) {
            if (networkErr && networkErr.name === 'AbortError') {
                throw networkErr;
            }
            const err = new Error('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้ กรุณาลองใหม่อีกครั้ง');
            err.code = 'NETWORK_ERROR';
            err.status = 0;
            if (!opts.silent) {
                toast(err.message, 'error');
            }
            throw err;
        }

        const envelope = await response.json().catch(() => null);

        // Auto-retry once on CSRF_INVALID after refreshing token
        if (
            response.status === 403 &&
            opts.retryCsrf &&
            isMutating &&
            envelope &&
            envelope.error &&
            envelope.error.code === 'CSRF_INVALID'
        ) {
            const freshToken = await refreshCsrfToken();
            if (freshToken) {
                return request(path, Object.assign({}, opts, { retryCsrf: false }));
            }
        }

        if (envelope && envelope.data && typeof envelope.data.csrf_token === 'string') {
            setCsrfToken(envelope.data.csrf_token);
        }

        if (!response.ok || !envelope || envelope.success !== true) {
            const errorObj = (envelope && envelope.error) || {};
            const message = errorObj.message || 'เกิดข้อผิดพลาดในการประมวลผลคำขอ';
            const err = new Error(message);
            err.code = errorObj.code || 'HTTP_' + response.status;
            err.status = response.status;
            err.details = errorObj.details || null;
            err.envelope = envelope;
            if (!opts.silent) {
                toast(message, 'error');
            }
            throw err;
        }

        return envelope;
    }

    function get(path, params, options) {
        let finalPath = path;
        if (params && typeof params === 'object') {
            const qs = new URLSearchParams();
            Object.keys(params).forEach(function (key) {
                const val = params[key];
                if (val !== undefined && val !== null && String(val).trim() !== '') {
                    qs.set(key, String(val));
                }
            });
            const qsStr = qs.toString();
            if (qsStr) {
                finalPath += (path.includes('?') ? '&' : '?') + qsStr;
            }
        }
        return request(finalPath, Object.assign({}, options, { method: 'GET' }));
    }

    function post(path, body, options) {
        return request(path, Object.assign({}, options, { method: 'POST', body: body }));
    }

    function patch(path, body, options) {
        return request(path, Object.assign({}, options, { method: 'PATCH', body: body }));
    }

    function del(path, options) {
        return request(path, Object.assign({}, options, { method: 'DELETE' }));
    }

    /**
     * Light / Dark Theme Persistence + Logout Handler
     */
    function initGlobalUi() {
        const htmlEl = document.documentElement;
        const themeBtn = document.getElementById('opacThemeToggle');
        const themeIcon = document.getElementById('opacThemeIcon');

        function applyTheme(theme) {
            const resolved = theme === 'dark' ? 'dark' : 'light';
            htmlEl.setAttribute('data-bs-theme', resolved);
            try {
                window.localStorage.setItem('opac_theme', resolved);
            } catch (_) {
                // Ignore storage errors in restricted contexts
            }
            if (themeIcon) {
                themeIcon.className = resolved === 'dark' ? 'bi bi-sun-fill' : 'bi bi-moon-stars-fill';
            }
            if (themeBtn) {
                themeBtn.setAttribute(
                    'aria-label',
                    resolved === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'
                );
            }
        }

        const currentTheme = htmlEl.getAttribute('data-bs-theme') || 'light';
        applyTheme(currentTheme);

        if (themeBtn) {
            themeBtn.addEventListener('click', function () {
                const next = htmlEl.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
                applyTheme(next);
            });
        }

        // Logout button handler (if signed in)
        const logoutBtn = document.getElementById('opacLogoutBtn');
        if (logoutBtn) {
            logoutBtn.addEventListener('click', async function (e) {
                e.preventDefault();
                logoutBtn.disabled = true;
                try {
                    await post('/api/v1/auth/logout', {});
                    toast('ออกจากระบบเรียบร้อยแล้ว', 'success');
                    window.location.href = url('/');
                } catch (_) {
                    logoutBtn.disabled = false;
                }
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initGlobalUi);
    } else {
        initGlobalUi();
    }

    window.OpacApi = {
        baseUrl: BASE_URL,
        url: url,
        getCsrfToken: getCsrfToken,
        setCsrfToken: setCsrfToken,
        refreshCsrfToken: refreshCsrfToken,
        request: request,
        get: get,
        post: post,
        patch: patch,
        delete: del,
        escapeHtml: escapeHtml,
        toast: toast,
    };
})(window, document);
