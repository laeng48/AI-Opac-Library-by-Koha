/**
 * AI OPAC Academic Tools (Phase 1)
 * - Persistent Book Cart backed by localStorage (`opac_book_cart`)
 * - Book Cart Offcanvas rendering, Print List, Remove/Clear
 * - Batch Citation Export (APA / MLA / Chicago / IEEE copy + BibTeX / RIS download)
 *   via POST /api/v1/citations/batch with automatic CSRF token handling
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    const CART_STORAGE_KEY = 'opac_book_cart';
    const MAX_CART_ITEMS = 100;
    let activeBatchIds = [];
    let batchCache = {};

    function normalizeBook(book) {
        if (!book || typeof book !== 'object') {
            return null;
        }
        const id = Number(book.id || book.biblio_id || 0);
        if (!Number.isFinite(id) || id <= 0) {
            return null;
        }
        return {
            id: id,
            title: String(book.title || 'ไม่มีชื่อเรื่อง').trim(),
            author: String(book.author || '').trim(),
            call_number: String(book.call_number || '').trim(),
            pub_year: book.pub_year ? String(book.pub_year).trim() : '',
            isbn: String(book.isbn || '').trim(),
        };
    }

    function getCart() {
        try {
            const raw = window.localStorage.getItem(CART_STORAGE_KEY);
            if (!raw) return [];
            const parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) return [];
            return parsed.map(normalizeBook).filter(Boolean);
        } catch (_) {
            return [];
        }
    }

    function saveCart(items) {
        const clean = Array.isArray(items) ? items.map(normalizeBook).filter(Boolean).slice(0, MAX_CART_ITEMS) : [];
        try {
            window.localStorage.setItem(CART_STORAGE_KEY, JSON.stringify(clean));
        } catch (_) {
            // Ignore storage quota errors
        }
        updateCartUi(clean);
        return clean;
    }

    function hasInCart(id) {
        const numId = Number(id || 0);
        if (!numId) return false;
        return getCart().some(function (item) {
            return Number(item.id) === numId;
        });
    }

    function addToCart(book) {
        const normalized = normalizeBook(book);
        if (!normalized) return false;
        const cart = getCart();
        if (cart.some(function (item) { return item.id === normalized.id; })) {
            return false;
        }
        if (cart.length >= MAX_CART_ITEMS) {
            api.toast('ตะกร้าหนังสือเต็มแล้ว (สูงสุด ' + MAX_CART_ITEMS + ' เล่ม)', 'warning');
            return false;
        }
        cart.push(normalized);
        saveCart(cart);
        api.toast('เพิ่ม "' + normalized.title + '" ลงตะกร้าแล้ว', 'success');
        return true;
    }

    function removeFromCart(id) {
        const numId = Number(id || 0);
        const cart = getCart();
        const next = cart.filter(function (item) {
            return item.id !== numId;
        });
        saveCart(next);
        return next;
    }

    function toggleCart(book) {
        const normalized = normalizeBook(book);
        if (!normalized) return false;
        if (hasInCart(normalized.id)) {
            removeFromCart(normalized.id);
            api.toast('นำ "' + normalized.title + '" ออกจากตะกร้าแล้ว', 'info');
            return false;
        }
        return addToCart(normalized);
    }

    function clearCart() {
        saveCart([]);
        api.toast('ล้างตะกร้าหนังสือทั้งหมดแล้ว', 'info');
    }

    function syncCartToggleButtons(cart) {
        const idSet = new Set(
            (cart || getCart()).map(function (item) {
                return Number(item.id);
            })
        );
        document.querySelectorAll('[data-cart-toggle-id]').forEach(function (btn) {
            const id = Number(btn.getAttribute('data-cart-toggle-id') || '0');
            const inCart = idSet.has(id);
            btn.classList.toggle('btn-success', inCart);
            btn.classList.toggle('btn-outline-secondary', !inCart && !btn.hasAttribute('data-cart-keep-outline'));
            btn.classList.toggle('btn-outline-success', !inCart && btn.hasAttribute('data-cart-keep-outline'));
            btn.setAttribute('aria-pressed', inCart ? 'true' : 'false');
            const labelEl = btn.querySelector('[data-cart-btn-label]');
            const iconEl = btn.querySelector('i');
            if (labelEl) {
                labelEl.textContent = inCart ? 'อยู่ในตะกร้าแล้ว' : (btn.getAttribute('data-cart-add-label') || '+ ตะกร้า');
            }
            if (iconEl) {
                iconEl.className = inCart ? 'bi bi-cart-check-fill me-1' : 'bi bi-cart-plus me-1';
            }
        });
    }

    function updateCartUi(cartOverride) {
        const cart = Array.isArray(cartOverride) ? cartOverride : getCart();
        const badge = document.getElementById('opacCartBadge');
        if (badge) {
            badge.textContent = cart.length > 99 ? '99+' : String(cart.length);
            badge.classList.toggle('d-none', cart.length === 0);
        }

        const countEl = document.getElementById('opacCartCountLabel');
        if (countEl) {
            countEl.textContent = String(cart.length);
        }

        syncCartToggleButtons(cart);
        renderCartDrawer(cart);
    }

    function renderCartDrawer(cart) {
        const listEl = document.getElementById('opacCartItemsList');
        const footerEl = document.getElementById('opacCartDrawerFooter');
        const compareBtn = document.getElementById('opacCartAiCompareBtn');
        if (!listEl) return;

        if (!Array.isArray(cart) || cart.length === 0) {
            listEl.innerHTML =
                '<div class="text-center py-5 px-3 text-body-secondary">' +
                '<i class="bi bi-cart3 display-5 d-block mb-3 opacity-50"></i>' +
                '<div class="fw-semibold mb-1">ตะกร้าหนังสือของคุณยังว่างอยู่</div>' +
                '<div class="small">กดปุ่ม "+ ตะกร้า" ที่การ์ดหนังสือหรือหน้ารายละเอียดเพื่อรวบรวมหนังสือสำหรับพิมพ์หรือส่งออกบรรณานุกรม</div>' +
                '</div>';
            if (footerEl) footerEl.classList.add('d-none');
            if (compareBtn) compareBtn.classList.add('d-none');
            return;
        }

        if (footerEl) footerEl.classList.remove('d-none');
        if (compareBtn) compareBtn.classList.toggle('d-none', cart.length < 2);
        listEl.innerHTML = '';

        cart.forEach(function (item) {
            const detailUrl = api.url('/books/' + item.id);
            const metaParts = [];
            if (item.author) metaParts.push(item.author);
            if (item.pub_year) metaParts.push(item.pub_year);

            const row = document.createElement('div');
            row.className = 'list-group-item bg-transparent px-3 py-3 d-flex align-items-start justify-content-between gap-2';
            row.innerHTML =
                '<div class="min-w-0 flex-grow-1">' +
                '<a href="' + api.escapeHtml(detailUrl) + '" class="fw-semibold small text-body text-decoration-none d-block">' +
                api.escapeHtml(item.title) +
                '</a>' +
                (metaParts.length > 0
                    ? '<div class="text-body-secondary mt-1" style="font-size:0.78rem;">' + api.escapeHtml(metaParts.join(' · ')) + '</div>'
                    : '') +
                (item.call_number
                    ? '<div class="mt-1"><code class="small">' + api.escapeHtml(item.call_number) + '</code></div>'
                    : '') +
                '</div>' +
                '<button type="button" class="btn btn-sm btn-outline-danger flex-shrink-0" data-cart-remove="' + item.id + '" title="นำออกจากตะกร้า" aria-label="นำออกจากตะกร้า">' +
                '<i class="bi bi-trash"></i></button>';

            const rmBtn = row.querySelector('[data-cart-remove]');
            if (rmBtn) {
                rmBtn.addEventListener('click', function () {
                    removeFromCart(item.id);
                });
            }
            listEl.appendChild(row);
        });
    }

    function printCartList() {
        const cart = getCart();
        if (cart.length === 0) {
            api.toast('ไม่มีรายการหนังสือในตะกร้าสำหรับพิมพ์', 'warning');
            return;
        }
        const win = window.open('', '_blank', 'width=860,height=700');
        if (!win) {
            api.toast('เบราว์เซอร์บล็อกหน้าต่างพิมพ์ กรุณาอนุญาต Pop-up', 'warning');
            return;
        }

        let rowsHtml = '';
        cart.forEach(function (item, index) {
            rowsHtml +=
                '<tr>' +
                '<td>' + (index + 1) + '</td>' +
                '<td><strong>' + api.escapeHtml(item.title) + '</strong>' +
                (item.isbn ? '<div style="font-size:12px;color:#555;">ISBN: ' + api.escapeHtml(item.isbn) + '</div>' : '') +
                '</td>' +
                '<td>' + api.escapeHtml(item.author || '-') + '</td>' +
                '<td>' + api.escapeHtml(item.pub_year || '-') + '</td>' +
                '<td><code>' + api.escapeHtml(item.call_number || '-') + '</code></td>' +
                '</tr>';
        });

        const html =
            '<!DOCTYPE html><html lang="th"><head><meta charset="utf-8">' +
            '<title>รายการหนังสือในตะกร้า - AI Library OPAC</title>' +
            '<style>' +
            'body{font-family:"IBM Plex Sans Thai","Noto Sans Thai",sans-serif;padding:24px;color:#111;}' +
            'h1{font-size:20px;margin:0 0 6px;} .meta{color:#555;font-size:13px;margin-bottom:18px;}' +
            'table{width:100%;border-collapse:collapse;font-size:13px;}' +
            'th,td{border:1px solid #cbd5e1;padding:8px 10px;text-align:left;vertical-align:top;}' +
            'th{background:#f1f5f9;} code{font-family:monospace;}' +
            '@media print{.no-print{display:none;}}' +
            '</style></head><body>' +
            '<div class="no-print" style="margin-bottom:16px;text-align:right;">' +
            '<button onclick="window.print()" style="padding:8px 16px;cursor:pointer;">พิมพ์หน้านี้</button>' +
            '</div>' +
            '<h1>รายการหนังสือที่เลือก (Book Cart)</h1>' +
            '<div class="meta">จำนวนทั้งหมด ' + cart.length + ' รายการ &middot; พิมพ์เมื่อ ' + api.escapeHtml(new Date().toLocaleString('th-TH')) + '</div>' +
            '<table><thead><tr><th>#</th><th>ชื่อเรื่อง</th><th>ผู้แต่ง</th><th>ปีที่พิมพ์</th><th>เลขเรียกหนังสือ</th></tr></thead>' +
            '<tbody>' + rowsHtml + '</tbody></table>' +
            '</body></html>';

        win.document.open();
        win.document.write(html);
        win.document.close();
        win.focus();
    }

    function fallbackCopyText(value) {
        const activeEl = document.activeElement;
        const container =
            (activeEl && typeof activeEl.closest === 'function' && activeEl.closest('.modal, .offcanvas, [role="dialog"]')) ||
            document.querySelector('.modal.show') ||
            document.body;

        const ta = document.createElement('textarea');
        ta.value = value;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '0';
        ta.style.left = '-9999px';
        ta.style.opacity = '0';
        ta.style.pointerEvents = 'none';
        container.appendChild(ta);

        let copied = false;
        try {
            ta.focus({ preventScroll: true });
            ta.select();
            ta.setSelectionRange(0, value.length);
            copied = Boolean(document.execCommand('copy'));
        } catch (_) {
            copied = false;
        } finally {
            if (ta.parentNode) {
                ta.parentNode.removeChild(ta);
            }
            if (activeEl && typeof activeEl.focus === 'function') {
                try {
                    activeEl.focus({ preventScroll: true });
                } catch (_) {}
            }
        }
        return copied;
    }

    async function copyText(text, successMsg) {
        const value = String(text || '');
        if (!value) {
            api.toast('ไม่มีข้อความสำหรับคัดลอก', 'warning');
            return false;
        }

        let copied = false;
        if (window.isSecureContext && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            try {
                await navigator.clipboard.writeText(value);
                copied = true;
            } catch (_) {
                copied = false;
            }
        }

        if (!copied) {
            copied = fallbackCopyText(value);
        }

        if (copied) {
            api.toast(successMsg || 'คัดลอกไปยังคลิปบอร์ดแล้ว', 'success');
            return true;
        }

        api.toast('ไม่สามารถคัดลอกอัตโนมัติได้ กรุณาเลือกข้อความแล้วกด Ctrl+C', 'warning');
        return false;
    }

    function downloadTextFile(content, filename, mimeType) {
        const blob = new Blob([String(content || '')], { type: mimeType || 'text/plain;charset=utf-8' });
        const blobUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = blobUrl;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        window.setTimeout(function () {
            URL.revokeObjectURL(blobUrl);
        }, 1000);
    }

    function extractCitationText(payload, format) {
        if (typeof payload === 'string') {
            return payload;
        }
        if (!payload || typeof payload !== 'object') {
            return '';
        }
        if (typeof payload.content === 'string') return payload.content;
        if (typeof payload.text === 'string') return payload.text;
        if (typeof payload.output === 'string') return payload.output;
        if (typeof payload.citation === 'string') return payload.citation;
        if (typeof payload[format] === 'string') return payload[format];

        const list = Array.isArray(payload.citations)
            ? payload.citations
            : Array.isArray(payload.items)
              ? payload.items
              : null;
        if (list) {
            return list
                .map(function (entry) {
                    if (typeof entry === 'string') return entry;
                    if (entry && typeof entry === 'object') {
                        return entry[format] || entry.citation || entry.text || entry.content || '';
                    }
                    return '';
                })
                .filter(Boolean)
                .join('\n\n');
        }
        return '';
    }

    /**
     * Calls POST /api/v1/citations/batch with CSRF header.
     * Supports both JSON envelope responses and raw file download responses.
     */
    async function fetchBatchCitations(biblioIds, format) {
        const cleanIds = Array.from(
            new Set(
                (Array.isArray(biblioIds) ? biblioIds : [])
                    .map(function (v) { return parseInt(String(v), 10); })
                    .filter(function (n) { return Number.isFinite(n) && n > 0; })
            )
        );
        if (cleanIds.length === 0) {
            throw new Error('ไม่มีรายการหนังสือสำหรับส่งออกบรรณานุกรม');
        }

        const fmt = String(format || 'apa').toLowerCase();
        let csrf = api.getCsrfToken();
        if (!csrf) {
            csrf = await api.refreshCsrfToken();
        }

        async function doPost(token) {
            const headers = {
                'Content-Type': 'application/json',
                Accept: 'application/json, text/plain, */*',
            };
            if (token) {
                headers['X-CSRF-Token'] = token;
            }
            return fetch(api.url('/api/v1/citations/batch'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: JSON.stringify({
                    biblio_ids: cleanIds,
                    format: fmt,
                }),
            });
        }

        let res = await doPost(csrf);
        const contentType = String(res.headers.get('content-type') || '').toLowerCase();

        if (res.status === 403 && contentType.includes('application/json')) {
            const errJson = await res.clone().json().catch(function () { return null; });
            if (errJson && errJson.error && errJson.error.code === 'CSRF_INVALID') {
                const fresh = await api.refreshCsrfToken();
                if (fresh) {
                    res = await doPost(fresh);
                }
            }
        }

        const finalType = String(res.headers.get('content-type') || '').toLowerCase();
        if (finalType.includes('application/json')) {
            const envelope = await res.json().catch(function () { return null; });
            if (!res.ok || !envelope || envelope.success !== true) {
                const msg =
                    (envelope && envelope.error && envelope.error.message) ||
                    'ไม่สามารถสร้างบรรณานุกรมแบบกลุ่มได้';
                throw new Error(msg);
            }
            if (envelope.data && typeof envelope.data.csrf_token === 'string') {
                api.setCsrfToken(envelope.data.csrf_token);
            }
            return {
                text: extractCitationText(envelope.data, fmt),
                filename: (envelope.data && envelope.data.filename) || null,
            };
        }

        const rawText = await res.text();
        if (!res.ok) {
            throw new Error('ไม่สามารถสร้างบรรณานุกรมแบบกลุ่มได้ (HTTP ' + res.status + ')');
        }
        return {
            text: rawText,
            filename: null,
        };
    }

    async function downloadBatchFile(biblioIds, format) {
        const fmt = String(format || 'bibtex').toLowerCase();
        try {
            const result = await fetchBatchCitations(biblioIds, fmt);
            const ext = fmt === 'ris' ? 'ris' : 'bib';
            const mime = fmt === 'ris' ? 'application/x-research-info-systems;charset=utf-8' : 'application/x-bibtex;charset=utf-8';
            const filename = result.filename || ('opac-citations.' + ext);
            downloadTextFile(result.text, filename, mime);
            api.toast('ดาวน์โหลดไฟล์ ' + filename + ' เรียบร้อยแล้ว', 'success');
        } catch (err) {
            api.toast((err && err.message) || 'ไม่สามารถดาวน์โหลดไฟล์บรรณานุกรมได้', 'error');
        }
    }

    function openBatchCitationModal(biblioIds, modalTitle) {
        const cleanIds = Array.from(
            new Set(
                (Array.isArray(biblioIds) ? biblioIds : [])
                    .map(function (v) { return parseInt(String(v), 10); })
                    .filter(function (n) { return Number.isFinite(n) && n > 0; })
            )
        );
        if (cleanIds.length === 0) {
            api.toast('ไม่มีรายการหนังสือสำหรับส่งออกบรรณานุกรม', 'warning');
            return;
        }

        const modalEl = document.getElementById('opacBatchCitationModal');
        if (!modalEl || !window.bootstrap) {
            return;
        }

        activeBatchIds = cleanIds;
        batchCache = {};

        const titleEl = document.getElementById('opacBatchCitationModalLabel');
        const countEl = document.getElementById('opacBatchCitationCount');
        const formatSelect = document.getElementById('opacBatchCitationFormat');
        if (titleEl) {
            titleEl.textContent = modalTitle || 'ส่งออกบรรณานุกรมทั้งหมด';
        }
        if (countEl) {
            countEl.textContent = 'จำนวน ' + cleanIds.length + ' รายการ';
        }
        if (formatSelect) {
            formatSelect.value = 'apa';
        }

        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        loadBatchCitationPreview('apa');
    }

    async function loadBatchCitationPreview(format) {
        const outputEl = document.getElementById('opacBatchCitationOutput');
        const loadingEl = document.getElementById('opacBatchCitationLoading');
        const fmt = String(format || 'apa').toLowerCase();
        if (!outputEl) return;

        if (batchCache[fmt]) {
            outputEl.value = batchCache[fmt];
            return;
        }

        if (loadingEl) loadingEl.classList.remove('d-none');
        outputEl.value = '';
        try {
            const res = await fetchBatchCitations(activeBatchIds, fmt);
            batchCache[fmt] = res.text || '';
            outputEl.value = batchCache[fmt] || 'ไม่พบข้อมูลบรรณานุกรม';
        } catch (err) {
            outputEl.value = (err && err.message) || 'ไม่สามารถโหลดบรรณานุกรมได้';
        } finally {
            if (loadingEl) loadingEl.classList.add('d-none');
        }
    }

    function initAcademicTools() {
        updateCartUi();

        // Sync across tabs
        window.addEventListener('storage', function (e) {
            if (e.key === CART_STORAGE_KEY) {
                updateCartUi();
            }
        });

        // Book Cart drawer action buttons
        const printBtn = document.getElementById('opacCartPrintBtn');
        const clearBtn = document.getElementById('opacCartClearBtn');
        const exportModalBtn = document.getElementById('opacCartExportModalBtn');
        const aiCompareBtn = document.getElementById('opacCartAiCompareBtn');
        const exportBibBtn = document.getElementById('opacCartExportBibtexBtn');
        const exportRisBtn = document.getElementById('opacCartExportRisBtn');

        if (printBtn) {
            printBtn.addEventListener('click', printCartList);
        }
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                if (getCart().length === 0) return;
                clearCart();
            });
        }
        if (aiCompareBtn) {
            aiCompareBtn.addEventListener('click', async function () {
                const ids = getCart().map(function (i) { return i.id; }).slice(0, 4);
                if (ids.length < 2) {
                    api.toast('กรุณาเพิ่มหนังสืออย่างน้อย 2 เล่มลงตะกร้าเพื่อเปรียบเทียบ', 'warning');
                    return;
                }
                const modalEl = document.getElementById('opacAiCompareModal');
                const bodyEl = document.getElementById('opacAiCompareBody');
                if (!modalEl || !bodyEl) return;

                bodyEl.innerHTML =
                    '<div class="text-center py-5 text-body-secondary small">' +
                    '<div class="spinner-border text-primary mb-2" role="status"></div>' +
                    '<div>กำลังให้ AI วิเคราะห์เปรียบเทียบหนังสือ ' + ids.length + ' เล่ม...</div></div>';

                if (window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }

                try {
                    const res = await api.post('/api/v1/ai/compare-books', { biblio_ids: ids }, { silent: true });
                    const d = (res && res.data) || {};
                    const books = Array.isArray(d.books) ? d.books : [];
                    if (books.length < 2) {
                        bodyEl.innerHTML = '<div class="alert alert-warning small mb-0">ไม่พบข้อมูลหนังสือเพียงพอสำหรับการเปรียบเทียบ</div>';
                        return;
                    }

                    let html = '';
                    if (d.summary) {
                        html += '<div class="alert alert-light border small mb-3"><strong>สรุปภาพรวม:</strong> ' + api.escapeHtml(d.summary) + '</div>';
                    }
                    html += '<div class="table-responsive"><table class="table table-bordered align-top small mb-3">';
                    html += '<thead class="table-light"><tr><th style="width: 150px;">หัวข้อเปรียบเทียบ</th>';
                    books.forEach(function (b) {
                        html += '<th><a href="' + api.escapeHtml(api.url('/books/' + Number(b.id))) + '" class="text-decoration-none">' +
                            api.escapeHtml(b.title || '') + '</a>' +
                            '<div class="fw-normal text-body-secondary mt-1">' + api.escapeHtml(b.author || '') +
                            (b.pub_year ? ' (' + api.escapeHtml(String(b.pub_year)) + ')' : '') + '</div></th>';
                    });
                    html += '</tr></thead><tbody>';

                    const rows = [
                        ['ระดับความยาก', 'difficulty_level'],
                        ['ขอบเขตเนื้อหา', 'scope'],
                        ['ความทันสมัย', 'recency'],
                        ['จุดเด่น', 'strengths'],
                        ['เหมาะกับใคร', 'best_for'],
                        ['เลขเรียกหนังสือ', 'call_number'],
                    ];
                    rows.forEach(function (r) {
                        html += '<tr><th class="table-light">' + r[0] + '</th>';
                        books.forEach(function (b) {
                            const val = String(b[r[1]] || '-');
                            html += '<td>' + (r[1] === 'call_number' && val !== '-' ? '<code>' + api.escapeHtml(val) + '</code>' : api.escapeHtml(val)) + '</td>';
                        });
                        html += '</tr>';
                    });
                    html += '</tbody></table></div>';

                    if (d.recommendation) {
                        html += '<div class="alert alert-primary small mb-0"><i class="bi bi-lightbulb-fill me-1"></i><strong>คำแนะนำในการเลือกอ่าน:</strong> ' + api.escapeHtml(d.recommendation) + '</div>';
                    }
                    bodyEl.innerHTML = html;
                } catch (err) {
                    bodyEl.innerHTML = '<div class="alert alert-danger small mb-0">' + api.escapeHtml((err && err.message) || 'ไม่สามารถเปรียบเทียบหนังสือได้ในขณะนี้') + '</div>';
                }
            });
        }

        if (exportModalBtn) {
            exportModalBtn.addEventListener('click', function () {
                const ids = getCart().map(function (i) { return i.id; });
                openBatchCitationModal(ids, 'ส่งออกบรรณานุกรมจากตะกร้าหนังสือ');
            });
        }
        if (exportBibBtn) {
            exportBibBtn.addEventListener('click', function () {
                const ids = getCart().map(function (i) { return i.id; });
                downloadBatchFile(ids, 'bibtex');
            });
        }
        if (exportRisBtn) {
            exportRisBtn.addEventListener('click', function () {
                const ids = getCart().map(function (i) { return i.id; });
                downloadBatchFile(ids, 'ris');
            });
        }

        // Batch Citation Modal controls
        const formatSelect = document.getElementById('opacBatchCitationFormat');
        const copyBtn = document.getElementById('opacBatchCitationCopyBtn');
        const dlBibBtn = document.getElementById('opacBatchCitationBibBtn');
        const dlRisBtn = document.getElementById('opacBatchCitationRisBtn');
        const outputEl = document.getElementById('opacBatchCitationOutput');

        if (formatSelect) {
            formatSelect.addEventListener('change', function () {
                loadBatchCitationPreview(formatSelect.value);
            });
        }
        if (copyBtn && outputEl) {
            copyBtn.addEventListener('click', function () {
                copyText(outputEl.value, 'คัดลอกบรรณานุกรมทั้งหมดแล้ว');
            });
        }
        if (dlBibBtn) {
            dlBibBtn.addEventListener('click', function () {
                downloadBatchFile(activeBatchIds, 'bibtex');
            });
        }
        if (dlRisBtn) {
            dlRisBtn.addEventListener('click', function () {
                downloadBatchFile(activeBatchIds, 'ris');
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAcademicTools);
    } else {
        initAcademicTools();
    }

    /**
     * Build an OpenURL 1.0 COinS <span class="Z3988"> HTML string for Zotero / Mendeley
     * browser connectors on dynamically rendered book cards.
     */
    function buildCoinsSpanHtml(book, bookUrl) {
        if (!book || typeof book !== 'object') return '';
        const rawTitle = String(book.title || '').trim().replace(/[/:;,.]+$/, '');
        const rawSubtitle = String(book.subtitle || '').trim().replace(/[/:;,.]+$/, '');
        const fullTitle = rawSubtitle ? rawTitle + ': ' + rawSubtitle : rawTitle;
        if (!fullTitle) return '';

        const itemType = String(book.item_type || '').trim().toUpperCase();
        const isJournal = itemType === 'SERIAL' || itemType === 'JOURNAL' || itemType === 'PERIODICAL';
        const isThesis = itemType === 'THESIS' || itemType === 'DISSERTATION';

        const pairs = [
            ['url_ver', 'Z39.88-2004'],
            ['ctx_ver', 'Z39.88-2004'],
            ['rfr_id', 'info:sid/opac.ai.library'],
        ];

        if (isJournal) {
            pairs.push(['rft_val_fmt', 'info:ofi/fmt:kev:mtx:journal']);
            pairs.push(['rft.genre', 'journal']);
            pairs.push(['rft.jtitle', fullTitle]);
        } else if (isThesis) {
            pairs.push(['rft_val_fmt', 'info:ofi/fmt:kev:mtx:dissertation']);
            pairs.push(['rft.title', fullTitle]);
        } else {
            pairs.push(['rft_val_fmt', 'info:ofi/fmt:kev:mtx:book']);
            pairs.push(['rft.genre', 'book']);
            pairs.push(['rft.btitle', fullTitle]);
        }

        const authors = [];
        if (book.author && String(book.author).trim() !== '') {
            authors.push(String(book.author).trim().replace(/[/:;,.]+$/, ''));
        }
        let extraAuthors = book.additional_authors;
        if (typeof extraAuthors === 'string' && extraAuthors.trim() !== '') {
            try { extraAuthors = JSON.parse(extraAuthors); } catch (_) { extraAuthors = []; }
        }
        if (Array.isArray(extraAuthors)) {
            extraAuthors.forEach(function (a) {
                const clean = String(a || '').trim().replace(/[/:;,.]+$/, '');
                if (clean && authors.indexOf(clean) === -1) authors.push(clean);
            });
        }
        authors.forEach(function (a) { pairs.push(['rft.au', a]); });

        const yearMatch = String(book.pub_year || '').match(/(\d{4})/);
        if (yearMatch) pairs.push(['rft.date', yearMatch[1]]);
        if (book.publisher && String(book.publisher).trim() !== '') {
            pairs.push(['rft.pub', String(book.publisher).trim()]);
        }
        if (book.edition && String(book.edition).trim() !== '') {
            pairs.push(['rft.edition', String(book.edition).trim()]);
        }
        const isbnMatch = String(book.isbn || '').match(/([0-9Xx\-]{8,20})/);
        if (isbnMatch) {
            pairs.push([isJournal ? 'rft.issn' : 'rft.isbn', isbnMatch[1].replace(/^-+|-+$/g, '')]);
        }
        if (book.language && String(book.language).trim() !== '') {
            pairs.push(['rft.language', String(book.language).trim()]);
        }
        if (bookUrl && /^https?:\/\//i.test(String(bookUrl))) {
            pairs.push(['rft_id', String(bookUrl)]);
        }

        const titleAttr = pairs
            .map(function (kv) { return kv[0] + '=' + encodeURIComponent(kv[1]); })
            .join('&');

        return '<span class="Z3988" title="' + api.escapeHtml(titleAttr) + '" aria-hidden="true"></span>';
    }

    /**
     * Notify Zotero Connector browser extension that COinS items were dynamically updated.
     */
    function notifyZotero() {
        try {
            document.dispatchEvent(new Event('ZoteroItemUpdated', { bubbles: true, cancelable: true }));
        } catch (_) {}
    }

    window.OpacAcademic = {
        getCart: getCart,
        hasInCart: hasInCart,
        addToCart: addToCart,
        removeFromCart: removeFromCart,
        toggleCart: toggleCart,
        clearCart: clearCart,
        updateCartUi: updateCartUi,
        syncCartToggleButtons: syncCartToggleButtons,
        printCartList: printCartList,
        copyText: copyText,
        downloadTextFile: downloadTextFile,
        fetchBatchCitations: fetchBatchCitations,
        downloadBatchFile: downloadBatchFile,
        openBatchCitationModal: openBatchCitationModal,
        buildCoinsSpanHtml: buildCoinsSpanHtml,
        notifyZotero: notifyZotero,
    };
})(window, document);
