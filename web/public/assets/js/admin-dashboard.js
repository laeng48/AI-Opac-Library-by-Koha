/**
 * AI OPAC Admin Intelligence Dashboard & Operations Client
 * - Chart.js analytics (Light/Dark theme aware)
 * - MARC 21 (.mrc) AJAX Dropzone + Real-Time Job Polling
 * - Manual AI Retraining trigger + Training Runs Comparison
 * - Server-side DataTables for Zero-Result Queries & User RBAC Management
 * - 100% XSS-safe DOM rendering via OpacApi.escapeHtml
 */
(function (window, document) {
    'use strict';

    const api = window.OpacApi;
    if (!api) {
        return;
    }

    let perfChart = null;
    let facultyChart = null;
    let trainingChart = null;
    let marcPollTimer = null;

    function getThemeColors() {
        const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        return {
            text: isDark ? '#cbd5e1' : '#334155',
            grid: isDark ? 'rgba(148, 163, 184, 0.16)' : 'rgba(15, 23, 42, 0.08)',
            primary: isDark ? '#60a5fa' : '#1d4ed8',
            accent: isDark ? '#2dd4bf' : '#0f766e',
            warning: '#f59e0b',
            purple: '#8b5cf6',
        };
    }

    function fmtNumber(val) {
        const n = Number(val);
        return Number.isFinite(n) ? n.toLocaleString() : '0';
    }

    function fmtPercent(val) {
        const n = Number(val);
        if (!Number.isFinite(n)) return '0.0%';
        const pct = n <= 1 && n >= 0 ? n * 100 : n;
        return pct.toFixed(1) + '%';
    }

    function fmtMetric(val) {
        const n = Number(val);
        return Number.isFinite(n) ? n.toFixed(4) : '-';
    }

    // =========================================================================
    // 1. Admin Dashboard Page (Overview, Health Monitor, Charts)
    // =========================================================================
    function initDashboardPage() {
        const refreshBtn = document.getElementById('btnRefreshOverview');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', loadDashboardData);
        }
        loadDashboardData();
    }

    async function loadDashboardData() {
        const [overviewRes, perfRes, facultyRes] = await Promise.allSettled([
            api.get('/api/v1/admin/analytics/overview', null, { silent: true }),
            api.get('/api/v1/admin/analytics/ai-performance', null, { silent: true }),
            api.get('/api/v1/admin/analytics/faculty-trends', null, { silent: true }),
        ]);

        if (overviewRes.status === 'fulfilled') {
            renderOverview(overviewRes.value.data || {});
        }
        if (perfRes.status === 'fulfilled') {
            renderAiPerformanceChart(perfRes.value.data || {});
        }
        if (facultyRes.status === 'fulfilled') {
            renderFacultyTrends(facultyRes.value.data || {});
        }
    }

    function renderOverview(data) {
        const stats = data.overview || data.stats || data;
        const health = data.system_health || data.health || {};
        const aiHealth = health.ai_service || health.python_ai || {};
        const dbHealth = health.database || health.mysql || {};

        const setEl = function (id, txt) {
            const el = document.getElementById(id);
            if (el) el.textContent = txt;
        };

        setEl('kpiTotalBiblios', fmtNumber(stats.total_biblios ?? dbHealth.active_biblios ?? 0));
        setEl('kpiQdrantVectors', 'Qdrant Vectors: ' + fmtNumber(aiHealth.qdrant_vectors ?? health.qdrant_vectors ?? 0));
        setEl('kpiSearches7d', fmtNumber(stats.searches_7d ?? stats.searches_last_7d ?? 0));
        setEl('kpiSearches30d', '30 วันล่าสุด: ' + fmtNumber(stats.searches_30d ?? stats.searches_last_30d ?? 0));

        const avgRating = Number(stats.avg_rating ?? stats.avg_ai_rating ?? 0);
        setEl('kpiAvgRating', avgRating > 0 ? avgRating.toFixed(2) + ' / 5' : '-');
        setEl('kpiZeroRate', 'Zero-Result Rate (30d): ' + fmtPercent(stats.zero_result_rate_30d ?? stats.zero_result_rate ?? 0));

        const avgMs = Number(stats.avg_response_time_ms ?? health.avg_latency_ms ?? 0);
        setEl('kpiAvgLatency', avgMs > 0 ? Math.round(avgMs) + ' ms' : '-');
        setEl('kpiTotalUsers', 'สมาชิกทั้งหมด: ' + fmtNumber(stats.total_users ?? 0));

        renderHealthBadge('healthMysqlBadge', dbHealth);
        renderHealthBadge('healthAiBadge', aiHealth);
        renderHealthBadge('healthLdapBadge', health.ldap || { ok: false, status: 'Not Configured' });
        renderHealthBadge('healthIlsBadge', health.ils || { ok: true, status: 'Configured' });
    }

    function renderHealthBadge(elementId, info) {
        const el = document.getElementById(elementId);
        if (!el) return;
        const isOk = typeof info === 'boolean'
            ? info
            : Boolean(info && (info.ok === true || info.status === 'ok' || info.status === 'healthy' || info.status === 'connected' || info.configured === true));
        const label = typeof info === 'string'
            ? info
            : (info && (info.status || info.adapter || (isOk ? 'Healthy' : 'Unavailable'))) || 'Unknown';

        el.innerHTML = isOk
            ? '<span class="badge text-bg-success me-1">OK</span>' + api.escapeHtml(label)
            : '<span class="badge text-bg-warning text-dark me-1">WARN</span>' + api.escapeHtml(label);
    }

    function renderAiPerformanceChart(data) {
        const canvas = document.getElementById('chartAiPerformance');
        if (!canvas || !window.Chart) return;

        const ctrSeries = Array.isArray(data.ctr_series) ? data.ctr_series : [];
        const ratingSeries = Array.isArray(data.rating_series) ? data.rating_series : [];

        const periodMap = new Map();
        ctrSeries.forEach((r) => {
            const p = String(r.period || '');
            if (!p) return;
            periodMap.set(p, { ctr: Number(r.ctr_at_5 ?? 0), rating: null });
        });
        ratingSeries.forEach((r) => {
            const p = String(r.period || '');
            if (!p) return;
            const cur = periodMap.get(p) || { ctr: 0, rating: null };
            cur.rating = Number(r.avg_rating ?? 0);
            periodMap.set(p, cur);
        });

        const labels = Array.from(periodMap.keys()).sort();
        const ctrData = labels.map((p) => {
            const v = Number((periodMap.get(p) || {}).ctr || 0);
            return v <= 1 ? Number((v * 100).toFixed(2)) : Number(v.toFixed(2));
        });
        const ratingData = labels.map((p) => {
            const v = (periodMap.get(p) || {}).rating;
            return v === null || v === undefined ? 0 : Number(v.toFixed(2));
        });

        const colors = getThemeColors();
        if (perfChart) perfChart.destroy();

        perfChart = new window.Chart(canvas, {
            type: 'line',
            data: {
                labels: labels.length > 0 ? labels : ['No Data'],
                datasets: [
                    {
                        label: 'CTR@5 (%)',
                        data: ctrData.length > 0 ? ctrData : [0],
                        borderColor: colors.primary,
                        backgroundColor: colors.primary,
                        tension: 0.3,
                        yAxisID: 'y',
                    },
                    {
                        label: 'Avg AI Rating (1-5)',
                        data: ratingData.length > 0 ? ratingData : [0],
                        borderColor: colors.warning,
                        backgroundColor: colors.warning,
                        tension: 0.3,
                        yAxisID: 'y1',
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: colors.text } } },
                scales: {
                    x: { ticks: { color: colors.text }, grid: { color: colors.grid } },
                    y: {
                        type: 'linear',
                        position: 'left',
                        min: 0,
                        max: 100,
                        ticks: { color: colors.text },
                        grid: { color: colors.grid },
                    },
                    y1: {
                        type: 'linear',
                        position: 'right',
                        min: 0,
                        max: 5,
                        ticks: { color: colors.text },
                        grid: { drawOnChartArea: false },
                    },
                },
            },
        });
    }

    function renderFacultyTrends(data) {
        const conversion = data.conversion || data.ai_conversion || {};
        const recRateEl = document.getElementById('kpiRecConversion');
        const borrowRateEl = document.getElementById('kpiBorrowConversion');
        if (recRateEl) {
            recRateEl.textContent = fmtPercent(conversion.search_to_click_rate ?? conversion.rec_click_rate ?? 0);
        }
        if (borrowRateEl) {
            borrowRateEl.textContent = fmtPercent(conversion.rec_to_borrow_rate ?? conversion.borrow_click_rate ?? 0);
        }

        const canvas = document.getElementById('chartFacultyTrends');
        if (!canvas || !window.Chart) return;

        const faculties = Array.isArray(data.by_faculty)
            ? data.by_faculty
            : Array.isArray(data.faculties)
              ? data.faculties
              : Array.isArray(data.items)
                ? data.items
                : [];
        const labels = faculties.slice(0, 8).map((f) => String(f.faculty || 'ไม่ระบุคณะ'));
        const counts = faculties.slice(0, 8).map((f) => Number(f.search_count ?? f.count ?? 0));

        const colors = getThemeColors();
        if (facultyChart) facultyChart.destroy();

        facultyChart = new window.Chart(canvas, {
            type: 'bar',
            data: {
                labels: labels.length > 0 ? labels : ['No Data'],
                datasets: [
                    {
                        label: 'จำนวนการสืบค้น',
                        data: counts.length > 0 ? counts : [0],
                        backgroundColor: colors.accent,
                        borderRadius: 6,
                    },
                ],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { ticks: { color: colors.text }, grid: { color: colors.grid } },
                    y: { ticks: { color: colors.text }, grid: { display: false } },
                },
            },
        });
    }

    // =========================================================================
    // 2. MARC 21 Import Dropzone & Real-Time Polling
    // =========================================================================
    function initMarcImportPage() {
        const dropzone = document.getElementById('marcDropzone');
        const fileInput = document.getElementById('marcFileInput');
        const refreshBtn = document.getElementById('btnRefreshMarcJobs');

        if (dropzone && fileInput) {
            dropzone.addEventListener('click', () => fileInput.click());
            dropzone.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInput.click();
                }
            });

            ['dragenter', 'dragover'].forEach((evt) => {
                dropzone.addEventListener(evt, (e) => {
                    e.preventDefault();
                    dropzone.classList.add('dragover');
                });
            });
            ['dragleave', 'drop'].forEach((evt) => {
                dropzone.addEventListener(evt, (e) => {
                    e.preventDefault();
                    dropzone.classList.remove('dragover');
                });
            });
            dropzone.addEventListener('drop', (e) => {
                const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
                if (file) uploadMarcFile(file);
            });
            fileInput.addEventListener('change', () => {
                const file = fileInput.files && fileInput.files[0];
                if (file) uploadMarcFile(file);
                fileInput.value = '';
            });
        }

        if (refreshBtn) {
            refreshBtn.addEventListener('click', loadMarcJobs);
        }

        loadMarcJobs();
    }

    async function uploadMarcFile(file) {
        const name = String(file.name || '').toLowerCase();
        if (!name.endsWith('.mrc')) {
            api.toast('รองรับเฉพาะไฟล์นามสกุล .mrc เท่านั้น', 'error');
            return;
        }
        if (file.size > 100 * 1024 * 1024) {
            api.toast('ขนาดไฟล์เกินขีดจำกัด 100 MB', 'error');
            return;
        }

        let csrf = api.getCsrfToken();
        if (!csrf) csrf = await api.refreshCsrfToken();

        const wrap = document.getElementById('marcUploadProgressWrap');
        const label = document.getElementById('marcUploadFileLabel');
        const pctEl = document.getElementById('marcUploadPct');
        const bar = document.getElementById('marcUploadBar');

        if (wrap) wrap.classList.remove('d-none');
        if (label) label.textContent = 'กำลังอัปโหลด: ' + file.name;
        if (pctEl) pctEl.textContent = '0%';
        if (bar) bar.style.width = '0%';

        const formData = new FormData();
        formData.append('file', file);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', api.url('/api/v1/admin/marc/upload'), true);
        xhr.withCredentials = true;
        if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.setRequestHeader('Accept', 'application/json');

        xhr.upload.onprogress = function (e) {
            if (e.lengthComputable && bar && pctEl) {
                const pct = Math.round((e.loaded / e.total) * 100);
                bar.style.width = pct + '%';
                bar.setAttribute('aria-valuenow', String(pct));
                pctEl.textContent = pct + '%';
            }
        };

        xhr.onload = function () {
            let envelope = null;
            try {
                envelope = JSON.parse(xhr.responseText || '{}');
            } catch (_) {}

            if (xhr.status >= 200 && xhr.status < 300 && envelope && envelope.success) {
                api.toast('อัปโหลดไฟล์สำเร็จ กำลังนำเข้าในพื้นหลัง', 'success');
                loadMarcJobs();
            } else {
                const msg = (envelope && envelope.error && envelope.error.message) || 'อัปโหลดไฟล์ไม่สำเร็จ';
                api.toast(msg, 'error');
            }
            setTimeout(() => {
                if (wrap) wrap.classList.add('d-none');
            }, 1200);
        };

        xhr.onerror = function () {
            api.toast('เกิดข้อผิดพลาดเครือข่ายระหว่างอัปโหลดไฟล์', 'error');
            if (wrap) wrap.classList.add('d-none');
        };

        xhr.send(formData);
    }

    async function loadMarcJobs() {
        const tbody = document.getElementById('marcJobsTableBody');
        const pollStatus = document.getElementById('marcPollingStatus');
        if (!tbody) return;

        if (marcPollTimer) {
            clearTimeout(marcPollTimer);
            marcPollTimer = null;
        }

        try {
            const res = await api.get('/api/v1/admin/marc/jobs', { limit: 30 }, { silent: true });
            const d = res.data || {};
            const jobs = Array.isArray(d.jobs) ? d.jobs : Array.isArray(d.items) ? d.items : [];

            if (jobs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center text-body-secondary py-4">ยังไม่มีประวัติการนำเข้าไฟล์ MARC</td></tr>';
                if (pollStatus) pollStatus.textContent = 'พร้อมรับไฟล์ .mrc ใหม่';
                return;
            }

            let hasActive = false;
            tbody.innerHTML = jobs
                .map(function (job) {
                    const st = String(job.status || 'pending');
                    if (st === 'pending' || st === 'processing') hasActive = true;
                    const badgeCls =
                        st === 'completed'
                            ? 'text-bg-success'
                            : st === 'failed'
                              ? 'text-bg-danger'
                              : st === 'processing'
                                ? 'text-bg-primary'
                                : 'text-bg-warning text-dark';

                    return (
                        '<tr>' +
                        '<td>#' + api.escapeHtml(job.id) + '</td>' +
                        '<td class="fw-medium">' + api.escapeHtml(job.filename || '') + '</td>' +
                        '<td><span class="badge ' + badgeCls + '">' + api.escapeHtml(st) + '</span></td>' +
                        '<td class="text-end">' + fmtNumber(job.total_records || 0) + '</td>' +
                        '<td class="text-end text-success">' + fmtNumber(job.inserted_count || 0) + '</td>' +
                        '<td class="text-end text-primary">' + fmtNumber(job.updated_count || 0) + '</td>' +
                        '<td class="text-end text-danger">' + fmtNumber(job.failed_count || 0) + '</td>' +
                        '<td>' + api.escapeHtml(job.uploaded_by_username || '-') + '</td>' +
                        '<td class="text-nowrap">' + api.escapeHtml(job.created_at || '-') + '</td>' +
                        '</tr>'
                    );
                })
                .join('');

            if (hasActive) {
                if (pollStatus) pollStatus.textContent = 'กำลังประมวลผลงานนำเข้า — อัปเดตอัตโนมัติทุก 3 วินาที...';
                marcPollTimer = setTimeout(loadMarcJobs, 3000);
            } else {
                if (pollStatus) pollStatus.textContent = 'งานนำเข้าทั้งหมดเสร็จสิ้นแล้ว';
            }
        } catch (err) {
            tbody.innerHTML =
                '<tr><td colspan="9" class="text-center text-danger py-3">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดรายการงานได้') +
                '</td></tr>';
        }
    }

    // =========================================================================
    // 3. AI Training & Re-ranker Page
    // =========================================================================
    function initAiTrainingPage() {
        const retrainBtn = document.getElementById('btnTriggerRetrain');
        const refreshBtn = document.getElementById('btnRefreshTrainingRuns');

        if (refreshBtn) refreshBtn.addEventListener('click', loadTrainingRuns);

        if (retrainBtn) {
            retrainBtn.addEventListener('click', async function () {
                let confirmed = true;
                if (window.Swal && typeof window.Swal.fire === 'function') {
                    const res = await window.Swal.fire({
                        icon: 'question',
                        title: 'ยืนยันการสั่ง Retrain โมเดล AI?',
                        text: 'ระบบจะดึงข้อมูลพฤติกรรมที่ผ่าน PDPA Anonymization มาเทรน LightGBM Re-ranker เวอร์ชันใหม่',
                        showCancelButton: true,
                        confirmButtonText: 'เริ่มเทรนทันที',
                        cancelButtonText: 'ยกเลิก',
                    });
                    confirmed = Boolean(res.isConfirmed);
                }
                if (!confirmed) return;

                retrainBtn.disabled = true;
                try {
                    await api.post('/api/v1/admin/ai/retrain', {});
                    api.toast('สั่งเทรนโมเดล AI เรียบร้อยแล้ว!', 'success');
                    loadTrainingRuns();
                } catch (_) {
                } finally {
                    retrainBtn.disabled = false;
                }
            });
        }

        loadTrainingRuns();
    }

    async function loadTrainingRuns() {
        const tbody = document.getElementById('trainingRunsTableBody');
        if (!tbody) return;

        try {
            const res = await api.get('/api/v1/admin/analytics/ai-performance', null, { silent: true });
            const d = res.data || {};
            const runs = Array.isArray(d.training_runs) ? d.training_runs : Array.isArray(d.runs) ? d.runs : [];

            if (runs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center text-body-secondary py-4">ยังไม่มีประวัติการเทรนโมเดล AI</td></tr>';
                renderTrainingChart([]);
                return;
            }

            tbody.innerHTML = runs
                .map(function (run) {
                    let metrics = run.metrics || run.metrics_json || {};
                    if (typeof metrics === 'string') {
                        try {
                            metrics = JSON.parse(metrics);
                        } catch (_) {
                            metrics = {};
                        }
                    }
                    const st = String(run.status || 'completed');
                    const badgeCls = st === 'completed' ? 'text-bg-success' : st === 'failed' ? 'text-bg-danger' : 'text-bg-primary';

                    return (
                        '<tr>' +
                        '<td class="fw-semibold"><code>' + api.escapeHtml(run.model_version || '-') + '</code></td>' +
                        '<td>' + api.escapeHtml(run.trigger_type || 'manual') + '</td>' +
                        '<td><span class="badge ' + badgeCls + '">' + api.escapeHtml(st) + '</span></td>' +
                        '<td class="text-end">' + fmtNumber(run.training_samples_count || 0) + '</td>' +
                        '<td class="text-end fw-semibold">' + fmtMetric(metrics.ndcg_at_5 ?? metrics.ndcg5) + '</td>' +
                        '<td class="text-end">' + fmtMetric(metrics.mrr) + '</td>' +
                        '<td class="text-end">' + fmtMetric(metrics.ctr_at_5 ?? metrics.ctr5) + '</td>' +
                        '<td class="text-nowrap">' + api.escapeHtml(run.started_at || '-') + '</td>' +
                        '<td class="text-nowrap">' + api.escapeHtml(run.finished_at || '-') + '</td>' +
                        '</tr>'
                    );
                })
                .join('');

            renderTrainingChart(runs);
        } catch (err) {
            tbody.innerHTML =
                '<tr><td colspan="9" class="text-center text-danger py-3">' +
                api.escapeHtml((err && err.message) || 'ไม่สามารถโหลดข้อมูลได้') +
                '</td></tr>';
        }
    }

    function renderTrainingChart(runs) {
        const canvas = document.getElementById('chartTrainingRuns');
        if (!canvas || !window.Chart) return;

        const ordered = runs.slice(0, 10).reverse();
        const labels = ordered.map((r) => String(r.model_version || 'v?'));
        const parseMetrics = function (r) {
            let m = r.metrics || r.metrics_json || {};
            if (typeof m === 'string') {
                try {
                    m = JSON.parse(m);
                } catch (_) {
                    m = {};
                }
            }
            return m || {};
        };

        const ndcg = ordered.map((r) => Number(parseMetrics(r).ndcg_at_5 ?? parseMetrics(r).ndcg5 ?? 0));
        const mrr = ordered.map((r) => Number(parseMetrics(r).mrr ?? 0));
        const ctr = ordered.map((r) => Number(parseMetrics(r).ctr_at_5 ?? parseMetrics(r).ctr5 ?? 0));

        const colors = getThemeColors();
        if (trainingChart) trainingChart.destroy();

        trainingChart = new window.Chart(canvas, {
            type: 'bar',
            data: {
                labels: labels.length > 0 ? labels : ['No Runs'],
                datasets: [
                    { label: 'NDCG@5', data: ndcg.length > 0 ? ndcg : [0], backgroundColor: colors.primary, borderRadius: 4 },
                    { label: 'MRR', data: mrr.length > 0 ? mrr : [0], backgroundColor: colors.accent, borderRadius: 4 },
                    { label: 'CTR@5', data: ctr.length > 0 ? ctr : [0], backgroundColor: colors.purple, borderRadius: 4 },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: colors.text } } },
                scales: {
                    x: { ticks: { color: colors.text }, grid: { display: false } },
                    y: { min: 0, max: 1, ticks: { color: colors.text }, grid: { color: colors.grid } },
                },
            },
        });
    }

    // =========================================================================
    // 4. Zero-Result Queries DataTable
    // =========================================================================
    function initZeroResultsPage() {
        if (!window.jQuery || !window.jQuery.fn.DataTable) return;
        const $ = window.jQuery;

        $('#adminZeroResultsTable').DataTable({
            processing: true,
            serverSide: true,
            ordering: false,
            pageLength: 15,
            ajax: function (dtParams, callback) {
                const searchVal = dtParams.search && dtParams.search.value ? dtParams.search.value : '';
                api.get(
                    '/api/v1/admin/analytics/zero-results',
                    {
                        draw: dtParams.draw,
                        start: dtParams.start,
                        length: dtParams.length,
                        'search[value]': searchVal,
                    },
                    { silent: true }
                )
                    .then(function (res) {
                        const d = res.data || {};
                        const rows = Array.isArray(d.items) ? d.items : Array.isArray(d.data) ? d.data : [];
                        callback({
                            draw: Number(d.draw || dtParams.draw || 1),
                            recordsTotal: Number(d.recordsTotal ?? rows.length),
                            recordsFiltered: Number(d.recordsFiltered ?? d.recordsTotal ?? rows.length),
                            data: rows,
                        });
                    })
                    .catch(function () {
                        callback({ draw: dtParams.draw || 1, recordsTotal: 0, recordsFiltered: 0, data: [] });
                    });
            },
            columns: [
                {
                    data: 'query_text',
                    render: function (val, _t, row) {
                        return '<span class="fw-semibold">' + api.escapeHtml(val || row.normalized_query || '') + '</span>';
                    },
                },
                {
                    data: 'frequency',
                    className: 'text-end fw-bold text-danger',
                    render: function (val, _t, row) {
                        return fmtNumber(val ?? row.search_count ?? row.count ?? 0);
                    },
                },
                {
                    data: 'last_searched_at',
                    render: function (val) {
                        return '<span class="text-nowrap">' + api.escapeHtml(val || '-') + '</span>';
                    },
                },
                {
                    data: null,
                    className: 'text-end',
                    render: function (row) {
                        const q = String(row.query_text || row.normalized_query || '');
                        const href = api.url('/?q=' + encodeURIComponent(q));
                        return (
                            '<a href="' +
                            api.escapeHtml(href) +
                            '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">ทดสอบค้นหา</a>'
                        );
                    },
                },
            ],
        });
    }

    // =========================================================================
    // 5. User Management (RBAC) DataTable
    // =========================================================================
    function initUsersPage() {
        if (!window.jQuery || !window.jQuery.fn.DataTable) return;
        const $ = window.jQuery;
        const selfMeta = document.querySelector('meta[name="admin-user-id"]');
        const currentAdminId = selfMeta ? Number(selfMeta.getAttribute('content') || 0) : 0;

        const table = $('#adminUsersTable').DataTable({
            processing: true,
            serverSide: true,
            ordering: false,
            pageLength: 15,
            ajax: function (dtParams, callback) {
                const searchVal = dtParams.search && dtParams.search.value ? dtParams.search.value : '';
                api.get(
                    '/api/v1/admin/users',
                    {
                        draw: dtParams.draw,
                        start: dtParams.start,
                        length: dtParams.length,
                        'search[value]': searchVal,
                    },
                    { silent: true }
                )
                    .then(function (res) {
                        const d = res.data || {};
                        const rows = Array.isArray(d.items) ? d.items : Array.isArray(d.data) ? d.data : [];
                        callback({
                            draw: Number(d.draw || dtParams.draw || 1),
                            recordsTotal: Number(d.recordsTotal ?? rows.length),
                            recordsFiltered: Number(d.recordsFiltered ?? d.recordsTotal ?? rows.length),
                            data: rows,
                        });
                    })
                    .catch(function () {
                        callback({ draw: dtParams.draw || 1, recordsTotal: 0, recordsFiltered: 0, data: [] });
                    });
            },
            columns: [
                {
                    data: 'username',
                    render: (val) => '<code>' + api.escapeHtml(val || '') + '</code>',
                },
                {
                    data: 'full_name',
                    render: (val, _t, row) =>
                        '<div class="fw-medium">' +
                        api.escapeHtml(val || '') +
                        '</div>' +
                        (row.email ? '<div class="text-body-secondary" style="font-size:0.75rem;">' + api.escapeHtml(row.email) + '</div>' : ''),
                },
                {
                    data: 'faculty',
                    render: (val) => api.escapeHtml(val || '-'),
                },
                {
                    data: 'user_type',
                    render: (val) => '<span class="badge text-bg-secondary">' + api.escapeHtml(val || 'student') + '</span>',
                },
                {
                    data: 'koha_cardnumber',
                    render: function (val, _t, row) {
                        const uid = Number(row.id || 0);
                        const card = val ? String(val) : '';
                        const uname = api.escapeHtml(row.username || '');
                        if (card) {
                            return (
                                '<div class="d-flex align-items-center gap-1">' +
                                '<span class="badge text-bg-success-subtle text-success-emphasis border border-success-subtle">' +
                                api.escapeHtml(card) +
                                '</span>' +
                                '<button type="button" class="btn btn-link btn-sm p-0 text-secondary opac-user-koha-btn" ' +
                                'data-user-id="' + uid + '" data-username="' + uname + '" data-card="' + api.escapeHtml(card) + '" title="แก้ไข/ยกเลิกบัญชี Koha">' +
                                '<i class="bi bi-pencil-square"></i></button></div>'
                            );
                        }
                        return (
                            '<button type="button" class="btn btn-outline-primary btn-sm py-0 px-2 opac-user-koha-btn" ' +
                            'style="font-size:0.75rem;" data-user-id="' + uid + '" data-username="' + uname + '" data-card="">' +
                            '<i class="bi bi-link-45deg me-1"></i>ผูก Koha</button>'
                        );
                    },
                },
                {
                    data: 'role',
                    render: function (val, _t, row) {
                        const uid = Number(row.id || 0);
                        const disabled = uid === currentAdminId ? ' disabled title="ไม่สามารถเปลี่ยนสิทธิ์ตนเองได้"' : '';
                        return (
                            '<select class="form-select form-select-sm opac-user-role-select" data-user-id="' +
                            uid +
                            '" style="min-width: 105px;"' +
                            disabled +
                            '>' +
                            '<option value="member"' + (val === 'member' ? ' selected' : '') + '>member</option>' +
                            '<option value="admin"' + (val === 'admin' ? ' selected' : '') + '>admin</option>' +
                            '</select>'
                        );
                    },
                },
                {
                    data: 'is_active',
                    render: function (val, _t, row) {
                        const uid = Number(row.id || 0);
                        const checked = Number(val) === 1 ? ' checked' : '';
                        const disabled = uid === currentAdminId ? ' disabled' : '';
                        return (
                            '<div class="form-check form-switch mb-0">' +
                            '<input class="form-check-input opac-user-active-toggle" type="checkbox" data-user-id="' +
                            uid +
                            '"' +
                            checked +
                            disabled +
                            '></div>'
                        );
                    },
                },
                {
                    data: 'last_login_at',
                    render: (val) => '<span class="text-nowrap">' + api.escapeHtml(val || '-') + '</span>',
                },
            ],
        });

        $('#adminUsersTable').on('change', '.opac-user-role-select', async function () {
            const uid = Number($(this).data('user-id') || 0);
            const role = String($(this).val() || 'member');
            if (!uid) return;
            try {
                await api.patch('/api/v1/admin/users', { user_id: uid, role: role });
                api.toast('อัปเดตบทบาทผู้ใช้เรียบร้อยแล้ว', 'success');
            } catch (_) {
                table.ajax.reload(null, false);
            }
        });

        $('#adminUsersTable').on('change', '.opac-user-active-toggle', async function () {
            const uid = Number($(this).data('user-id') || 0);
            const isActive = $(this).is(':checked');
            if (!uid) return;
            try {
                await api.patch('/api/v1/admin/users', { user_id: uid, is_active: isActive });
                api.toast('อัปเดตสถานะผู้ใช้งานเรียบร้อยแล้ว', 'success');
            } catch (_) {
                table.ajax.reload(null, false);
            }
        });

        $('#adminUsersTable').on('click', '.opac-user-koha-btn', async function () {
            const uid = Number($(this).data('user-id') || 0);
            const uname = String($(this).data('username') || '');
            const currentCard = String($(this).data('card') || '');
            if (!uid) return;

            let newCard = null;
            if (window.Swal) {
                const res = await window.Swal.fire({
                    title: 'ผูกบัญชี Koha สำหรับ ' + uname,
                    input: 'text',
                    inputLabel: 'รหัสสมาชิกห้องสมุด (Cardnumber / UserID) — เว้นว่างเพื่อยกเลิกการผูก',
                    inputValue: currentCard,
                    inputPlaceholder: 'เช่น 6512345678',
                    showCancelButton: true,
                    confirmButtonText: 'บันทึก',
                    cancelButtonText: 'ยกเลิก',
                });
                if (!res.isConfirmed) return;
                newCard = String(res.value || '').trim();
            } else {
                const entered = window.prompt('กรอกรหัสสมาชิก Koha (เว้นว่างเพื่อยกเลิกการผูก):', currentCard);
                if (entered === null) return;
                newCard = entered.trim();
            }

            try {
                await api.patch('/api/v1/admin/users', { user_id: uid, koha_cardnumber: newCard });
                api.toast(newCard ? 'ผูกบัญชี Koha เรียบร้อยแล้ว' : 'ยกเลิกการผูกบัญชี Koha เรียบร้อยแล้ว', 'success');
                table.ajax.reload(null, false);
            } catch (_) {
                // Error toast already displayed by OpacApi
            }
        });
    }

    function init() {
        const root = document.getElementById('adminPageRoot');
        if (!root) return;
        const page = root.getAttribute('data-admin-page') || '';
        if (page === 'dashboard') initDashboardPage();
        else if (page === 'marc-import') initMarcImportPage();
        else if (page === 'ai-training') initAiTrainingPage();
        else if (page === 'zero-results') initZeroResultsPage();
        else if (page === 'users') initUsersPage();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window, document);
