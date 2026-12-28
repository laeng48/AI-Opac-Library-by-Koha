/**
 * AI OPAC Discovery Hub Client
 * - Fetches GET /api/v1/discovery/hub?limit=14 -> { data: { new_arrivals, popular_books, recommended_books, news } }
 * - Renders Library News & Announcements, New Arrivals, Popular Books, and Recommended Reads
 * - Scrollbar-free horizontal carousels with seamless continuous auto-scroll + prev/next button controls
 * - Automatically pauses on hover, focus, touch, or manual arrow click; respects prefers-reduced-motion
 * - 100% XSS-safe via OpacApi.escapeHtml and .textContent
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    const carouselControllers = new Map();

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
                '<h3 class="h6 fw-semibold mb-1" style="font-size:0.92rem;">' + api.escapeHtml(title) + '</h3>' +
                '<p class="small text-body-secondary mb-0" style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;">' +
                    api.escapeHtml(body) +
                '</p>';

            col.appendChild(card);
            list.appendChild(col);
        });

        wrap.classList.remove('d-none');
        return true;
    }

    function createBookCardElement(book, locale, badgeBuilder) {
        const bookId = Number(book.id || book.biblio_id || 0);
        if (!bookId) return null;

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

        return a;
    }

    function setupAutoScroll(strip) {
        if (!strip || strip.getAttribute('data-autoscroll') !== '1') {
            return;
        }

        // Clean up any previous controller on this strip
        const prev = carouselControllers.get(strip.id);
        if (prev && typeof prev.destroy === 'function') {
            prev.destroy();
        }

        const originalChildren = Array.from(strip.children);
        const canOverflow = strip.scrollWidth > strip.clientWidth + 16;
        let loopWidth = 0;

        // Duplicate cards once for seamless infinite looping when content overflows
        if (canOverflow && originalChildren.length >= 3) {
            loopWidth = strip.scrollWidth;
            const frag = document.createDocumentFragment();
            originalChildren.forEach(function (node) {
                const clone = node.cloneNode(true);
                clone.setAttribute('aria-hidden', 'true');
                clone.setAttribute('tabindex', '-1');
                clone.dataset.clone = '1';
                frag.appendChild(clone);
            });
            strip.appendChild(frag);
        }

        const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const speedPxPerFrame = Math.max(0.2, parseFloat(strip.getAttribute('data-autoscroll-speed') || '0.4') || 0.4);

        let isHovered = false;
        let isFocused = false;
        let pauseUntil = 0;
        let rafId = null;
        let lastTs = 0;
        let floatPos = strip.scrollLeft;

        function onMouseEnter() { isHovered = true; }
        function onMouseLeave() {
            isHovered = false;
            floatPos = strip.scrollLeft;
        }
        function onFocusIn() { isFocused = true; }
        function onFocusOut() {
            isFocused = false;
            floatPos = strip.scrollLeft;
        }
        function onPointerOrTouch() {
            pauseUntil = Date.now() + 3000;
            floatPos = strip.scrollLeft;
        }

        strip.addEventListener('mouseenter', onMouseEnter);
        strip.addEventListener('mouseleave', onMouseLeave);
        strip.addEventListener('focusin', onFocusIn);
        strip.addEventListener('focusout', onFocusOut);
        strip.addEventListener('touchstart', onPointerOrTouch, { passive: true });
        strip.addEventListener('wheel', onPointerOrTouch, { passive: true });

        function tick(ts) {
            rafId = window.requestAnimationFrame(tick);
            if (reducedMotion || document.hidden || isHovered || isFocused || Date.now() < pauseUntil) {
                lastTs = ts;
                return;
            }
            const maxScroll = strip.scrollWidth - strip.clientWidth;
            if (maxScroll <= 4) {
                lastTs = ts;
                return;
            }
            if (!lastTs) {
                lastTs = ts;
                floatPos = strip.scrollLeft;
                return;
            }
            const dt = Math.min(50, ts - lastTs);
            lastTs = ts;

            // Normalize to ~60fps frame units
            floatPos += speedPxPerFrame * (dt / 16.67);
            if (loopWidth > 0 && floatPos >= loopWidth) {
                floatPos -= loopWidth;
            } else if (loopWidth === 0 && floatPos >= maxScroll) {
                floatPos = 0;
            }
            strip.scrollLeft = floatPos;
        }

        if (!reducedMotion && canOverflow) {
            rafId = window.requestAnimationFrame(tick);
        }

        const controller = {
            scrollByDir: function (dir) {
                pauseUntil = Date.now() + 3000;
                const step = Math.max(260, Math.round(strip.clientWidth * 0.65));
                if (loopWidth > 0 && dir < 0 && strip.scrollLeft <= 10) {
                    strip.scrollLeft = loopWidth;
                } else if (loopWidth > 0 && dir > 0 && strip.scrollLeft >= loopWidth) {
                    strip.scrollLeft -= loopWidth;
                }
                strip.scrollBy({ left: dir * step, behavior: 'smooth' });
                window.setTimeout(function () {
                    floatPos = strip.scrollLeft;
                }, 450);
            },
            destroy: function () {
                if (rafId !== null) {
                    window.cancelAnimationFrame(rafId);
                }
                strip.removeEventListener('mouseenter', onMouseEnter);
                strip.removeEventListener('mouseleave', onMouseLeave);
                strip.removeEventListener('focusin', onFocusIn);
                strip.removeEventListener('focusout', onFocusOut);
                strip.removeEventListener('touchstart', onPointerOrTouch);
                strip.removeEventListener('wheel', onPointerOrTouch);
            },
        };

        carouselControllers.set(strip.id, controller);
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
            const card = createBookCardElement(book, locale, badgeBuilder);
            if (card) {
                strip.appendChild(card);
            }
        });

        wrap.classList.remove('d-none');
        window.requestAnimationFrame(function () {
            setupAutoScroll(strip);
        });
        return true;
    }

    async function loadDiscoveryHub() {
        const loadingEl = document.getElementById('opacDiscoveryLoading');
        const emptyEl = document.getElementById('opacDiscoveryEmpty');
        try {
            const res = await api.get('/api/v1/discovery/hub', { limit: 14 }, { silent: true });
            const d = (res && res.data) || {};
            const hasNews = renderNews(d.news || []);
            const hasNew = renderBookStrip('opacDiscoveryNewArrivalsWrap', 'opacDiscoveryNewArrivalsStrip', d.new_arrivals || [], function (b, locale) {
                return '<span class="badge text-bg-success align-self-start mb-1" style="font-size:0.62rem;">' + (locale === 'en' ? 'New Book' : 'หนังสือใหม่') + '</span>';
            });
            const hasNewJournals = renderBookStrip('opacDiscoveryNewJournalsWrap', 'opacDiscoveryNewJournalsStrip', d.new_journals || [], function (b, locale) {
                const issue = b.latest_issue ? (' · ' + String(b.latest_issue)) : '';
                return '<span class="badge text-bg-info text-dark align-self-start mb-1" style="font-size:0.62rem;"><i class="bi bi-journals me-1"></i>' +
                    api.escapeHtml((locale === 'en' ? 'New Journal' : 'วารสารใหม่') + issue) + '</span>';
            });
            const hasPop = renderBookStrip('opacDiscoveryPopularWrap', 'opacDiscoveryPopularStrip', d.popular_books || [], function (b) {
                const rating = Number(b.avg_rating || 0);
                if (rating > 0) {
                    return '<span class="badge text-bg-warning text-dark align-self-start mb-1" style="font-size:0.62rem;"><i class="bi bi-star-fill me-1"></i>' + api.escapeHtml(rating.toFixed(1)) + '</span>';
                }
                return '';
            });
            const hasRec = renderBookStrip('opacDiscoveryRecommendedWrap', 'opacDiscoveryRecommendedStrip', d.recommended_books || [], function (b, locale) {
                const rating = Number(b.avg_rating || 0);
                if (rating > 0) {
                    return '<span class="badge text-bg-primary align-self-start mb-1" style="font-size:0.62rem;"><i class="bi bi-bookmark-star-fill me-1"></i>' + api.escapeHtml(rating.toFixed(1)) + '</span>';
                }
                return '<span class="badge text-bg-primary align-self-start mb-1" style="font-size:0.62rem;"><i class="bi bi-bookmark-star-fill me-1"></i>' + (locale === 'en' ? 'Recommended' : 'น่าอ่าน') + '</span>';
            });

            if (!hasNews && !hasNew && !hasNewJournals && !hasPop && !hasRec && emptyEl) {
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

        // Horizontal scroll arrow buttons
        section.querySelectorAll('[data-hub-scroll-target]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const targetId = btn.getAttribute('data-hub-scroll-target') || '';
                const dir = parseInt(btn.getAttribute('data-hub-scroll-dir') || '1', 10);
                const controller = carouselControllers.get(targetId);
                if (controller) {
                    controller.scrollByDir(dir);
                    return;
                }
                const strip = document.getElementById(targetId);
                if (strip) {
                    strip.scrollBy({ left: dir * 340, behavior: 'smooth' });
                }
            });
        });

        loadDiscoveryHub();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDiscoveryHub);
    } else {
        initDiscoveryHub();
    }
})(window, document);
