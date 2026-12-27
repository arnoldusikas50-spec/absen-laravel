/**
 * Attendance Mobile JavaScript
 * Dependencies: SweetAlert2, face-api.js
 */

const AbsensiApp = (function () {
    'use strict';

    // Configuration
    let config = {
        baseUrl: '',
        csrfToken: '',
        csrfName: 'csrf_test_name',
        // "Hari ini" dari server (appTimezone); diisi halaman lewat init.
        hariIni: '',
        endpoints: {
            history: '/presensi/history',
            myAttendance: '/presensi/my-attendance',
            myCorrections: '/presensi/my-corrections',
            koreksi: '/presensi/koreksi'
        }
    };

    // State
    let state = {
        izinKuota: null,
        isModelLoaded: false,
        koreksiRecords: {},
    };

    // Safe URL builder to prevent double or missing slashes
    function apiUrl(path) {
        if (!path) return config.baseUrl || '';
        if (/^https?:\/\//i.test(path)) return path;
        const base = (config.baseUrl || '').replace(/\/+$/, '');
        const cleanPath = String(path).replace(/^\/+/, '');
        return base ? (base + '/' + cleanPath) : ('/' + cleanPath);
    }

    // ── Helper DOM ringan (pengganti jQuery) ─────────────────────────
    const $id = (id) => document.getElementById(id);

    function setHtml(id, html) {
        const el = $id(id);
        if (el) el.innerHTML = html;
    }

    function setText(id, text) {
        const el = $id(id);
        if (el) el.textContent = text;
    }

    // Escape ringan untuk nama/teks dinamis di HTML riwayat & koreksi.
    function escHtml(s) {
        return escapeHtml(s);
    }

    // ── HTTP helpers (fetch, menggantikan jQuery.get/post/ajax) ──
    // getJson: resolve JSON pada respons OK, reject {status,responseJSON}.
    function getJson(url) {
        return fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((response) => response.text().then((text) => {
                let json = null;
                try { json = JSON.parse(text); } catch (e) {}
                if (response.ok && json !== null) return json;
                const err = new Error('HTTP ' + response.status);
                err.status = response.status;
                err.statusText = response.statusText;
                err.responseJSON = json;
                err.responseText = text;
                throw err;
            }));
    }

    // postForm: POST urlencoded → JSON. Serialisasi gaya jQuery: array → key[],
    // null/undefined → string kosong. Promise punya .done/.fail/.always dan
    // error membawa status/responseJSON.
    function postForm(url, data) {
        const body = new URLSearchParams();
        Object.entries(data || {}).forEach(([k, v]) => {
            if (v === undefined || v === null) { body.append(k, ''); return; }
            if (Array.isArray(v)) { v.forEach((item) => body.append(k + '[]', item)); return; }
            body.append(k, v);
        });
        const real = fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: body,
        }).then((response) => response.text().then((text) => {
            let json = null;
            try { json = JSON.parse(text); } catch (e) {}
            if (response.ok && json !== null) return json;
            const err = new Error('HTTP ' + response.status);
            err.status = response.status;
            err.statusText = response.statusText;
            err.responseJSON = json;
            err.responseText = text;
            throw err;
        })).catch((err) => {
            if (err && err.status !== undefined) throw err;
            const net = new Error('Network Error');
            net.status = 0;
            net.statusText = 'error';
            throw net;
        });
        real.done = (fn) => { real.then((v) => fn(v), () => {}); return real; };
        return real;
    }

    // Initialize
    function init(options) {
        Object.assign(config, options);
        if (config.baseUrl) {
            config.baseUrl = config.baseUrl.replace(/\/+$/, '');
        }
        if (config.endpoints) {
            for (const k in config.endpoints) {
                if (typeof config.endpoints[k] === 'string') {
                    config.endpoints[k] = '/' + config.endpoints[k].replace(/^\/+/, '');
                }
            }
        }

        bindEvents();
        // Pre-load models if possible
        loadFaceModels();
        fetchWfhQuota();
        fetchIzinKuota();
    }
    async function fetchWfhQuota() {
        try {
            const res = await getJson(apiUrl('/presensi/wfh-quota'));
            if (res.status && res.data) {
                const container = $id('wfhCheckContainer');
                const quotaText = $id('wfhQuotaText');
                const checkbox = $id('wfhCheck');
                if (container) {
                    if (res.data.wfh_enabled && res.data.wfh_remaining > 0 && !res.data.already_checked_in) {
                        container.style.display = '';
                        if (checkbox) checkbox.disabled = false;
                        if (quotaText) quotaText.textContent = 'Sisa kuota: ' + res.data.wfh_remaining + '/' + res.data.wfh_max + ' bulan ini';
                    } else if (!res.data.wfh_enabled) {
                        container.style.display = 'none';
                    } else if (res.data.already_checked_in) {
                        container.style.display = '';
                        if (checkbox) checkbox.disabled = true;
                        if (quotaText) {
                            quotaText.textContent = res.data.today_is_wfh
                                ? 'Sudah absen WFH hari ini'
                                : 'Sudah absen hari ini (non-WFH)';
                        }
                        if (res.data.today_is_wfh && checkbox) checkbox.checked = true;
                    } else {
                        container.style.display = '';
                        if (checkbox) checkbox.disabled = true;
                        if (quotaText) quotaText.textContent = 'Kuota WFH habis bulan ini';
                    }
                }
            }
        } catch (e) {
            console.warn('Failed to fetch WFH quota:', e);
        }
    }

    // Library face-api dimuat malas (halaman utama ringan): muat script-nya dulu
    // bila global `faceapi` belum ada, agar kedua jalur (bundle ini & FaceScan inline)
    // tidak bergantung pada tag <script> eager di Blade.
    function ensureFaceApi(base) {
        if (window.faceapi) return Promise.resolve();
        return new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = base + '/js/face-api.min.js';
            s.onload = () => resolve();
            s.onerror = () => reject(new Error('Library face-api gagal dimuat'));
            document.head.appendChild(s);
        });
    }

    async function loadFaceModels() {
        if (state.isModelLoaded) return;

        let base = (config.assetsUrl || (config.baseUrl ? config.baseUrl.replace(/\/+$/, '') + '/assets' : '/assets')).replace(/\/+$/, '');
        base = base.replace(/\/index\.php\/?/i, '');
        try {
            await ensureFaceApi(base);
        } catch (e) {
            console.error('All FaceAPI Sources Failed', e);
            return;
        }
        const localUrl = base + '/models';
        const cdnUrl = 'https://justadudewhohacks.github.io/face-api.js/models';

        // Try local first (faster, works offline), then CDN as fallback
        try {
            await Promise.all([
                faceapi.nets.tinyFaceDetector.loadFromUri(localUrl),
                faceapi.nets.faceLandmark68Net.loadFromUri(localUrl),
                faceapi.nets.faceRecognitionNet.loadFromUri(localUrl)
            ]);
            console.log("FaceAPI Models Loaded (Local)");
            state.isModelLoaded = true;
        } catch (e) {
            console.warn("Local FaceAPI Load Failed, trying CDN...", e);
            try {
                await Promise.all([
                    faceapi.nets.tinyFaceDetector.loadFromUri(cdnUrl),
                    faceapi.nets.faceLandmark68Net.loadFromUri(cdnUrl),
                    faceapi.nets.faceRecognitionNet.loadFromUri(cdnUrl)
                ]);
                console.log("FaceAPI Models Loaded (CDN)");
                state.isModelLoaded = true;
            } catch (ex) {
                console.error("All FaceAPI Sources Failed", ex);
            }
        }
    }

    // Delegasi event: cari elemen yang cocok dari target event ke atas.
    function onDelegated(eventName, selector, handler) {
        document.addEventListener(eventName, function (e) {
            const el = e.target instanceof Element ? e.target.closest(selector) : null;
            if (el) handler.call(el, e);
        });
    }

    // Bind Events
    function bindEvents() {
        // Tab navigation
        onDelegated('click', '[data-tab]', function () {
            bukaTab(this.dataset.tab);
        });

        // Attendance Button (Main & Nav)
        onDelegated('click', '#btn-absen', function () {
            handleScanClick();
        });
        onDelegated('click', '#nav-btn-absen', function (e) {
            e.preventDefault();
            handleScanClick();
        });

        // "Sampai Tanggal" ikut mengunci "Mulai Tanggal" agar rentang mundur
        // tidak bisa dipilih, tanpa melonggarkan batas bawah dari server.
        onDelegated('change', '#izinTglMulai', function () {
            const selesai = $id('izinTglSelesai');
            if (!selesai) return;
            const batasServer = this.getAttribute('min') || '';
            const mulai = this.value || '';
            const batas = mulai && mulai > batasServer ? mulai : batasServer;
            selesai.setAttribute('min', batas);
            if (selesai.value && selesai.value < batas) selesai.value = '';
        });

        // "Coba lagi" pada state gagal-muat (riwayat & koreksi).
        onDelegated('click', '[data-muat-history]', function (e) {
            e.preventDefault();
            loadHistory();
        });
        onDelegated('click', '[data-muat-koreksi]', function (e) {
            e.preventDefault();
            loadKoreksiData();
        });

        // Form koreksi: ganti tanggal/field → render ulang opsi jenis dan
        // kotak "Nilai tercatat".
        onDelegated('change', '#koreksiAttendanceId', function () {
            perbaruiFormKoreksi();
        });
        onDelegated('change', '#formKoreksi [name="field_name"]', function () {
            perbaruiFormKoreksi();
        });
    }

    // Tab Management: manajer tab halaman /presensi adalah window.showTab
    // (didefinisikan di absen_mobile.php). Dulu modul ini punya showTab
    // sendiri, sehingga satu ketukan pada grid aksi menjalankan dua manajer:
    // data tab (riwayat/koreksi) dimuat dua kali dan animasi halaman tidak
    // pernah terlihat.
    function bukaTab(tab) {
        if (typeof window.showTab === 'function') {
            window.showTab(tab);
        }
    }


    function handleScanClick() {
        // Satu-satunya pintu absen di halaman mobile adalah modul FaceScan.
        if (window.FaceScan && typeof window.FaceScan.open === 'function') {
            window.FaceScan.open();
            return;
        }
        showAlert('error', 'Face Scan Tidak Tersedia', 'Muat ulang halaman lalu coba lagi.');
    }


    // History Functions

    /**
     * Riwayat gagal dimuat (status false ATAU network fail). Tanpa varian
     * network, spinner #history-loading tertinggal selamanya karena callback
     * sukses tidak pernah terpanggil.
     */
    function riwayatGagalMuat() {
        $id('history-loading')?.classList.add('hidden');
        setHtml('history-list', '<div class="text-center py-5 text-slate-400">'
            + '<i class="bi bi-cloud-slash text-3xl mb-2 block"></i>'
            + '<div class="text-[13px]">Gagal memuat riwayat absensi.</div>'
            + '<button type="button" class="mt-1.5 text-[13px] font-bold text-blue-600 underline" data-muat-history>Coba lagi</button>'
            + '</div>');
        $id('history-data')?.classList.remove('hidden');
    }

    function loadHistory() {
        $id('history-loading')?.classList.remove('hidden');
        $id('history-data')?.classList.add('hidden');

        getJson(apiUrl(config.endpoints.history)).then((res) => {
            $id('history-loading')?.classList.add('hidden');
            if (!res || !res.status) {
                riwayatGagalMuat();
                return;
            }

            $id('history-data')?.classList.remove('hidden');
            const stats = res.data.stats;
            const records = res.data.week;
            const disciplineRank = res.data.discipline_rank;

            // Render Stats
            renderStats(stats, disciplineRank);

            // Render Calendar
            if (res.data.calendar && res.data.calendar.length > 0) {
                renderCalendar(res.data.calendar);
            }

            // Render List
            renderHistoryList(records);
        }).catch(riwayatGagalMuat);
    }

    function renderStats(stats, disciplineRank) {
        let disciplineHtml = '';
        if (disciplineRank && typeof disciplineRank.rank !== 'undefined' && disciplineRank.rank !== null) {
            const rank = parseInt(disciplineRank.rank, 10) || 0;
            const total = parseInt(disciplineRank.total, 10) || 0;
            const score = (disciplineRank.score !== undefined && disciplineRank.score !== null) ? Number(disciplineRank.score) : 0;
            const ontime = parseInt(disciplineRank.ontime, 10) || 0;
            const late = parseInt(disciplineRank.late, 10) || 0;
            const datangAwal = parseInt(disciplineRank.datang_awal || 0);

            disciplineHtml = `
            <div class="col-span-2">
                <div class="stat-card rank-card rounded-2xl bg-gradient-to-br from-white via-indigo-50/20 to-blue-50/30 p-4 border border-blue-100/80 shadow-sm hover:border-blue-300 transition cursor-pointer" onclick="showTab('ranking')">
                    <div class="flex items-center justify-between gap-2 mb-2">
                        <div class="flex items-center gap-1.5 min-w-0 text-xs font-bold text-slate-700 leading-tight">
                            <span class="w-6 h-6 rounded-lg bg-amber-50 text-amber-500 flex items-center justify-center text-xs shrink-0">
                                <i class="bi bi-trophy-fill"></i>
                            </span>
                            <span>Ranking Kedisiplinan</span>
                            <i class="bi bi-info-circle text-slate-400 text-[11px] shrink-0" title="Berdasarkan kedisiplinan & ketepatan waktu"></i>
                        </div>
                        <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-emerald-50 px-[0.6rem] py-[0.2rem] text-[0.68rem] font-bold tracking-[0.015em] text-emerald-700 border border-emerald-200/80 shrink-0">
                            Top Performance
                        </span>
                    </div>
                    <div class="flex items-baseline justify-between mt-1">
                        <div class="flex items-baseline gap-1.5">
                            <span class="text-3xl font-black text-blue-600 tracking-tight">#${rank}</span>
                            <span class="text-xs font-semibold text-slate-400">/ ${total} Guru</span>
                        </div>
                        <div class="text-right">
                            <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Skor Disiplin</div>
                            <div class="text-base font-black text-slate-800">${score.toFixed(1)}</div>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-2 mt-3 pt-3 border-t border-slate-100 text-xs">
                        <div class="bg-white/90 rounded-xl p-2.5 border border-slate-100 shadow-2xs">
                            <div class="text-[10px] text-slate-400 font-semibold uppercase">Awal Datang</div>
                            <div class="font-extrabold text-slate-700 flex items-center gap-1 mt-0.5 text-xs">
                                <i class="bi bi-star-fill text-amber-500"></i> ${datangAwal} Menit
                            </div>
                        </div>
                        <div class="bg-white/90 rounded-xl p-2.5 border border-slate-100 shadow-2xs text-right">
                            <div class="text-[10px] text-slate-400 font-semibold uppercase">Detail Kehadiran</div>
                            <div class="font-extrabold text-slate-700 mt-0.5 text-xs">
                                <span class="text-emerald-600">${ontime} Tepat</span> • <span class="text-rose-500">${late} Telat</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`;
        } else {
            disciplineHtml = `
            <div class="col-span-2">
                <div class="stat-card rounded-2xl bg-white p-4 border border-slate-100 shadow-sm text-center">
                    <div class="text-xs font-bold text-slate-500 mb-1">Ranking Kedisiplinan</div>
                    <div class="text-xs text-slate-400 py-1">Data belum tersedia bulan ini</div>
                </div>
            </div>`;
        }

        const statsHtml = `
        <div class="grid grid-cols-2 gap-3">
            <!-- 1. Persentase Kehadiran -->
            <div class="col-span-2">
                <div class="stat-card rounded-2xl bg-white p-4 border border-slate-100 shadow-sm">
                    <div class="flex justify-between items-start gap-2 mb-2">
                        <div class="min-w-0">
                            <span class="stat-label text-xs font-bold text-slate-500 flex items-center gap-1.5 mb-1 leading-tight">
                                <i class="bi bi-calendar-check text-brand-600 shrink-0"></i>
                                Kehadiran (Bulan Ini)
                            </span>
                            <div class="stat-value text-3xl font-black text-slate-800 tracking-tight">${stats.percentage}%</div>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="inline-flex items-center gap-1 whitespace-nowrap bg-emerald-50 text-emerald-700 border border-emerald-200/80 rounded-full px-2.5 py-1 text-xs font-bold shadow-2xs">
                                <i class="bi bi-check2-circle"></i> ${stats.hadir} Hari Hadir
                            </span>
                        </div>
                    </div>
                    <div class="progress-m3 w-full bg-slate-100 rounded-full h-2.5 overflow-hidden mt-3">
                        <div class="progress-m3-bar bg-gradient-to-r from-emerald-500 to-teal-500 h-2.5 rounded-full transition-all duration-500" style="width: ${Math.min(100, Math.max(0, stats.percentage))}%;"></div>
                    </div>
                    <div class="flex justify-between items-center mt-2 text-[11px] text-slate-400 font-medium">
                        <span>Target: 100%</span>
                        <span>${stats.percentage >= 90 ? 'Sangat Baik' : (stats.percentage >= 75 ? 'Cukup' : 'Perlu Ditingkatkan')}</span>
                    </div>
                </div>
            </div>
            
            <!-- 2. Terlambat -->
            <div>
                <div class="stat-card rounded-2xl bg-gradient-to-br from-white to-rose-50/40 p-3.5 border border-rose-100/70 shadow-sm">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="stat-label text-xs font-bold text-slate-500">Terlambat</span>
                        <span class="w-7 h-7 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center text-xs">
                            <i class="bi bi-alarm"></i>
                        </span>
                    </div>
                    <div class="stat-value text-2xl font-black text-rose-600 tracking-tight">${stats.telat_kali}<span class="text-xs font-bold text-slate-400 ms-0.5">x</span></div>
                    <div class="stat-sub text-[11px] font-medium text-slate-500 mt-1 truncate">
                        ${stats.telat_menit > 0 ? `<span class="text-rose-600 font-bold"><i class="bi bi-exclamation-circle-fill"></i> ${stats.telat_menit} Menit</span>` : '<span class="text-emerald-600 font-semibold"><i class="bi bi-check-circle-fill"></i> Luar biasa! 0m</span>'}
                    </div>
                </div>
            </div>
            
            <!-- 3. Dinas Luar -->
            <div>
                <div class="stat-card rounded-2xl bg-gradient-to-br from-white to-sky-50/40 p-3.5 border border-sky-100/70 shadow-sm">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="stat-label text-xs font-bold text-slate-500">Dinas Luar</span>
                        <span class="w-7 h-7 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center text-xs">
                            <i class="bi bi-briefcase"></i>
                        </span>
                    </div>
                    <div class="stat-value text-2xl font-black text-sky-600 tracking-tight">${stats.dinas}<span class="text-xs font-bold text-slate-400 ms-0.5">hari</span></div>
                    <div class="stat-sub text-[11px] font-medium text-slate-500 mt-1 truncate">
                        Hari aktif dinas
                    </div>
                </div>
            </div>

            <!-- 4. Izin & Cuti -->
            <div class="col-span-2">
                <div class="stat-card rounded-2xl bg-white p-3.5 border border-slate-100 shadow-sm hover:border-emerald-200 transition cursor-pointer" onclick="showTab('izin')">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 border border-amber-100 flex items-center justify-center shrink-0">
                            <i class="bi bi-calendar-minus text-lg"></i>
                        </div>
                        <div class="min-w-0 grow">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Izin & Cuti</span>
                            <div class="font-extrabold text-sm text-slate-800">${stats.izin_hari} Hari Terpakai</div>
                        </div>
                        <div class="text-xs font-semibold text-brand-600 flex items-center gap-0.5 bg-brand-50 px-2.5 py-1 rounded-xl">
                            <span>Kelola</span>
                            <i class="bi bi-chevron-right text-[10px]"></i>
                        </div>
                    </div>
                </div>
            </div>
            
            ${disciplineHtml}
        </div>`;
        setHtml('history-stats', statsHtml);
    }

    function renderCalendar(calendarData) {
        const today = witaYMD();
        const dayNames = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

        let html = '';
        dayNames.forEach(d => {
            html += `<div class="cal-day-header">${d}</div>`;
        });

        if (calendarData.length > 0) {
            const firstDate = new Date(calendarData[0].date);
            const firstDayOfWeek = firstDate.getDay();

            for (let i = 0; i < firstDayOfWeek; i++) {
                html += '<div class="cal-day" style="background:transparent;border-color:transparent" aria-hidden="true"></div>';
            }

            const statusLabels = {
                present: 'Hadir', late: 'Telat', dinas: 'Dinas Luar',
                holiday: 'Libur', alpha: 'Alpha', none: 'Belum ada data', future: 'Tanggal mendatang'
            };

            calendarData.forEach(day => {
                const isToday = day.date === today ? 'today' : '';
                let style = '';
                let extraClass = '';

                if (isToday) {
                    // Today handled by CSS class .today
                } else if (day.status !== 'none' && day.status !== 'future') {
                    // Light colored background for presence status
                    const bgColor = day.color || '#e2e8f0';
                    style = `background-color: ${bgColor}22; color: ${bgColor};`; // 22 is ~13% opacity in hex
                    extraClass = 'has-status';
                } else if (day.status === 'future') {
                    style = 'background: transparent; color: #cbd5e1; font-weight: 400;';
                }

                const label = statusLabels[day.status] || day.status;
                html += `<div class="cal-day ${isToday} ${extraClass}" style="${style}" title="${day.date} — ${label}">${day.day}</div>`;
            });
        }

        setHtml('history-calendar', html);
    }

    // Jam bisa datang sebagai "HH:MM:SS" atau "YYYY-MM-DD HH:MM:SS"; tanggal nol dianggap kosong
    function fmtJam(value) {
        if (!value) return '-';
        const str = String(value).trim();
        if (!str || str.indexOf('0000-00-00') === 0) return '-';
        const parts = str.split(' ');
        return (parts.length > 1 ? parts[1] : parts[0]).substr(0, 5);
    }

    // "2026-10-28" → "Sen, 28 Okt" (diparse manual agar tidak bergeser karena zona waktu)
    function fmtTglShort(tgl) {
        const raw = String(tgl || '');
        const parts = raw.split('-');
        if (parts.length < 3) return raw || '-';
        const d = new Date(+parts[0], +parts[1] - 1, +parts[2]);
        if (isNaN(d.getTime())) return raw;
        return d.toLocaleDateString('id-ID', { weekday: 'short', day: 'numeric', month: 'short' });
    }

    function renderHistoryList(records) {
        if (!records || records.length === 0) {
            setHtml('history-list', '<div class="text-center py-4 text-slate-400 text-[13px]">Belum ada riwayat minggu ini.</div>');
            return;
        }

        let listHtml = '<div class="mt-4"><h6 class="font-bold text-[11px] uppercase tracking-wider text-slate-400 px-1 mb-2">Riwayat Absensi Terakhir</h6>';
        records.forEach(r => {
            let badge = 'bg-emerald-50 text-emerald-700 border-emerald-200';
            let dot = '#10b981';
            let text = 'Tepat Waktu';
            const st = r.status_masuk || '';
            if (st === 'LATE') {
                badge = 'bg-amber-50 text-amber-700 border-amber-200';
                dot = '#f59e0b';
                text = 'Terlambat ' + (r.telat_menit || 0) + 'm';
            } else if (st.indexOf('DINAS') !== -1) {
                badge = 'bg-sky-50 text-sky-700 border-sky-200';
                dot = '#0284c7';
                text = 'Dinas';
            } else if (st.indexOf('IZIN') !== -1 || st.indexOf('IJIN') !== -1) {
                badge = 'bg-purple-50 text-purple-700 border-purple-200';
                dot = '#7c3aed';
                text = 'Izin';
            } else if (st === 'SAKIT') {
                badge = 'bg-rose-50 text-rose-700 border-rose-200';
                dot = '#e11d48';
                text = 'Sakit';
            } else if (st.indexOf('ALPHA') !== -1 || st === 'ABSEN') {
                badge = 'bg-red-50 text-red-700 border-red-200';
                dot = '#ef4444';
                text = 'Alpha';
            }

            listHtml += `
                <div class="activity-card">
                    <span class="self-start mt-2 h-2 w-2 shrink-0 rounded-full" style="background:${dot}"></span>
                    <div class="grow min-w-0">
                        <div class="flex justify-between items-center gap-2">
                            <div class="font-bold text-base truncate">${escHtml(fmtTglShort(r.tgl))}</div>
                            <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full px-[0.6rem] py-[0.2rem] text-[0.68rem] font-bold tracking-[0.015em] ${badge} shrink-0" style="font-size:0.7rem">${text}</span>
                        </div>
                        <div class="text-slate-400 text-[13px] mt-1">
                            Masuk: ${fmtJam(r.jam_masuk)}
                            | Pulang: ${fmtJam(r.jam_pulang)}
                        </div>
                    </div>
                </div>`;
        });
        listHtml += '</div>';
        setHtml('history-list', listHtml);
    }

    // Koreksi Functions

    /**
     * Pesan di bawah pemilih tanggal koreksi. Tanpa ini, permintaan yang
     * gagal membuat dropdown membeku pada "Memuat data..." dan guru tidak
     * punya jalan keluar sama sekali.
     */
    function koreksiPesanMuat(teks, kosong) {
        const pesan = $id('koreksiMuatPesan');
        if (!pesan) return;
        if (!teks) {
            pesan.classList.add('hidden');
            pesan.innerHTML = '';
            return;
        }
        pesan.classList.remove('hidden');
        pesan.innerHTML =
            '<i class="bi bi-' + (kosong ? 'inbox' : 'cloud-slash') + ' me-1 opacity-60"></i>' + escHtml(teks) +
            (kosong ? '' : ' <button type="button" class="font-bold text-blue-600 underline" data-muat-koreksi>Coba lagi</button>');
    }

    function labelFieldKoreksi(f) {
        return f === 'jam_masuk' ? 'masuk' : 'pulang';
    }

    /**
     * Status koreksi per field untuk baris absensi terpilih, atau null bila
     * belum ada pilihan. Dipakai untuk men-disable opsi "Jenis Koreksi" dan
     * menampilkan nilai lama.
     */
    function koreksiTerpilih() {
        const sel = $id('koreksiAttendanceId');
        const fieldSel = document.querySelector('#formKoreksi [name="field_name"]');
        if (!sel || !sel.value || !fieldSel || !fieldSel.value) return null;
        const rec = state.koreksiRecords[sel.value];
        if (!rec) return null;
        return { rec: rec, field: fieldSel.value };
    }

    /**
     * Render ulang opsi "Jenis Koreksi" (disable field yang sudah punya
     * koreksi pending/approved) dan kotak "Nilai saat ini".
     */
    function perbaruiFormKoreksi() {
        const fieldSel = document.querySelector('#formKoreksi [name="field_name"]');
        const info = $id('koreksiNilaiLama');
        const terpilih = koreksiTerpilih();

        if (fieldSel) {
            const fields = terpilih
                ? (Array.isArray(terpilih.rec.koreksi_fields) ? terpilih.rec.koreksi_fields : [])
                : [];
            Array.prototype.forEach.call(fieldSel.options, function (opt) {
                const f = opt.value;
                const sudah = fields.indexOf(f) !== -1;
                opt.disabled = sudah;
                opt.textContent = (f === 'jam_masuk' ? 'Jam Masuk' : 'Jam Pulang')
                    + (sudah ? ' (sudah dikoreksi)' : '');
            });
            // Bila field terpilih sekarang disabled, pindah ke yang masih bisa.
            if (fieldSel.selectedOptions.length && fieldSel.selectedOptions[0].disabled) {
                const next = Array.prototype.find.call(fieldSel.options, function (o) { return !o.disabled && o.value; });
                if (next) fieldSel.value = next.value;
            }
        }

        if (!info) return;
        if (!terpilih) {
            info.classList.add('hidden');
            info.innerHTML = '';
            return;
        }
        const nilaiLama = terpilih.field === 'jam_masuk' ? terpilih.rec.jam_masuk : terpilih.rec.jam_pulang;
        const sudah = (terpilih.rec.koreksi_fields || []).indexOf(terpilih.field) !== -1;
        info.classList.remove('hidden');
        info.innerHTML =
            '<i class="bi bi-clock-history me-1 opacity-60"></i>' +
            'Nilai tercatat: <b>' + escHtml(fmtJam(nilaiLama)) + '</b>' +
            (sudah ? ' <span class="text-amber-600">— field ini sudah punya koreksi aktif</span>' : '');
    }

    function muatTanggalKoreksi() {
        const sel = $id('koreksiAttendanceId');
        if (!sel) return;
        sel.disabled = true;
        sel.innerHTML = '<option value="">Memuat data...</option>';
        koreksiPesanMuat('', true);
        state.koreksiRecords = {};

        const gagal = function () {
            sel.disabled = true;
            sel.innerHTML = '<option value="">—</option>';
            koreksiPesanMuat('Gagal memuat daftar absensi yang bisa dikoreksi.');
        };

        getJson(apiUrl(config.endpoints.myAttendance)).then((res) => {
            if (!res || !res.status || !Array.isArray(res.data)) {
                gagal();
                return;
            }

            // Tanggal acuan dari server (appTimezone); jam perangkat hanya
            // dipakai bila nilai server belum tersedia.
            const today = config.hariIni || new Date().toLocaleDateString('en-CA');
            let options = '<option value="">-- Pilih Tanggal --</option>';
            let adaYangBisa = false;

            res.data.forEach(r => {
                state.koreksiRecords[r.id] = r;

                // Cast 'date' bisa terserialisasi sebagai ISO datetime —
                // pangkas ke YYYY-MM-DD untuk label & pembanding "Hari Ini".
                const tgl = String(r.tgl || '').substr(0, 10);
                const fields = Array.isArray(r.koreksi_fields) ? r.koreksi_fields : [];
                const terlindungi = r.bisa_dikoreksi === false;
                const semuaTerpakai = fields.indexOf('jam_masuk') !== -1
                    && fields.indexOf('jam_pulang') !== -1;
                const disabled = terlindungi || semuaTerpakai;
                if (!disabled) adaYangBisa = true;

                let label = fmtTglShort(tgl)
                    + ' • Masuk ' + fmtJam(r.jam_masuk)
                    + ' • Pulang ' + fmtJam(r.jam_pulang);
                if (tgl === today) label += ' (Hari Ini)';
                if (terlindungi) {
                    label += ' — Izin/Dinas, tidak bisa dikoreksi';
                } else if (fields.length) {
                    label += ' (' + fields.map(labelFieldKoreksi).join(' & ') + ' sudah dikoreksi)';
                }

                options += '<option value="' + r.id + '"' + (disabled ? ' disabled' : '') + '>'
                    + escHtml(label) + '</option>';
            });
            sel.disabled = false;
            sel.innerHTML = options;
            perbaruiFormKoreksi();

            if (!res.data.length) {
                koreksiPesanMuat('Belum ada absensi yang bisa dikoreksi.', true);
            } else if (!adaYangBisa) {
                koreksiPesanMuat('Semua absensi 30 hari terakhir sudah dikoreksi atau berstatus izin/dinas.', true);
            }
        }).catch(gagal);
    }

    function muatRiwayatKoreksi() {
        // Load corrections history
        getJson(apiUrl(config.endpoints.myCorrections)).then((res) => {
            if (res.status && res.data && res.data.length > 0) {
                let html = '';
                res.data.forEach(c => {
                    let badgeClass = 'bg-amber-100 text-amber-500';
                    let dotColor = '#f59e0b';
                    let statusLabel = 'Menunggu';

                    if (c.status === 'approved') {
                        badgeClass = 'bg-emerald-100 text-emerald-500';
                        dotColor = '#10b981';
                        statusLabel = 'Disetujui';
                    } else if (c.status === 'rejected') {
                        badgeClass = 'bg-red-100 text-red-500';
                        dotColor = '#ef4444';
                        statusLabel = 'Ditolak';
                    }

                    const tglParsed = c.tgl ? fmtTglShort(String(c.tgl).substr(0, 10)) : '—';
                    const fieldLabel = c.field_name === 'jam_masuk' ? 'Jam Masuk' : 'Jam Pulang';
                    const diprosesPada = (c.status !== 'pending' && c.processed_at)
                        ? fmtTglShort(String(c.processed_at).substr(0, 10))
                        : '';

                    html += `
                    <div class="activity-card m3-card-elevated mb-3 shadow-none border-0" style="background: var(--m3-surface);">
                        <div class="grow min-w-0">
                            <div class="flex justify-between items-start gap-2 mb-2">
                                <div class="min-w-0">
                                    <div class="font-bold truncate" style="font-size: 13px;">${tglParsed}</div>
                                    <div class="text-blue-600 font-bold uppercase" style="font-size: 11px;">${fieldLabel}</div>
                                </div>
                                <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full px-[0.6rem] py-[0.2rem] text-[0.68rem] font-bold tracking-[0.015em] ${badgeClass} shrink-0" style="font-size: 10px;">${statusLabel}</span>
                            </div>
                            <div class="flex items-center gap-2 p-2 rounded-xl bg-slate-100 mb-2">
                                <div class="text-slate-400 text-[13px] line-through">${escHtml(fmtJam(c.old_value))}</div>
                                <i class="bi bi-arrow-right text-slate-400 text-[13px] shrink-0"></i>
                                <div class="font-bold text-blue-600">${escHtml(fmtJam(c.new_value))}</div>
                            </div>
                            <div class="text-slate-400 text-[11px] leading-snug" style="overflow-wrap: anywhere;">
                                <i class="bi bi-chat-left-text me-1 opacity-50"></i> "${escHtml(c.reason)}"
                            </div>
                            ${c.admin_note ? `
                            <div class="mt-1.5 text-[11px] leading-snug ${c.status === 'rejected' ? 'text-red-500' : 'text-slate-400'}" style="overflow-wrap: anywhere;">
                                <i class="bi bi-info-circle me-1 opacity-60"></i>${escHtml(c.admin_note)}
                            </div>` : ''}
                            ${diprosesPada ? `
                            <div class="mt-1 text-[10.5px] text-slate-400">
                                <i class="bi bi-check2-circle me-1 opacity-50"></i>Diproses ${diprosesPada}
                            </div>` : ''}
                        </div>
                    </div>`;
                });
                setHtml('my-corrections-list', html);
            } else if (res && res.status && Array.isArray(res.data)) {
                setHtml('my-corrections-list', `
                    <div class="text-center py-5 opacity-50">
                        <i class="bi bi-clipboard-x text-4xl mb-3 block"></i>
                        <div class="text-[13px]">Belum ada riwayat pengajuan koreksi</div>
                    </div>
                `);
            } else {
                koreksiListGagal();
            }
        }).catch(koreksiListGagal);
    }

    /**
     * Riwayat koreksi gagal dimuat. Dulu bagian ini tidak ditangani sama
     * sekali: tab membuka ruang kosong tanpa penjelasan maupun percobaan lagi.
     */
    function koreksiListGagal() {
        setHtml('my-corrections-list', `
            <div class="text-center py-5 opacity-70">
                <i class="bi bi-cloud-slash text-3xl mb-2 block"></i>
                <div class="text-[13px]">Gagal memuat riwayat pengajuan koreksi.</div>
                <button type="button" class="mt-1.5 text-[13px] font-bold text-blue-600 underline" data-muat-koreksi>Coba lagi</button>
            </div>
        `);
    }

    function loadKoreksiData() {
        muatTanggalKoreksi();
        muatRiwayatKoreksi();
    }

    function submitKoreksi() {
        const form = $id('formKoreksi');
        if (!form) return;
        const attendanceId = $id('koreksiAttendanceId')?.value;
        const fieldName = form.querySelector('[name="field_name"]')?.value;
        const newValue = form.querySelector('[name="new_value"]')?.value;
        const reason = form.querySelector('[name="reason"]')?.value;
        const btn = $id('btnSubmitKoreksi');

        if (!attendanceId || !fieldName || !newValue || !reason) {
            showAlert('error', 'Error', 'Semua field harus diisi');
            return;
        }
        if (reason.trim().length < 5) {
            showAlert('warning', 'Alasan Terlalu Singkat', 'Jelaskan alasan koreksi minimal 5 karakter agar admin bisa menilai.');
            return;
        }

        // Cegah nilai yang sama dengan data tercatat — server juga menolak,
        // tapi lebih baik tidak usah menunggu respon.
        const terpilih = koreksiTerpilih();
        if (terpilih && terpilih.field === fieldName) {
            const nilaiLama = terpilih.field === 'jam_masuk' ? terpilih.rec.jam_masuk : terpilih.rec.jam_pulang;
            if (fmtJam(nilaiLama) === fmtJam(newValue)) {
                showAlert('warning', 'Tidak Ada Perubahan', 'Jam baru sama dengan jam yang tercatat saat ini.');
                return;
            }
        }

        showLoading('Mengirim...');
        if (btn) btn.disabled = true;

        const data = {
            attendance_id: attendanceId,
            field_name: fieldName,
            new_value: newValue,
            reason: reason
        };
        data[config.csrfName] = config.csrfToken;

        const selesai = function () { if (btn) btn.disabled = false; };

        postForm(apiUrl(config.endpoints.koreksi), data).then(function (res) {
            selesai();
            if (res && res.status) {
                showAlert('success', 'Berhasil', res.message);
                form.reset();
                loadKoreksiData();
            } else {
                showAlert('error', 'Gagal', (res && res.message) || 'Pengajuan gagal dikirim.');
            }
        }).catch(function (err) {
            // Dulu request gagal (jaringan/500) membuat dialog loading
            // Swal tidak pernah tertutup dan guru tidak tahu apa-apa.
            selesai();
            const pesan = (err && err.responseJSON && err.responseJSON.message)
                || (err && err.status ? 'Server merespons ' + err.status : 'Koneksi bermasalah. Periksa internet lalu coba lagi.');
            showAlert('error', 'Gagal Mengirim', pesan);
        });
    }

    // Izin Functions
    function submitIzin() {
        const form = document.getElementById('formIzin');
        const formData = new FormData(form);

        // Get values for validation
        const jenis = formData.get('jenis');
        const kategoriCuti = formData.get('kategori_cuti') || '';
        const tglMulai = formData.get('tgl_mulai');
        const tglSelesai = formData.get('tgl_selesai');
        const bukti = formData.get('bukti');

        // Pengajuan tidak boleh mundur, dan cuti biasa butuh beberapa hari
        // maju. Batasnya dirender server (hari ini versi appTimezone), jadi
        // jam/tanggal perangkat tidak ikut menentukan; server menolak ulang
        // sebagai penjaga.
        const batas = batasIzin(jenis, kategoriCuti);
        const cutiMepet = jenis === 'cuti' && butuhMajuCuti(kategoriCuti) && tglMulai && tglMulai < batas;
        if (!tglMulai) {
            showAlert('warning', 'Tanggal Belum Diisi', 'Tentukan tanggal mulai pengajuan.');
            return;
        }
        if (cutiMepet) {
            showAlert('warning', 'Cuti Harus Diajukan Lebih Awal',
                'Cuti harus diajukan minimal ' + hariMajuCuti() + ' hari sebelum tanggal mulai. '
                + 'Tanggal mulai paling cepat ' + fmtTglID(batas) + '.');
            return;
        }
        if (tglMulai < batas) {
            showAlert('warning', 'Tanggal Tidak Boleh Mundur',
                'Pengajuan hanya untuk ' + fmtTglShort(batas) + ' ke depan. Untuk tanggal yang sudah lewat, gunakan tab Koreksi.');
            return;
        }
        if (tglSelesai && tglSelesai < tglMulai) {
            showAlert('warning', 'Rentang Tanggal Tidak Valid', 'Tanggal selesai tidak boleh sebelum tanggal mulai.');
            return;
        }

        // Calculate duration
        let durasi = 1;
        if (tglMulai && tglSelesai) {
            const start = new Date(tglMulai);
            const end = new Date(tglSelesai);
            durasi = Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1;
        }

        // Validation: Check if attachment is required
        let requiresAttachment = false;
        let errorMessage = '';

        if (jenis === 'cuti') {
            // Kategori wajib dipilih bila pegawai punya hak kategori
            // (dropdown ditampilkan). Pegawai tanpa hak kategori boleh
            // mengirim generik (kategori NULL di server).
            const wrapKat = $id('wrapKategoriCuti');
            const kategoriCutiEl = $id('kategoriCuti');
            const kategoriCutiVal = (kategoriCutiEl ? kategoriCutiEl.value : '') || '';
            if (wrapKat && !wrapKat.classList.contains('hidden')
                && wrapKat.querySelectorAll('option').length > 1 && !kategoriCutiVal) {
                showAlert('warning', 'Jenis Cuti Belum Dipilih', 'Silakan pilih jenis cuti (Tahunan, Besar, Melahirkan, atau Karena Alasan Penting).');
                return;
            }
            requiresAttachment = true;
            errorMessage = 'Untuk pengajuan Cuti, wajib melampirkan surat cuti.';
        } else if (jenis === 'ijin') {
            requiresAttachment = true;
            errorMessage = 'Untuk pengajuan Izin, wajib melampirkan bukti screenshot ijin via wa/sms ke kepala sekolah.';
        } else if (jenis === 'sakit' && durasi > 3) {
            // Pengecekan di browser memakai hitungan kalender; server memakai
            // hari kerja efektif. Browser yang lebih longgar itu aman —
            // kalau server menolak, guru tinggal melampirkan surat. Yang
            // berbahaya adalah sebaliknya: browser mewajibkan lampiran
            // sementara server ternyata tidak membutuhkannya.
            requiresAttachment = true;
            errorMessage = 'Untuk sakit lebih dari 3 hari kerja, wajib melampirkan surat keterangan dokter.';
        }

        // Check if file is uploaded when required
        if (requiresAttachment && (!bukti || bukti.size === 0)) {
            showAlert('warning', 'Lampiran Diperlukan', errorMessage);
            return;
        }

        formData.append(config.csrfName, config.csrfToken);

        showLoading('Mengirim...');

        fetch(apiUrl('/presensi/izin'), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: formData
        }).then((response) => response.json().then((res) => {
            if (!response.ok) {
                showAlert('error', 'Error', 'Terjadi kesalahan jaringan');
                return;
            }
            if (res.status) {
                showAlert('success', 'Berhasil', res.message);
                form.reset();
                updateLampiranLabel(); // Reset label
                updateKategoriCuti();  // Reset dropdown kategori cuti
                updateBatasTanggalIzin(); // Reset batas tanggal ke "hari ini"
                // Sisa kuota berubah setelah pengajuan masuk, jadi
                // angka yang tampil harus di-refresh juga.
                fetchIzinKuota();
                bukaTab('home');
            } else {
                showAlert('error', 'Gagal', res.message);
            }
        })).catch(() => {
            showAlert('error', 'Error', 'Terjadi kesalahan jaringan');
        });
    }

    // Tema warna per jenis ikon — selaras dengan gaya popup denda
    // (ikon glowing + tombol pill + backdrop gelap).
    const ALERT_THEMES = {
        info:    { color: '#0284c7', bg: '#e0f2fe', glow: 'rgba(2, 132, 199, 0.15)',  icon: 'bi-info-circle-fill' },
        success: { color: '#16a34a', bg: '#dcfce7', glow: 'rgba(22, 163, 74, 0.15)',  icon: 'bi-check-circle-fill' },
        error:   { color: '#dc2626', bg: '#fee2e2', glow: 'rgba(220, 38, 38, 0.15)',  icon: 'bi-x-circle-fill' },
        warning: { color: '#d97706', bg: '#fef3c7', glow: 'rgba(217, 119, 6, 0.15)',   icon: 'bi-exclamation-triangle-fill' }
    };

    function escapeHtml(s) {
        return String(s ?? '').replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function showAlert(icon, title, text) {
        const theme = ALERT_THEMES[icon] || ALERT_THEMES.info;
        const safeTitle = escapeHtml(title);
        const safeText = escapeHtml(text).replace(/\n/g, '<br>');
        Swal.fire({
            html: `
                <div class="px-1 py-2 text-center">
                    <div class="mb-3 inline-flex items-center justify-center"
                        style="width: 64px; height: 64px; background: ${theme.bg}; color: ${theme.color}; border-radius: 22px; box-shadow: 0 8px 24px ${theme.glow};">
                        <i class="bi ${theme.icon}" style="font-size: 30px;"></i>
                    </div>
                    <h5 class="font-bold text-slate-800 mb-1" style="font-size: 18px; letter-spacing: -0.3px;">${safeTitle}</h5>
                    <p class="text-slate-400 text-[13px] mb-1" style="line-height: 1.5;">${safeText}</p>
                </div>`,
            showConfirmButton: true,
            confirmButtonText: 'OK',
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-3xl border-0 shadow-lg px-2 py-3',
                confirmButton: 'inline-flex items-center justify-center gap-1.5 rounded-full border-[1.5px] border-brand-600 bg-brand-600 px-[1.1rem] py-[0.55rem] text-[0.8125rem] font-bold tracking-[0.01em] text-white no-underline cursor-pointer select-none transition-all duration-150 active:scale-[0.97] shadow-[0_4px_6px_-1px_rgb(var(--brand-600-rgb)/0.3)] w-full',
                actions: 'flex flex-column w-100 px-3 mt-3 gap-1'
            },
            didOpen: () => {
                const btn = Swal.getConfirmButton();
                if (btn) {
                    btn.style.backgroundColor = theme.color;
                    btn.style.borderColor = theme.color;
                }
            },
            focusConfirm: false,
            backdrop: 'rgba(15, 23, 42, 0.65)'
        });
    }

    function showLoading(title) {
        Swal.fire({
            title: title || 'Loading...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });
    }

    function updateLampiranLabel() {
        const jenisEl = $id('jenisIzin');
        const jenis = jenisEl ? jenisEl.value : '';
        let label = 'Lampirkan Bukti (Foto/PDF)';

        if (jenis === 'cuti') label = 'Unggah Surat Cuti (PDF/Gambar)';
        if (jenis === 'sakit') label = 'Unggah Surat Keterangan Dokter';
        if (jenis === 'ijin') label = 'Unggah Bukti Izin (Screenshot WA)';

        setText('lampiranLabel', label);
    }

    /**
     * Tampilkan/sembunyikan dropdown kategori cuti saat jenis "Cuti"
     * dipilih. Opsi sudah difilter server-side sesuai status kepegawaian
     * (PNS/PPPK) dan jenis kelamin pegawai (CutiKategoriService).
     */
    function updateKategoriCuti() {
        const wrap = $id('wrapKategoriCuti');
        if (!wrap) return;

        const jenisEl = $id('jenisIzin');
        const jenis = jenisEl ? jenisEl.value : '';
        // Guru tanpa hak kategori cukup bila opsi kosong: dropdown tetap
        // disembunyikan dan cuti dikirim generik (kategori NULL).
        const adaOpsi = wrap.querySelectorAll('option').length > 1;

        if (jenis === 'cuti' && adaOpsi) {
            wrap.classList.remove('hidden');
            updateKetentuanCuti();
        } else {
            wrap.classList.add('hidden');
            const katEl = $id('kategoriCuti');
            if (katEl) katEl.value = '';
            const ketEl = $id('ketentuanCuti');
            if (ketEl) {
                ketEl.classList.add('hidden');
                ketEl.textContent = '';
            }
        }
        renderSisaKuota();
    }

    /** Tampilkan ketentuan singkat kategori cuti yang terpilih. */
    function updateKetentuanCuti() {
        const opt = document.querySelector('#kategoriCuti option:selected');
        const box = $id('ketentuanCuti');
        if (!box) return;

        const ketentuan = (opt && opt.dataset.ketentuan) || '';
        if (ketentuan) {
            box.textContent = ketentuan;
            box.classList.remove('hidden');
        } else {
            box.classList.add('hidden');
            box.textContent = '';
        }
    }

    /** "2026-11-01" → "01/11/2026" (diparse manual agar tidak bergeser zona waktu) */
    function fmtTglID(iso) {
        const p = String(iso || '').split('-');
        return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : (iso || '-');
    }

    /**
     * Kategori cuti yang dikecualikan dari aturan hari maju. Daftarnya
     * dirender server dari CutiKategoriService::KATEGORI_BEBAS_HARI_MAJU,
     * supaya daftar pengecualian cukup diubah di satu tempat.
     */
    function kategoriBebasHariMaju() {
        const wrap = document.getElementById('izinTanggal');
        return ((wrap && wrap.dataset.kategoriBebasMaju) || '').split(/\s+/).filter(Boolean);
    }

    function butuhMajuCuti(kategori) {
        return kategoriBebasHariMaju().indexOf(String(kategori || '')) === -1;
    }

    /**
     * Batas bawah tanggal mulai untuk kategori terpilih. Kedua angkanya
     * dirender server lewat data-min-* (hari ini versi appTimezone), jadi jam
     * perangkat tidak ikut menentukan. Cuti biasa butuh beberapa hari maju;
     * kategori kedaruratan dan jenis lain cukup mulai hari ini.
     */
    function batasIzin(jenis, kategori) {
        const wrap = document.getElementById('izinTanggal');
        const dasar = (wrap && wrap.dataset.minDasar) || new Date().toLocaleDateString('en-CA');
        return jenis === 'cuti' && butuhMajuCuti(kategori)
            ? ((wrap && wrap.dataset.minCuti) || dasar)
            : dasar;
    }

    /** Banyak hari majunya aturan cuti, dihitung dari kedua batas server. */
    function hariMajuCuti() {
        const wrap = document.getElementById('izinTanggal');
        const dasar = batasIzin(''), cuti = (wrap && wrap.dataset.minCuti) || '';
        if (!cuti || !/^\d{4}-\d{2}-\d{2}$/.test(dasar) || !/^\d{4}-\d{2}-\d{2}$/.test(cuti)) return 0;
        const d = (s) => new Date(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10));
        return Math.max(0, Math.round((d(cuti) - d(dasar)) / 86400000));
    }

    /** Kunci pemilih tanggal + teks bantu mengikuti kategori yang dipilih. */
    function updateBatasTanggalIzin() {
        const mulai = document.getElementById('izinTglMulai');
        const selesai = document.getElementById('izinTglSelesai');
        if (!mulai || !selesai) return;

        const jenisEl = $id('jenisIzin');
        const katEl = $id('kategoriCuti');
        const jenis = (jenisEl ? jenisEl.value : '') || '';
        const kategori = (katEl ? katEl.value : '') || '';
        const perluMaju = jenis === 'cuti' && butuhMajuCuti(kategori);
        const batas = batasIzin(jenis, kategori);
        mulai.min = batas;
        selesai.min = batas;
        // Nilai terisi yang jadi terlarang dikosongkan, bukan digeser paksa,
        // agar guru melihat sendiri apa yang berubah.
        if (mulai.value && mulai.value < batas) mulai.value = '';
        if (selesai.value && selesai.value < batas) selesai.value = '';

        const hint = document.getElementById('izinTanggalHint');
        if (hint) {
            if (perluMaju) {
                hint.textContent = 'Cuti harus diajukan minimal ' + hariMajuCuti() + ' hari sebelum: mulai '
                    + fmtTglID(batas) + ' dan seterusnya.';
            } else if (jenis === 'cuti') {
                const opt = document.querySelector('#kategoriCuti option:selected');
                const lbl = ((opt && opt.textContent) || '').trim();
                hint.textContent = (lbl ? lbl + ' ' : 'Cuti ini ')
                    + 'boleh dimulai hari ini (' + fmtTglID(batas) + '), tanpa menunggu '
                    + hariMajuCuti() + ' hari.';
            } else {
                hint.textContent = 'Tanggal pengajuan tidak boleh mundur: mulai ' + fmtTglID(batas) + ' dan seterusnya.';
            }
        }

        // "Sampai Tanggal" tetap mengikuti "Mulai Tanggal" yang sudah terisi.
        mulai.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // Batas durasi kalender per kategori — sisi server (CutiKategoriService)
    // yang menegakkan angka final; ini hanya untuk hint sisa kuota.
    const KATEGORI_CUTI_MAKS = { besar: 90, melahirkan: 90, cap: 30 };

    /**
     * Sisa kuota izin/cuti/sakit/dinas untuk kategori terpilih.
     *
     * Tanpa ini guru baru tahu sisa kuotanya setelah form terisi penuh dan
     * submit ditolak. Kuotanya sendiri ditegakkan server
     * (IzinKuotaService); ini murni tampilan agar angka itu terlihat
     * sebelum kecewa.
     */
    function renderSisaKuota() {
        const box = $id('sisaKuota');
        if (!box) return;

        const jenisEl = $id('jenisIzin');
        const jenis = jenisEl ? jenisEl.value : '';
        if (!jenis) {
            box.classList.remove('text-rose-600', 'text-amber-600', 'text-slate-500');
            box.classList.add('text-slate-500');
            box.textContent = 'Pilih kategori untuk melihat sisa kuota tahun ini.';
            return;
        }

        // Kategori cuti besar/melahirkan/CAP bukan bagian dari kuota cuti
        // tahunan — tampilkan batas durasi haknya, bukan saldo kuota.
        const katEl = $id('kategoriCuti');
        const kategoriCuti = (katEl ? katEl.value : '') || '';
        if (jenis === 'cuti' && kategoriCuti && kategoriCuti !== 'tahunan') {
            box.classList.remove('text-rose-600', 'text-amber-600', 'text-slate-500');
            if (kategoriCuti === 'besar') {
                box.classList.add('text-rose-600');
                box.textContent = 'Cuti Besar hanguskan Cuti Tahunan tahun berjalan. Durasi pengajuan maksimal 90 hari (3 bulan).';
            } else if (KATEGORI_CUTI_MAKS[kategoriCuti]) {
                box.classList.add('text-slate-500');
                box.textContent = 'Hak mandiri — bukan bagian kuota Cuti Tahunan. Durasi pengajuan maksimal ' + KATEGORI_CUTI_MAKS[kategoriCuti] + ' hari.';
            }
            return;
        }

        const q = state.izinKuota && state.izinKuota[jenis];
        if (!q) {
            box.classList.remove('text-rose-600', 'text-amber-600', 'text-slate-500');
            box.classList.add('text-slate-500');
            box.textContent = 'Sisa kuota tidak tersedia.';
            return;
        }

        box.classList.remove('text-rose-600', 'text-amber-600', 'text-slate-500');

        // Kuota tahunan habis = tidak ada jalan lagi sama sekali.
        if (q.batas > 0 && q.sisa <= 0) {
            box.classList.add('text-rose-600');
            box.textContent =
                'Kuota ' + q.label + ' tahun ini sudah habis (' + q.terpakai + '/' + q.batas + ' hari kerja).';
            return;
        }

        let teks = '';
        if (q.batas > 0) {
            teks += 'Sisa kuota ' + q.label + ': ' + q.sisa + ' dari ' + q.batas
                 + ' hari kerja (terpakai ' + q.terpakai + ')';
        } else {
            teks += 'Kuota ' + q.label + ' tahunan tidak dibatasi';
        }

        if (q.batasPengajuan > 0) {
            teks += ' · max ' + q.batasPengajuan + ' hari per pengajuan';
            if (q.sisa > 0 && q.sisa < q.batasPengajuan) {
                box.classList.add('text-amber-600');
                teks += ' — sisa tidak cukup untuk batas per pengajuan';
            } else {
                box.classList.add('text-slate-500');
            }
        } else {
            box.classList.add('text-slate-500');
        }

        box.textContent = teks;
    }

    async function fetchIzinKuota() {
        try {
            const res = await getJson(apiUrl('/presensi/izin-kuota'));
            if (res.status && res.data && res.data.kuota) {
                state.izinKuota = res.data.kuota;
            }
        } catch (e) {
            console.warn('Failed to fetch leave quota:', e);
        }
        renderSisaKuota();
    }

    // Public API
    return {
        init: init,
        handleScanClick: handleScanClick,
        submitIzin: submitIzin,
        submitKoreksi: submitKoreksi,
        loadHistory: loadHistory,
        loadKoreksiData: loadKoreksiData,
        updateLampiranLabel: updateLampiranLabel,
        updateKategoriCuti: updateKategoriCuti,
        updateKetentuanCuti: updateKetentuanCuti,
        updateBatasTanggalIzin: updateBatasTanggalIzin,
        fetchIzinKuota: fetchIzinKuota,
        updateSisaKuota: renderSisaKuota,
        config: config
    };
})();

// Expose to global for onclick handlers
// (showTab tidak diekspor di sini: halaman /presensi punya manajer tab
// sendiri — lihat window.showTab di absen_mobile.php — dan modul ini hanya
// memanggilnya lewat bukaTab.)
window.handleScanClick = function () { AbsensiApp.handleScanClick(); };
window.submitIzin = function () { AbsensiApp.submitIzin(); };
window.updateLampiranLabel = function () { AbsensiApp.updateLampiranLabel(); };
window.updateKategoriCuti = function () { AbsensiApp.updateKategoriCuti(); };
window.updateKetentuanCuti = function () { AbsensiApp.updateKetentuanCuti(); };
window.updateBatasTanggalIzin = function () { AbsensiApp.updateBatasTanggalIzin(); };
window.updateSisaKuota = function () { AbsensiApp.updateSisaKuota(); };
window.submitKoreksi = function () { AbsensiApp.submitKoreksi(); };
window.loadHistory = function () { AbsensiApp.loadHistory(); };
window.loadKoreksiData = function () { AbsensiApp.loadKoreksiData(); };

;window.AbsensiApp = AbsensiApp;// Modul dimuat sebagai ES module (defer): kabari skrip inline di halaman
// bahwa AbsensiApp sudah siap dipakai.
if (typeof document !== 'undefined') {
    document.dispatchEvent(new CustomEvent('absensi:ready'));
}
