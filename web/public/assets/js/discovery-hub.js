/**
 * AI OPAC Discovery Hub Client
 * - Fetches GET /api/v1/discovery/hub -> { data: { new_arrivals, popular_books, news } }
 * - Renders Library News & Announcements, New Arrivals strip, and Popular Books strip
 * - Respects document.documentElement.lang ('th' | 'en') for localized titles/bodies
 * - Automatically collapses when a search query is submitted so results stay front & center
 * - 100% XSS-safe via OpacApi.escapeHtml and .textContent
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    function getLocale() {
        return (document.documentElement.lang || 'th').toLowerCase() === 'en' ? 'en' : 'th';
    }

    function pickLocalized(item, thKey, enKey, fallbackKey) {
        const locale = getLocale();
        const primary = locale === 'en' ? item[enKey] : item[thKey];
        const secondary = locale === 'en' ? item[thKey] : item[enKey];
        const fallback = fallbackKey ? item[fallbackKey] : '';
        return String(primary || secondary || fallback || '').trim();
    }

    function formatShortDate(raw) {
        if (!raw) return '';
        const str = String(raw).trim();
        return str.length >= 10 ? str.slice(0, 10) : str;
    }

    function renderNews(newsItems) {
        const wrap = document.getElementById('opacDiscoveryNewsWrap');
        const list = document.getElementById('opacDiscoveryNewsList');
        if (!wrap || !list) return false;

        if (!Array.isArray(newsItems) || newsItems.length === 0) {
            wrap.classList.add('d-none');
            return false;
        }

        const locale = getLocale();
        const catLabels = {
            announcement: locale === 'en' ? 'Announcement' : 'ประกาศ',
            event: locale === 'en' ? 'Event' : 'กิจกรรม',
            new_service: locale === 'en' ? 'New Service' : 'บริการใหม่',
            maintenance: locale === 'en' ? 'Maintenance' : 'แจ้งปิดปรับปรุง',
            general: locale === 'en' ? 'News' : 'ข่าวสาร',
        };

        list.innerHTML = '';
        newsItems.slice(0, 6).forEach(function (item) {
            const col = document.createElement('div');
            col.className = 'col-md-6 col-lg-4';

            const isPinned = Boolean(Number(item.is_pinned || 0));
            const catKey = String(item.category || 'general').toLowerCase();
            const catLabel = catLabels[catKey] || catKey;
            const title = pickLocalized(item, 'title_th', 'title_en', 'title');
            const body = pickLocalized(item, 'body_th', 'body_en', 'body');
            const dateStr = formatShortDate(item.published_at || item.created_at || '');

            const card = document.createElement('article');
            card.className = 'opac-news-card' + (isPinned ? ' opac-news-card-pinned' : '');
            card.innerHTML =
                '<div class="d-flex align-items-center justify-content-between gap-2 mb-1">' +
                    '<div class="d-flex align-items-center gap-1 flex-wrap">' +
                        (isPinned
                            ? '<span class="badge text-bg-primary" style="font-size:0.68rem;"><i class="bi bi-pin-angle-fill me-1"></i>' + (locale === 'en' ? 'Pinned' : 'ปักหมุด') + '</span>'
                            : '') +
                        '<span class="badge text-bg-light border text-body" style="font-size:0.68rem;">' + api.escapeHtml(catLabel) + '</span>' +
                    '</div>' +
                    (dateStr ? '<span class="text-body-secondary" style="font-size:0.72rem;">' + api.escapeHtml(dateStr) + '</span>' : '') +
                '</div>' +
                '<h4 class="h6 fw-semibold mb-1" style="font-size:0.92rem;">' + api.escapeHtml(title) + '</h4>' +
                '<p class="small text-body-secondary mb-0" style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;">' +
                    api.escapeHtml(body) +
                '</p>';

            col.appendChild(card);
            list.appendChild(col);
        });

        wrap.classList.remove('d-none');
        return true;
    }

    function renderBookStrip(wrapId, stripId, books, badgeBuilder) {
        const wrap = document.getElementById(wrapId);
        const strip = document.getElementById(stripId);
        if (!wrap || !strip) return false;

        if (!Array.isArray(books) || books.length === 0) {
            wrap.classList.add('d-none');
            return false;
        }

        const locale = getLocale();
        strip.innerHTML = '';
        books.slice(0, 14).forEach(function (book) {
            const bookId = Number(book.id || book.biblio_id || 0);
            if (!bookId) return;

            const a = document.createElement('a');
            a.href = api.url('/books/' + bookId);
            a.className = 'opac-shelf-item';

            const coverUrl = book.cover_url
                ? String(book.cover_url)
                : api.url('/api/v1/books/' + bookId + '/cover?size=thumb');
            const callNo = book.call_number ? api.escapeHtml(String(book.call_number)) : 'OPAC';
            const extraBadge = typeof badgeBuilder === 'function' ? badgeBuilder(book, locale) : '';

            const coverMarkup =
                '<img src="' + api.escapeHtml(coverUrl) + '" alt="' + api.escapeHtml(book.title || '') + '" class="opac-shelf-cover" loading="lazy" ' +
                    'onerror="this.classList.add(\'d-none\');if(this.nextElementSibling)this.nextElementSibling.classList.remove(\'d-none\');">' +
                '<div class="opac-shelf-cover-placeholder d-none"><i class="bi bi-book fs-4 mb-1"></i><span style="font-size:0.65rem;">' + callNo + '</span></div>';

            a.innerHTML =
                coverMarkup +
                extraBadge +
                '<div class="opac-shelf-title">' + api.escapeHtml(book.title || (locale === 'en' ? 'Untitled' : 'ไม่มีชื่อเรื่อง')) + '</div>' +
                '<div class="text-body-secondary text-truncate" style="font-size:0.72rem;">' + api.escapeHtml(book.author || (locale === 'en' ? 'Unknown author' : 'ไม่ระบุผู้แต่ง')) + '</div>' +
                '<div class="mt-auto pt-1 d-flex align-items-center justify-content-between gap-1">' +
                    (book.pub_year ? '<span class="text-body-secondary" style="font-size:0.7rem;">' + api.escapeHtml(String(book.pub_year)) + '</span>' : '<span></span>') +
                    (book.call_number ? '<code style="font-size:0.68rem;">' + callNo + '</code>' : '') +
                '</div>';

            strip.appendChild(a);
        });

        wrap.classList.remove('d-none');
        return true;
    }

    function updateToggleUi(isExpanded) {
        const icon = document.getElementById('opacDiscoveryToggleIcon');
        const label = document.getElementById('opacDiscoveryToggleLabel');
        const locale = getLocale();
        if (icon) {
            icon.className = 'bi ' + (isExpanded ? 'bi-chevron-up' : 'bi-chevron-down') + ' me-1';
        }
        if (label) {
            label.textContent = isExpanded
                ? (locale === 'en' ? 'Minimize' : 'ย่อส่วนนี้')
                : (locale === 'en' ? 'Show Discovery Hub' : 'แสดง Discovery Hub');
        }
    }

    function collapseHub() {
        const body = document.getElementById('opacDiscoveryHubBody');
        if (!body || !window.bootstrap) return;
        const inst = window.bootstrap.Collapse.getOrCreateInstance(body, { toggle: false });
        inst.hide();
    }

    async function loadDiscoveryHub() {
        const loadingEl = document.getElementById('opacDiscoveryLoading');
        const emptyEl = document.getElementById('opacDiscoveryEmpty');
        try {
            const res = await api.get('/api/v1/discovery/hub', null, { silent: true });
            const d = (res && res.data) || {};
            const hasNews = renderNews(d.news || []);
            const hasNew = renderBookStrip('opacDiscoveryNewArrivalsWrap', 'opacDiscoveryNewArrivalsStrip', d.new_arrivals || [], function (b, locale) {
                return '<span class="badge text-bg-success align-self-start mb-1" style="font-size:0.62rem;">' + (locale === 'en' ? 'New' : 'ใหม่') + '</span>';
            });
            const hasPop = renderBookStrip('opacDiscoveryPopularWrap', 'opacDiscoveryPopularStrip', d.popular_books || [], function (b) {
                const rating = Number(b.avg_rating || 0);
                if (rating > 0) {
                    return '<span class="badge text-bg-warning text-dark align-self-start mb-1" style="font-size:0.62rem;"><i class="bi bi-star-fill me-1"></i>' + api.escapeHtml(rating.toFixed(1)) + '</span>';
                }
                return '';
            });

            if (!hasNews && !hasNew && !hasPop && emptyEl) {
                emptyEl.classList.remove('d-none');
            }
        } catch (_) {
            if (emptyEl) {
                emptyEl.classList.remove('d-none');
            }
        } finally {
            if (loadingEl) {
                loadingEl.classList.add('d-none');
            }
        }
    }

    function initDiscoveryHub() {
        const section = document.getElementById('opacDiscoveryHubSection');
        if (!section) return;

        // Horizontal scroll buttons
        section.querySelectorAll('[data-hub-scroll-target]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const targetId = btn.getAttribute('data-hub-scroll-target') || '';
                const dir = parseInt(btn.getAttribute('data-hub-scroll-dir') || '1', 10);
                const strip = document.getElementById(targetId);
                if (strip) {
                    strip.scrollBy({ left: dir * 340, behavior: 'smooth' });
                }
            });
        });

        // Sync collapse button icon/label
        const hubBody = document.getElementById('opacDiscoveryHubBody');
        if (hubBody) {
            hubBody.addEventListener('shown.bs.collapse', function () {
                updateToggleUi(true);
            });
            hubBody.addEventListener('hidden.bs.collapse', function () {
                updateToggleUi(false);
            });
        }

        // Auto-collapse when the user submits a search query so results stay front & center
        const searchForm = document.getElementById('opacSearchForm');
        const searchInput = document.getElementById('opacSearchInput');
        if (searchForm) {
            searchForm.addEventListener('submit', function () {
                if (searchInput && searchInput.value.trim() !== '') {
                    collapseHub();
                }
            });
        }

        const advForm = document.getElementById('opacAdvancedSearchForm');
        if (advForm) {
            advForm.addEventListener('submit', function () {
                collapseHub();
            });
        }

        loadDiscoveryHub();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDiscoveryHub);
    } else {
        initDiscoveryHub();
    }
})(window, document);
