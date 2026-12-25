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

    // =========================================================================
    // 6. System & AI Models Control Page (/admin/system)
    // =========================================================================
    let pullPollTimer = null;
    let serviceRestartPollTimer = null;

    function fmtBytes(bytes) {
        const b = Number(bytes);
        if (!Number.isFinite(b) || b <= 0) return '-';
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let val = b;
        let idx = 0;
        while (val >= 1024 && idx < units.length - 1) {
            val /= 1024;
            idx++;
        }
        return val.toFixed(idx >= 2 ? 2 : 0) + ' ' + units[idx];
    }

    function initSystemPage() {
        const btnRefresh = document.getElementById('btnRefreshSystem');
        const btnCheck = document.getElementById('btnCheckSystemUpdates');
        const pullForm = document.getElementById('formPullOllamaModel');
        const btnClosePull = document.getElementById('btnClosePullProgress');

        if (btnClosePull) {
            btnClosePull.addEventListener('click', function () {
                const box = document.getElementById('ollamaPullProgressBox');
                if (box) box.classList.add('d-none');
            });
        }

        if (btnRefresh) {
            btnRefresh.addEventListener('click', function () {
                loadSystemStatus(false);
            });
        }
        if (btnCheck) {
            btnCheck.addEventListener('click', function () {
                loadSystemStatus(true);
            });
        }
        if (pullForm) {
            pullForm.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                const input = document.getElementById('inputOllamaModelName');
                const model = input ? input.value.trim() : '';
                if (!model) return;
                await triggerOllamaPull(model);
            });
        }

        // Delegated clicks for Ollama models & Systemd services tables
        const modelsTbody = document.getElementById('ollamaModelsTableBody');
        if (modelsTbody) {
            modelsTbody.addEventListener('click', async function (ev) {
                const btn = ev.target.closest('button[data-ollama-action]');
                if (!btn) return;
                const action = btn.getAttribute('data-ollama-action');
                const model = btn.getAttribute('data-model') || '';
                if (!model) return;

                if (action === 'pull') {
                    await triggerOllamaPull(model);
                } else if (action === 'switch') {
                    await triggerOllamaSwitch(model);
                } else if (action === 'delete') {
                    await triggerOllamaDelete(model);
                }
            });
        }

        const svcTbody = document.getElementById('systemServicesTableBody');
        if (svcTbody) {
            svcTbody.addEventListener('click', async function (ev) {
                const btn = ev.target.closest('button[data-svc-key]');
                if (!btn) return;
                const svcKey = btn.getAttribute('data-svc-key') || '';
                const svcAction = btn.getAttribute('data-svc-action') || 'restart';
                const svcLabel = btn.getAttribute('data-svc-label') || svcKey;
                if (!svcKey) return;
                await triggerServiceRestart(svcKey, svcAction, svcLabel);
            });
        }

        loadSystemStatus(false);
    }

    async function loadSystemStatus(forceRefresh) {
        try {
            const url = forceRefresh ? '/api/v1/admin/system/status?refresh=true' : '/api/v1/admin/system/status';
            const res = await api.get(url, null, { silent: true });
            const data = res.data || {};
            renderSystemStatus(data);
        } catch (err) {
            api.toast('ไม่สามารถโหลดสถานะระบบได้: ' + (err.message || 'Unknown error'), 'error');
        }
    }

    function renderSystemStatus(data) {
        const setEl = function (id, txt) {
            const el = document.getElementById(id);
            if (el) el.textContent = txt;
        };

        const degradedAlert = document.getElementById('systemDegradedAlert');
        const degradedText = document.getElementById('systemDegradedText');
        if (degradedAlert) {
            if (data.ai_service_online === false) {
                degradedAlert.classList.remove('d-none');
                if (degradedText) {
                    degradedText.textContent = 'ไม่สามารถเชื่อมต่อ Python AI Service ได้ชั่วคราว (' + (data.ai_service_error || 'offline') + ')';
                }
            } else {
                degradedAlert.classList.add('d-none');
            }
        }

        const plat = data.platform || {};
        const ollama = data.ollama || {};

        setEl('sysOllamaVersion', ollama.installed_version ? ('v' + ollama.installed_version) : (ollama.reachable ? 'Online' : 'Offline'));
        setEl('sysActiveModel', ollama.active_model || '-');
        setEl('sysOllamaEndpoint', ollama.base_url || '-');
        setEl('sysEmbeddingModel', plat.embedding_model || '-');
        setEl('sysVectorBackend', String(plat.vector_backend || '-').toUpperCase());
        setEl('sysPlatformOs', (plat.os || '-') + (plat.release ? (' ' + String(plat.release).slice(0, 24)) : ''));
        setEl('sysSystemdMode', plat.systemd_available ? 'Systemd Control: พร้อมใช้งาน' : 'Systemd Control: โหมดดูสถานะ (ไม่ใช่ Linux systemd)');

        const updateBadge = document.getElementById('sysOllamaUpdateBadge');
        const latestInfo = document.getElementById('sysOllamaLatestInfo');
        if (updateBadge) {
            if (!ollama.reachable) {
                updateBadge.className = 'badge text-bg-danger';
                updateBadge.textContent = 'Offline';
            } else if (ollama.engine_update_available) {
                updateBadge.className = 'badge text-bg-warning';
                updateBadge.textContent = 'มีอัปเดตใหม่';
            } else if (ollama.latest_version) {
                updateBadge.className = 'badge text-bg-success';
                updateBadge.textContent = 'ล่าสุดแล้ว';
            } else {
                updateBadge.className = 'badge text-bg-secondary';
                updateBadge.textContent = 'Online';
            }
        }
        if (latestInfo) {
            if (ollama.latest_version) {
                latestInfo.innerHTML = 'รุ่นล่าสุดบน GitHub: <a href="' + api.escapeHtml(ollama.release_url || 'https://github.com/ollama/ollama/releases') + '" target="_blank" rel="noopener noreferrer">v' + api.escapeHtml(ollama.latest_version) + '</a>';
            } else if (ollama.release_check_error) {
                latestInfo.textContent = 'ไม่สามารถเช็กรุ่นล่าสุดจาก GitHub ได้';
            } else {
                latestInfo.textContent = 'รุ่นล่าสุดบน GitHub: -';
            }
        }

        // Render active pull job only while running/queued (do not re-show old completed banner on reload)
        if (data.pull_job && (data.pull_job.status === 'running' || data.pull_job.status === 'queued')) {
            renderPullProgress(data.pull_job);
            startPullPolling(data.pull_job.job_id);
        }

        // Render Ollama Models Table
        const modelsTbody = document.getElementById('ollamaModelsTableBody');
        if (modelsTbody) {
            const models = Array.isArray(ollama.models) ? ollama.models : [];
            if (!ollama.reachable) {
                modelsTbody.innerHTML = '<tr><td colspan="6" class="text-center text-danger py-4"><i class="bi bi-wifi-off me-1"></i>ไม่สามารถเชื่อมต่อ Ollama ที่ ' + api.escapeHtml(ollama.base_url || '') + ' ได้</td></tr>';
            } else if (models.length === 0) {
                modelsTbody.innerHTML = '<tr><td colspan="6" class="text-center text-body-secondary py-4">ยังไม่มีโมเดลติดตั้งใน Ollama — กรอกชื่อโมเดลด้านบนเพื่อดาวน์โหลด</td></tr>';
            } else {
                modelsTbody.innerHTML = models.map(function (m) {
                    const name = String(m.name || '');
                    const isActive = Boolean(m.is_active);
                    const activeBadge = isActive ? ' <span class="badge text-bg-primary ms-1">กำลังใช้งาน</span>' : '';
                    const params = [m.parameter_size, m.quantization_level].filter(Boolean).join(' / ') || '-';
                    const modDate = m.modified_at ? String(m.modified_at).replace('T', ' ').slice(0, 19) : '-';
                    const switchBtn = isActive
                        ? ''
                        : '<button type="button" class="btn btn-outline-success btn-sm" data-ollama-action="switch" data-model="' + api.escapeHtml(name) + '" title="ตั้งเป็นโมเดลหลัก"><i class="bi bi-check2-circle me-1"></i>ใช้รุ่นนี้</button>';
                    const deleteBtn = isActive
                        ? ''
                        : '<button type="button" class="btn btn-outline-danger btn-sm" data-ollama-action="delete" data-model="' + api.escapeHtml(name) + '" title="ลบโมเดล"><i class="bi bi-trash"></i></button>';

                    return '<tr>' +
                        '<td class="fw-semibold font-monospace">' + api.escapeHtml(name) + activeBadge + '</td>' +
                        '<td>' + api.escapeHtml(params) + '</td>' +
                        '<td class="text-end font-monospace">' + api.escapeHtml(fmtBytes(m.size_bytes)) + '</td>' +
                        '<td class="font-monospace text-body-secondary">' + api.escapeHtml(m.digest || '-') + '</td>' +
                        '<td class="text-body-secondary">' + api.escapeHtml(modDate) + '</td>' +
                        '<td class="text-end"><div class="btn-group btn-group-sm">' +
                            '<button type="button" class="btn btn-outline-primary btn-sm" data-ollama-action="pull" data-model="' + api.escapeHtml(name) + '" title="เช็ค/อัปเดตโมเดลนี้"><i class="bi bi-arrow-repeat me-1"></i>อัปเดต</button>' +
                            switchBtn +
                            deleteBtn +
                        '</div></td>' +
                    '</tr>';
                }).join('');
            }
        }

        // Render Systemd Services Table
        const svcTbody = document.getElementById('systemServicesTableBody');
        if (svcTbody) {
            const services = Array.isArray(data.services) ? data.services : [];
            if (services.length === 0) {
                svcTbody.innerHTML = '<tr><td colspan="5" class="text-center text-body-secondary py-4">ไม่พบข้อมูลบริการ</td></tr>';
            } else {
                svcTbody.innerHTML = services.map(function (svc) {
                    const st = String(svc.status || 'unknown');
                    let badgeCls = 'text-bg-secondary';
                    if (st === 'active') badgeCls = 'text-bg-success';
                    else if (st === 'activating' || st === 'reloading') badgeCls = 'text-bg-warning';
                    else if (st === 'inactive' || st === 'failed') badgeCls = 'text-bg-danger';

                    const allowed = Array.isArray(svc.allowed_actions) ? svc.allowed_actions : [];
                    let actionHtml = '<span class="small text-body-secondary">' + api.escapeHtml(svc.note || 'ดูสถานะเท่านั้น') + '</span>';
                    if (svc.control_supported && allowed.length > 0) {
                        actionHtml = allowed.map(function (act) {
                            const isReload = act === 'reload';
                            const btnCls = isReload ? 'btn-outline-primary' : 'btn-outline-warning';
                            const icon = isReload ? 'bi-arrow-clockwise' : 'bi-bootstrap-reboot';
                            const label = isReload ? 'Reload' : 'Restart';
                            return '<button type="button" class="btn ' + btnCls + ' btn-sm ms-1" data-svc-key="' + api.escapeHtml(svc.key) + '" data-svc-action="' + api.escapeHtml(act) + '" data-svc-label="' + api.escapeHtml(svc.label) + '"><i class="bi ' + icon + ' me-1"></i>' + label + '</button>';
                        }).join('');
                    }

                    return '<tr>' +
                        '<td><div class="fw-semibold">' + api.escapeHtml(svc.label || svc.key) + '</div><div class="small text-body-secondary">' + api.escapeHtml(svc.description || '') + '</div></td>' +
                        '<td class="font-monospace">' + api.escapeHtml(svc.unit || '-') + '</td>' +
                        '<td><span class="badge ' + badgeCls + '">' + api.escapeHtml(st) + '</span></td>' +
                        '<td class="text-body-secondary">' + api.escapeHtml(svc.started_at || svc.note || '-') + '</td>' +
                        '<td class="text-end text-nowrap">' + actionHtml + '</td>' +
                    '</tr>';
                }).join('');
            }
        }

        // Render Audit Logs Table
        const auditTbody = document.getElementById('systemAuditTableBody');
        if (auditTbody) {
            const logs = Array.isArray(data.audit_logs) ? data.audit_logs : [];
            if (logs.length === 0) {
                auditTbody.innerHTML = '<tr><td colspan="6" class="text-center text-body-secondary py-3">ยังไม่มีประวัติคำสั่งระบบ</td></tr>';
            } else {
                auditTbody.innerHTML = logs.map(function (entry) {
                    const st = String(entry.status || '');
                    const cls = st === 'completed' ? 'text-bg-success' : (st === 'failed' || st === 'rejected' ? 'text-bg-danger' : 'text-bg-info');
                    return '<tr>' +
                        '<td class="font-monospace text-body-secondary">' + api.escapeHtml(String(entry.timestamp || '').replace('T', ' ').slice(0, 19)) + '</td>' +
                        '<td>' + api.escapeHtml(entry.initiated_by || '-') + '</td>' +
                        '<td class="font-monospace">' + api.escapeHtml(entry.action || '-') + '</td>' +
                        '<td class="font-monospace">' + api.escapeHtml(entry.target || '-') + '</td>' +
                        '<td><span class="badge ' + cls + '">' + api.escapeHtml(st) + '</span></td>' +
                        '<td class="text-body-secondary">' + api.escapeHtml(entry.detail || '') + '</td>' +
                    '</tr>';
                }).join('');
            }
        }
    }

    function renderPullProgress(job) {
        const box = document.getElementById('ollamaPullProgressBox');
        if (!box) return;
        box.classList.remove('d-none');

        const pct = Math.max(0, Math.min(100, Number(job.percent || 0)));
        const iconEl = document.getElementById('pullJobIcon');
        const labelEl = document.getElementById('pullJobTitleLabel');
        const modelEl = document.getElementById('pullJobModel');
        const pctEl = document.getElementById('pullJobPercentText');
        const barEl = document.getElementById('pullJobProgressBar');
        const msgEl = document.getElementById('pullJobMessage');
        const bytesEl = document.getElementById('pullJobBytes');

        if (iconEl) {
            iconEl.className = job.status === 'completed'
                ? 'bi bi-check-circle-fill text-success me-1'
                : (job.status === 'failed'
                    ? 'bi bi-x-circle-fill text-danger me-1'
                    : 'bi bi-arrow-down-circle-fill text-primary me-1');
        }
        if (labelEl) {
            labelEl.textContent = job.status === 'completed'
                ? 'อัปเดต/ดาวน์โหลดเสร็จสมบูรณ์:'
                : (job.status === 'failed' ? 'อัปเดต/ดาวน์โหลดล้มเหลว:' : 'กำลังดึงโมเดล:');
        }
        if (modelEl) modelEl.textContent = job.model || '-';
        if (pctEl) pctEl.textContent = pct + '%';
        if (barEl) {
            barEl.style.width = pct + '%';
            barEl.className = 'progress-bar ' + (
                job.status === 'completed' ? 'bg-success' :
                job.status === 'failed' ? 'bg-danger' :
                'progress-bar-striped progress-bar-animated'
            );
        }
        if (msgEl) msgEl.textContent = job.message || job.status || '';
        if (bytesEl) {
            bytesEl.textContent = job.total_bytes > 0
                ? (fmtBytes(job.completed_bytes) + ' / ' + fmtBytes(job.total_bytes))
                : '';
        }
    }

    async function triggerOllamaPull(model) {
        try {
            const res = await api.post('/api/v1/admin/system/ollama/pull', { model: model });
            const job = res.data || {};
            api.toast('เริ่มตรวจสอบ/ดาวน์โหลดโมเดล ' + model + ' เบื้องหลังแล้ว', 'info');
            renderPullProgress(job);
            startPullPolling(job.job_id);
        } catch (_) {
            // OpacApi handles error toast
        }
    }

    function startPullPolling(jobId) {
        if (pullPollTimer) {
            window.clearInterval(pullPollTimer);
        }
        pullPollTimer = window.setInterval(async function () {
            try {
                const url = '/api/v1/admin/system/ollama/pull-status' + (jobId ? ('?job_id=' + encodeURIComponent(jobId)) : '');
                const res = await api.get(url, null, { silent: true });
                const job = res.data || {};
                renderPullProgress(job);
                if (job.status === 'completed' || job.status === 'failed' || job.status === 'idle') {
                    window.clearInterval(pullPollTimer);
                    pullPollTimer = null;
                    if (job.status === 'completed') {
                        api.toast('อัปเดตโมเดล ' + (job.model || '') + ' เสร็จสมบูรณ์', 'success');
                        window.setTimeout(function () {
                            const box = document.getElementById('ollamaPullProgressBox');
                            if (box && !pullPollTimer) box.classList.add('d-none');
                        }, 6000);
                    } else if (job.status === 'failed') {
                        api.toast('อัปเดตโมเดลล้มเหลว: ' + (job.error || ''), 'error');
                    }
                    loadSystemStatus(false);
                }
            } catch (_) {
                // Keep polling briefly on transient network hiccup
            }
        }, 1500);
    }

    async function triggerOllamaSwitch(model) {
        let confirmed = true;
        if (window.Swal) {
            const res = await window.Swal.fire({
                title: 'สลับโมเดล AI หลัก?',
                text: 'ต้องการเปลี่ยนโมเดล RAG Chat เป็น "' + model + '" และบันทึกลง .env ทันทีหรือไม่?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'ยืนยันสลับโมเดล',
                cancelButtonText: 'ยกเลิก',
            });
            confirmed = res.isConfirmed;
        }
        if (!confirmed) return;

        try {
            await api.post('/api/v1/admin/system/ollama/switch', { model: model, persist_env: true });
            api.toast('สลับโมเดลหลักเป็น ' + model + ' เรียบร้อยแล้ว', 'success');
            loadSystemStatus(false);
        } catch (_) {}
    }

    async function triggerOllamaDelete(model) {
        let confirmed = true;
        if (window.Swal) {
            const res = await window.Swal.fire({
                title: 'ลบโมเดลออกจากเครื่อง?',
                text: 'ยืนยันการลบโมเดล "' + model + '" เพื่อคืนพื้นที่ดิสก์ (สามารถดาวน์โหลดใหม่ได้ภายหลัง)',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'ลบโมเดล',
                cancelButtonText: 'ยกเลิก',
            });
            confirmed = res.isConfirmed;
        }
        if (!confirmed) return;

        try {
            await api.post('/api/v1/admin/system/ollama/delete', { model: model });
            api.toast('ลบโมเดล ' + model + ' เรียบร้อยแล้ว', 'success');
            loadSystemStatus(false);
        } catch (_) {}
    }

    async function triggerServiceRestart(serviceKey, action, label) {
        let confirmed = true;
        if (window.Swal) {
            const res = await window.Swal.fire({
                title: 'ยืนยันคำสั่ง ' + action.toUpperCase() + ' บริการ?',
                text: 'ต้องการสั่ง ' + action + ' บริการ "' + label + '" แบบทำงานเบื้องหลังหรือไม่? ระบบอาจหยุดชั่วขณะ 2-5 วินาที',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d97706',
                confirmButtonText: 'ยืนยัน ' + action.toUpperCase(),
                cancelButtonText: 'ยกเลิก',
            });
            confirmed = res.isConfirmed;
        }
        if (!confirmed) return;

        try {
            const res = await api.post('/api/v1/admin/system/services/action', {
                service: serviceKey,
                action: action,
            });
            api.toast((res.data && res.data.message) || ('รับคำสั่ง ' + action + ' ' + label + ' แล้ว'), 'info');

            // Poll status after delay until service comes back online
            if (serviceRestartPollTimer) {
                window.clearTimeout(serviceRestartPollTimer);
            }
            serviceRestartPollTimer = window.setTimeout(function () {
                loadSystemStatus(false);
                serviceRestartPollTimer = window.setTimeout(function () {
                    loadSystemStatus(false);
                }, 4000);
            }, 3000);
        } catch (_) {}
    }

    // =========================================================================
    // 7. Koha Auto-Sync Control Panel (/admin/koha-sync)
    // =========================================================================
    let kohaRunsOffset = 0;
    const KOHA_RUNS_LIMIT = 20;

    function initKohaSyncPage() {
        const refreshAllBtn = document.getElementById('btnRefreshKohaSync');
        const refreshRunsBtn = document.getElementById('btnRefreshKohaRuns');
        const settingsForm = document.getElementById('kohaSyncSettingsForm');
        const manualForm = document.getElementById('kohaManualSyncForm');
        const modeSelect = document.getElementById('kohaSyncMode');
        const runModeSelect = document.getElementById('kohaRunMode');
        const oaiUrlInput = document.getElementById('kohaOaiPmhUrl');
        const intervalSelect = document.getElementById('kohaSyncIntervalHours');
        const copyCronBtn = document.getElementById('btnCopyKohaCron');
        const prevBtn = document.getElementById('btnKohaRunsPrev');
        const nextBtn = document.getElementById('btnKohaRunsNext');

        if (refreshAllBtn) {
            refreshAllBtn.addEventListener('click', function () {
                loadKohaSyncStatus();
                loadKohaSyncRuns(kohaRunsOffset);
            });
        }
        if (refreshRunsBtn) {
            refreshRunsBtn.addEventListener('click', function () {
                loadKohaSyncRuns(kohaRunsOffset);
            });
        }
        if (modeSelect) {
            modeSelect.addEventListener('change', toggleKohaOaiFields);
        }
        if (runModeSelect) {
            runModeSelect.addEventListener('change', updateKohaManualOaiNotice);
        }
        if (oaiUrlInput) {
            oaiUrlInput.addEventListener('input', updateKohaManualOaiNotice);
        }
        if (intervalSelect) {
            intervalSelect.addEventListener('change', updateKohaCronSnippet);
        }
        if (settingsForm) {
            settingsForm.addEventListener('submit', handleKohaSettingsSave);
        }
        if (manualForm) {
            manualForm.addEventListener('submit', handleKohaManualRun);
        }
        if (copyCronBtn) {
            copyCronBtn.addEventListener('click', handleCopyKohaCron);
        }
        if (prevBtn) {
            prevBtn.addEventListener('click', function () {
                if (kohaRunsOffset >= KOHA_RUNS_LIMIT) {
                    loadKohaSyncRuns(kohaRunsOffset - KOHA_RUNS_LIMIT);
                }
            });
        }
        if (nextBtn) {
            nextBtn.addEventListener('click', function () {
                loadKohaSyncRuns(kohaRunsOffset + KOHA_RUNS_LIMIT);
            });
        }

        toggleKohaOaiFields();
        updateKohaCronSnippet();
        loadKohaSyncStatus();
        loadKohaSyncRuns(0);
    }

    function toggleKohaOaiFields() {
        const modeSelect = document.getElementById('kohaSyncMode');
        const oaiGroup = document.getElementById('kohaOaiFieldsGroup');
        if (!modeSelect || !oaiGroup) return;
        const isOai = modeSelect.value === 'oai_pmh';
        oaiGroup.classList.toggle('d-none', !isOai);
        updateKohaManualOaiNotice();
    }

    function updateKohaManualOaiNotice() {
        const runModeSelect = document.getElementById('kohaRunMode');
        const noticeEl = document.getElementById('kohaManualOaiNotice');
        const oaiUrlInput = document.getElementById('kohaOaiPmhUrl');
        if (!runModeSelect || !noticeEl) return;
        if (runModeSelect.value !== 'oai_pmh') {
            noticeEl.classList.add('d-none');
            return;
        }
        const url = ((oaiUrlInput && oaiUrlInput.value) || '').trim();
        noticeEl.classList.remove('d-none');
        if (url) {
            noticeEl.className = 'alert alert-info py-2 px-2 mt-2 mb-0 small';
            noticeEl.innerHTML = '<i class="bi bi-globe2 me-1"></i>Endpoint: <span class="font-monospace text-break">' + api.escapeHtml(url) + '</span>';
        } else {
            noticeEl.className = 'alert alert-warning py-2 px-2 mt-2 mb-0 small';
            noticeEl.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>ยังไม่ได้ระบุ OAI-PMH URL กรุณาเลือกโหมด OAI-PMH ด้านซ้าย กรอก URL แล้วกดบันทึกก่อนสั่งซิงก์';
        }
    }

    function updateKohaCronSnippet() {
        const intervalSelect = document.getElementById('kohaSyncIntervalHours');
        const snippetEl = document.getElementById('kohaCronSnippet');
        if (!snippetEl) return;
        const hours = Number(intervalSelect ? intervalSelect.value : 6);
        let schedule = '0 */6 * * *';
        if (hours === 1) {
            schedule = '0 * * * *';
        } else if (hours === 12) {
            schedule = '0 */12 * * *';
        } else if (hours === 24) {
            schedule = '0 2 * * *';
        }
        snippetEl.textContent = schedule + ' /opt/opac/scripts/cron-koha-sync.sh >> /var/log/opac-koha-sync.log 2>&1';
    }

    function toBool(v) {
        if (typeof v === 'boolean') return v;
        if (typeof v === 'number') return v !== 0;
        if (typeof v === 'string') {
            const norm = v.trim().toLowerCase();
            return norm === '1' || norm === 'true' || norm === 'yes';
        }
        return false;
    }

    function isKohaDryRun(run) {
        if (!run || typeof run !== 'object') return false;
        return toBool(run.dry_run) || Boolean(run.summary && toBool(run.summary.dry_run));
    }

    function formatKohaModeLabel(mode) {
        if (mode === 'oai_pmh') return 'OAI-PMH';
        if (mode === 'koha_rest') return 'Koha REST API';
        return mode ? String(mode) : '-';
    }

    function renderKohaStatusBadge(status) {
        const s = String(status || 'unknown').toLowerCase();
        if (s === 'completed' || s === 'success') {
            return '<span class="badge text-bg-success">' + api.escapeHtml(s) + '</span>';
        }
        if (s === 'running' || s === 'pending' || s === 'queued') {
            return '<span class="badge text-bg-info text-dark">' + api.escapeHtml(s) + '</span>';
        }
        if (s === 'partial' || s === 'warning') {
            return '<span class="badge text-bg-warning text-dark">' + api.escapeHtml(s) + '</span>';
        }
        if (s === 'failed' || s === 'error') {
            return '<span class="badge text-bg-danger">' + api.escapeHtml(s) + '</span>';
        }
        return '<span class="badge text-bg-secondary">' + api.escapeHtml(s) + '</span>';
    }

    async function loadKohaSyncStatus() {
        try {
            const res = await api.get('/api/v1/admin/koha-sync/status', null, { silent: false });
            const data = res.data || {};
            renderKohaSyncStatus(data);
        } catch (_) {
            const cfgEl = document.getElementById('kpiKohaConfigured');
            if (cfgEl) {
                cfgEl.innerHTML = '<span class="badge text-bg-danger">โหลดสถานะไม่สำเร็จ</span>';
            }
        }
    }

    function renderKohaSyncStatus(data) {
        const settings = data.settings || {};
        const latestRun = data.latest_run || null;
        const kohaConfigured = toBool(data.koha_configured);

        const syncEnabled = toBool(settings.sync_enabled);
        const syncMode = settings.sync_mode === 'oai_pmh' ? 'oai_pmh' : 'koha_rest';
        const intervalHours = Number(settings.sync_interval_hours || 6);
        const autoSuppress = toBool(settings.auto_suppress_deleted);
        const lastSyncAt = settings.last_successful_sync_at || (latestRun && latestRun.finished_at) || '';

        // 1. Top KPI cards
        const cfgEl = document.getElementById('kpiKohaConfigured');
        if (cfgEl) {
            cfgEl.innerHTML = kohaConfigured
                ? '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>พร้อมเชื่อมต่อ</span>'
                : '<span class="badge text-bg-warning text-dark"><i class="bi bi-exclamation-triangle me-1"></i>ยังไม่ได้ตั้งค่า</span>';
        }

        const autoStateEl = document.getElementById('kpiAutoSyncState');
        if (autoStateEl) {
            autoStateEl.innerHTML = syncEnabled
                ? 'Auto-Sync: <span class="text-success fw-semibold">เปิดใช้งาน</span>'
                : 'Auto-Sync: <span class="text-body-secondary fw-semibold">ปิดใช้งาน</span>';
        }

        const modeEl = document.getElementById('kpiKohaSyncMode');
        if (modeEl) {
            modeEl.textContent = formatKohaModeLabel(syncMode);
        }

        const intervalEl = document.getElementById('kpiKohaSyncInterval');
        if (intervalEl) {
            intervalEl.textContent = 'รอบเวลาซิงก์: ทุก ' + String(intervalHours) + ' ชั่วโมง';
        }

        const lastSyncEl = document.getElementById('kpiLastSyncAt');
        if (lastSyncEl) {
            lastSyncEl.textContent = lastSyncAt ? String(lastSyncAt) : 'ยังไม่เคยซิงก์';
        }

        const latestStatusEl = document.getElementById('kpiLatestRunStatus');
        if (latestStatusEl) {
            if (latestRun) {
                latestStatusEl.innerHTML = 'สถานะรอบล่าสุด: ' + renderKohaStatusBadge(latestRun.status);
            } else {
                latestStatusEl.textContent = 'ยังไม่มีประวัติการซิงก์';
            }
        }

        const summaryEl = document.getElementById('kpiLatestSummary');
        const subSummaryEl = document.getElementById('kpiLatestSubSummary');
        if (summaryEl && subSummaryEl) {
            if (latestRun) {
                const ins = fmtNumber(latestRun.inserted_count ?? latestRun.records_inserted ?? 0);
                const upd = fmtNumber(latestRun.updated_count ?? latestRun.records_updated ?? 0);
                const sup = fmtNumber(latestRun.suppressed_count ?? latestRun.records_suppressed ?? 0);
                const fail = Number(latestRun.failed_count ?? latestRun.records_failed ?? 0);
                summaryEl.innerHTML =
                    '<span class="text-success">+' + api.escapeHtml(ins) + '</span> / ' +
                    '<span class="text-primary">~' + api.escapeHtml(upd) + '</span> / ' +
                    '<span class="text-warning">-' + api.escapeHtml(sup) + '</span>';
                subSummaryEl.textContent =
                    'เพิ่ม / อัปเดต / ซ่อนออก' + (fail > 0 ? ' (ผิดพลาด ' + fmtNumber(fail) + ')' : '');
            } else {
                summaryEl.textContent = '-';
                subSummaryEl.textContent = 'เพิ่มใหม่ / อัปเดต / ซ่อนออก';
            }
        }

        // 2. Populate Settings Form
        const enabledInput = document.getElementById('kohaSyncEnabled');
        const modeSelect = document.getElementById('kohaSyncMode');
        const oaiUrlInput = document.getElementById('kohaOaiPmhUrl');
        const oaiPrefixInput = document.getElementById('kohaOaiMetadataPrefix');
        const intervalSelect = document.getElementById('kohaSyncIntervalHours');
        const suppressInput = document.getElementById('kohaAutoSuppressDeleted');
        const runModeSelect = document.getElementById('kohaRunMode');

        if (enabledInput) enabledInput.checked = syncEnabled;
        if (modeSelect) modeSelect.value = syncMode;
        if (oaiUrlInput) oaiUrlInput.value = settings.oai_pmh_url ? String(settings.oai_pmh_url) : '';
        if (oaiPrefixInput) {
            oaiPrefixInput.value = settings.oai_metadata_prefix ? String(settings.oai_metadata_prefix) : 'marcxml';
        }
        if (intervalSelect) {
            const validIntervals = ['1', '6', '12', '24'];
            const strInterval = String(intervalHours);
            intervalSelect.value = validIntervals.includes(strInterval) ? strInterval : '6';
        }
        if (suppressInput) suppressInput.checked = autoSuppress;
        if (runModeSelect && !runModeSelect.dataset.userChanged) {
            runModeSelect.value = syncMode;
            runModeSelect.addEventListener('change', function () {
                runModeSelect.dataset.userChanged = '1';
            }, { once: true });
        }

        toggleKohaOaiFields();
        updateKohaCronSnippet();

        // If recent_runs came with status and table is still loading, render immediately
        if (Array.isArray(data.recent_runs) && kohaRunsOffset === 0) {
            const tbody = document.getElementById('kohaRunsTableBody');
            if (tbody && tbody.dataset.loaded !== '1') {
                renderKohaRunsTable(data.recent_runs, data.recent_runs.length, 0);
            }
        }
    }

    function showKohaSettingsFeedback(message, level) {
        const box = document.getElementById('kohaSettingsFeedback');
        if (!box) return;
        const alertClass =
            level === 'success'
                ? 'alert-success'
                : level === 'warning'
                  ? 'alert-warning'
                  : 'alert-danger';
        const iconClass =
            level === 'success'
                ? 'bi-check-circle-fill'
                : level === 'warning'
                  ? 'bi-exclamation-triangle-fill'
                  : 'bi-x-circle-fill';
        box.className = 'alert ' + alertClass + ' py-2 px-3 small mb-3';
        box.innerHTML = '<i class="bi ' + iconClass + ' me-1"></i>' + api.escapeHtml(message);
    }

    async function handleKohaSettingsSave(e) {
        e.preventDefault();
        const saveBtn = document.getElementById('btnSaveKohaSettings');
        const spinner = document.getElementById('kohaSaveSpinner');
        const feedbackBox = document.getElementById('kohaSettingsFeedback');
        if (feedbackBox) feedbackBox.classList.add('d-none');

        const syncMode = (document.getElementById('kohaSyncMode') || {}).value || 'koha_rest';
        const oaiUrl = ((document.getElementById('kohaOaiPmhUrl') || {}).value || '').trim();
        const oaiPrefix = ((document.getElementById('kohaOaiMetadataPrefix') || {}).value || 'marcxml').trim();
        const intervalHours = Number((document.getElementById('kohaSyncIntervalHours') || {}).value || 6);

        if (syncMode === 'oai_pmh' && !oaiUrl) {
            const msg = 'กรุณาระบุ OAI-PMH Endpoint URL เมื่อเลือกโหมด OAI-PMH';
            showKohaSettingsFeedback(msg, 'warning');
            api.toast(msg, 'warning');
            const urlEl = document.getElementById('kohaOaiPmhUrl');
            if (urlEl) urlEl.focus();
            return;
        }

        const payload = {
            sync_enabled: Boolean((document.getElementById('kohaSyncEnabled') || {}).checked),
            sync_mode: syncMode,
            oai_pmh_url: oaiUrl,
            oai_metadata_prefix: oaiPrefix || 'marcxml',
            sync_interval_hours: intervalHours,
            auto_suppress_deleted: Boolean((document.getElementById('kohaAutoSuppressDeleted') || {}).checked),
        };

        if (saveBtn) saveBtn.disabled = true;
        if (spinner) spinner.classList.remove('d-none');

        try {
            const res = await api.patch('/api/v1/admin/koha-sync/settings', payload);
            const savedAt = new Date().toLocaleTimeString('th-TH', { hour12: false });
            showKohaSettingsFeedback('บันทึกการตั้งค่า Koha Auto-Sync เรียบร้อยแล้ว (' + savedAt + ')', 'success');
            api.toast('บันทึกการตั้งค่า Koha Auto-Sync เรียบร้อยแล้ว', 'success');
            if (res && res.data && res.data.settings) {
                renderKohaSyncStatus({
                    settings: res.data.settings,
                    koha_configured: document.getElementById('kpiKohaConfigured')?.textContent?.includes('พร้อมเชื่อมต่อ') ?? false,
                });
            }
            await loadKohaSyncStatus();
        } catch (err) {
            let errMsg = (err && err.message) || 'ไม่สามารถบันทึกการตั้งค่าได้';
            if (err && err.details && typeof err.details === 'object') {
                const detailParts = Object.values(err.details)
                    .map(function (v) { return String(v || '').trim(); })
                    .filter(Boolean);
                if (detailParts.length > 0) {
                    errMsg += ' — ' + detailParts.join(' / ');
                }
            }
            showKohaSettingsFeedback(errMsg, 'danger');
        } finally {
            if (saveBtn) saveBtn.disabled = false;
            if (spinner) spinner.classList.add('d-none');
        }
    }

    async function handleKohaManualRun(e) {
        e.preventDefault();
        const runBtn = document.getElementById('btnRunKohaSync');
        const spinner = document.getElementById('kohaRunSpinner');
        const resultBox = document.getElementById('kohaRunResultBox');

        const mode = (document.getElementById('kohaRunMode') || {}).value || 'koha_rest';
        const sinceRaw = ((document.getElementById('kohaRunSince') || {}).value || '').trim();
        const dryRun = Boolean((document.getElementById('kohaRunDryRun') || {}).checked);

        let sinceIso = null;
        if (sinceRaw) {
            const parsedDate = new Date(sinceRaw);
            sinceIso = Number.isNaN(parsedDate.getTime()) ? sinceRaw : parsedDate.toISOString();
        }

        const oaiUrl = ((document.getElementById('kohaOaiPmhUrl') || {}).value || '').trim();
        const payload = {
            mode: mode,
            since: sinceIso,
            dry_run: dryRun,
        };
        if (mode === 'oai_pmh' && oaiUrl) {
            payload.oai_pmh_url = oaiUrl;
        }

        if (runBtn) runBtn.disabled = true;
        if (spinner) spinner.classList.remove('d-none');

        try {
            const res = await api.post('/api/v1/admin/koha-sync/run', payload);
            const run = (res.data && res.data.run) || res.data || {};
            renderKohaManualRunResult(run, dryRun);
            api.toast(
                dryRun ? 'ทดสอบซิงก์ (Dry Run) เสร็จสิ้น' : 'ซิงก์ข้อมูลจาก Koha เสร็จสิ้น',
                run.status === 'failed' ? 'warning' : 'success'
            );
            await Promise.allSettled([
                loadKohaSyncStatus(),
                loadKohaSyncRuns(0),
            ]);
        } catch (err) {
            if (resultBox) {
                resultBox.classList.remove('d-none');
                const badgeEl = document.getElementById('kohaRunResultBadge');
                const bodyEl = document.getElementById('kohaRunResultBody');
                if (badgeEl) {
                    badgeEl.className = 'badge text-bg-danger';
                    badgeEl.textContent = 'failed';
                }
                if (bodyEl) {
                    bodyEl.innerHTML =
                        '<div class="text-danger">' +
                        api.escapeHtml((err && err.message) || 'การซิงก์ล้มเหลว') +
                        '</div>';
                }
            }
        } finally {
            if (runBtn) runBtn.disabled = false;
            if (spinner) spinner.classList.add('d-none');
        }
    }

    function renderKohaManualRunResult(run, dryRun) {
        const resultBox = document.getElementById('kohaRunResultBox');
        const badgeEl = document.getElementById('kohaRunResultBadge');
        const bodyEl = document.getElementById('kohaRunResultBody');
        if (!resultBox || !bodyEl) return;

        resultBox.classList.remove('d-none');
        const status = String(run.status || 'completed');
        const isDry = Boolean(dryRun) || isKohaDryRun(run);
        if (badgeEl) {
            badgeEl.className = status === 'failed'
                ? 'badge text-bg-danger'
                : (status === 'partial' ? 'badge text-bg-warning text-dark' : 'badge text-bg-success');
            badgeEl.textContent = isDry ? status + ' (Dry Run)' : status;
        }

        const fetched = fmtNumber(run.fetched_count ?? run.records_fetched ?? 0);
        const inserted = fmtNumber(run.inserted_count ?? run.records_inserted ?? 0);
        const updated = fmtNumber(run.updated_count ?? run.records_updated ?? 0);
        const suppressed = fmtNumber(run.suppressed_count ?? run.records_suppressed ?? 0);
        const failed = fmtNumber(run.failed_count ?? run.records_failed ?? 0);
        const errMsg = run.error_message ? String(run.error_message) : '';

        let html =
            '<div class="row g-2 text-center mb-2">' +
                '<div class="col-4"><div class="text-body-secondary">ดึงมา</div><div class="fw-bold">' + api.escapeHtml(fetched) + '</div></div>' +
                '<div class="col-4"><div class="text-body-secondary">เพิ่มใหม่</div><div class="fw-bold text-success">+' + api.escapeHtml(inserted) + '</div></div>' +
                '<div class="col-4"><div class="text-body-secondary">อัปเดต</div><div class="fw-bold text-primary">~' + api.escapeHtml(updated) + '</div></div>' +
                '<div class="col-6"><div class="text-body-secondary">ซ่อนออก</div><div class="fw-bold text-warning">-' + api.escapeHtml(suppressed) + '</div></div>' +
                '<div class="col-6"><div class="text-body-secondary">ผิดพลาด</div><div class="fw-bold text-danger">' + api.escapeHtml(failed) + '</div></div>' +
            '</div>';

        if (errMsg) {
            html += '<div class="alert alert-danger py-1 px-2 mb-0 small">' + api.escapeHtml(errMsg) + '</div>';
        }
        bodyEl.innerHTML = html;
    }

    async function loadKohaSyncRuns(offset) {
        const safeOffset = Math.max(0, Number(offset || 0));
        kohaRunsOffset = safeOffset;
        try {
            const res = await api.get(
                '/api/v1/admin/koha-sync/runs',
                { limit: KOHA_RUNS_LIMIT, offset: safeOffset },
                { silent: true }
            );
            const data = res.data || {};
            const items = Array.isArray(data.items) ? data.items : [];
            const total = Number(data.total ?? items.length);
            renderKohaRunsTable(items, total, safeOffset);
        } catch (_) {
            const tbody = document.getElementById('kohaRunsTableBody');
            if (tbody) {
                tbody.innerHTML =
                    '<tr><td colspan="11" class="text-center text-danger py-4">ไม่สามารถโหลดประวัติการซิงก์ได้</td></tr>';
            }
        }
    }

    function renderKohaRunsTable(items, total, offset) {
        const tbody = document.getElementById('kohaRunsTableBody');
        const metaEl = document.getElementById('kohaRunsMeta');
        const paginationWrap = document.getElementById('kohaRunsPagination');
        const pageInfoEl = document.getElementById('kohaRunsPageInfo');
        const prevBtn = document.getElementById('btnKohaRunsPrev');
        const nextBtn = document.getElementById('btnKohaRunsNext');

        if (!tbody) return;
        tbody.dataset.loaded = '1';

        if (metaEl) {
            metaEl.textContent = 'ทั้งหมด ' + fmtNumber(total) + ' รอบการซิงก์';
        }

        if (!items.length) {
            tbody.innerHTML =
                '<tr><td colspan="11" class="text-center text-body-secondary py-4">ยังไม่มีประวัติการซิงก์ข้อมูล</td></tr>';
            if (paginationWrap) paginationWrap.classList.add('d-none');
            return;
        }

        tbody.innerHTML = items.map(function (run) {
            const id = run.id ?? '-';
            const mode = run.sync_mode || run.mode || '-';
            const trigger = String(run.trigger_type || 'manual').toLowerCase();
            const isDryRun = isKohaDryRun(run);
            const triggerBadge = trigger === 'scheduled' || trigger === 'cron'
                ? '<span class="badge text-bg-primary">Scheduled</span>'
                : '<span class="badge text-bg-secondary">Manual</span>';
            const dryRunTag = isDryRun ? ' <span class="badge text-bg-light border text-dark">Dry Run</span>' : '';
            const started = run.started_at ? String(run.started_at) : '-';
            const finished = run.finished_at ? String(run.finished_at) : '-';
            const errMsg = run.error_message ? String(run.error_message) : '';

            return (
                '<tr>' +
                    '<td class="font-monospace">#' + api.escapeHtml(id) + '</td>' +
                    '<td><span class="font-monospace">' + api.escapeHtml(formatKohaModeLabel(mode)) + '</span></td>' +
                    '<td>' + triggerBadge + dryRunTag + '</td>' +
                    '<td>' + renderKohaStatusBadge(run.status) + '</td>' +
                    '<td class="text-end font-monospace">' + api.escapeHtml(fmtNumber(run.fetched_count ?? run.records_fetched ?? 0)) + '</td>' +
                    '<td class="text-end font-monospace text-success">' + api.escapeHtml(fmtNumber(run.inserted_count ?? run.records_inserted ?? 0)) + '</td>' +
                    '<td class="text-end font-monospace text-primary">' + api.escapeHtml(fmtNumber(run.updated_count ?? run.records_updated ?? 0)) + '</td>' +
                    '<td class="text-end font-monospace text-warning">' + api.escapeHtml(fmtNumber(run.suppressed_count ?? run.records_suppressed ?? 0)) + '</td>' +
                    '<td class="text-end font-monospace text-danger">' + api.escapeHtml(fmtNumber(run.failed_count ?? run.records_failed ?? 0)) + '</td>' +
                    '<td class="small">' +
                        '<div>' + api.escapeHtml(started) + '</div>' +
                        '<div class="text-body-secondary">' + api.escapeHtml(finished) + '</div>' +
                    '</td>' +
                    '<td class="small text-danger" style="max-width: 240px; word-break: break-word;">' +
                        (errMsg ? api.escapeHtml(errMsg) : '<span class="text-body-secondary">-</span>') +
                    '</td>' +
                '</tr>'
            );
        }).join('');

        if (paginationWrap && pageInfoEl && prevBtn && nextBtn) {
            if (total > KOHA_RUNS_LIMIT) {
                paginationWrap.classList.remove('d-none');
                const startNum = offset + 1;
                const endNum = Math.min(offset + items.length, total);
                pageInfoEl.textContent = 'แสดง ' + fmtNumber(startNum) + ' - ' + fmtNumber(endNum) + ' จาก ' + fmtNumber(total) + ' รายการ';
                prevBtn.disabled = offset <= 0;
                nextBtn.disabled = offset + items.length >= total;
            } else {
                paginationWrap.classList.add('d-none');
            }
        }
    }

    async function handleCopyKohaCron() {
        const snippetEl = document.getElementById('kohaCronSnippet');
        if (!snippetEl) return;
        const text = (snippetEl.textContent || '').trim();
        if (!text) return;

        try {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                await navigator.clipboard.writeText(text);
            } else {
                const tmp = document.createElement('textarea');
                tmp.value = text;
                tmp.setAttribute('readonly', '');
                tmp.style.position = 'absolute';
                tmp.style.left = '-9999px';
                document.body.appendChild(tmp);
                tmp.select();
                document.execCommand('copy');
                document.body.removeChild(tmp);
            }
            api.toast('คัดลอกคำสั่ง crontab เรียบร้อยแล้ว', 'success');
        } catch (_) {
            api.toast('ไม่สามารถคัดลอกได้ กรุณาคัดลอกด้วยตนเอง', 'warning');
        }
    }

    // =========================================================================
    // 8. Admin Community Page (Review Moderation + Library News Manager)
    // =========================================================================
    function initAdminCommunityPage() {
        const refreshBtn = document.getElementById('btnRefreshCommunity');
        const statusFilter = document.getElementById('adminReviewStatusFilter');
        const newsForm = document.getElementById('adminNewsCreateForm');

        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () {
                loadAdminReviews();
                loadAdminNews();
            });
        }

        if (statusFilter) {
            statusFilter.addEventListener('change', loadAdminReviews);
        }

        if (newsForm) {
            newsForm.addEventListener('submit', handleCreateAdminNews);
        }

        loadAdminReviews();
        loadAdminNews();
    }

    async function loadAdminReviews() {
        const tbody = document.getElementById('adminReviewsTbody');
        const statusFilter = document.getElementById('adminReviewStatusFilter');
        const pendingBadge = document.getElementById('adminPendingReviewsBadge');
        if (!tbody) return;

        const status = statusFilter ? statusFilter.value : 'pending';
        tbody.innerHTML = '<tr><td colspan="7" class="text-center text-body-secondary py-4">กำลังโหลดรายการรีวิว...</td></tr>';

        try {
            const params = status && status !== 'all' ? { status: status } : { status: 'all' };
            const res = await api.get('/api/v1/admin/reviews', params, { silent: true });
            const d = (res && res.data) || {};
            const items = Array.isArray(d.items) ? d.items : (Array.isArray(d.reviews) ? d.reviews : (Array.isArray(d) ? d : []));

            if (pendingBadge) {
                const pendingCount = d.pending_count !== undefined
                    ? Number(d.pending_count)
                    : (status === 'pending' ? items.length : 0);
                if (pendingCount > 0) {
                    pendingBadge.textContent = String(pendingCount);
                    pendingBadge.classList.remove('d-none');
                } else if (status === 'pending') {
                    pendingBadge.classList.add('d-none');
                }
            }

            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center text-body-secondary py-4">ไม่พบรายการรีวิวตามตัวกรองที่เลือก</td></tr>';
                return;
            }

            const statusBadgeMap = {
                pending: '<span class="badge text-bg-warning text-dark">Pending</span>',
                approved: '<span class="badge text-bg-success">Approved</span>',
                rejected: '<span class="badge text-bg-danger">Rejected</span>',
            };

            tbody.innerHTML = '';
            items.forEach(function (rev) {
                const revId = Number(rev.id || 0);
                const biblioId = Number(rev.biblio_id || 0);
                const st = String(rev.status || 'pending').toLowerCase();
                const ratingNum = Math.max(0, Math.min(5, Math.round(Number(rev.rating || 0))));
                let stars = '';
                for (let i = 1; i <= 5; i++) {
                    stars += '<i class="bi ' + (i <= ratingNum ? 'bi-star-fill text-warning' : 'bi-star text-body-secondary') + '"></i>';
                }

                const tr = document.createElement('tr');
                tr.innerHTML =
                    '<td>' +
                        (biblioId > 0
                            ? '<a href="' + api.escapeHtml(api.url('/books/' + biblioId)) + '" target="_blank" rel="noopener noreferrer" class="fw-semibold text-decoration-none">' + api.escapeHtml(rev.book_title || ('Biblio #' + biblioId)) + '</a>'
                            : api.escapeHtml(rev.book_title || '—')) +
                    '</td>' +
                    '<td>' + api.escapeHtml(rev.reviewer_name || rev.full_name || rev.username || '—') + '</td>' +
                    '<td class="text-nowrap">' + stars + '</td>' +
                    '<td style="max-width: 320px; white-space: pre-line; word-break: break-word;">' + api.escapeHtml(rev.review_text || '') + '</td>' +
                    '<td>' + (statusBadgeMap[st] || '<span class="badge text-bg-secondary">' + api.escapeHtml(st) + '</span>') + '</td>' +
                    '<td class="text-body-secondary text-nowrap">' + api.escapeHtml(rev.created_at ? String(rev.created_at).slice(0, 10) : '—') + '</td>' +
                    '<td class="text-end text-nowrap">' +
                        '<div class="btn-group btn-group-sm">' +
                            '<button type="button" class="btn btn-outline-success" data-review-action="approved" data-review-id="' + revId + '"' + (st === 'approved' ? ' disabled' : '') + ' title="อนุมัติ"><i class="bi bi-check-lg"></i> อนุมัติ</button>' +
                            '<button type="button" class="btn btn-outline-danger" data-review-action="rejected" data-review-id="' + revId + '"' + (st === 'rejected' ? ' disabled' : '') + ' title="ไม่อนุมัติ"><i class="bi bi-x-lg"></i> ปฏิเสธ</button>' +
                        '</div>' +
                    '</td>';
                tbody.appendChild(tr);
            });

            tbody.querySelectorAll('[data-review-action]').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const id = btn.getAttribute('data-review-id');
                    const nextStatus = btn.getAttribute('data-review-action');
                    if (!id || !nextStatus) return;
                    btn.disabled = true;
                    try {
                        await api.patch('/api/v1/admin/reviews/' + encodeURIComponent(id), { status: nextStatus });
                        api.toast(nextStatus === 'approved' ? 'อนุมัติรีวิวเรียบร้อยแล้ว' : 'ปฏิเสธรีวิวเรียบร้อยแล้ว', 'success');
                        loadAdminReviews();
                    } catch (_) {
                        btn.disabled = false;
                    }
                });
            });
        } catch (_) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-center text-danger py-4">ไม่สามารถโหลดรายการรีวิวได้</td></tr>';
        }
    }

    async function loadAdminNews() {
        const tbody = document.getElementById('adminNewsTbody');
        const countBadge = document.getElementById('adminNewsCountBadge');
        if (!tbody) return;

        tbody.innerHTML = '<tr><td colspan="4" class="text-center text-body-secondary py-4">กำลังโหลดรายการข่าว...</td></tr>';

        try {
            const res = await api.get('/api/v1/admin/news', null, { silent: true });
            const d = (res && res.data) || {};
            const items = Array.isArray(d.items) ? d.items : (Array.isArray(d.news) ? d.news : (Array.isArray(d) ? d : []));

            if (countBadge) {
                countBadge.textContent = String(items.length);
            }

            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="text-center text-body-secondary py-4">ยังไม่มีข่าวประชาสัมพันธ์ในระบบ</td></tr>';
                return;
            }

            tbody.innerHTML = '';
            items.forEach(function (item) {
                const newsId = Number(item.id || 0);
                const isPinned = Boolean(Number(item.is_pinned || 0));
                const isPublished = Boolean(Number(item.is_published || 0));

                const tr = document.createElement('tr');
                tr.innerHTML =
                    '<td>' +
                        '<div class="fw-semibold">' + api.escapeHtml(item.title_th || '—') + '</div>' +
                        (item.title_en ? '<div class="text-body-secondary" style="font-size:0.75rem;">' + api.escapeHtml(item.title_en) + '</div>' : '') +
                        (item.created_at ? '<div class="text-body-secondary" style="font-size:0.7rem;">' + api.escapeHtml(String(item.created_at).slice(0, 10)) + '</div>' : '') +
                    '</td>' +
                    '<td><span class="badge text-bg-light border text-body">' + api.escapeHtml(item.category || 'general') + '</span></td>' +
                    '<td>' +
                        '<div class="d-flex flex-column gap-1 align-items-start">' +
                            (isPublished
                                ? '<span class="badge text-bg-success">Published</span>'
                                : '<span class="badge text-bg-secondary">Draft</span>') +
                            (isPinned
                                ? '<span class="badge text-bg-primary"><i class="bi bi-pin-angle-fill me-1"></i>Pinned</span>'
                                : '') +
                        '</div>' +
                    '</td>' +
                    '<td class="text-end text-nowrap">' +
                        '<div class="btn-group btn-group-sm">' +
                            '<button type="button" class="btn ' + (isPinned ? 'btn-primary' : 'btn-outline-secondary') + '" data-news-toggle="pin" data-news-id="' + newsId + '" data-next-val="' + (isPinned ? '0' : '1') + '" title="ปักหมุด/เลิกปักหมุด"><i class="bi bi-pin-angle"></i></button>' +
                            '<button type="button" class="btn ' + (isPublished ? 'btn-outline-warning' : 'btn-outline-success') + '" data-news-toggle="publish" data-news-id="' + newsId + '" data-next-val="' + (isPublished ? '0' : '1') + '" title="' + (isPublished ? 'ซ่อนข่าว' : 'เผยแพร่') + '"><i class="bi ' + (isPublished ? 'bi-eye-slash' : 'bi-eye') + '"></i></button>' +
                            '<button type="button" class="btn btn-outline-danger" data-news-delete="' + newsId + '" title="ลบข่าว"><i class="bi bi-trash"></i></button>' +
                        '</div>' +
                    '</td>';
                tbody.appendChild(tr);
            });

            tbody.querySelectorAll('[data-news-toggle]').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const id = btn.getAttribute('data-news-id');
                    const mode = btn.getAttribute('data-news-toggle');
                    const nextVal = btn.getAttribute('data-next-val') === '1';
                    if (!id) return;
                    btn.disabled = true;
                    try {
                        const payload = mode === 'pin' ? { is_pinned: nextVal } : { is_published: nextVal };
                        await api.patch('/api/v1/admin/news/' + encodeURIComponent(id), payload);
                        api.toast('อัปเดตสถานะข่าวเรียบร้อยแล้ว', 'success');
                        loadAdminNews();
                    } catch (_) {
                        btn.disabled = false;
                    }
                });
            });

            tbody.querySelectorAll('[data-news-delete]').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const id = btn.getAttribute('data-news-delete');
                    if (!id) return;
                    let confirmed = true;
                    if (window.Swal && typeof window.Swal.fire === 'function') {
                        const result = await window.Swal.fire({
                            icon: 'warning',
                            title: 'ยืนยันการลบข่าว?',
                            text: 'ข่าวนี้จะถูกลบออกจากระบบอย่างถาวร',
                            showCancelButton: true,
                            confirmButtonText: 'ลบข่าว',
                            cancelButtonText: 'ยกเลิก',
                            confirmButtonColor: '#dc2626',
                        });
                        confirmed = Boolean(result && result.isConfirmed);
                    }
                    if (!confirmed) return;

                    btn.disabled = true;
                    try {
                        await api.delete('/api/v1/admin/news/' + encodeURIComponent(id));
                        api.toast('ลบข่าวประชาสัมพันธ์เรียบร้อยแล้ว', 'success');
                        loadAdminNews();
                    } catch (_) {
                        btn.disabled = false;
                    }
                });
            });
        } catch (_) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-center text-danger py-4">ไม่สามารถโหลดรายการข่าวได้</td></tr>';
        }
    }

    async function handleCreateAdminNews(e) {
        e.preventDefault();
        const form = e.currentTarget;
        const submitBtn = document.getElementById('adminNewsCreateSubmitBtn');
        const titleTh = (document.getElementById('newsTitleTh')?.value || '').trim();
        const titleEn = (document.getElementById('newsTitleEn')?.value || '').trim();
        const bodyTh = (document.getElementById('newsBodyTh')?.value || '').trim();
        const bodyEn = (document.getElementById('newsBodyEn')?.value || '').trim();
        const category = (document.getElementById('newsCategory')?.value || 'announcement').trim();
        const isPinned = Boolean(document.getElementById('newsIsPinned')?.checked);
        const isPublished = Boolean(document.getElementById('newsIsPublished')?.checked);

        if (!titleTh || !bodyTh) {
            api.toast('กรุณากรอกหัวข้อและเนื้อหาภาษาไทย', 'warning');
            return;
        }

        if (submitBtn) submitBtn.disabled = true;
        try {
            await api.post('/api/v1/admin/news', {
                title_th: titleTh,
                title_en: titleEn,
                body_th: bodyTh,
                body_en: bodyEn,
                category: category,
                is_pinned: isPinned,
                is_published: isPublished,
            });
            api.toast('สร้างข่าวประชาสัมพันธ์เรียบร้อยแล้ว', 'success');
            form.reset();
            const pubCheck = document.getElementById('newsIsPublished');
            if (pubCheck) pubCheck.checked = true;
            loadAdminNews();
        } catch (_) {
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    function init() {
        const root = document.getElementById('adminPageRoot');
        if (!root) return;
        const page = root.getAttribute('data-admin-page') || '';
        if (page === 'dashboard') initDashboardPage();
        else if (page === 'marc-import') initMarcImportPage();
        else if (page === 'koha-sync') initKohaSyncPage();
        else if (page === 'ai-training') initAiTrainingPage();
        else if (page === 'zero-results') initZeroResultsPage();
        else if (page === 'community') initAdminCommunityPage();
        else if (page === 'users') initUsersPage();
        else if (page === 'system') {
            initSystemPage();
            initSystemUpdateManager();
        }
        checkAdminSidebarUpdateBadge();
    }

    // =========================================================================
    // 8. WordPress-Style System Update & DB Migration Manager
    // =========================================================================
    function updateSidebarUpdateBadges(data) {
        if (!data || typeof data !== 'object') return;
        const hasUpdate = Boolean(data.update_available);
        const curVer = String(data.current_version || '1.1.0');
        const latestVer = String(data.latest_version || curVer);
        const pendingMig = Number((data.migrations && data.migrations.pending_count) || 0);

        document.querySelectorAll('.opac-sys-update-nav-badge').forEach(function (badge) {
            if (hasUpdate) {
                badge.textContent = 'v' + latestVer;
                badge.classList.remove('d-none');
            } else if (pendingMig > 0) {
                badge.textContent = 'DB ' + String(pendingMig);
                badge.classList.remove('d-none');
            } else {
                badge.classList.add('d-none');
            }
        });

        const topBtn = document.getElementById('adminTopbarVersionBadge');
        const topText = document.getElementById('adminTopbarVersionText');
        if (topBtn && topText) {
            if (hasUpdate) {
                topBtn.classList.remove('btn-outline-secondary');
                topBtn.classList.add('btn-danger');
                topText.textContent = 'อัปเดต v' + latestVer;
            } else if (pendingMig > 0) {
                topBtn.classList.remove('btn-outline-secondary');
                topBtn.classList.add('btn-warning');
                topText.textContent = 'DB Migration (' + pendingMig + ')';
            } else {
                topBtn.classList.remove('btn-danger', 'btn-warning');
                topBtn.classList.add('btn-outline-secondary');
                topText.textContent = 'v' + curVer;
            }
        }

        const banner = document.getElementById('adminGlobalUpdateBanner');
        const bannerText = document.getElementById('adminGlobalUpdateBannerText');
        if (banner && bannerText) {
            if (hasUpdate) {
                bannerText.innerHTML =
                    'พบ <strong>AI OPAC เวอร์ชันใหม่ v' + api.escapeHtml(latestVer) + '</strong> ' +
                    '(ปัจจุบัน v' + api.escapeHtml(curVer) + ') พร้อมให้อัปเดตและ Migrate ฐานข้อมูลอัตโนมัติ';
                banner.classList.remove('d-none');
                banner.classList.add('d-flex');
            } else if (pendingMig > 0) {
                bannerText.innerHTML =
                    'พบไฟล์ <strong>Database Migration รออัปเดต ' + api.escapeHtml(String(pendingMig)) + ' ไฟล์</strong> ' +
                    'กรุณาไปที่หน้าอัปเดตระบบเพื่อรัน Migration';
                banner.classList.remove('d-none');
                banner.classList.add('d-flex');
            } else {
                banner.classList.add('d-none');
                banner.classList.remove('d-flex');
            }
        }
    }

    async function checkAdminSidebarUpdateBadge() {
        try {
            const res = await api.get('/api/v1/admin/system/update/status', null, { silent: true });
            if (res && res.data) {
                updateSidebarUpdateBadges(res.data);
            }
        } catch (_) {}
    }

    function initSystemUpdateManager() {
        const card = document.getElementById('systemUpdateManagerCard');
        if (!card) return;

        const checkBtn = document.getElementById('btnCheckGithubUpdate');
        const applyBtn = document.getElementById('btnApplySystemUpdate');
        const migBtn = document.getElementById('btnRunDbMigrations');
        const rbBtn = document.getElementById('btnRollbackSystemUpdate');

        if (checkBtn) {
            checkBtn.addEventListener('click', function () {
                loadSystemUpdateStatus(true);
            });
        }
        if (applyBtn) {
            applyBtn.addEventListener('click', handleApplySystemUpdate);
        }
        if (migBtn) {
            migBtn.addEventListener('click', handleRunDbMigrations);
        }
        if (rbBtn) {
            rbBtn.addEventListener('click', handleRollbackSystemUpdate);
        }

        loadSystemUpdateStatus(false);
    }

    async function loadSystemUpdateStatus(forceRefresh) {
        const checkBtn = document.getElementById('btnCheckGithubUpdate');
        if (checkBtn && forceRefresh) checkBtn.disabled = true;
        try {
            const res = await api.get(
                '/api/v1/admin/system/update/status',
                forceRefresh ? { refresh: '1' } : null,
                { silent: !forceRefresh }
            );
            const d = (res && res.data) || {};
            renderSystemUpdateStatus(d);
            updateSidebarUpdateBadges(d);
            if (forceRefresh) {
                api.toast(
                    d.update_available
                        ? ('พบเวอร์ชันใหม่ v' + d.latest_version + ' บน GitHub')
                        : 'ระบบเป็นเวอร์ชันล่าสุดแล้ว (v' + (d.current_version || '-') + ')',
                    d.update_available ? 'info' : 'success'
                );
            }
        } catch (_) {
            const badge = document.getElementById('sysAppUpdateStatusBadge');
            if (badge) {
                badge.className = 'badge text-bg-danger';
                badge.textContent = 'ตรวจไม่สำเร็จ';
            }
        } finally {
            if (checkBtn) checkBtn.disabled = false;
        }
    }

    function renderSystemUpdateStatus(d) {
        const curEl = document.getElementById('sysAppCurrentVer');
        const latestEl = document.getElementById('sysAppLatestVer');
        const statusBadge = document.getElementById('sysAppUpdateStatusBadge');
        const repoMeta = document.getElementById('sysAppRepoMeta');
        const checkedAt = document.getElementById('sysAppCheckedAt');
        const releaseLink = document.getElementById('sysAppReleaseLink');
        const migBadge = document.getElementById('sysMigrationBadge');
        const migSummary = document.getElementById('sysMigrationSummary');
        const notesWrap = document.getElementById('sysReleaseNotesWrap');
        const notesName = document.getElementById('sysReleaseName');
        const notesBody = document.getElementById('sysReleaseNotesBody');
        const preflightRow = document.getElementById('sysPreflightRow');
        const cliBox = document.getElementById('sysCliFallbackBox');
        const applyBtn = document.getElementById('btnApplySystemUpdate');
        const migBtn = document.getElementById('btnRunDbMigrations');
        const migBtnCount = document.getElementById('sysPendingMigBtnCount');
        const rbBtn = document.getElementById('btnRollbackSystemUpdate');

        if (curEl) curEl.textContent = 'v' + String(d.current_version || '-');
        if (latestEl) latestEl.textContent = 'v' + String(d.latest_version || d.current_version || '-');
        if (repoMeta) repoMeta.textContent = String(d.github_repo || '');
        if (checkedAt) {
            checkedAt.textContent = 'ตรวจล่าสุด: ' + String(d.checked_at || '-') + (d.cached ? ' (cache)' : '');
        }
        if (releaseLink && d.html_url) {
            releaseLink.href = String(d.html_url);
            releaseLink.classList.remove('d-none');
        }

        const hasUpdate = Boolean(d.update_available);
        if (statusBadge) {
            if (d.check_error) {
                statusBadge.className = 'badge text-bg-warning text-dark';
                statusBadge.textContent = 'เช็ค GitHub ไม่ได้';
            } else if (hasUpdate) {
                statusBadge.className = 'badge text-bg-danger';
                statusBadge.textContent = 'มีเวอร์ชันใหม่!';
            } else {
                statusBadge.className = 'badge text-bg-success';
                statusBadge.textContent = 'ล่าสุดแล้ว';
            }
        }

        const mig = d.migrations || {};
        const pendingCount = Number(mig.pending_count || 0);
        const appliedCount = Number(mig.applied_count || 0);
        if (migBadge) {
            migBadge.className = pendingCount > 0 ? 'badge text-bg-warning text-dark' : 'badge text-bg-success';
            migBadge.textContent = pendingCount > 0 ? ('รออัปเดต ' + pendingCount + ' ไฟล์') : 'Up to date';
        }
        if (migSummary) {
            migSummary.textContent = 'รันแล้ว ' + appliedCount + ' / ' + Number(mig.total_files || 0) + ' ไฟล์';
        }

        if (notesWrap && notesBody) {
            const notes = String(d.release_notes || '').trim();
            if (notes) {
                if (notesName) notesName.textContent = String(d.release_name || d.tag_name || '');
                notesBody.textContent = notes;
                notesWrap.classList.remove('d-none');
            } else {
                notesWrap.classList.add('d-none');
            }
        }

        const pf = d.preflight || {};
        if (preflightRow) {
            const pills = [
                { ok: Boolean(pf.root_writable), label: 'สิทธิ์เขียนไฟล์' },
                { ok: Boolean(pf.git_available), label: 'Git พร้อมใช้' },
                { ok: Boolean(pf.zip_available), label: 'ZIP พร้อมใช้' },
            ];
            preflightRow.innerHTML =
                '<span class="text-body-secondary fw-semibold">Pre-flight:</span>' +
                pills.map(function (p) {
                    return '<span class="badge ' + (p.ok ? 'text-bg-success-subtle text-success border' : 'text-bg-secondary-subtle text-secondary border') + '">' +
                        '<i class="bi ' + (p.ok ? 'bi-check-circle-fill' : 'bi-dash-circle') + ' me-1"></i>' +
                        api.escapeHtml(p.label) + '</span>';
                }).join('') +
                (pf.recommended_method
                    ? '<span class="badge text-bg-light border text-body">โหมดอัปเดต: <code>' + api.escapeHtml(String(pf.recommended_method)) + '</code></span>'
                    : '');
        }

        if (cliBox) {
            cliBox.classList.toggle('d-none', Boolean(pf.can_one_click_update));
        }

        if (applyBtn) {
            applyBtn.classList.toggle('d-none', !(hasUpdate || pendingCount > 0));
            applyBtn.disabled = !pf.can_one_click_update;
        }
        if (migBtn) {
            migBtn.classList.toggle('d-none', pendingCount === 0);
            if (migBtnCount) migBtnCount.textContent = String(pendingCount);
        }

        const recentLogs = Array.isArray(d.recent_logs) ? d.recent_logs : [];
        if (rbBtn) {
            const hasBackup = recentLogs.some(function (r) { return Boolean(r.backup_path); });
            rbBtn.classList.toggle('d-none', !hasBackup);
        }

        const histWrap = document.getElementById('sysUpdateHistoryWrap');
        const histBody = document.getElementById('sysUpdateHistoryBody');
        if (histWrap && histBody) {
            if (recentLogs.length === 0) {
                histWrap.classList.add('d-none');
            } else {
                histWrap.classList.remove('d-none');
                histBody.innerHTML = recentLogs.map(function (r) {
                    const st = String(r.status || '');
                    const stCls = st === 'completed' ? 'text-bg-success' : (st === 'failed' ? 'text-bg-danger' : 'text-bg-secondary');
                    const mCount = Array.isArray(r.migrations_applied) ? r.migrations_applied.length : 0;
                    return '<tr>' +
                        '<td>#' + api.escapeHtml(String(r.id || '')) + '</td>' +
                        '<td class="font-monospace">v' + api.escapeHtml(String(r.from_version || '')) + ' &rarr; v' + api.escapeHtml(String(r.to_version || '')) + '</td>' +
                        '<td><code>' + api.escapeHtml(String(r.update_method || '')) + '</code></td>' +
                        '<td><span class="badge ' + stCls + '">' + api.escapeHtml(st) + '</span></td>' +
                        '<td>' + api.escapeHtml(String(mCount)) + '</td>' +
                        '<td class="text-body-secondary">' + api.escapeHtml(String(r.started_at || '')) + '</td>' +
                    '</tr>';
                }).join('');
            }
        }
    }

    async function handleApplySystemUpdate() {
        let confirmed = true;
        if (window.Swal && typeof window.Swal.fire === 'function') {
            const result = await window.Swal.fire({
                icon: 'warning',
                title: 'ยืนยันการอัปเดตระบบ?',
                text: 'ระบบจะสำรองข้อมูล, เปิด Maintenance Mode ชั่วคราว, อัปเดตโค้ดจาก GitHub และรัน Database Migration อัตโนมัติ',
                showCancelButton: true,
                confirmButtonText: 'ยืนยันอัปเดตตอนนี้',
                cancelButtonText: 'ยกเลิก',
            });
            confirmed = Boolean(result && result.isConfirmed);
        }
        if (!confirmed) return;

        const btn = document.getElementById('btnApplySystemUpdate');
        const spinner = document.getElementById('sysUpdateApplySpinner');
        const logBox = document.getElementById('sysUpdateLogBox');
        if (btn) btn.disabled = true;
        if (spinner) spinner.classList.remove('d-none');
        if (logBox) {
            logBox.classList.remove('d-none');
            logBox.textContent = 'กำลังดำเนินการอัปเดตระบบและฐานข้อมูล กรุณารอสักครู่...';
        }

        try {
            const res = await api.post('/api/v1/admin/system/update/apply', { confirm: true });
            const upd = (res && res.data && res.data.update) || {};
            if (logBox && Array.isArray(upd.logs)) {
                logBox.textContent = upd.logs.join('\n');
            }
            api.toast('อัปเดตระบบเรียบร้อยแล้ว (v' + (upd.to_version || '') + ')', 'success');
            if (res && res.data && res.data.status) {
                renderSystemUpdateStatus(res.data.status);
                updateSidebarUpdateBadges(res.data.status);
            } else {
                await loadSystemUpdateStatus(true);
            }
        } catch (err) {
            const detailLogs = err && err.details && err.details.update && Array.isArray(err.details.update.logs)
                ? err.details.update.logs.join('\n')
                : ((err && err.message) || 'การอัปเดตล้มเหลว');
            if (logBox) {
                logBox.classList.remove('d-none');
                logBox.textContent = detailLogs;
            }
        } finally {
            if (btn) btn.disabled = false;
            if (spinner) spinner.classList.add('d-none');
        }
    }

    async function handleRunDbMigrations() {
        const btn = document.getElementById('btnRunDbMigrations');
        if (btn) btn.disabled = true;
        try {
            const res = await api.post('/api/v1/admin/system/update/migrate', {});
            const applied = (res && res.data && res.data.migration && res.data.migration.applied) || [];
            api.toast('รัน Database Migration สำเร็จ ' + applied.length + ' ไฟล์', 'success');
            await loadSystemUpdateStatus(false);
        } catch (_) {
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function handleRollbackSystemUpdate() {
        let confirmed = true;
        if (window.Swal && typeof window.Swal.fire === 'function') {
            const result = await window.Swal.fire({
                icon: 'warning',
                title: 'ยืนยันการ Rollback เวอร์ชัน?',
                text: 'ระบบจะย้อนโค้ดกลับไปยัง commit ก่อนการอัปเดตครั้งล่าสุด',
                showCancelButton: true,
                confirmButtonText: 'ยืนยัน Rollback',
                cancelButtonText: 'ยกเลิก',
                confirmButtonColor: '#dc2626',
            });
            confirmed = Boolean(result && result.isConfirmed);
        }
        if (!confirmed) return;

        const btn = document.getElementById('btnRollbackSystemUpdate');
        if (btn) btn.disabled = true;
        try {
            const res = await api.post('/api/v1/admin/system/update/rollback', { confirm: true });
            api.toast((res && res.data && res.data.rollback && res.data.rollback.message) || 'Rollback สำเร็จ', 'success');
            await loadSystemUpdateStatus(true);
        } catch (_) {
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window, document);
