/**
 * AI OPAC Strict RAG Chat Drawer (SSE Streaming Client)
 * - Streams POST /api/v1/ai/chat with X-CSRF-Token
 * - Handles SSE events: books, token, done, error
 * - Renders grounded book cards linking to /books/{biblio_id}
 * - 100% XSS-safe DOM rendering & AbortController cancellation
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    let activeController = null;
    let chatHistory = [];
    let lastGroundedBooks = [];
    let cachedLibraries = null;

    function initAiChat() {
        const form = document.getElementById('opacAiChatForm');
        const input = document.getElementById('opacAiChatInput');
        const sendBtn = document.getElementById('opacAiChatSendBtn');
        const stopBtn = document.getElementById('opacAiChatStopBtn');
        const clearBtn = document.getElementById('opacAiChatClearBtn');
        const messagesEl = document.getElementById('opacAiChatMessages');

        if (!form || !input || !messagesEl) {
            return;
        }

        // Quick prompt buttons inside drawer
        document.querySelectorAll('[data-ai-prompt]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const promptText = btn.getAttribute('data-ai-prompt') || '';
                if (!promptText) {
                    return;
                }
                input.value = promptText;
                form.dispatchEvent(new Event('submit', { cancelable: true }));
            });
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                abortActiveStream();
                chatHistory = [];
                lastGroundedBooks = [];
                messagesEl.innerHTML = '';
                appendWelcomeMessage(messagesEl);
            });
        }

        if (stopBtn) {
            stopBtn.addEventListener('click', function () {
                abortActiveStream();
            });
        }

        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const message = input.value.trim();
            if (!message || activeController !== null) {
                return;
            }

            input.value = '';
            appendUserBubble(messagesEl, message);

            const aiNode = appendAssistantContainer(messagesEl);
            setStreamingState(true, sendBtn, stopBtn, input);

            try {
                await streamChat(message, aiNode, messagesEl);
            } catch (err) {
                if (err && err.name === 'AbortError') {
                    appendStatusNote(aiNode.textEl, ' (หยุดการสร้างคำตอบแล้ว)');
                } else {
                    const errMsg = (err && err.message) || 'ไม่สามารถเชื่อมต่อผู้ช่วย AI ได้ในขณะนี้';
                    renderErrorInBubble(aiNode.textEl, errMsg);
                }
            } finally {
                removeTypingCursor(aiNode.textEl);
                activeController = null;
                setStreamingState(false, sendBtn, stopBtn, input);
                input.focus();
            }
        });
    }

    function abortActiveStream() {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    }

    function setStreamingState(isStreaming, sendBtn, stopBtn, input) {
        if (sendBtn) {
            sendBtn.disabled = isStreaming;
            sendBtn.classList.toggle('d-none', isStreaming);
        }
        if (stopBtn) {
            stopBtn.classList.toggle('d-none', !isStreaming);
        }
        if (input) {
            input.disabled = isStreaming;
        }
    }

    function appendWelcomeMessage(container) {
        const div = document.createElement('div');
        div.className = 'opac-chat-bubble opac-chat-bubble-ai';
        div.innerHTML =
            '<div class="fw-semibold mb-1"><i class="bi bi-stars text-primary me-1"></i>ผู้ช่วยบรรณารักษ์ AI (Strict Catalog RAG)</div>' +
            '<div class="small text-body-secondary">ถามคำถามเกี่ยวกับหนังสือ งานวิจัย หรือหัวข้อที่สนใจได้ทั้งภาษาไทยและอังกฤษ ระบบจะตอบโดยอ้างอิงเฉพาะรายการหนังสือที่มีอยู่จริงในฐานข้อมูลห้องสมุดเท่านั้น</div>';
        container.appendChild(div);
    }

    function appendUserBubble(container, text) {
        const div = document.createElement('div');
        div.className = 'opac-chat-bubble opac-chat-bubble-user';
        div.textContent = text;
        container.appendChild(div);
        scrollToBottom(container);
    }

    function appendAssistantContainer(container) {
        const wrapper = document.createElement('div');
        wrapper.className = 'opac-chat-bubble opac-chat-bubble-ai';

        const textEl = document.createElement('div');
        textEl.className = 'opac-ai-answer-text';
        textEl.innerHTML = '<span class="opac-typing-cursor" aria-hidden="true"></span>';

        const booksEl = document.createElement('div');
        booksEl.className = 'opac-ai-books-list mt-2 d-none';

        const actionEl = document.createElement('div');
        actionEl.className = 'opac-ai-action-box mt-2 d-none';

        const footerEl = document.createElement('div');
        footerEl.className = 'opac-ai-answer-footer mt-2 pt-2 border-top d-none';

        wrapper.appendChild(textEl);
        wrapper.appendChild(booksEl);
        wrapper.appendChild(actionEl);
        wrapper.appendChild(footerEl);
        container.appendChild(wrapper);
        scrollToBottom(container);

        return { wrapper: wrapper, textEl: textEl, booksEl: booksEl, actionEl: actionEl, footerEl: footerEl };
    }

    function removeTypingCursor(textEl) {
        const cursor = textEl.querySelector('.opac-typing-cursor');
        if (cursor) {
            cursor.remove();
        }
    }

    function appendStatusNote(textEl, note) {
        const span = document.createElement('span');
        span.className = 'text-body-secondary small';
        span.textContent = note;
        textEl.appendChild(span);
    }

    function renderErrorInBubble(textEl, errorMsg) {
        textEl.innerHTML = '';
        const alertDiv = document.createElement('div');
        alertDiv.className = 'text-danger small d-flex align-items-start gap-2';
        alertDiv.innerHTML =
            '<i class="bi bi-exclamation-triangle-fill mt-1"></i><span>' +
            api.escapeHtml(errorMsg) +
            '</span>';
        textEl.appendChild(alertDiv);
    }

    /**
     * Format safe escaped text with line breaks and clickable [biblio_id:123] pills.
     */
    function formatAnswerHtml(rawText, validBookIds) {
        const escaped = api.escapeHtml(rawText);
        const withCitations = escaped.replace(/\[biblio_id:(\d+)\]/g, function (_match, idStr) {
            const id = parseInt(idStr, 10);
            if (validBookIds.size > 0 && !validBookIds.has(id)) {
                return '';
            }
            const bookUrl = api.url('/books/' + id);
            return (
                '<a class="opac-citation-pill" href="' +
                api.escapeHtml(bookUrl) +
                '" target="_blank" rel="noopener">' +
                '<i class="bi bi-book me-1"></i>#' +
                id +
                '</a>'
            );
        });
        return withCitations.replace(/\n/g, '<br>');
    }

    function renderGroundedBooks(booksEl, books, actionEl, messagesEl) {
        if (!Array.isArray(books) || books.length === 0) {
            return;
        }
        lastGroundedBooks = books.slice(0, 10);
        booksEl.innerHTML = '';
        booksEl.classList.remove('d-none');

        const heading = document.createElement('div');
        heading.className = 'small fw-semibold text-body-secondary mb-2';
        heading.innerHTML = '<i class="bi bi-journal-check me-1"></i>หนังสืออ้างอิงจากฐานข้อมูลห้องสมุด';
        booksEl.appendChild(heading);

        const stack = document.createElement('div');
        stack.className = 'd-flex flex-column gap-2';

        books.forEach(function (book, idx) {
            const id = book.biblio_id || book.id;
            if (!id) {
                return;
            }
            const card = document.createElement('div');
            card.className = 'opac-chat-book-card';

            const link = document.createElement('a');
            link.className = 'opac-chat-book-card-link text-decoration-none text-body';
            link.href = api.url('/books/' + encodeURIComponent(String(id)));
            link.setAttribute('data-track-biblio-id', String(id));
            link.setAttribute('data-track-event', 'click');

            const title = api.escapeHtml(book.title || 'ไม่มีชื่อเรื่อง');
            const author = api.escapeHtml(book.author || '');
            const callNo = api.escapeHtml(book.call_number || '');
            const pubYear = book.pub_year ? api.escapeHtml(String(book.pub_year)) : '';

            let metaParts = [];
            if (author) metaParts.push(author);
            if (pubYear) metaParts.push(pubYear);
            if (callNo) metaParts.push('เลขเรียก: ' + callNo);

            link.innerHTML =
                '<div class="fw-semibold small opac-chat-book-title">' +
                '<span class="text-primary me-1">' +
                (idx + 1) +
                '.</span>' +
                title +
                '</div>' +
                (metaParts.length > 0
                    ? '<div class="text-body-secondary opac-chat-book-meta">' +
                      metaParts.join(' &middot; ') +
                      '</div>'
                    : '');

            card.appendChild(link);

            // Quick-reserve button for every book card (when holdable is not explicitly false)
            if (book.holdable !== false && actionEl) {
                const holdBtn = document.createElement('button');
                holdBtn.type = 'button';
                holdBtn.className = 'btn btn-outline-primary btn-sm py-0 px-2 text-nowrap flex-shrink-0';
                holdBtn.style.fontSize = '0.75rem';
                holdBtn.innerHTML = '<i class="bi bi-calendar-check me-1"></i>จอง';
                holdBtn.addEventListener('click', function () {
                    renderHoldActionCard(
                        actionEl,
                        {
                            type: 'confirm_hold',
                            books: [
                                {
                                    biblio_id: Number(id),
                                    id: Number(id),
                                    title: book.title || '',
                                    call_number: book.call_number || '',
                                    ils_biblio_id: book.ils_biblio_id || null,
                                    holdable: true,
                                },
                            ],
                        },
                        messagesEl
                    );
                });
                card.appendChild(holdBtn);
            }

            stack.appendChild(card);
        });

        booksEl.appendChild(stack);
    }

    async function loadKohaLibrariesCached() {
        if (Array.isArray(cachedLibraries) && cachedLibraries.length > 0) {
            return cachedLibraries;
        }
        const res = await api.get('/api/v1/ils/libraries', null, { silent: true });
        const items = res && res.data && Array.isArray(res.data.items) ? res.data.items : [];
        if (items.length > 0) {
            cachedLibraries = items;
        }
        return items;
    }

    async function renderHoldActionCard(actionEl, payload, messagesEl) {
        if (!actionEl || !payload) {
            return;
        }
        actionEl.innerHTML = '';
        actionEl.classList.remove('d-none');

        if (payload.type === 'view_holds') {
            const box = document.createElement('div');
            box.className = 'border rounded p-3 bg-body-tertiary';
            if (payload.authenticated) {
                box.innerHTML =
                    '<a href="' +
                    api.escapeHtml(api.url(payload.holds_url || '/member/holds')) +
                    '" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold">' +
                    '<i class="bi bi-calendar-check me-1"></i>เปิดหน้ารายการจองของฉัน (Koha)</a>';
            } else {
                const loginUrl = api.url('/login?next=' + encodeURIComponent('/member/holds'));
                box.innerHTML =
                    '<a href="' +
                    api.escapeHtml(loginUrl) +
                    '" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-semibold">' +
                    '<i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบเพื่อดูรายการจอง</a>';
            }
            actionEl.appendChild(box);
            if (messagesEl) scrollToBottom(messagesEl);
            return;
        }

        const books = Array.isArray(payload.books) ? payload.books : [];
        if (books.length === 0) {
            actionEl.classList.add('d-none');
            return;
        }

        const box = document.createElement('div');
        box.className = 'border border-primary-subtle rounded p-3 bg-body-tertiary';
        box.innerHTML =
            '<div class="small text-body-secondary d-flex align-items-center gap-2">' +
            '<div class="spinner-border spinner-border-sm text-primary" role="status"></div>' +
            '<span>กำลังตรวจสอบสิทธิ์สมาชิกและสาขาห้องสมุด Koha...</span></div>';
        actionEl.appendChild(box);
        if (messagesEl) scrollToBottom(messagesEl);

        // 1. Check auth & Koha patron linkage
        let linkData = null;
        try {
            const statusRes = await api.get('/api/v1/member/koha-link', null, { silent: true });
            linkData = (statusRes && statusRes.data) || {};
        } catch (err) {
            if (err && err.status === 401) {
                const loginUrl = api.url('/login?next=' + encodeURIComponent(window.location.pathname + window.location.search));
                box.innerHTML =
                    '<div class="small fw-semibold mb-2"><i class="bi bi-lock text-primary me-1"></i>กรุณาเข้าสู่ระบบสมาชิกก่อนจองหนังสือ</div>' +
                    '<a href="' +
                    api.escapeHtml(loginUrl) +
                    '" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold">' +
                    '<i class="bi bi-box-arrow-in-right me-1"></i>เข้าสู่ระบบด้วยบัญชีมหาวิทยาลัย</a>';
                if (messagesEl) scrollToBottom(messagesEl);
                return;
            }
            box.innerHTML =
                '<div class="small text-danger"><i class="bi bi-exclamation-triangle me-1"></i>' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถตรวจสอบบัญชี Koha ได้ในขณะนี้') +
                '</div>';
            return;
        }

        // 2. If logged in via LDAP but not linked to Koha yet, render inline cardnumber link form
        if (!linkData || !linkData.patron || !linkData.patron.patron_id) {
            box.innerHTML =
                '<div class="small fw-bold mb-1"><i class="bi bi-link-45deg text-primary me-1"></i>ผูกบัญชีสมาชิก Koha ก่อนจอง</div>' +
                '<div class="small text-body-secondary mb-2">กรอกรหัสสมาชิกห้องสมุด (Cardnumber / UserID) เพื่อเชื่อมโยงกับบัญชีของคุณ</div>' +
                '<div class="input-group input-group-sm mb-2">' +
                '<input type="text" class="form-control opac-chat-link-card" maxlength="100" placeholder="เช่น 2000003724">' +
                '<button type="button" class="btn btn-primary fw-semibold opac-chat-link-btn">ผูกบัญชี Koha</button>' +
                '</div>' +
                '<div class="small text-danger d-none opac-chat-link-err"></div>';

            const cardInput = box.querySelector('.opac-chat-link-card');
            const linkBtn = box.querySelector('.opac-chat-link-btn');
            const errEl = box.querySelector('.opac-chat-link-err');

            if (linkBtn && cardInput) {
                linkBtn.addEventListener('click', async function () {
                    const card = cardInput.value.trim();
                    if (!card) {
                        if (errEl) {
                            errEl.textContent = 'กรุณาระบุรหัสสมาชิกห้องสมุด (Cardnumber)';
                            errEl.classList.remove('d-none');
                        }
                        return;
                    }
                    if (errEl) errEl.classList.add('d-none');
                    linkBtn.disabled = true;
                    try {
                        await api.post('/api/v1/member/koha-link', { cardnumber: card }, { silent: true });
                        api.toast('ผูกบัญชี Koha เรียบร้อยแล้ว', 'success');
                        renderHoldActionCard(actionEl, payload, messagesEl);
                    } catch (e) {
                        if (errEl) {
                            errEl.textContent = (e && e.message) || 'ไม่พบรหัสสมาชิกนี้ในระบบ Koha';
                            errEl.classList.remove('d-none');
                        }
                    } finally {
                        linkBtn.disabled = false;
                    }
                });
            }
            if (messagesEl) scrollToBottom(messagesEl);
            return;
        }

        // 3. Load pickup libraries from Koha
        let libraries = [];
        try {
            libraries = await loadKohaLibrariesCached();
        } catch (_) {
            libraries = [];
        }

        const patron = linkData.patron;
        const defaultLib = String(patron.library_id || (libraries[0] ? libraries[0].library_id : '') || '');

        let bookSelectorHtml = '';
        if (books.length === 1) {
            const b = books[0];
            bookSelectorHtml =
                '<div class="small fw-semibold mb-2 text-body">' +
                '<i class="bi bi-book text-primary me-1"></i>' +
                api.escapeHtml(b.title || '') +
                (b.call_number ? ' <code class="ms-1">' + api.escapeHtml(b.call_number) + '</code>' : '') +
                '</div>' +
                '<input type="hidden" class="opac-chat-hold-biblio" value="' +
                api.escapeHtml(String(b.biblio_id || b.id)) +
                '">';
        } else {
            let opts = books
                .map(function (b, i) {
                    const bid = b.biblio_id || b.id;
                    return (
                        '<option value="' +
                        api.escapeHtml(String(bid)) +
                        '">' +
                        (i + 1) +
                        '. ' +
                        api.escapeHtml(b.title || '') +
                        (b.call_number ? ' (' + api.escapeHtml(b.call_number) + ')' : '') +
                        '</option>'
                    );
                })
                .join('');
            bookSelectorHtml =
                '<div class="mb-2">' +
                '<label class="form-label small fw-semibold mb-1">เลือกหนังสือที่ต้องการจอง</label>' +
                '<select class="form-select form-select-sm opac-chat-hold-biblio">' +
                opts +
                '</select></div>';
        }

        let libOptionsHtml = '';
        if (libraries.length > 0) {
            libOptionsHtml = libraries
                .map(function (lib) {
                    const lid = String(lib.library_id || '');
                    const sel = lid === defaultLib ? ' selected' : '';
                    return (
                        '<option value="' +
                        api.escapeHtml(lid) +
                        '"' +
                        sel +
                        '>' +
                        api.escapeHtml((lib.name || lid) + ' (' + lid + ')') +
                        '</option>'
                    );
                })
                .join('');
        } else if (defaultLib) {
            libOptionsHtml =
                '<option value="' + api.escapeHtml(defaultLib) + '" selected>' + api.escapeHtml(defaultLib) + '</option>';
        } else {
            libOptionsHtml = '<option value="">ไม่พบรายชื่อสาขาห้องสมุด</option>';
        }

        box.innerHTML =
            '<div class="d-flex align-items-center justify-content-between gap-2 mb-2">' +
            '<span class="small fw-bold text-primary"><i class="bi bi-calendar-check me-1"></i>ยืนยันการจองหนังสือ (Koha)</span>' +
            '<span class="badge text-bg-light border text-body" style="font-size:0.72rem;">Card #' +
            api.escapeHtml(patron.cardnumber || String(patron.patron_id)) +
            '</span></div>' +
            bookSelectorHtml +
            '<div class="mb-2">' +
            '<label class="form-label small fw-semibold mb-1">จุดรับหนังสือ (Pickup Library)</label>' +
            '<select class="form-select form-select-sm opac-chat-hold-lib">' +
            libOptionsHtml +
            '</select></div>' +
            '<div class="mb-2">' +
            '<input type="text" class="form-control form-control-sm opac-chat-hold-notes" maxlength="200" placeholder="หมายเหตุถึงเจ้าหน้าที่ (ไม่บังคับ)">' +
            '</div>' +
            '<div class="small text-danger d-none mb-2 opac-chat-hold-err"></div>' +
            '<div class="d-flex gap-2">' +
            '<button type="button" class="btn btn-primary btn-sm fw-semibold opac-chat-hold-confirm">' +
            '<i class="bi bi-send-check me-1"></i>ยืนยันการจองเข้า Koha</button>' +
            '</div>';

        const confirmBtn = box.querySelector('.opac-chat-hold-confirm');
        const biblioEl = box.querySelector('.opac-chat-hold-biblio');
        const libEl = box.querySelector('.opac-chat-hold-lib');
        const notesEl = box.querySelector('.opac-chat-hold-notes');
        const holdErrEl = box.querySelector('.opac-chat-hold-err');

        if (confirmBtn && biblioEl && libEl) {
            confirmBtn.addEventListener('click', async function () {
                const biblioId = String(biblioEl.value || '').trim();
                const pickupLib = String(libEl.value || '').trim();
                const notes = notesEl ? notesEl.value.trim() : '';

                if (holdErrEl) {
                    holdErrEl.classList.add('d-none');
                    holdErrEl.textContent = '';
                }
                if (!biblioId || !pickupLib) {
                    if (holdErrEl) {
                        holdErrEl.textContent = 'กรุณาเลือกหนังสือและจุดรับหนังสือให้ครบถ้วน';
                        holdErrEl.classList.remove('d-none');
                    }
                    return;
                }

                confirmBtn.disabled = true;
                confirmBtn.innerHTML =
                    '<span class="spinner-border spinner-border-sm me-1" role="status"></span>กำลังส่งคำสั่งจอง...';

                try {
                    const holdRes = await api.post(
                        '/api/v1/books/' + encodeURIComponent(biblioId) + '/hold',
                        { pickup_library_id: pickupLib, notes: notes },
                        { silent: true }
                    );
                    const hd = (holdRes && holdRes.data) || {};
                    const holdId = hd.hold && hd.hold.hold_id ? String(hd.hold.hold_id) : '';
                    const bookTitle = (hd.book && hd.book.title) || '';
                    box.className = 'alert alert-success small mb-0';
                    box.innerHTML =
                        '<div class="fw-bold mb-1"><i class="bi bi-check-circle-fill me-1"></i>ส่งคำสั่งจองเข้า Koha เรียบร้อยแล้ว!' +
                        (holdId ? ' (Hold #' + api.escapeHtml(holdId) + ')' : '') +
                        '</div>' +
                        (bookTitle ? '<div class="mb-2">' + api.escapeHtml(bookTitle) + '</div>' : '') +
                        '<a href="' +
                        api.escapeHtml(api.url('/member/holds')) +
                        '" class="btn btn-success btn-sm rounded-pill px-3 fw-semibold">' +
                        '<i class="bi bi-calendar-check me-1"></i>ดูรายการจองของฉัน</a>';
                    api.toast('จองหนังสือใน Koha เรียบร้อยแล้ว', 'success');
                } catch (err) {
                    if (holdErrEl) {
                        holdErrEl.textContent = (err && err.message) || 'ไม่สามารถส่งคำสั่งจองไปยัง Koha ได้';
                        holdErrEl.classList.remove('d-none');
                    }
                    confirmBtn.disabled = false;
                    confirmBtn.innerHTML = '<i class="bi bi-send-check me-1"></i>ยืนยันการจองเข้า Koha';
                }
                if (messagesEl) scrollToBottom(messagesEl);
            });
        }

        if (messagesEl) scrollToBottom(messagesEl);
    }

    function renderRatingFooter(footerEl, searchLogId) {
        footerEl.innerHTML = '';
        footerEl.classList.remove('d-none');

        const row = document.createElement('div');
        row.className = 'd-flex align-items-center justify-content-between gap-2 flex-wrap';

        const label = document.createElement('span');
        label.className = 'small text-body-secondary';
        label.textContent = 'คำตอบนี้เป็นประโยชน์หรือไม่?';

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-outline-secondary py-0 px-2';
        btn.innerHTML = '<i class="bi bi-star me-1"></i>ให้คะแนนคำตอบ';
        btn.addEventListener('click', function () {
            if (typeof window.opacOpenRatingModal === 'function') {
                window.opacOpenRatingModal({
                    feedback_target: 'rag_answer',
                    search_log_id: searchLogId || null,
                    title: 'ให้คะแนนคำตอบผู้ช่วย AI',
                });
            }
        });

        row.appendChild(label);
        row.appendChild(btn);
        footerEl.appendChild(row);
    }

    function scrollToBottom(container) {
        container.scrollTop = container.scrollHeight;
    }

    async function streamChat(message, aiNode, messagesEl) {
        activeController = new AbortController();

        let csrf = api.getCsrfToken();
        if (!csrf) {
            csrf = await api.refreshCsrfToken();
        }

        const ilsBox = document.getElementById('opacIlsAvailabilityBox');
        const currentBookId = ilsBox ? parseInt(ilsBox.getAttribute('data-biblio-id') || '0', 10) : 0;
        const recentBookIds = lastGroundedBooks
            .map(function (b) {
                return Number(b.biblio_id || b.id || 0);
            })
            .filter(function (id) {
                return id > 0;
            });

        const response = await fetch(api.url('/api/v1/ai/chat'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'text/event-stream',
                'X-CSRF-Token': csrf || '',
            },
            body: JSON.stringify({
                message: message,
                history: chatHistory.slice(-6),
                recent_book_ids: recentBookIds,
                current_book_id: currentBookId > 0 ? currentBookId : null,
            }),
            signal: activeController.signal,
        });

        if (!response.ok) {
            const errJson = await response.json().catch(() => null);
            const msg =
                (errJson && errJson.error && errJson.error.message) ||
                'คำขอแชท AI ไม่สำเร็จ (HTTP ' + response.status + ')';
            throw new Error(msg);
        }

        const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
        if (contentType.includes('application/json')) {
            // Non-streaming JSON fallback response
            const json = await response.json();
            if (!json.success) {
                throw new Error((json.error && json.error.message) || 'เกิดข้อผิดพลาดจาก AI');
            }
            const data = json.data || {};
            const books = Array.isArray(data.books) ? data.books : [];
            const validIds = new Set(books.map((b) => Number(b.biblio_id || b.id)));
            const answer = String(data.answer || data.response || '');
            aiNode.textEl.innerHTML = formatAnswerHtml(answer, validIds);
            renderGroundedBooks(aiNode.booksEl, books, aiNode.actionEl, messagesEl);
            renderRatingFooter(aiNode.footerEl, data.search_log_id || null);
            chatHistory.push({ role: 'user', content: message });
            chatHistory.push({ role: 'assistant', content: answer });
            scrollToBottom(messagesEl);
            return;
        }

        if (!response.body || typeof response.body.getReader !== 'function') {
            throw new Error('เบราว์เซอร์ไม่รองรับการสตรีมข้อมูล (ReadableStream)');
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let buffer = '';
        let accumulatedText = '';
        let groundedBooks = [];
        let validBookIds = new Set();
        let searchLogId = null;

        function handleSseEvent(eventName, rawData) {
            if (!rawData) {
                return;
            }
            let payload = null;
            try {
                payload = JSON.parse(rawData);
            } catch (_) {
                payload = { token: rawData };
            }

            if (eventName === 'books') {
                const books = Array.isArray(payload) ? payload : payload.books || [];
                groundedBooks = books;
                validBookIds = new Set(
                    books.map(function (b) {
                        return Number(b.biblio_id || b.id);
                    })
                );
                renderGroundedBooks(aiNode.booksEl, groundedBooks, aiNode.actionEl, messagesEl);
                scrollToBottom(messagesEl);
                return;
            }

            if (eventName === 'hold_action') {
                renderHoldActionCard(aiNode.actionEl, payload, messagesEl);
                scrollToBottom(messagesEl);
                return;
            }

            if (eventName === 'token' || eventName === 'message') {
                const delta =
                    typeof payload === 'string'
                        ? payload
                        : payload.token || payload.delta || payload.content || '';
                if (delta) {
                    accumulatedText += delta;
                    aiNode.textEl.innerHTML =
                        formatAnswerHtml(accumulatedText, validBookIds) +
                        '<span class="opac-typing-cursor" aria-hidden="true"></span>';
                    scrollToBottom(messagesEl);
                }
                return;
            }

            if (eventName === 'done') {
                if (payload && typeof payload.response_text === 'string' && payload.response_text.trim() !== '') {
                    accumulatedText = payload.response_text;
                } else if (payload && typeof payload.answer === 'string' && payload.answer.trim() !== '') {
                    accumulatedText = payload.answer;
                }
                if (payload && Array.isArray(payload.books) && groundedBooks.length === 0) {
                    groundedBooks = payload.books;
                    validBookIds = new Set(groundedBooks.map((b) => Number(b.biblio_id || b.id)));
                    renderGroundedBooks(aiNode.booksEl, groundedBooks, aiNode.actionEl, messagesEl);
                }
                if (payload && payload.search_log_id) {
                    searchLogId = payload.search_log_id;
                }
                aiNode.textEl.innerHTML = formatAnswerHtml(
                    accumulatedText || 'ไม่พบข้อมูลหนังสือที่ตรงกับคำถามในฐานข้อมูลห้องสมุด',
                    validBookIds
                );
                renderRatingFooter(aiNode.footerEl, searchLogId);
                scrollToBottom(messagesEl);
                return;
            }

            if (eventName === 'error') {
                const errMsg = (payload && (payload.message || payload.error)) || 'เกิดข้อผิดพลาดระหว่างสร้างคำตอบ AI';
                renderErrorInBubble(aiNode.textEl, errMsg);
                scrollToBottom(messagesEl);
            }
        }

        function processBuffer(flushAll) {
            const chunks = buffer.split(/\r?\n\r?\n/);
            buffer = flushAll ? '' : chunks.pop() || '';

            chunks.forEach(function (block) {
                const lines = block.split(/\r?\n/);
                let eventName = 'message';
                const dataLines = [];

                lines.forEach(function (line) {
                    if (line.startsWith('event:')) {
                        eventName = line.slice(6).trim();
                    } else if (line.startsWith('data:')) {
                        dataLines.push(line.slice(5).trimStart());
                    }
                });

                if (dataLines.length > 0) {
                    handleSseEvent(eventName, dataLines.join('\n'));
                }
            });
        }

        while (true) {
            const result = await reader.read();
            if (result.done) {
                buffer += decoder.decode();
                processBuffer(true);
                break;
            }
            buffer += decoder.decode(result.value, { stream: true });
            processBuffer(false);
        }

        if (accumulatedText) {
            aiNode.textEl.innerHTML = formatAnswerHtml(accumulatedText, validBookIds);
            renderRatingFooter(aiNode.footerEl, searchLogId);
            chatHistory.push({ role: 'user', content: message });
            chatHistory.push({ role: 'assistant', content: accumulatedText });
            scrollToBottom(messagesEl);
        } else if (groundedBooks.length > 0 && aiNode.footerEl.classList.contains('d-none')) {
            renderRatingFooter(aiNode.footerEl, searchLogId);
            scrollToBottom(messagesEl);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAiChat);
    } else {
        initAiChat();
    }
})(window, document);
