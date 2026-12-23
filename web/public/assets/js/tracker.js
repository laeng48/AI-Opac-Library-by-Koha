/**
 * AI OPAC Implicit & Explicit Feedback Tracker (OpacTracker)
 * - Tracks click, rec_click, bookmark, unbookmark, check_availability, borrow_click, dwell
 * - Sends POST /api/v1/events/interaction (supports keepalive / sendBeacon on page unload)
 * - Provides submitRating() helper for POST /api/v1/ratings
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    const ALLOWED_EVENTS = new Set([
        'click',
        'dwell',
        'bookmark',
        'unbookmark',
        'check_availability',
        'borrow_click',
        'rec_click',
    ]);

    /**
     * Send an implicit interaction event to POST /api/v1/events/interaction.
     */
    async function track(payload, options) {
        if (!payload || typeof payload !== 'object') {
            return false;
        }
        const biblioId = Number(payload.biblio_id || 0);
        const eventType = String(payload.event_type || '');
        if (!biblioId || !ALLOWED_EVENTS.has(eventType)) {
            return false;
        }

        const body = {
            biblio_id: biblioId,
            event_type: eventType,
        };
        if (payload.search_log_id) body.search_log_id = Number(payload.search_log_id);
        if (payload.dwell_seconds !== undefined && payload.dwell_seconds !== null) {
            body.dwell_seconds = Math.max(0, Math.round(Number(payload.dwell_seconds)));
        }
        if (payload.rank_position !== undefined && payload.rank_position !== null) {
            body.rank_position = Math.max(1, Number(payload.rank_position));
        }
        if (payload.metadata && typeof payload.metadata === 'object') {
            body.metadata = payload.metadata;
        }

        const opts = options || {};
        const csrf = api.getCsrfToken();

        if (opts.keepalive) {
            if (csrf) {
                body._csrf = csrf;
            }
            const endpoint = api.url('/api/v1/events/interaction');
            const serialized = JSON.stringify(body);
            try {
                await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-Token': csrf || '',
                    },
                    body: serialized,
                });
                return true;
            } catch (_) {
                if (typeof navigator.sendBeacon === 'function') {
                    try {
                        const blob = new Blob([serialized], { type: 'application/json' });
                        return navigator.sendBeacon(endpoint, blob);
                    } catch (_) {
                        return false;
                    }
                }
                return false;
            }
        }

        try {
            await api.post('/api/v1/events/interaction', body, { silent: true });
            return true;
        } catch (_) {
            return false;
        }
    }

    /**
     * Submit an explicit 1–5 star rating to POST /api/v1/ratings.
     */
    async function submitRating(payload) {
        const rating = Math.min(5, Math.max(1, parseInt(String(payload.rating || '5'), 10) || 5));
        const body = {
            feedback_target: String(payload.feedback_target || 'search_result'),
            rating: rating,
        };
        if (payload.biblio_id) body.biblio_id = Number(payload.biblio_id);
        if (payload.search_log_id) body.search_log_id = Number(payload.search_log_id);
        if (payload.comment && String(payload.comment).trim() !== '') {
            body.comment = String(payload.comment).trim().slice(0, 500);
        }

        return api.post('/api/v1/ratings', body);
    }

    /**
     * Delegated click tracking for links/buttons annotated with data-track-biblio-id.
     */
    function initClickTracking() {
        document.addEventListener('click', function (e) {
            const target = e.target && typeof e.target.closest === 'function'
                ? e.target.closest('[data-track-biblio-id]')
                : null;
            if (!target) {
                return;
            }

            const biblioId = Number(target.getAttribute('data-track-biblio-id') || 0);
            if (!biblioId) {
                return;
            }

            const eventType = target.getAttribute('data-track-event') || 'click';
            const rankPos = target.getAttribute('data-track-rank');
            const searchLogId = target.getAttribute('data-track-search-log-id');

            track(
                {
                    biblio_id: biblioId,
                    event_type: eventType,
                    rank_position: rankPos ? Number(rankPos) : undefined,
                    search_log_id: searchLogId ? Number(searchLogId) : undefined,
                },
                { keepalive: true }
            );
        });
    }

    /**
     * Dwell-time tracking on /books/{id} pages.
     * Fires on visibilitychange (hidden) or pagehide when elapsed >= 3 seconds.
     */
    function initDwellTracking() {
        const ilsBox = document.getElementById('opacIlsAvailabilityBox');
        if (!ilsBox) {
            return;
        }
        const biblioId = Number(ilsBox.getAttribute('data-biblio-id') || 0);
        if (!biblioId) {
            return;
        }

        let visibleStart = Date.now();
        let accumulatedMs = 0;
        let sent = false;

        function flushDwell() {
            if (sent) {
                return;
            }
            if (visibleStart !== null) {
                accumulatedMs += Date.now() - visibleStart;
                visibleStart = null;
            }
            const dwellSeconds = Math.floor(accumulatedMs / 1000);
            if (dwellSeconds < 3) {
                return;
            }
            sent = true;
            track(
                {
                    biblio_id: biblioId,
                    event_type: 'dwell',
                    dwell_seconds: Math.min(dwellSeconds, 3600),
                },
                { keepalive: true }
            );
        }

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') {
                flushDwell();
            } else if (document.visibilityState === 'visible' && !sent) {
                visibleStart = Date.now();
            }
        });

        window.addEventListener('pagehide', flushDwell);
    }

    function init() {
        initClickTracking();
        initDwellTracking();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.OpacTracker = {
        track: track,
        submitRating: submitRating,
    };
})(window, document);
