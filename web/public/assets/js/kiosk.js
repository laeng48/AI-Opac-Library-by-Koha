/**
 * Library Kiosk Mode Controller
 * - Activates on /kiosk, ?kiosk=1, or persisted sessionStorage flag
 * - Displays top Kiosk status bar with live inactivity countdown
 * - Auto-resets session (clears cart, logs out if signed in, redirects to /kiosk)
 *   after inactivity timeout (default 120s, warning modal at 15s remaining)
 */
(function (window, document) {
    'use strict';

    const STORAGE_KEY = 'opac_kiosk_mode';
    const TIMEOUT_KEY = 'opac_kiosk_timeout';
    const DEFAULT_TIMEOUT = 120;
    const WARNING_THRESHOLD = 15;

    function getBaseUrl() {
        const meta = document.querySelector('meta[name="app-base-url"]');
        return meta ? String(meta.getAttribute('content') || '').replace(/\/+$/, '') : '';
    }

    function readTimeoutSeconds() {
        const params = new URLSearchParams(window.location.search);
        const paramTimeout = parseInt(params.get('timeout') || '', 10);
        if (Number.isFinite(paramTimeout) && paramTimeout >= 30 && paramTimeout <= 600) {
            try { sessionStorage.setItem(TIMEOUT_KEY, String(paramTimeout)); } catch (_) {}
            return paramTimeout;
        }
        const kioskEl = document.querySelector('[data-kiosk-timeout]');
        if (kioskEl) {
            const attrVal = parseInt(kioskEl.getAttribute('data-kiosk-timeout') || '', 10);
            if (Number.isFinite(attrVal) && attrVal >= 30 && attrVal <= 600) {
                try { sessionStorage.setItem(TIMEOUT_KEY, String(attrVal)); } catch (_) {}
                return attrVal;
            }
        }
        try {
            const saved = parseInt(sessionStorage.getItem(TIMEOUT_KEY) || '', 10);
            if (Number.isFinite(saved) && saved >= 30 && saved <= 600) return saved;
        } catch (_) {}
        return DEFAULT_TIMEOUT;
    }

    function shouldActivateKiosk() {
        const params = new URLSearchParams(window.location.search);
        if (params.get('kiosk') === '0') {
            try {
                sessionStorage.removeItem(STORAGE_KEY);
                sessionStorage.removeItem(TIMEOUT_KEY);
            } catch (_) {}
            return false;
        }
        const isKioskRoute =
            Boolean(document.querySelector('[data-kiosk-page="1"]')) ||
            /\/kiosk\/?$/i.test(window.location.pathname);

        if (isKioskRoute || params.get('kiosk') === '1') {
            try { sessionStorage.setItem(STORAGE_KEY, '1'); } catch (_) {}
            return true;
        }
        try {
            return sessionStorage.getItem(STORAGE_KEY) === '1';
        } catch (_) {
            return false;
        }
    }

    function formatSeconds(sec) {
        const s = Math.max(0, Math.floor(sec));
        const mins = Math.floor(s / 60);
        const rem = s % 60;
        return mins + ':' + (rem < 10 ? '0' : '') + rem;
    }

    function initKioskMode() {
        if (!shouldActivateKiosk()) {
            return;
        }

        const base = getBaseUrl();
        const timeoutSeconds = readTimeoutSeconds();
        let remaining = timeoutSeconds;
        let warningModalInstance = null;
        let isResetting = false;

        document.body.classList.add('opac-kiosk-mode');

        const bar = document.getElementById('opacKioskBar');
        const timerEl = document.getElementById('opacKioskTimer');
        const exitBtn = document.getElementById('opacKioskExitBtn');
        const resetNowBtn = document.getElementById('opacKioskResetNowBtn');
        const warnModalEl = document.getElementById('opacKioskWarnModal');
        const warnSecEl = document.getElementById('opacKioskWarnSeconds');
        const stayBtn = document.getElementById('opacKioskStayBtn');

        if (bar) {
            bar.classList.remove('d-none');
        }

        function updateTimerDisplay() {
            if (timerEl) {
                timerEl.textContent = formatSeconds(remaining);
            }
            if (warnSecEl) {
                warnSecEl.textContent = String(Math.max(0, remaining));
            }
        }

        async function performKioskReset() {
            if (isResetting) return;
            isResetting = true;
            try {
                if (window.OpacAcademic && typeof window.OpacAcademic.clearCart === 'function') {
                    window.OpacAcademic.clearCart();
                } else {
                    localStorage.removeItem('opac_book_cart_v1');
                }
            } catch (_) {}

            // Best-effort logout if a patron accidentally signed in on a public kiosk
            if (window.OpacApi && document.getElementById('opacLogoutBtn')) {
                try {
                    await window.OpacApi.post('/api/v1/auth/logout', {}, { silent: true });
                } catch (_) {}
            }

            window.location.href = base + '/kiosk';
        }

        function resetInactivityTimer() {
            if (isResetting) return;
            remaining = timeoutSeconds;
            updateTimerDisplay();
            if (warningModalInstance && warnModalEl && warnModalEl.classList.contains('show')) {
                warningModalInstance.hide();
            }
        }

        if (exitBtn) {
            exitBtn.addEventListener('click', function () {
                try {
                    sessionStorage.removeItem(STORAGE_KEY);
                    sessionStorage.removeItem(TIMEOUT_KEY);
                } catch (_) {}
                window.location.href = base + '/?kiosk=0';
            });
        }

        if (resetNowBtn) {
            resetNowBtn.addEventListener('click', function () {
                performKioskReset();
            });
        }

        if (stayBtn) {
            stayBtn.addEventListener('click', function () {
                resetInactivityTimer();
            });
        }

        ['mousemove', 'mousedown', 'keydown', 'touchstart', 'scroll'].forEach(function (evt) {
            window.addEventListener(evt, resetInactivityTimer, { passive: true });
        });

        updateTimerDisplay();

        window.setInterval(function () {
            if (isResetting) return;
            // On the idle /kiosk landing page with an empty input, keep timer paused
            const isLanding = Boolean(document.querySelector('[data-kiosk-page="1"]'));
            const landingInput = document.getElementById('opacKioskSearchInput');
            if (isLanding && (!landingInput || !landingInput.value.trim())) {
                remaining = timeoutSeconds;
                updateTimerDisplay();
                return;
            }

            remaining -= 1;
            updateTimerDisplay();

            if (remaining <= WARNING_THRESHOLD && remaining > 0) {
                if (warnModalEl && window.bootstrap && window.bootstrap.Modal) {
                    warningModalInstance = window.bootstrap.Modal.getOrCreateInstance(warnModalEl);
                    if (!warnModalEl.classList.contains('show')) {
                        warningModalInstance.show();
                    }
                }
            } else if (remaining <= 0) {
                performKioskReset();
            }
        }, 1000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initKioskMode);
    } else {
        initKioskMode();
    }
})(window, document);
