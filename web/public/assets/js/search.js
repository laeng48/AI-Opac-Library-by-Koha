/**
 * AI OPAC Search & Autocomplete Client
 * - Debounced autocomplete via GET /api/v1/search/suggest?q=
 * - Faceted hybrid search via GET /api/v1/search
 * - URL query state synchronization (pushState / popstate)
 * - Skeleton shimmer loading, Search Mode badge, pagination, safe DOM escaping
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    const DEFAULT_LIMIT = 12;
    let suggestTimer = null;
    let suggestAbort = null;
    let searchAbort = null;
    let availAbort = null;
    let availGeneration = 0;
    let activeSuggestIndex = -1;
    let lastSearchLogId = null;

    function initSearch() {
        const searchForm = document.getElementById('opacSearchForm');
        const searchInput = document.getElementById('opacSearchInput');
        const suggestBox = document.getElementById('opacSuggestDropdown');
        const filterForm = document.getElementById('opacFilterForm');
        const advForm = document.getElementById('opacAdvancedSearchForm');
        const advClearBtn = document.getElementById('opacAdvClearBtn');
        const sortSelect = document.getElementById('opacSortSelect');
        const resetBtn = document.getElementById('opacFilterResetBtn');
        const rateSearchBtn = document.getElementById('opacRateSearchBtn');

        if (!searchForm || !searchInput) {
            return;
        }

        const isRedirectMode =
            searchForm.getAttribute('data-search-redirect') === '1' ||
            !document.getElementById('opacSearchResults');

        // Submit main search
        searchForm.addEventListener('submit', function (e) {
            e.preventDefault();
            hideSuggestions();
            const state = collectStateFromInputs(1);
            pushStateAndSearch(state);
        });

        // Submit advanced search
        if (advForm) {
            advForm.addEventListener('submit', function (e) {
                e.preventDefault();
                hideSuggestions();
                pushStateAndSearch(collectStateFromInputs(1));
            });
        }

        // Clear advanced search conditions
        if (advClearBtn) {
            advClearBtn.addEventListener('click', function () {
                const advField1 = document.getElementById('advField1');
                const advOp = document.getElementById('advOp');
                const advQ2 = document.getElementById('advQ2');
                const advField2 = document.getElementById('advField2');
                if (advField1) advField1.value = 'all';
                if (advOp) advOp.value = 'AND';
                if (advQ2) advQ2.value = '';
                if (advField2) advField2.value = 'all';
                if (!isRedirectMode) {
                    pushStateAndSearch(collectStateFromInputs(1));
                }
            });
        }

        // Sort change
        if (sortSelect) {
            sortSelect.addEventListener('change', function () {
                pushStateAndSearch(collectStateFromInputs(1));
            });
        }

        // Submit faceted filters
        if (filterForm) {
            filterForm.addEventListener('submit', function (e) {
                e.preventDefault();
                const state = collectStateFromInputs(1);
                pushStateAndSearch(state);
            });
        }

        // Reset all filters
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                const yearFrom = document.getElementById('filterYearFrom');
                const yearTo = document.getElementById('filterYearTo');
                const lang = document.getElementById('filterLang');
                const subject = document.getElementById('filterSubject');
                const avail = document.getElementById('filterAvailableOnly');
                const itemType = document.getElementById('filterItemType');
                const branch = document.getElementById('filterBranch');
                const loc = document.getElementById('filterLocation');
                if (yearFrom) yearFrom.value = '';
                if (yearTo) yearTo.value = '';
                if (lang) lang.value = '';
                if (subject) subject.value = '';
                if (avail) avail.checked = false;
                if (itemType) itemType.value = '';
                if (branch) branch.value = '';
                if (loc) loc.value = '';
                pushStateAndSearch(collectStateFromInputs(1));
            });
        }

        // Rate search results trigger
        if (rateSearchBtn) {
            rateSearchBtn.addEventListener('click', function () {
                if (typeof window.opacOpenRatingModal === 'function') {
                    window.opacOpenRatingModal({
                        feedback_target: 'search_result',
                        search_log_id: lastSearchLogId,
                        title: 'ให้คะแนนความแม่นยำของผลลัพธ์การค้นหา',
                    });
                }
            });
        }

        // Debounced autocomplete
        searchInput.addEventListener('input', function () {
            const q = searchInput.value.trim();
            if (suggestTimer) {
                clearTimeout(suggestTimer);
            }
            if (q.length < 2) {
                hideSuggestions();
                return;
            }
            suggestTimer = setTimeout(function () {
                fetchSuggestions(q);
            }, 220);
        });

        // Keyboard navigation in autocomplete
        searchInput.addEventListener('keydown', function (e) {
            if (!suggestBox || suggestBox.classList.contains('d-none')) {
                return;
            }
            const items = suggestBox.querySelectorAll('.opac-suggest-item');
            if (items.length === 0) {
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeSuggestIndex = (activeSuggestIndex + 1) % items.length;
                highlightSuggestion(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeSuggestIndex = (activeSuggestIndex - 1 + items.length) % items.length;
                highlightSuggestion(items);
            } else if (e.key === 'Enter' && activeSuggestIndex >= 0) {
                e.preventDefault();
                items[activeSuggestIndex].click();
            } else if (e.key === 'Escape') {
                hideSuggestions();
            }
        });

        document.addEventListener('click', function (e) {
            if (suggestBox && !suggestBox.contains(e.target) && e.target !== searchInput) {
                hideSuggestions();
            }
        });

        if (!isRedirectMode) {
            // Sync on browser Back / Forward
            window.addEventListener('popstate', function () {
                const state = readStateFromUrl();
                applyStateToInputs(state);
                executeSearch(state);
            });

            // Initial load from URL
            const initialState = readStateFromUrl();
            applyStateToInputs(initialState);
            executeSearch(initialState);
        }
    }

    function readStateFromUrl() {
        const params = new URLSearchParams(window.location.search);
        return {
            q: (params.get('q') || '').trim(),
            page: Math.max(1, parseInt(params.get('page') || '1', 10) || 1),
            limit: DEFAULT_LIMIT,
            year_from: (params.get('year_from') || '').trim(),
            year_to: (params.get('year_to') || '').trim(),
            lang: (params.get('lang') || '').trim(),
            subject: (params.get('subject') || '').trim(),
            available_only: params.get('available_only') === '1' || params.get('available_only') === 'true' ? '1' : '',
            item_type: (params.get('item_type') || '').trim(),
            branch: (params.get('branch') || '').trim(),
            location: (params.get('location') || '').trim(),
            sort: (params.get('sort') || 'relevance').trim() || 'relevance',
            adv_field: (params.get('adv_field') || 'all').trim() || 'all',
            adv_op: (params.get('adv_op') || 'AND').trim().toUpperCase() || 'AND',
            adv_q2: (params.get('adv_q2') || '').trim(),
            adv_field2: (params.get('adv_field2') || 'all').trim() || 'all',
        };
    }

    function collectStateFromInputs(page) {
        const searchInput = document.getElementById('opacSearchInput');
        const yearFrom = document.getElementById('filterYearFrom');
        const yearTo = document.getElementById('filterYearTo');
        const lang = document.getElementById('filterLang');
        const subject = document.getElementById('filterSubject');
        const avail = document.getElementById('filterAvailableOnly');
        const itemType = document.getElementById('filterItemType');
        const branch = document.getElementById('filterBranch');
        const loc = document.getElementById('filterLocation');
        const sortSelect = document.getElementById('opacSortSelect');
        const advField1 = document.getElementById('advField1');
        const advOp = document.getElementById('advOp');
        const advQ2 = document.getElementById('advQ2');
        const advField2 = document.getElementById('advField2');

        return {
            q: searchInput ? searchInput.value.trim() : '',
            page: Math.max(1, page || 1),
            limit: DEFAULT_LIMIT,
            year_from: yearFrom ? yearFrom.value.trim() : '',
            year_to: yearTo ? yearTo.value.trim() : '',
            lang: lang ? lang.value.trim() : '',
            subject: subject ? subject.value.trim() : '',
            available_only: avail && avail.checked ? '1' : '',
            item_type: itemType ? itemType.value.trim() : '',
            branch: branch ? branch.value.trim() : '',
            location: loc ? loc.value.trim() : '',
            sort: sortSelect ? sortSelect.value.trim() : 'relevance',
            adv_field: advField1 ? advField1.value.trim() : 'all',
            adv_op: advOp ? advOp.value.trim() : 'AND',
            adv_q2: advQ2 ? advQ2.value.trim() : '',
            adv_field2: advField2 ? advField2.value.trim() : 'all',
        };
    }

    function applyStateToInputs(state) {
        const searchInput = document.getElementById('opacSearchInput');
        const yearFrom = document.getElementById('filterYearFrom');
        const yearTo = document.getElementById('filterYearTo');
        const lang = document.getElementById('filterLang');
        const subject = document.getElementById('filterSubject');
        const avail = document.getElementById('filterAvailableOnly');
        const itemType = document.getElementById('filterItemType');
        const branch = document.getElementById('filterBranch');
        const loc = document.getElementById('filterLocation');
        const sortSelect = document.getElementById('opacSortSelect');
        const advField1 = document.getElementById('advField1');
        const advOp = document.getElementById('advOp');
        const advQ2 = document.getElementById('advQ2');
        const advField2 = document.getElementById('advField2');

        if (searchInput) searchInput.value = state.q;
        if (yearFrom) yearFrom.value = state.year_from;
        if (yearTo) yearTo.value = state.year_to;
        if (lang) lang.value = state.lang;
        if (subject) subject.value = state.subject;
        if (avail) avail.checked = state.available_only === '1';
        if (itemType) itemType.value = state.item_type || '';
        if (branch) branch.value = state.branch || '';
        if (loc) loc.value = state.location || '';
        if (sortSelect) sortSelect.value = state.sort || 'relevance';
        if (advField1) advField1.value = state.adv_field || 'all';
        if (advOp) advOp.value = state.adv_op || 'AND';
        if (advQ2) advQ2.value = state.adv_q2 || '';
        if (advField2) advField2.value = state.adv_field2 || 'all';
    }

    function pushStateAndSearch(state) {
        const qs = new URLSearchParams();
        if (state.q) qs.set('q', state.q);
        if (state.page > 1) qs.set('page', String(state.page));
        if (state.year_from) qs.set('year_from', state.year_from);
        if (state.year_to) qs.set('year_to', state.year_to);
        if (state.lang) qs.set('lang', state.lang);
        if (state.subject) qs.set('subject', state.subject);
        if (state.available_only === '1') qs.set('available_only', '1');
        if (state.item_type) qs.set('item_type', state.item_type);
        if (state.branch) qs.set('branch', state.branch);
        if (state.location) qs.set('location', state.location);
        if (state.sort && state.sort !== 'relevance') qs.set('sort', state.sort);
        if (state.adv_field && state.adv_field !== 'all') qs.set('adv_field', state.adv_field);
        if (state.adv_q2) {
            qs.set('adv_op', state.adv_op || 'AND');
            qs.set('adv_q2', state.adv_q2);
            if (state.adv_field2 && state.adv_field2 !== 'all') qs.set('adv_field2', state.adv_field2);
        }

        const queryString = qs.toString();
        const searchForm = document.getElementById('opacSearchForm');
        const isRedirectMode =
            (searchForm && searchForm.getAttribute('data-search-redirect') === '1') ||
            !document.getElementById('opacSearchResults');

        if (isRedirectMode) {
            window.location.href = api.url('/search' + (queryString ? '?' + queryString : ''));
            return;
        }

        const nextUrl = window.location.pathname + (queryString ? '?' + queryString : '');
        window.history.pushState(state, '', nextUrl);
        executeSearch(state);
    }

    async function fetchSuggestions(query) {
        const suggestBox = document.getElementById('opacSuggestDropdown');
        const searchInput = document.getElementById('opacSearchInput');
        if (!suggestBox || !searchInput) return;

        if (suggestAbort) {
            suggestAbort.abort();
        }
        suggestAbort = new AbortController();

        try {
            const res = await api.get('/api/v1/search/suggest', { q: query }, { silent: true, signal: suggestAbort.signal });
            const data = res.data || {};
            const list = Array.isArray(data) ? data : data.suggestions || data.items || [];
            renderSuggestions(list);
        } catch (err) {
            if (!err || err.name !== 'AbortError') {
                hideSuggestions();
            }
        }
    }

    function renderSuggestions(items) {
        const suggestBox = document.getElementById('opacSuggestDropdown');
        const searchInput = document.getElementById('opacSearchInput');
        if (!suggestBox || !searchInput) return;

        suggestBox.innerHTML = '';
        activeSuggestIndex = -1;

        if (!Array.isArray(items) || items.length === 0) {
            hideSuggestions();
            return;
        }

        items.forEach(function (item) {
            const text = typeof item === 'string' ? item : item.title || item.text || item.label || '';
            const author = typeof item === 'object' && item.author ? String(item.author) : '';
            const pubYear = typeof item === 'object' && item.pub_year ? String(item.pub_year) : '';
            const type = typeof item === 'object' && item.type ? String(item.type) : 'book';
            const biblioId = typeof item === 'object' && (item.biblio_id || item.id) ? Number(item.biblio_id || item.id) : null;

            if (!text) return;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'opac-suggest-item';
            btn.setAttribute('role', 'option');

            const leftWrap = document.createElement('span');
            leftWrap.className = 'text-truncate d-flex flex-column';
            const subtitleParts = [];
            if (author) subtitleParts.push(author);
            if (pubYear) subtitleParts.push(pubYear);
            leftWrap.innerHTML =
                '<span class="text-truncate"><i class="bi bi-search text-body-secondary me-2"></i>' +
                api.escapeHtml(text) +
                '</span>' +
                (subtitleParts.length > 0
                    ? '<span class="small text-body-secondary ps-4 text-truncate">' +
                      api.escapeHtml(subtitleParts.join(' · ')) +
                      '</span>'
                    : '');

            const typeSpan = document.createElement('span');
            typeSpan.className = 'opac-suggest-type';
            typeSpan.textContent = pubYear || type;

            btn.appendChild(leftWrap);
            btn.appendChild(typeSpan);

            btn.addEventListener('click', function () {
                hideSuggestions();
                if (type === 'subject') {
                    const subjInput = document.getElementById('filterSubject');
                    if (subjInput) subjInput.value = text;
                    pushStateAndSearch(collectStateFromInputs(1));
                } else if (biblioId) {
                    window.location.href = api.url('/books/' + biblioId);
                } else {
                    searchInput.value = text;
                    pushStateAndSearch(collectStateFromInputs(1));
                }
            });

            suggestBox.appendChild(btn);
        });

        suggestBox.classList.remove('d-none');
        searchInput.setAttribute('aria-expanded', 'true');
    }

    function highlightSuggestion(items) {
        items.forEach(function (el, idx) {
            el.classList.toggle('active', idx === activeSuggestIndex);
        });
    }

    function hideSuggestions() {
        const suggestBox = document.getElementById('opacSuggestDropdown');
        const searchInput = document.getElementById('opacSearchInput');
        if (suggestBox) {
            suggestBox.classList.add('d-none');
            suggestBox.innerHTML = '';
        }
        if (searchInput) {
            searchInput.setAttribute('aria-expanded', 'false');
        }
        activeSuggestIndex = -1;
    }

    function setLoading(isLoading) {
        const skeleton = document.getElementById('opacSearchSkeleton');
        const resultsEl = document.getElementById('opacSearchResults');
        const paginationEl = document.getElementById('opacSearchPagination');
        if (skeleton) skeleton.classList.toggle('d-none', !isLoading);
        if (resultsEl) resultsEl.classList.toggle('d-none', isLoading);
        if (paginationEl && isLoading) paginationEl.classList.add('d-none');
    }

    async function executeSearch(state) {
        if (searchAbort) {
            searchAbort.abort();
        }
        searchAbort = new AbortController();

        setLoading(true);

        const summaryEl = document.getElementById('opacResultSummary');
        if (summaryEl) {
            summaryEl.textContent = state.q ? 'กำลังค้นหา "' + state.q + '"...' : 'กำลังโหลดรายการหนังสือ...';
        }

        try {
            const searchParams = {
                q: state.q,
                page: state.page,
                limit: state.limit,
                year_from: state.year_from,
                year_to: state.year_to,
                lang: state.lang,
                subject: state.subject,
                available_only: state.available_only,
                item_type: state.item_type,
                branch: state.branch,
                location: state.location,
                sort: state.sort,
            };
            if (state.exact) {
                searchParams.exact = 1;
            }
            if (state.adv_field && state.adv_field !== 'all') {
                searchParams.adv_field = state.adv_field;
            }
            if (state.adv_q2) {
                searchParams.adv_op = state.adv_op || 'AND';
                searchParams.adv_q2 = state.adv_q2;
                searchParams.adv_field2 = state.adv_field2 || 'all';
            }

            const res = await api.get(
                '/api/v1/search',
                searchParams,
                { silent: true, signal: searchAbort.signal }
            );

            const data = res.data || {};
            const meta = res.meta || {};
            renderSearchResponse(state, data, meta);
        } catch (err) {
            if (err && err.name === 'AbortError') {
                return;
            }
            renderSearchError((err && err.message) || 'ไม่สามารถโหลดผลลัพธ์การค้นหาได้ในขณะนี้');
        } finally {
            setLoading(false);
        }
    }

    function renderSearchResponse(state, data, meta) {
        const resultsEl = document.getElementById('opacSearchResults');
        const summaryEl = document.getElementById('opacResultSummary');
        const modeBadge = document.getElementById('opacSearchModeBadge');
        const timeEl = document.getElementById('opacResponseTime');
        const rateBtn = document.getElementById('opacRateSearchBtn');

        const items = Array.isArray(data.items) ? data.items : Array.isArray(data.results) ? data.results : [];
        const pagination = data.pagination && typeof data.pagination === 'object' ? data.pagination : {};
        const total = Number(
            pagination.total !== undefined
                ? pagination.total
                : data.total !== undefined
                  ? data.total
                  : items.length
        );
        const page = Number(pagination.page || data.page || state.page || 1);
        const limit = Number(pagination.limit || data.limit || state.limit || DEFAULT_LIMIT);
        const searchMode = String(data.search_mode || meta.search_mode || 'keyword_fallback');
        const responseTimeMs = data.response_time_ms !== undefined ? data.response_time_ms : meta.response_time_ms;
        lastSearchLogId = data.search_log_id || meta.search_log_id || null;

        if (summaryEl) {
            if (state.q) {
                summaryEl.textContent = 'พบ ' + total.toLocaleString() + ' รายการสำหรับ "' + state.q + '"';
            } else {
                summaryEl.textContent = 'รายการหนังสือในฐานข้อมูลทั้งหมด ' + total.toLocaleString() + ' รายการ';
            }
        }

        if (modeBadge) {
            modeBadge.classList.remove('d-none', 'opac-mode-hybrid', 'opac-mode-fallback');
            if (searchMode === 'hybrid') {
                modeBadge.classList.add('opac-mode-hybrid');
                modeBadge.innerHTML = '<i class="bi bi-stars"></i> Hybrid AI';
            } else {
                modeBadge.classList.add('opac-mode-fallback');
                modeBadge.innerHTML = '<i class="bi bi-database"></i> Keyword Fallback';
            }
        }

        if (timeEl) {
            if (responseTimeMs !== undefined && responseTimeMs !== null) {
                timeEl.textContent = '(' + Number(responseTimeMs) + ' ms)';
                timeEl.classList.remove('d-none');
            } else {
                timeEl.classList.add('d-none');
            }
        }

        if (rateBtn) {
            rateBtn.classList.toggle('d-none', !state.q && items.length === 0);
        }

        renderSubjectFacets(data.facets || null, state.subject);
        renderExtraFacets(data.facets || null, state);

        if (!resultsEl) return;
        resultsEl.innerHTML = '';

        // Smart Typo / Wrong Keyboard Layout Correction & "Did You Mean?" Banner
        const correction = data.query_correction && typeof data.query_correction === 'object' ? data.query_correction : null;
        const didYouMean = Array.isArray(data.did_you_mean) ? data.did_you_mean.filter(Boolean) : [];

        if (correction && correction.corrected_query) {
            const corrBanner = document.createElement('div');
            corrBanner.className = 'alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3';
            corrBanner.setAttribute('role', 'status');
            const origQ = String(correction.original_query || state.q || '');
            const fixedQ = String(correction.corrected_query || '');
            const reason = String(correction.reason || 'ปรับคำค้นหาอัตโนมัติ');
            corrBanner.innerHTML =
                '<div class="small">' +
                '<i class="bi bi-magic text-primary me-1"></i>' +
                'แสดงผลลัพธ์สำหรับ <strong>' + api.escapeHtml(fixedQ) + '</strong> ' +
                '<span class="text-body-secondary">(' + api.escapeHtml(reason) + ')</span>' +
                '</div>' +
                '<button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3" data-exact-query="' + api.escapeHtml(origQ) + '">' +
                'ค้นหาคำเดิม "' + api.escapeHtml(origQ) + '" แทน' +
                '</button>';
            const exactBtn = corrBanner.querySelector('[data-exact-query]');
            if (exactBtn) {
                exactBtn.addEventListener('click', function () {
                    const nextState = Object.assign({}, state, { q: origQ, exact: true, page: 1 });
                    executeSearch(nextState, true);
                });
            }
            resultsEl.appendChild(corrBanner);
        } else if (didYouMean.length > 0) {
            const dymBanner = document.createElement('div');
            dymBanner.className = 'alert alert-light border d-flex flex-wrap align-items-center gap-2 mb-3';
            dymBanner.setAttribute('role', 'status');
            let pillsHtml = '<span class="small fw-semibold"><i class="bi bi-lightbulb text-warning me-1"></i>หรือคุณหมายถึง:</span>';
            didYouMean.forEach(function (term) {
                pillsHtml +=
                    '<button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" data-dym-term="' +
                    api.escapeHtml(String(term)) +
                    '">' +
                    api.escapeHtml(String(term)) +
                    '</button>';
            });
            dymBanner.innerHTML = pillsHtml;
            dymBanner.querySelectorAll('[data-dym-term]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const term = btn.getAttribute('data-dym-term') || '';
                    if (!term) return;
                    const qInput = document.getElementById('opacSearchInput');
                    if (qInput) qInput.value = term;
                    executeSearch(Object.assign({}, state, { q: term, exact: false, page: 1 }), true);
                });
            });
            resultsEl.appendChild(dymBanner);
        }

        if (items.length === 0) {
            const emptyCard = document.createElement('div');
            emptyCard.className = 'opac-card p-5 text-center';
            const suggestUrl = api.url('/member/suggestions' + (state.q ? '?title=' + encodeURIComponent(state.q) : ''));
            emptyCard.innerHTML =
                '<i class="bi bi-search display-5 text-body-secondary d-block mb-3"></i>' +
                '<h3 class="h5 fw-bold mb-2">ไม่พบรายการหนังสือที่ตรงกับเงื่อนไข</h3>' +
                '<p class="small text-body-secondary mb-3">ลองปรับเปลี่ยนคำค้นหา ล้างตัวกรอง สอบถามผู้ช่วยบรรณารักษ์ AI หรือเสนอซื้อหนังสือเล่มนี้เข้าห้องสมุด</p>' +
                '<div class="d-flex flex-wrap justify-content-center gap-2">' +
                '<button type="button" class="btn btn-primary btn-sm rounded-pill px-4" data-bs-toggle="offcanvas" data-bs-target="#opacAiChatDrawer">' +
                '<i class="bi bi-stars me-1"></i>ถามผู้ช่วย AI</button>' +
                '<a href="' + api.escapeHtml(suggestUrl) + '" class="btn btn-outline-primary btn-sm rounded-pill px-4">' +
                '<i class="bi bi-bag-plus me-1"></i>เสนอซื้อหนังสือเล่มนี้เข้าห้องสมุด</a>' +
                '</div>';
            resultsEl.appendChild(emptyCard);
            renderPagination(0, page, limit, state);
            return;
        }

        items.forEach(function (book, idx) {
            const rankPos = (page - 1) * limit + idx + 1;
            resultsEl.appendChild(buildBookCard(book, rankPos, lastSearchLogId));
        });

        if (window.OpacAcademic && typeof window.OpacAcademic.notifyZotero === 'function') {
            window.OpacAcademic.notifyZotero();
        }

        renderPagination(total, page, limit, state);
        hydrateLiveAvailability(items);
    }

    function renderAvailabilityBadgeHtml(availCopies, totalCopies, status) {
        const avail = Number(availCopies || 0);
        const total = Number(totalCopies || 0);
        if (avail > 0) {
            return (
                '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>ว่างบนชั้น ' +
                avail +
                (total > 0 ? '/' + total : '') +
                ' เล่ม</span>'
            );
        }
        if (total > 0) {
            return (
                '<span class="badge text-bg-warning text-dark"><i class="bi bi-clock-history me-1"></i>ถูกยืมหมด (0/' +
                total +
                ' เล่ม)</span>'
            );
        }
        if (status === 'no_items') {
            return '<span class="badge text-bg-secondary"><i class="bi bi-dash-circle me-1"></i>ไม่มีตัวเล่มในระบบ</span>';
        }
        if (status === 'disabled' || status === 'unconfigured') {
            return '';
        }
        return '<span class="badge text-bg-secondary"><i class="bi bi-question-circle me-1"></i>ไม่ทราบสถานะ</span>';
    }

    function hydrateLiveAvailability(items) {
        if (availAbort) {
            availAbort.abort();
        }
        availAbort = new AbortController();
        const signal = availAbort.signal;
        const gen = ++availGeneration;

        // Fetch live Koha availability for physical cards on the current page that are not yet cached
        const queue = items
            .map(function (b) {
                return {
                    id: Number(b.id || b.biblio_id || 0),
                    total: Number(b.total_copies || 0),
                    isEbook: Boolean(b.is_ebook) || (Array.isArray(b.ebook_links) && b.ebook_links.length > 0),
                };
            })
            .filter(function (entry) {
                return entry.id > 0 && entry.total === 0 && !entry.isEbook;
            });

        if (queue.length === 0) {
            return;
        }

        const CONCURRENCY = 2;
        const MAX_RETRIES = 2;
        let cursor = 0;

        async function fetchWithRetry(entry, slot) {
            for (let attempt = 0; attempt <= MAX_RETRIES; attempt++) {
                if (signal.aborted || gen !== availGeneration) return;
                if (attempt > 0) {
                    slot.innerHTML =
                        '<span class="badge text-bg-light border text-body-secondary">' +
                        '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true" style="width:0.6rem;height:0.6rem;"></span>' +
                        'กำลังลองเช็กใหม่…</span>';
                    await new Promise(function (resolve) {
                        window.setTimeout(resolve, attempt * 2500);
                    });
                    if (signal.aborted || gen !== availGeneration) return;
                }

                try {
                    const url = '/api/v1/books/' + entry.id + '/availability' + (attempt > 0 ? '?refresh=1' : '');
                    const res = await api.get(url, null, {
                        silent: true,
                        signal: signal,
                    });
                    if (signal.aborted || gen !== availGeneration) return;
                    const d = (res && res.data) || {};
                    if (d.status === 'unavailable' && attempt < MAX_RETRIES) {
                        continue;
                    }
                    if (d.status === 'unavailable') {
                        renderRetryBadge(slot, entry);
                    } else {
                        slot.innerHTML = renderAvailabilityBadgeHtml(d.available_copies, d.total_copies, d.status);
                    }
                    return;
                } catch (err) {
                    if (err && err.name === 'AbortError') return;
                    if (attempt >= MAX_RETRIES && gen === availGeneration && slot) {
                        renderRetryBadge(slot, entry);
                    }
                }
            }
        }

        function renderRetryBadge(slot, entry) {
            slot.innerHTML =
                '<button type="button" class="badge text-bg-secondary border-0" title="คลิกเพื่อลองดึงสถานะจาก Koha ใหม่">' +
                '<i class="bi bi-arrow-clockwise me-1"></i>เช็กสถานะใหม่</button>';
            const btn = slot.querySelector('button');
            if (btn) {
                btn.addEventListener('click', function () {
                    fetchWithRetry(entry, slot);
                });
            }
        }

        async function worker() {
            while (cursor < queue.length) {
                if (signal.aborted || gen !== availGeneration) {
                    return;
                }
                const entry = queue[cursor++];
                const slot = document.querySelector('[data-avail-badge="' + entry.id + '"]');
                if (!slot) continue;
                await fetchWithRetry(entry, slot);
            }
        }

        const workers = [];
        for (let i = 0; i < Math.min(CONCURRENCY, queue.length); i++) {
            workers.push(worker());
        }
        Promise.all(workers).catch(function () {});
    }

    function buildBookCard(book, rankPosition, searchLogId) {
        const id = Number(book.id || book.biblio_id || 0);
        const detailUrl = api.url('/books/' + id);
        const trackAttrs =
            ' data-track-biblio-id="' +
            id +
            '" data-track-event="click"' +
            (rankPosition ? ' data-track-rank="' + Number(rankPosition) + '"' : '') +
            (searchLogId ? ' data-track-search-log-id="' + Number(searchLogId) + '"' : '');
        const title = api.escapeHtml(book.title || 'ไม่มีชื่อเรื่อง');
        const subtitle = book.subtitle ? api.escapeHtml(book.subtitle) : '';
        const author = book.author ? api.escapeHtml(book.author) : 'ไม่ระบุผู้แต่ง';
        const callNo = book.call_number ? api.escapeHtml(book.call_number) : '';
        const pubYear = book.pub_year ? api.escapeHtml(String(book.pub_year)) : '';
        const lang = book.language ? api.escapeHtml(String(book.language).toUpperCase()) : '';
        const publisher = book.publisher ? api.escapeHtml(book.publisher) : '';
        const abstractText = book.abstract ? String(book.abstract).trim() : '';
        const snippet = abstractText.length > 220 ? abstractText.slice(0, 220) + '…' : abstractText;
        const avgRating = Number(book.avg_rating || 0);
        const ratingCount = Number(book.rating_count || 0);

        let subjects = [];
        if (Array.isArray(book.subjects)) {
            subjects = book.subjects;
        } else if (typeof book.subjects === 'string' && book.subjects.trim() !== '') {
            try {
                const parsed = JSON.parse(book.subjects);
                if (Array.isArray(parsed)) subjects = parsed;
            } catch (_) {}
        }

        const card = document.createElement('article');
        card.className = 'opac-card opac-book-card p-3 p-md-4';

        const coverSrc = book.cover_url
            ? String(book.cover_url)
            : (id > 0 ? api.url('/api/v1/books/' + id + '/cover?size=thumb') : '');
        const coverHtml = coverSrc
            ? '<img src="' +
              api.escapeHtml(coverSrc) +
              '" alt="' +
              title +
              '" class="opac-book-cover" loading="lazy" onerror="this.classList.add(\'d-none\');if(this.nextElementSibling)this.nextElementSibling.classList.remove(\'d-none\');">' +
              '<div class="opac-book-cover-placeholder d-none"><i class="bi bi-book fs-4 mb-1"></i><span style="font-size:0.68rem;">' +
              (callNo || 'BOOK') +
              '</span></div>'
            : '<div class="opac-book-cover-placeholder"><i class="bi bi-book fs-4 mb-1"></i><span style="font-size:0.68rem;">' +
              (callNo || 'BOOK') +
              '</span></div>';

        const cachedTotal = Number(book.total_copies || 0);
        const cachedAvail = Number(book.available_copies || 0);
        const ebookLinks = Array.isArray(book.ebook_links) ? book.ebook_links : [];
        const isEbook = Boolean(book.is_ebook) || ebookLinks.length > 0;
        const ebookBadgeHtml = isEbook
            ? '<span class="badge text-bg-info"><i class="bi bi-tablet me-1"></i>E-Book / ออนไลน์</span>'
            : '';
        const availInnerHtml =
            cachedTotal > 0
                ? renderAvailabilityBadgeHtml(cachedAvail, cachedTotal, cachedAvail > 0 ? 'available' : 'checked_out')
                : (isEbook
                    ? ''
                    : '<span class="badge text-bg-light border text-body-secondary">' +
                      '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true" style="width:0.65rem;height:0.65rem;"></span>' +
                      'กำลังเช็กสถานะ…</span>');
        const availHtml = availInnerHtml ? '<span data-avail-badge="' + id + '">' + availInnerHtml + '</span>' : '';
        const primaryEbookBtnHtml =
            ebookLinks.length > 0 && ebookLinks[0] && ebookLinks[0].url
                ? '<a href="' +
                  api.escapeHtml(ebookLinks[0].url) +
                  '" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-success rounded-pill px-3 fw-semibold">' +
                  '<i class="bi bi-box-arrow-up-right me-1"></i>' +
                  api.escapeHtml(ebookLinks[0].label || 'เปิดอ่าน E-Book') +
                  '</a>'
                : '';

        const ratingHtml =
            ratingCount > 0
                ? '<span class="badge text-bg-warning text-dark"><i class="bi bi-star-fill me-1"></i>' +
                  avgRating.toFixed(1) +
                  ' (' +
                  ratingCount +
                  ')</span>'
                : '';

        let matchBadgeHtml = '';
        let matchReasonsHtml = '';
        if (book.match_percent !== undefined && book.match_percent !== null) {
            const pct = Number(book.match_percent);
            const lvl = String(book.match_level || 'low');
            const badgeClass =
                lvl === 'high'
                    ? 'text-bg-success'
                    : lvl === 'medium'
                      ? 'text-bg-primary'
                      : 'text-bg-light border text-body';
            const bd = book.match_breakdown || {};
            const tooltip =
                'คะแนนความสอดคล้อง ' +
                pct +
                '% (คำค้น/ฟิลด์ ' +
                Number(bd.lexical || 0) +
                '/40 · ความหมาย AI ' +
                Number(bd.semantic || 0) +
                '/30 · Hybrid ' +
                Number(bd.hybrid || 0) +
                '/15 · คุณภาพ/ความใหม่ ' +
                Number(bd.quality || 0) +
                '/15)';
            const labelPrefix = lvl === 'high' ? 'แนะนำ · ตรงคำค้น ' : 'ตรงคำค้น ';
            matchBadgeHtml =
                '<span class="badge ' +
                badgeClass +
                '" title="' +
                api.escapeHtml(tooltip) +
                '"><i class="bi bi-bullseye me-1"></i>' +
                labelPrefix +
                pct +
                '%</span>';

            const reasons = Array.isArray(book.match_reasons) ? book.match_reasons : [];
            if (reasons.length > 0) {
                matchReasonsHtml =
                    '<div class="small text-body-secondary mb-2 d-flex flex-wrap align-items-center gap-1">' +
                    '<i class="bi bi-check2-circle text-success"></i>' +
                    '<span>เหตุผล: ' +
                    api.escapeHtml(reasons.join(' · ')) +
                    '</span></div>';
            }
        }

        let subjectHtml = '';
        if (subjects.length > 0) {
            subjectHtml = '<div class="d-flex flex-wrap gap-1 mt-2">';
            subjects.slice(0, 5).forEach(function (subj) {
                const sText = String(subj || '').trim();
                if (!sText) return;
                subjectHtml +=
                    '<button type="button" class="opac-subject-badge border-0" data-filter-subject="' +
                    api.escapeHtml(sText) +
                    '">' +
                    api.escapeHtml(sText) +
                    '</button>';
            });
            subjectHtml += '</div>';
        }

        const inCart = window.OpacAcademic && typeof window.OpacAcademic.hasInCart === 'function' && window.OpacAcademic.hasInCart(id);
        const cartBtnClass = inCart ? 'btn-success' : 'btn-outline-secondary';
        const cartBtnIcon = inCart ? 'bi-cart-check-fill' : 'bi-cart-plus';
        const cartBtnLabel = inCart ? 'อยู่ในตะกร้าแล้ว' : '+ ตะกร้า';

        const coinsSpanHtml =
            window.OpacAcademic && typeof window.OpacAcademic.buildCoinsSpanHtml === 'function'
                ? window.OpacAcademic.buildCoinsSpanHtml(book, window.location.origin + detailUrl)
                : '';

        card.innerHTML =
            coinsSpanHtml +
            '<div class="d-flex gap-3">' +
            '<a href="' +
            api.escapeHtml(detailUrl) +
            '" class="text-decoration-none"' +
            trackAttrs +
            '>' +
            coverHtml +
            '</a>' +
            '<div class="flex-grow-1 min-w-0">' +
            '<div class="d-flex flex-wrap align-items-center gap-2 mb-1">' +
            matchBadgeHtml +
            ebookBadgeHtml +
            (book.item_type ? '<span class="badge text-bg-light border text-body">' + api.escapeHtml(String(book.item_type)) + '</span>' : '') +
            (lang ? '<span class="badge text-bg-secondary">' + lang + '</span>' : '') +
            (pubYear ? '<span class="badge text-bg-light border text-body">' + pubYear + '</span>' : '') +
            availHtml +
            ratingHtml +
            '</div>' +
            '<h3 class="h6 fw-bold mb-1"><a href="' +
            api.escapeHtml(detailUrl) +
            '" class="text-body text-decoration-none stretched-link-title"' +
            trackAttrs +
            '>' +
            title +
            '</a></h3>' +
            (subtitle ? '<div class="small text-body-secondary mb-1">' + subtitle + '</div>' : '') +
            '<div class="small text-body-secondary mb-2">' +
            '<i class="bi bi-person me-1"></i>' +
            author +
            (publisher ? ' &middot; ' + publisher : '') +
            (callNo ? ' &middot; <code>' + callNo + '</code>' : '') +
            '</div>' +
            matchReasonsHtml +
            (snippet ? '<p class="small text-body-secondary mb-2">' + api.escapeHtml(snippet) + '</p>' : '') +
            subjectHtml +
            '<div class="mt-3 d-flex flex-wrap align-items-center gap-2">' +
            primaryEbookBtnHtml +
            '<a href="' +
            api.escapeHtml(detailUrl) +
            '" class="btn btn-sm btn-outline-primary rounded-pill px-3"' +
            trackAttrs +
            '>' +
            (isEbook && cachedTotal === 0 ? 'ดูรายละเอียดบรรณานุกรม' : 'ดูรายละเอียด &amp; สถานะบนชั้น') +
            '</a>' +
            '<button type="button" class="btn btn-sm ' +
            cartBtnClass +
            ' rounded-pill px-3" data-cart-toggle-id="' +
            id +
            '" data-cart-add-label="+ ตะกร้า" aria-pressed="' +
            (inCart ? 'true' : 'false') +
            '">' +
            '<i class="bi ' +
            cartBtnIcon +
            ' me-1"></i><span data-cart-btn-label>' +
            cartBtnLabel +
            '</span></button>' +
            '</div>' +
            '</div>' +
            '</div>';

        // Wire "+ ตะกร้า (Cart)" button
        const cartBtn = card.querySelector('[data-cart-toggle-id]');
        if (cartBtn) {
            cartBtn.addEventListener('click', function () {
                if (window.OpacAcademic && typeof window.OpacAcademic.toggleCart === 'function') {
                    window.OpacAcademic.toggleCart({
                        id: id,
                        title: book.title || 'ไม่มีชื่อเรื่อง',
                        author: book.author || '',
                        call_number: book.call_number || '',
                        pub_year: book.pub_year || '',
                        isbn: book.isbn || '',
                    });
                }
            });
        }

        // Wire clickable subject filter badges inside the card
        card.querySelectorAll('[data-filter-subject]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const subj = btn.getAttribute('data-filter-subject') || '';
                const subjInput = document.getElementById('filterSubject');
                if (subjInput) subjInput.value = subj;
                pushStateAndSearch(collectStateFromInputs(1));
            });
        });

        return card;
    }

    function renderSubjectFacets(facets, activeSubject) {
        const wrap = document.getElementById('opacSubjectFacets');
        if (!wrap) return;
        wrap.innerHTML = '';

        if (!facets || !Array.isArray(facets.subjects) || facets.subjects.length === 0) {
            return;
        }

        facets.subjects.slice(0, 8).forEach(function (entry) {
            const label = typeof entry === 'string' ? entry : entry.name || entry.subject || entry.value || '';
            const count = typeof entry === 'object' && entry.count !== undefined ? entry.count : null;
            if (!label) return;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'opac-subject-badge' + (activeSubject === label ? ' border-primary text-primary' : '');
            btn.textContent = count !== null ? label + ' (' + count + ')' : label;
            btn.addEventListener('click', function () {
                const subjInput = document.getElementById('filterSubject');
                if (subjInput) subjInput.value = label;
                pushStateAndSearch(collectStateFromInputs(1));
            });
            wrap.appendChild(btn);
        });
    }

    function renderExtraFacets(facets, state) {
        function fillFacetWrap(wrapId, inputId, list, activeVal) {
            const wrap = document.getElementById(wrapId);
            if (!wrap) return;
            wrap.innerHTML = '';
            if (!Array.isArray(list) || list.length === 0) return;
            list.slice(0, 6).forEach(function (entry) {
                const val = typeof entry === 'string' ? entry : entry.name || entry.code || entry.value || '';
                const count = typeof entry === 'object' && entry.count !== undefined ? entry.count : null;
                if (!val) return;
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'opac-subject-badge' + (activeVal === val ? ' border-primary text-primary' : '');
                btn.textContent = count !== null ? val + ' (' + count + ')' : val;
                btn.addEventListener('click', function () {
                    const input = document.getElementById(inputId);
                    if (input) input.value = val;
                    pushStateAndSearch(collectStateFromInputs(1));
                });
                wrap.appendChild(btn);
            });
        }
        if (!facets) return;
        fillFacetWrap('opacBranchFacets', 'filterBranch', facets.branches, state.branch);
        fillFacetWrap('opacLocationFacets', 'filterLocation', facets.locations, state.location);
    }

    function renderPagination(total, currentPage, limit, state) {
        const nav = document.getElementById('opacSearchPagination');
        if (!nav) return;

        const totalPages = Math.ceil(total / limit);
        if (totalPages <= 1) {
            nav.classList.add('d-none');
            nav.innerHTML = '';
            return;
        }

        nav.classList.remove('d-none');
        const ul = document.createElement('ul');
        ul.className = 'pagination justify-content-center flex-wrap mb-0';

        function addPageItem(label, targetPage, disabled, active) {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.textContent = label;
            if (!disabled && !active) {
                btn.addEventListener('click', function () {
                    const nextState = Object.assign({}, state, { page: targetPage });
                    pushStateAndSearch(nextState);
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                });
            }
            li.appendChild(btn);
            ul.appendChild(li);
        }

        addPageItem('ก่อนหน้า', currentPage - 1, currentPage <= 1, false);

        const startPage = Math.max(1, currentPage - 2);
        const endPage = Math.min(totalPages, currentPage + 2);

        if (startPage > 1) {
            addPageItem('1', 1, false, false);
            if (startPage > 2) {
                addPageItem('…', currentPage, true, false);
            }
        }

        for (let p = startPage; p <= endPage; p++) {
            addPageItem(String(p), p, false, p === currentPage);
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) {
                addPageItem('…', currentPage, true, false);
            }
            addPageItem(String(totalPages), totalPages, false, false);
        }

        addPageItem('ถัดไป', currentPage + 1, currentPage >= totalPages, false);

        nav.innerHTML = '';
        nav.appendChild(ul);
    }

    function renderSearchError(message) {
        const resultsEl = document.getElementById('opacSearchResults');
        const summaryEl = document.getElementById('opacResultSummary');
        if (summaryEl) {
            summaryEl.textContent = 'เกิดข้อผิดพลาดในการค้นหา';
        }
        if (resultsEl) {
            resultsEl.innerHTML =
                '<div class="alert alert-danger d-flex align-items-center gap-2 mb-0" role="alert">' +
                '<i class="bi bi-exclamation-triangle-fill"></i>' +
                '<span>' +
                api.escapeHtml(message) +
                '</span></div>';
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSearch);
    } else {
        initSearch();
    }
})(window, document);
