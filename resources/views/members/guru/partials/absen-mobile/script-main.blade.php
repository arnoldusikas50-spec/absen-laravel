<script>
    // Integration logic — modul absensi dimuat sebagai ES module (defer), jadi
    // init ditunda sampai event 'absensi:ready' bila modul belum jalan.
    (function () {
        const opsi = {
            baseUrl: '{{ url('/') . '/' }}',
            assetsUrl: '{{ url('assets') }}',
            csrfToken: '{{ csrf_token() }}',
            csrfName: '_token',
            // "Hari ini" versi aplikasi (appTimezone), dipakai penanda
            // "Hari Ini" pada daftar koreksi agar tidak bergantung jam perangkat.
            hariIni: '{{ date('Y-m-d') }}',
            endpoints: {
                myAttendance: '/presensi/my-attendance',
                koreksi: '/presensi/koreksi',
                myCorrections: '/presensi/my-corrections',
                history: '/presensi/history'
            }
        };
        const mulai = function () {
            if (!window.AbsensiApp) return;
            window.AbsensiApp.init(opsi);
        };
        if (window.AbsensiApp) {
            mulai();
        } else {
            document.addEventListener('absensi:ready', mulai, { once: true });
        }
    })();

    // Cek denda yang belum dibayar saat dashboard absen mobile dimuat
    (function () {
        const baseUrl = '{{ rtrim(url('/'), '/') }}';
        fetch(baseUrl + '/presensi/denda-ytd', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((res) => {
            if (res && res.status && res.data && res.data.sisa_denda > 0) {
                // Prevent alert fatigue if dismissed within the same browsing session
                if (sessionStorage.getItem('denda_alert_dismissed_' + res.data.sisa_denda)) {
                    return;
                }

                let sisaDenda = parseInt(res.data.sisa_denda).toLocaleString('id-ID');
                let totalDenda = parseInt(res.data.total_denda || res.data.sisa_denda).toLocaleString('id-ID');
                let terbayar = parseInt(res.data.terbayar || 0).toLocaleString('id-ID');

                Swal.fire({
                    html: `
                        <div class="px-1 py-2 text-center">
                            <!-- Glowing Icon Header -->
                            <div class="mb-3 inline-flex items-center justify-center" 
                                 style="width: 64px; height: 64px; background: #fee2e2; color: #dc2626; border-radius: 22px; box-shadow: 0 8px 24px rgba(220, 38, 38, 0.15);">
                                <i class="bi bi-receipt-cutoff" style="font-size: 30px;"></i>
                            </div>

                            <h5 class="font-bold text-slate-800 mb-1" style="font-size: 18px; letter-spacing: -0.3px;">Pemberitahuan Denda</h5>
                            <p class="text-slate-400 text-sm mb-3">Terdapat akumulasi denda absensi yang perlu diselesaikan.</p>

                            <!-- Fine Card Box -->
                            <div class="p-3 mb-3 text-left"
                                 style="background: #fff5f5; border: 1.5px dashed #fca5a5; border-radius: 18px;">
                                <div class="flex justify-between items-center mb-1">
                                    <span class="text-slate-400" style="font-size: 10.5px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px;">Sisa Denda Belum Lunas</span>
                                    <span class="{{ $badgeDasar }} bg-red-100 text-red-700" style="font-size: 9.5px;">Belum Lunas</span>
                                </div>
                                <div class="font-bold text-red-600 my-1" style="font-size: 24px; letter-spacing: -0.5px;">Rp ${sisaDenda}</div>
                                <div class="flex justify-between text-slate-400 pt-2 border-t" style="border-color: #fee2e2 !important; font-size: 11px;">
                                    <span>Total: <strong>Rp ${totalDenda}</strong></span>
                                    <span>Terbayar/Voucher: <strong class="text-emerald-600">Rp ${terbayar}</strong></span>
                                </div>
                            </div>

                            <div class="border-0 py-2 px-3 mb-1 text-left flex items-center gap-2 rounded-xl bg-slate-50" style="background: #f8fafc;">
                                <i class="bi bi-info-circle-fill text-brand-600 flex-shrink-0" style="font-size: 14px;"></i>
                                <span class="text-slate-400" style="font-size: 11px; line-height: 1.35;">
                                    Gunakan poin reward untuk memotong denda atau selesaikan via administrasi sekolah.
                                </span>
                            </div>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: '<i class="bi bi-wallet2 mr-1.5"></i> Lihat Rincian & Bayar',
                    cancelButtonText: 'Nanti Saja',
                    buttonsStyling: false,
                    customClass: {
                        popup: 'rounded-3xl border-0 shadow-lg px-2 py-3',
                        confirmButton: '{{ $btnDasar }} bg-red-600 text-white border-red-600 w-full shadow-[0_4px_6px_-1px_rgba(220,38,38,0.3)] mb-2 order-1',
                        cancelButton: '{{ $btnDasar }} bg-slate-50 text-slate-700 border-slate-200 w-full order-2',
                        actions: 'flex flex-col w-full px-3 mt-1 gap-1'
                    },
                    focusConfirm: false,
                    backdrop: 'rgba(15, 23, 42, 0.65)'
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.location.href = baseUrl + '/presensi/rekap-denda';
                    } else {
                        sessionStorage.setItem('denda_alert_dismissed_' + res.data.sisa_denda, '1');
                    }
                });
            }
            })
            .catch(function() {
                console.error('Gagal memuat status denda YTD untuk notifikasi');
            });
    })();

    // ── Jembatan ke komponen Alpine halaman ini (presensiPage) ──
    // Inline onclick lama (showTab/showRankingDetail) dan AbsensiApp tetap
    // memanggil nama global ini; semuanya diteruskan ke state Alpine.
    function presensiPageComponent() {
        const root = document.querySelector('[x-data^="presensiPage"]');
        return root && window.Alpine ? window.Alpine.$data(root) : null;
    }

    window.showTab = function (tab) {
        const page = presensiPageComponent();
        if (page) page.openTab(tab);
    };

    window.showRankingDetail = function (idx) {
        const page = presensiPageComponent();
        if (page) page.showRankingDetail(idx);
    };

    // Tombol grid ber-data-tab (Izin/Sakit, Koreksi, Statistik) membuka tab terkait.
    document.addEventListener('click', function (e) {
        const item = e.target.closest('.action-item[data-tab]');
        if (!item) return;
        e.preventDefault();
        window.showTab(item.getAttribute('data-tab'));
    });

    // Detail Denda Modal via SweetAlert2
    window.showDendaDetail = function(userId, month) {
        month = month || '{{ date('Y-m') }}';
        if (!userId) {
            Swal.fire({
                icon: 'warning',
                title: 'Perhatian',
                text: 'ID pengguna tidak valid.',
                confirmButtonColor: '#e11d48'
            });
            return;
        }

        Swal.fire({
            title: 'Memuat data...',
            allowOutsideClick: false,
            didOpen: () => { Swal.showLoading(); }
        });

        const detailParams = new URLSearchParams({ user_id: userId, month: month });
        fetch('{{ url('presensi/denda-detail') }}?' + detailParams.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(r)))
            .then((res) => {
                if (!res || !res.status || !res.data) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Detail Denda',
                        text: (res && res.message) ? res.message : 'Tidak ada data denda ditemukan.',
                        confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}'
                    });
                    return;
                }

                const data = res.data;
                const items = data.items || [];
                let itemsHtml = '';

                if (items.length === 0) {
                    itemsHtml = '<div class="text-center py-4 text-slate-400 text-sm">Tidak ada rincian denda pada bulan ini.</div>';
                } else {
                    itemsHtml = '<div class="space-y-2 text-left" style="max-height: 240px; overflow-y: auto;">';
                    items.forEach(function(item) {
                        const tglFmt = item.tgl ? new Date(item.tgl).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' }) : '-';
                        const dendaFmt = 'Rp' + parseInt(item.denda || 0).toLocaleString('id-ID');
                        let desc = item.keterangan_denda || '';
                        if (!desc && item.telat_menit > 0) desc = 'Terlambat ' + item.telat_menit + ' menit';
                        if (!desc && item.pulang_cepat_menit > 0) desc = 'Pulang cepat ' + item.pulang_cepat_menit + ' menit';
                        if (!desc) desc = 'Denda kehadiran';

                        itemsHtml += `
                            <div class="flex items-center justify-between p-2.5 rounded-xl bg-slate-50 border border-slate-100 text-xs">
                                <div>
                                    <div class="font-bold text-slate-700">${tglFmt}</div>
                                    <div class="text-[11px] text-slate-500">${desc}</div>
                                </div>
                                <div class="font-bold text-rose-600">${dendaFmt}</div>
                            </div>`;
                    });
                    itemsHtml += '</div>';
                }

                const totalFmt = 'Rp' + parseInt(data.total_denda || 0).toLocaleString('id-ID');
                const contentHtml = `
                    <div class="text-left mb-3">
                        <div class="text-xs text-slate-500">Guru: <span class="font-semibold text-slate-700">${data.display_name || 'Guru'}</span></div>
                        <div class="text-xs text-slate-500">Periode: <span class="font-semibold text-slate-700">${data.month}</span></div>
                        <div class="mt-2 p-2.5 rounded-xl bg-rose-50 border border-rose-100 flex justify-between items-center">
                            <span class="text-xs font-semibold text-rose-800">Total Denda:</span>
                            <span class="text-sm font-bold text-rose-600">${totalFmt}</span>
                        </div>
                    </div>
                    ${itemsHtml}
                `;

                Swal.fire({
                    title: 'Rincian Denda',
                    html: contentHtml,
                    confirmButtonText: 'Tutup',
                    confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-5 py-2 font-medium text-sm'
                    }
                });
            })
            .catch(function() {
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal',
                    text: 'Gagal memuat detail denda.',
                    confirmButtonColor: '#e11d48'
                });
            });
    };

    /* ═══════════════════════════════════════════════════════════
       FaceScan — modal biometrik,
       disambungkan ke endpoint asli /presensi/check-in & /check-out.
       Alur: GPS+geofence → liveness/face → submit + face_descriptor.
       ═══════════════════════════════════════════════════════════ */
    window.FaceScan = (function () {
        const BASE = '{{ rtrim(url('/') . '/', '/') }}';
        const CSRF_NAME = '_token';
        let CSRF_HASH = '{{ csrf_token() }}';

        // Token CSRF menempel di HTML; halaman PWA yang lama terbuka atau
        // disajikan service worker bisa membawa token kedaluwarsa. Segarkan
        // saat aplikasi kembali aktif dan sebelum submit (maks. tiap 15 menit)
        // agar sesi ikut diperpanjang dan submit tidak berakhir 403.
        let LAST_CSRF_REFRESH = 0;
        let CSRF_REFRESHING = null;
        async function refreshCsrf(force) {
            // Offline: jangan tunda submit, antrean offline yang menangani.
            if (typeof navigator !== 'undefined' && navigator.onLine === false) return false;
            if (!force && Date.now() - LAST_CSRF_REFRESH < 15 * 60 * 1000) return true;
            // Satu permintaan saja: dua refresh paralel bisa menghasilkan
            // hash berbeda (cookie baru) dan membuat submit berikutnya 403.
            if (CSRF_REFRESHING) return CSRF_REFRESHING;
            const task = (async () => {
                try {
                    const ctrl = new AbortController();
                    const timer = setTimeout(() => ctrl.abort(), 6000);
                    const res = await fetch(BASE + '/presensi/csrf-refresh?_=' + Date.now(), {
                        credentials: 'same-origin', cache: 'no-store', signal: ctrl.signal
                    });
                    clearTimeout(timer);
                    // Redirect = sesi habis dan diarahkan ke login; jangan
                    // anggap token baru valid.
                    if (!res.ok || res.redirected) return false;
                    const segar = await res.json();
                    if (!segar || !segar.status || !segar.csrfHash) return false;
                    CSRF_HASH = segar.csrfHash;
                    LAST_CSRF_REFRESH = Date.now();
                    if (window.AbsensiApp && AbsensiApp.config) {
                        AbsensiApp.config.csrfToken = segar.csrfHash;
                        if (segar.csrfName) AbsensiApp.config.csrfName = segar.csrfName;
                    }
                    return true;
                } catch (e) {
                    return false;
                }
            })();
            CSRF_REFRESHING = task;
            try {
                return await task;
            } finally {
                if (CSRF_REFRESHING === task) CSRF_REFRESHING = null;
            }
        }
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshCsrf(false);
        });
        window.addEventListener('pageshow', function (e) { if (e.persisted) refreshCsrf(false); });
        window.addEventListener('online', function () { refreshCsrf(true); });

        const TARGET0 = '{{ (!$attendance ? 'MASUK' : ((!empty($attendance->jam_pulang) && $attendance->jam_pulang !== '0000-00-00 00:00:00') ? 'DONE' : 'PULANG')) }}';
        const FOTO_WAJIB = {{ isset($setting->foto_wajib) ? (int) $setting->foto_wajib : 0 }};
        const IS_HOLIDAY = {{ ($is_holiday) ? 'true' : 'false' }};
        const HOLIDAY_REASON = @js((string) ($holiday_reason ?? ''));
        const LOCATIONS = {!! \Illuminate\Support\Js::from($locations ?? []) !!};
        const MODEL_LOCAL = '{{ asset('assets/models') }}';
        const FACEAPI_SRC = '{{ asset('assets/js/face-api.min.js') }}';

        // Muat face-api malas (hanya saat dibutuhkan) agar halaman utama tetap ringan.
        function muatFaceApi() {
            if (window.faceapi) return Promise.resolve();
            return new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = FACEAPI_SRC;
                s.onload = () => resolve();
                s.onerror = () => reject({ code: 'NO_MODEL', msg: 'Library AI wajah gagal dimuat. Periksa koneksi lalu ulangi.' });
                document.head.appendChild(s);
            });
        }
        const TEGURAN_FRASA = 'ya, saya akan meningkatkan disiplin';

        const S = {
            stream: null, detectTimer: null, target: 'MASUK',
            lat: null, lng: null, acc: 0, inRange: false,
            locName: '', locDist: 0, foto: null, descriptor: null,
            busy: false, modelsLoaded: false, stable: 0,
            dwellTimer: null, sudahMuatUlang: false
        };

        const $ = (id) => document.getElementById(id);

        // ── HTTP helpers (fetch, menggantikan jQuery.get/post) ──
        // getJson: resolve JSON pada 2xx, reject {status,responseJSON} selainnya.
        function getJson(url) {
            return fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then((response) => response.text().then((text) => {
                    let json = null;
                    try { json = JSON.parse(text); } catch (e) {}
                    if (response.ok && json !== null) return json;
                    const err = new Error('HTTP ' + response.status);
                    err.status = response.status;
                    err.responseJSON = json;
                    err.responseText = text;
                    throw err;
                }));
        }
        // postForm: POST urlencoded → JSON. Promise punya .done/.fail/.always
        // (gaya jQuery) dan juga bisa di-await; error membawa status/responseJSON.
        function postForm(url, data) {
            const body = new URLSearchParams();
            Object.entries(data || {}).forEach(([k, v]) => { if (v !== undefined && v !== null) body.append(k, v); });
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
                err.responseJSON = json;
                err.responseText = text;
                throw err;
            })).catch((err) => {
                if (err && err.status !== undefined) throw err;
                const net = new Error('Network Error');
                net.status = 0;
                throw net;
            });
            real.done = (fn) => { real.then((v) => fn(v), () => {}); return real; };
            real.fail = (fn) => { real.then(() => {}, (e) => fn(e)); return real; };
            real.always = (fn) => { real.then(() => fn(), () => fn()); return real; };
            return real;
        }

        // ── Suara notifikasi (HTML5 Audio + WAV) ─────────────────────────
        // Tanpa Web Audio API dan tanpa speechSynthesis: di Chrome Windows
        // keduanya terbukti menutup paksa browser (crash) saat dipicu,
        // terutama dari listener klik/tap pertama. Nada dibuat sebagai WAV
        // kecil (data URL) lalu diputar lewat elemen Audio biasa, mengikuti
        // pola modul bel sekolah. Tidak ada audio yang dibuat saat halaman
        // diklik; bunyi hanya diputar pada aksi absen yang sebenarnya.
        const SND_KEY = 'presensi_guru_sound';
        let sndOn = true;
        try { sndOn = localStorage.getItem(SND_KEY) !== '0'; } catch (e) { sndOn = true; }
        let audioEl = null;
        const wavCache = {};

        function buatWavPresensi(tipe) {
            if (wavCache[tipe]) return wavCache[tipe];
            const pola = {
                masuk: [[659.25, 0, 0.22], [830.61, 0.08, 0.22], [987.77, 0.16, 0.55]],
                pulang: [[987.77, 0, 0.2], [830.61, 0.09, 0.2], [659.25, 0.18, 0.5]],
                catatan: [[523.25, 0, 0.16], [440, 0.18, 0.22]],
                gagal: [[220, 0, 0.28], [130, 0.1, 0.25]],
                peringatan: [[440, 0, 0.16], [349.23, 0.14, 0.2]],
                tik: [[660, 0, 0.05]]
            };
            const seq = pola[tipe] || pola.tik;
            const vol = tipe === 'tik' ? 0.06 : 0.22;
            const sampleRate = 22050;
            const totalSec = Math.max(...seq.map(([, o, d]) => o + d)) + 0.05;
            const numSamples = Math.floor(sampleRate * totalSec);
            const buffer = new ArrayBuffer(44 + numSamples * 2);
            const view = new DataView(buffer);
            const writeStr = (off, s) => { for (let i = 0; i < s.length; i++) view.setUint8(off + i, s.charCodeAt(i)); };
            writeStr(0, 'RIFF');
            view.setUint32(4, 36 + numSamples * 2, true);
            writeStr(8, 'WAVE');
            writeStr(12, 'fmt ');
            view.setUint32(16, 16, true);
            view.setUint16(20, 1, true);
            view.setUint16(22, 1, true);
            view.setUint32(24, sampleRate, true);
            view.setUint32(28, sampleRate * 2, true);
            view.setUint16(32, 2, true);
            view.setUint16(34, 16, true);
            writeStr(36, 'data');
            view.setUint32(40, numSamples * 2, true);
            for (let i = 0; i < numSamples; i++) {
                const t = i / sampleRate;
                let sample = 0;
                for (const [freq, off, dur] of seq) {
                    if (t >= off && t < off + dur) {
                        const lt = t - off;
                        const env = Math.min(1, lt / 0.015) * Math.exp(-3.2 * (lt / dur));
                        sample += Math.sin(2 * Math.PI * freq * lt) * env * vol;
                    }
                }
                view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, sample)) * 32767, true);
            }
            const url = URL.createObjectURL(new Blob([buffer], { type: 'audio/wav' }));
            wavCache[tipe] = url;
            return url;
        }

        // tipe: 'masuk' | 'pulang' | 'catatan' | 'gagal' | 'peringatan' | 'tik'
        function bunyi(tipe) {
            if (!sndOn) return;
            try {
                audioEl = audioEl || new Audio();
                audioEl.pause();
                audioEl.src = buatWavPresensi(tipe);
                audioEl.currentTime = 0;
                audioEl.volume = 0.7;
                const p = audioEl.play();
                if (p && typeof p.catch === 'function') p.catch(() => {});
            } catch (e) {}
        }

        // Ucapan TTS dihapus: speechSynthesis di Chrome Windows ikut memicu
        // penutupan paksa. Hasil tetap dibedakan lewat pola nada di atas.
        function ucapHasil(teks, tunda) {}

        function sinkronTombolSuara() {
            const b = $('facescan-sound');
            if (!b) return;
            b.setAttribute('aria-pressed', sndOn ? 'true' : 'false');
            b.setAttribute('aria-label', sndOn ? 'Suara notifikasi aktif' : 'Suara notifikasi dimatikan');
            b.title = sndOn ? 'Suara notifikasi aktif — ketuk untuk membisukan' : 'Suara dibisukan — ketuk untuk mengaktifkan';
            const i = b.querySelector('i');
            if (i) i.className = 'bi ' + (sndOn ? 'bi-volume-up-fill' : 'bi-volume-mute-fill');
        }
        function toggleSuara() {
            sndOn = !sndOn;
            try { localStorage.setItem(SND_KEY, sndOn ? '1' : '0'); } catch (e) {}
            sinkronTombolSuara();
            if (sndOn) bunyi('tik');
        }
        function setProgress(p) {
            p = Math.max(0, Math.min(100, Math.round(p)));
            $('facescan-progress-bar').style.width = p + '%';
            $('facescan-progress-pct').textContent = p + '%';
            const bar = $('facescan-progress');
            if (bar) bar.setAttribute('aria-valuenow', String(p));
        }
        function setStep(t) { $('facescan-step-text').textContent = t; }
        function setHint(t) { $('facescan-explainer').textContent = t; }
        function setStatus(t, ok) {
            $('facescan-status-label').textContent = t;
            $('facescan-status-icon').className = ok === true
                ? 'bi bi-check-circle-fill text-emerald-500'
                : (ok === false
                    ? 'bi bi-exclamation-circle-fill text-rose-500'
                    : 'bi bi-arrow-repeat animate-spin text-slate-400');
        }
        // Kelas tombol "Pindai Ulang" dipakai ulang saat status berubah.
        const RETRY_DASAR = 'flex-1 h-[46px] items-center justify-center gap-1.5 rounded-[15px] border-0 text-white text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97] active:brightness-[.94]';
        const RETRY_PRIMARY = RETRY_DASAR + ' inline-flex bg-[linear-gradient(135deg,#1e293b_0%,#0f172a_100%)] shadow-[0_10px_22px_-14px_rgba(15,23,42,.9)]';
        const RETRY_BRAND = RETRY_DASAR + ' inline-flex bg-[linear-gradient(135deg,var(--brand-500)_0%,var(--brand-600)_100%)] shadow-[0_10px_22px_-14px_rgb(var(--brand-600-rgb)/.9)]';

        // Tampil/sembunyi tiap bagian mengikuti keadaan modal. Satu tempat saja
        // supaya setViewportState() dan tampilSukses() tidak saling bertentangan.
        function aturVisibilitas(state) {
            const rapat = state === 'error' || state === 'warn' || state === 'info';
            const sukses = state === 'success';
            const vp = $('facescan-viewport');
            if (vp) {
                vp.classList.toggle('h-[clamp(196px,28vh,238px)]', rapat);
                vp.classList.toggle('h-[clamp(236px,38vh,300px)]', !rapat);
                vp.classList.toggle('border-transparent', sukses);
            }
            [[$('facescan-panel'), rapat || sukses],
             [$('facescan-steppill'), rapat || sukses],
             [$('facescan-vactions'), sukses],
             [$('facescan-gpsbar'), sukses],
             [$('facescan-actions'), sukses],
             [$('facescan-privacy'), sukses],
             [$('fsModePanel'), sukses]].forEach(function (pasangan) {
                if (pasangan[0]) pasangan[0].classList.toggle('hidden', pasangan[1]);
            });
            const retry = $('facescan-retry');
            if (retry) {
                const tampil = state === 'error' || state === 'warn';
                retry.classList.toggle('hidden', !tampil);
                retry.classList.toggle('inline-flex', tampil);
            }
        }
        function setViewportState(state, title, sub) {
            const m = $('facescan-modal');
            if (!m) return;
            m.dataset.state = state;
            aturVisibilitas(state);
            if (title !== undefined) $('facescan-fallback-title').textContent = title;
            if (sub !== undefined) $('facescan-fallback-sub').textContent = sub;
        }
        const ERROR_TITLES = {
            CAMERA_DENIED: 'Kamera tidak bisa diakses',
            NO_FACE: 'Wajah belum terdeteksi',
            NO_GPS: 'GPS belum aktif',
            NO_LOC: 'Lokasi belum diatur',
            OUT_OF_RANGE: 'Di luar area sekolah',
            NO_MODEL: 'AI wajah gagal dimuat',
            SESI: 'Sesi berakhir',
            SERVER: 'Presensi belum tersimpan',
            INPUT: 'Data absen belum lengkap',
            FACE_MISMATCH: 'Wajah tidak cocok',
            FACE_PROFILE: 'Data wajah belum ada',
            GPS_MOCK: 'Lokasi dicurigai palsu',
            SUDAH_MASUK: 'Sudah absen masuk',
            SUDAH_PULANG: 'Sudah absen pulang',
            BELUM_MASUK: 'Belum absen masuk',
            BELUM_WAKTU: 'Belum waktunya absen',
            LEWAT_WAKTU: 'Batas waktu absen lewat',
            LIBUR: 'Hari libur',
            THROTTLE: 'Terlalu sering mencoba',
            MODE_DITOLAK: 'Mode Dinas/WFH ditolak',
            JURNAL: 'Jurnal belum lengkap',
            QUEUED: 'Tersimpan di perangkat',
            BATAL: 'Absen dibatalkan',
            TEGURAN: 'Belum dikonfirmasi',
            ABORTED: 'Pemindaian dihentikan'
        };
        const ERROR_HINTS = {
            CAMERA_DENIED: 'Izinkan kamera lewat ikon gembok di address bar, lalu tekan Pindai Ulang.',
            NO_FACE: 'Cari tempat lebih terang dan hadapkan wajah ke kamera.',
            NO_GPS: 'Aktifkan GPS dan izin lokasi, lalu coba lagi.',
            NO_LOC: 'Minta admin mengatur titik lokasi sekolah.',
            OUT_OF_RANGE: 'Bila bertugas di luar, buka "Opsi dinas / WFH" di bawah, pilih Mode Dinas, isi alasannya, lalu Pindai Ulang.',
            NO_MODEL: 'Periksa koneksi internet lalu tekan Pindai Ulang.',
            SESI: 'Muat ulang halaman lalu login kembali.',
            SERVER: 'Pemindaian wajah Anda berhasil — server yang menolak. Baca alasannya di atas.',
            INPUT: 'Buka "Opsi dinas / WFH" di modal ini, lengkapi isian, lalu ulangi.',
            FACE_MISMATCH: 'Coba lagi di tempat terang, menghadap kamera, tanpa masker/kacamata hitam.',
            FACE_PROFILE: 'Buka menu Profil, daftarkan foto wajah Anda, lalu absen lagi.',
            GPS_MOCK: 'Matikan aplikasi lokasi palsu, gunakan GPS asli, lalu ulangi.',
            SUDAH_MASUK: 'Tidak perlu absen dua kali. Tekan Selesai untuk melihat status hari ini.',
            SUDAH_PULANG: 'Absen pulang hari ini sudah tercatat. Tidak perlu diulang.',
            BELUM_MASUK: 'Lakukan absen masuk terlebih dahulu, baru absen pulang.',
            BELUM_WAKTU: 'Tunggu sampai jendela absen dibuka, lalu pindai lagi.',
            LEWAT_WAKTU: 'Lewat batas waktu — absen perlu dibantu admin. Hubungi operator.',
            LIBUR: 'Hari ini libur. Absen hanya bila Anda memang bertugas.',
            THROTTLE: 'Tunggu sekitar satu menit, lalu tekan Pindai Ulang.',
            MODE_DITOLAK: 'Ubah pilihan Mode Dinas / WFH, atau hubungi admin.',
            JURNAL: 'Isi jurnal sesi yang sudah dimulai, lalu ulangi absen pulang.',
            QUEUED: 'Presensi akan terkirim otomatis saat online.',
            BATAL: 'Tekan tombol Absen lagi bila ingin melanjutkan.',
            TEGURAN: 'Konfirmasi surat teguran untuk melanjutkan absen.',
            ABORTED: 'Tekan Pindai Ulang untuk memulai lagi.'
        };
        // Sub-teks viewport per kode. Default "Silakan coba lagi." menyesatkan
        // untuk penolakan server (jam absen belum masuk, dsb.) — mencoba ulang
        // tidak menyelesaikannya, dan pemindaian wajahnya justru sukses.
        const ERROR_SUBS = {
            CAMERA_DENIED: 'Izinkan kamera lewat pengaturan browser, lalu coba lagi.',
            NO_FACE: 'Cari tempat lebih terang, lalu pindai ulang.',
            NO_GPS: 'Aktifkan GPS dan izin lokasi, lalu coba lagi.',
            NO_LOC: 'Minta admin mengatur titik lokasi sekolah.',
            OUT_OF_RANGE: 'Gunakan Mode Dinas / WFH bila bertugas di luar.',
            NO_MODEL: 'Periksa koneksi, lalu pindai ulang.',
            SERVER: 'Pemindaian berhasil — lihat alasannya di bawah.',
            SESI: 'Anda perlu login ulang untuk melanjutkan.',
            INPUT: 'Lengkapi data yang diminta, lalu ulangi absen.',
            FACE_MISMATCH: 'Pemindaian selesai, tapi hasilnya tidak cocok.',
            FACE_PROFILE: 'Belum ada wajah yang bisa dibandingkan.',
            GPS_MOCK: 'Sistem menolak koordinat dari lokasi palsu.',
            SUDAH_MASUK: 'Catatan Anda sudah ada, jadi tidak ditimpa.',
            SUDAH_PULANG: 'Catatan Anda sudah lengkap hari ini.',
            BELUM_MASUK: 'Urutannya belum pas, bukan wajahnya yang gagal.',
            BELUM_WAKTU: 'Wajahnya berhasil — waktunya yang belum pas.',
            LEWAT_WAKTU: 'Wajahnya berhasil — waktunya sudah lewat.',
            LIBUR: 'Silakan lanjut bila Anda memang bertugas.',
            THROTTLE: 'Tunggu sebentar, lalu coba lagi.',
            MODE_DITOLAK: 'Pilih mode yang diizinkan sekolah.',
            JURNAL: 'Daftar sesi ada di dialog berikutnya.',
            QUEUED: 'Jangan tutup aplikasi sebelum terkirim.',
            BATAL: 'Tidak ada yang tersimpan.',
            TEGURAN: 'Tidak ada yang tersimpan.',
            ABORTED: 'Tidak ada yang tersimpan.'
        };
        // Label status bar per kode. Default "Gagal memindai" salah untuk kasus
        // non-pemindaian (server menolak / sesi habis / data kurang).
        const ERROR_STATUS = {
            CAMERA_DENIED: 'Kamera tidak aktif',
            NO_FACE: 'Wajah tidak terdeteksi',
            NO_GPS: 'GPS belum terbaca',
            NO_LOC: 'Lokasi sekolah belum ada',
            NO_MODEL: 'Model AI belum termuat',
            SERVER: 'Presensi ditolak server',
            SESI: 'Sesi berakhir',
            INPUT: 'Data belum lengkap',
            OUT_OF_RANGE: 'Tidak dalam radius sekolah',
            FACE_MISMATCH: 'Wajah tidak dikenali',
            FACE_PROFILE: 'Data wajah belum terdaftar',
            GPS_MOCK: 'Lokasi ditolak sistem',
            SUDAH_MASUK: 'Sudah tercatat hari ini',
            SUDAH_PULANG: 'Sudah tercatat hari ini',
            BELUM_MASUK: 'Belum ada absen masuk',
            BELUM_WAKTU: 'Belum masuk jadwal',
            LEWAT_WAKTU: 'Melewati jadwal',
            LIBUR: 'Hari libur',
            THROTTLE: 'Tunggu sebentar',
            MODE_DITOLAK: 'Mode ditolak',
            JURNAL: 'Jurnal mengajar belum lengkap',
            QUEUED: 'Menunggu koneksi',
            BATAL: 'Absen dibatalkan',
            TEGURAN: 'Menunggu konfirmasi surat',
            ABORTED: 'Pemindaian dihentikan'
        };
        // Nada presentasi per kode. Penolakan kebijakan (sudah absen, belum
        // waktunya, hari libur) TIDAK sama dengan kegagalan perangkat: membingungkan
        // guru bila keduanya merah dan berbunyi "gagal".
        const ERROR_TONES = {
            SUDAH_MASUK: 'info', SUDAH_PULANG: 'info', LIBUR: 'info', QUEUED: 'info',
            BATAL: 'info', ABORTED: 'info', BELUM_MASUK: 'info',
            BELUM_WAKTU: 'warn', LEWAT_WAKTU: 'warn', OUT_OF_RANGE: 'warn',
            FACE_MISMATCH: 'warn', THROTTLE: 'warn', MODE_DITOLAK: 'warn',
            JURNAL: 'warn', TEGURAN: 'warn', INPUT: 'warn',
            CAMERA_DENIED: 'error', NO_FACE: 'error', NO_GPS: 'error', NO_LOC: 'error',
            NO_MODEL: 'error', SESI: 'error', SERVER: 'error',
            FACE_PROFILE: 'error', GPS_MOCK: 'error'
        };
        // Ikon viewport per kode agar kategori masalah langsung terbaca
        // sebelum guru membaca teks (kamera, GPS, jaringan, sesi).
        const ERROR_ICONS = {
            CAMERA_DENIED: 'bi-camera-video-off',
            NO_FACE: 'bi-person-bounding-box',
            NO_GPS: 'bi-geo-alt',
            NO_LOC: 'bi-geo-alt',
            OUT_OF_RANGE: 'bi-geo-alt',
            GPS_MOCK: 'bi-geo-alt',
            NO_MODEL: 'bi-cpu',
            SESI: 'bi-person-x',
            SERVER: 'bi-wifi',
            INPUT: 'bi-clipboard-x',
            FACE_MISMATCH: 'bi-person-dash',
            FACE_PROFILE: 'bi-person-video3',
            SUDAH_MASUK: 'bi-check2-circle',
            SUDAH_PULANG: 'bi-check2-circle',
            BELUM_MASUK: 'bi-box-arrow-in-right',
            BELUM_WAKTU: 'bi-clock-history',
            LEWAT_WAKTU: 'bi-alarm',
            LIBUR: 'bi-calendar-x',
            THROTTLE: 'bi-hourglass-split',
            MODE_DITOLAK: 'bi-slash-circle',
            JURNAL: 'bi-journal-text',
            QUEUED: 'bi-cloud-arrow-up',
            BATAL: 'bi-x-circle',
            TEGURAN: 'bi-envelope-exclamation',
            ABORTED: 'bi-stop-circle'
        };
        // Peta kosakata penolakan server (Attendance::checkIn/checkOut) ke kode +
        // kalimat yang bisa dipahami guru. Tanpa ini, teks teknis seperti
        // "Anda sudah absen masuk hari ini (Tgl: 2026-11-02)" atau
        // "Terjadi kesalahan sistem: Deadlock found..." masuk apa adanya ke
        // bingkai merah "Gagal memindai", dan guru memindai ulang berulang kali
        // padahal wajahnya sudah lolos.
        function tebakPesanServer(m) {
            const s = String(m || '');
            const l = s.toLowerCase();
            if (/terlalu banyak permintaan/.test(l)) return { code: 'THROTTLE', msg: 'Terlalu sering mencoba. Tunggu sekitar satu menit, lalu pindai lagi.' };
            if (/sudah absen pulang/.test(l)) return { code: 'SUDAH_PULANG', msg: 'Absen pulang hari ini sudah tercatat, jadi tidak perlu diulang.' };
            if (/sudah absen masuk/.test(l)) return { code: 'SUDAH_MASUK', msg: 'Absen masuk hari ini sudah tercatat, jadi tidak ditimpa lagi.' };
            if (/belum absen masuk/.test(l)) return { code: 'BELUM_MASUK', msg: 'Absen pulang baru bisa dilakukan setelah absen masuk tercatat.' };
            if (/waktu absen masuk habis/.test(l)) return { code: 'LEWAT_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/belum dibuka/.test(l)) return { code: 'BELUM_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/belum waktunya pulang/.test(l)) return { code: 'BELUM_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/hari libur|hari ini libur/.test(l)) return { code: 'LIBUR', msg: s.replace(/\s+/g, ' ').trim() };
            if (/di luar area lokasi/.test(l)) return { code: 'OUT_OF_RANGE', msg: 'Anda berada di luar area sekolah. Gunakan Mode Dinas / WFH bila sedang bertugas di luar.' };
            if (/titik lokasi .*(belum dikonfigurasi|belum disetting)/.test(l)) return { code: 'NO_LOC', msg: 'Titik lokasi sekolah belum diatur admin. Hubungi operator.' };
            if (/wajah tidak cocok/.test(l)) {
                const skor = (s.match(/\(([^)]*)\)/) || [])[1] || '';
                return { code: 'FACE_MISMATCH', msg: 'Wajah Anda tidak cukup mirip dengan foto di profil' + (skor ? ' (' + skor + ')' : '') + '. Coba lagi di tempat terang dan menghadap kamera.' };
            }
            if (/daftarkan wajah/.test(l)) return { code: 'FACE_PROFILE', msg: 'Foto wajah Anda belum terdaftar. Buka menu Profil, daftarkan wajah, lalu absen lagi.' };
            if (/data wajah profil rusak/.test(l)) return { code: 'FACE_PROFILE', msg: 'Data wajah di profil Anda rusak. Daftarkan ulang foto wajah di menu Profil.' };
            if (/verifikasi wajah gagal/.test(l)) return { code: 'FACE_PROFILE', msg: 'Verifikasi wajah gagal karena data wajah tidak tersedia. Daftarkan ulang foto wajah di menu Profil.' };
            if (/palsu|mock location/.test(l)) return { code: 'GPS_MOCK', msg: 'Lokasi terdeteksi berasal dari aplikasi lokasi palsu. Matikan, gunakan GPS asli, lalu ulangi.' };
            if (/akurasi gps/i.test(l)) return { code: 'NO_GPS', msg: 'Sinyal GPS kurang akurat. Buka jendela atau keluar ruangan, lalu ulangi.' };
            if (/fitur wfh tidak aktif/.test(l)) return { code: 'MODE_DITOLAK', msg: 'Mode WFH sedang tidak diaktifkan oleh sekolah.' };
            if (/kuota wfh/.test(l)) return { code: 'MODE_DITOLAK', msg: s.replace(/\s+/g, ' ').trim() };
            if (/pilih salah satu antara mode dinas/.test(l)) return { code: 'INPUT', msg: 'Pilih salah satu saja: Mode Dinas atau WFH, bukan keduanya.' };
            if (/(wajib mengisi keterangan|wajib mengisi alasan)/.test(l)) return { code: 'INPUT', msg: s.replace(/\s+/g, ' ').trim() };
            if (/foto wajib/.test(l)) return { code: 'INPUT', msg: 'Presensi ini mewajibkan foto. Biarkan kamera aktif, lalu ulangi.' };
            if (/waktu perangkat tidak valid/.test(l)) return { code: 'SERVER', msg: 'Jam perangkat Anda berbeda lebih dari 5 menit dari jam server. Aktifkan pengaturan waktu otomatis, lalu ulangi.' };
            if (/sync offline hanya bisa untuk hari ini/.test(l)) return { code: 'SERVER', msg: 'Antrean offline hanya berlaku untuk hari yang sama. Connect internet lalu kirim ulang, atau absen lewat admin.' };
            if (/terlalu banyak|gagal menyimpan absensi/.test(l)) return { code: 'SERVER', msg: 'Belum bisa disimpan sekarang. Tunggu sebentar lalu tekan Pindai Ulang.' };
            if (/terjadi kesalahan sistem/.test(l)) return { code: 'SERVER', msg: 'Sistem bermasalah saat menyimpan presensi Anda. Coba lagi sebentar; bila terus gagal, hubungi admin.' };
            if (/jurnal/i.test(l)) return { code: 'JURNAL', msg: s.replace(/\s+/g, ' ').trim() };
            if (/jaringan|tidak merespons/.test(l)) return { code: 'SERVER', msg: 'Koneksi terputus. Periksa internet Anda, lalu ulangi.' };
            return null;
        }

        // Bersihkan teks yang tidak pantas muncul di layar guru.
        function rapikanPesan(m) {
            return String(m || '')
                // tanggal mentah "(Tgl: 2026-11-02)" / "(2026-11-02)"
                .replace(/\(\s*Tgl:?\s*\d{4}-\d{2}-\d{2}\s*\)/gi, '')
                .replace(/\(\s*\d{4}-\d{2}-\d{2}\s*\)/g, '')
                // kutipan motivasi multi-baris yang ditempel server di akhir pesan
                .replace(/\n{2,}[\s\S]*$/, '')
                // sisa detail exception server
                .replace(/:(.*)\b(?:SQL|SQLSTATE|stack trace|on line \d+).*$/i, ':')
                .replace(/\s{2,}/g, ' ')
                .trim();
        }

        // Buka panel Mode Dinas / WFH di dalam modal FaceScan dan sorot isiannya.
        function bukaModePanel() {
            const panel = $('fsModePanel');
            if (panel) {
                panel.open = true;
                try { panel.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e) {}
            }
            const dinas = $('dinasCheck');
            const ket = $('dinasKeterangan');
            if (ket && dinas && dinas.checked) {
                try { ket.focus({ preventScroll: true }); } catch (e) {}
            }
        }

        function showError(msg, showLegacy, code) {
            const box = $('facescan-error');
            const teks = rapikanPesan(msg);
            box.classList.remove('hidden');
            box.classList.add('flex');
            const ton = ERROR_TONES[code] || 'error';
            box.dataset.state = ton;
            const isRange = code === 'OUT_OF_RANGE';
            // Server menolak pulang karena jam belum tiba. Wajah sudah lolos,
            // jadi memindai ulang tidak mengubah apa pun. Tawarkan jalur pulang
            // awal: isi alasan sekali, presensi langsung dikirim ulang.
            const bolehPulangAwal = code === 'BELUM_WAKTU' && S.target === 'PULANG' && /belum waktunya pulang/i.test(String(msg || ''));
            // Mode Dinas yang dicentang tanpa alasan juga diberi pintu yang sama:
            // "Pindai Ulang" akan gagal berulang sampai alasannya diisi.
            const modeSekarang = (code === 'INPUT') ? modeAbsenDipilih() : null;
            const isDinasKurang = !!(modeSekarang && modeSekarang.is_dinas && !modeSekarang.keterangan);
            const kePanelMode = isRange || isDinasKurang;
            const cancel = $('facescan-cancel');
            if (cancel) cancel.textContent = ton === 'info' ? 'Mengerti' : (kePanelMode ? 'Tutup' : 'Batalkan');
            const retry = $('facescan-retry');
            if (retry) {
                if (bolehPulangAwal) {
                    retry.className = RETRY_BRAND;
                    retry.innerHTML = '<i class="bi bi-box-arrow-right"></i> Pulang Awal';
                    retry.onclick = function () { ajukanPulangAwal(); };
                } else if (kePanelMode) {
                    // Memindai ulang tidak akan mengubah hasil sebelum mode/alasan
                    // diisi, jadi aksi utama diarahkan ke panel opsi di modal ini.
                    retry.className = RETRY_BRAND;
                    retry.innerHTML = '<i class="bi bi-shield-check"></i> ' + (isRange ? 'Buka Mode Dinas / WFH' : 'Lengkapi Alasan Dinas');
                    retry.onclick = function () { bukaModePanel(); };
                } else {
                    retry.className = RETRY_PRIMARY;
                    retry.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Pindai Ulang';
                    retry.onclick = function () { if (!S.busy) start(); };
                }
            }
            $('facescan-error-text').textContent = teks;
            setStatus(ERROR_STATUS[code] || 'Gagal memindai', ton === 'error' ? false : null);
            setHint(bolehPulangAwal
                ? 'Bila harus pulang lebih awal (sakit / berhalangan), tekan Pulang Awal lalu isi alasannya.'
                : (ERROR_HINTS[code] || 'Periksa izin perangkat dan koneksi, lalu coba lagi.'));
            setViewportState(ton, bolehPulangAwal ? 'Belum waktunya pulang' : (ERROR_TITLES[code] || 'Pemindaian terhenti'), bolehPulangAwal ? 'Wajahnya sudah sesuai — tinggal waktunya.' : (ERROR_SUBS[code] || 'Silakan coba lagi.'));
            const v = $('facescan-video');
            v.classList.add('hidden'); v.srcObject = null;
            $('facescan-fallback').classList.remove('hidden');
            $('facescan-fallback').classList.add('flex');
            const ic = $('facescan-fallback-icon');
            if (ic) {
                ic.className = 'bi ' + (ERROR_ICONS[code] || 'bi-exclamation-triangle');
            }
            return ton;
        }
        // Titik masuk seragam untuk semua penolakan: tebak kode dari pesan server
        // bila pemanggil belum menyertakannya, lalu tampilkan dengan nada yang pas.
        function tampilkanPenolakan(err) {
            let code = err.code || 'UNKNOWN';
            let msg = err.msg || 'Presensi belum tersimpan.';
            if (code === 'SERVER') {
                const t = tebakPesanServer(err.msg);
                if (t) { code = t.code; msg = t.msg; }
            }
            if (code === 'UNKNOWN' || !ERROR_TITLES[code]) {
                const t = tebakPesanServer(err.msg);
                if (t) { code = t.code; msg = t.msg; }
            }
            const ton = showError(msg, !!err.legacy, code);
            bunyi(ton === 'error' ? 'gagal' : 'peringatan');
            setProgress(0);
            return ton;
        }
        function hideError() {
            const box = $('facescan-error');
            box.classList.add('hidden');
            box.classList.remove('flex');
        }

        // Pulang sebelum jamnya: wajah sudah lolos, jadi guru tidak perlu
        // memindai ulang. Alasan diisi sekali di sini, lalu presensi dikirim
        // ulang memakai hasil pindai yang masih tersimpan di memori.
        async function ajukanPulangAwal() {
            if (S.busy || typeof Swal === 'undefined') return;
            const jam = (String(($('facescan-error-text') || {}).textContent || '').match(/\b(\d{1,2}[:.]\d{2})/) || [])[1] || '';
            const r = await Swal.fire({
                html: '<div style="text-align:left;font-size:12.5px;color:#475569;line-height:1.5;">'
                    + '<p style="margin:0 0 10px;">' + (jam ? 'Jam pulang Anda <b>' + jam + '</b>. ' : '')
                    + 'Anda akan pulang lebih awal dari jadwal.</p>'
                    + '<p style="margin:0;font-size:11.5px;color:#64748b;">Izin pulang awal tercatat dan menunggu verifikasi admin. Denda pulang awal ditahan sampai admin memutuskan.</p>'
                    + '</div>',
                title: 'Pulang Awal',
                input: 'text',
                inputLabel: 'Alasan pulang awal (wajib)',
                inputPlaceholder: 'mis. Sakit — harus berobat ke puskesmas',
                inputAttributes: { maxlength: 200, autocomplete: 'off' },
                inputValidator: (v) => (String(v || '').trim().length < 3 ? 'Tulis alasan pulang awal dulu.' : undefined),
                showCancelButton: true,
                confirmButtonText: 'Kirim & Pulang Awal',
                cancelButtonText: 'Batal',
                reverseButtons: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b'
            });
            if (!r || !r.isConfirmed) return;
            const alasan = String(r.value || '').trim().slice(0, 200);

            // Panel tidak punya sakelar lagi. Status dipasang di sini supaya
            // bila guru menekan Pindai Ulang, kiriman berikutnya tetap membawa
            // alasan yang sama.
            const cb = $('izinPulangAwalCheck'), ket = $('izinPulangKeterangan');
            if (cb) cb.checked = true;
            if (ket) ket.value = alasan;

            hideError();
            await kirimUlangCheckout();
        }

        // Kirim ulang check-out tanpa memindai ulang wajah.
        async function kirimUlangCheckout() {
            if (S.busy) return;
            S.busy = true;
            setStatus('Mengirim izin pulang awal...');
            setHint('Presensi pulang dikirim dengan alasan yang Anda isi.');
            setProgress(88);
            try {
                await submitStage();
            } catch (e) {
                tanganiGagal(e);
            } finally {
                S.busy = false;
            }
        }
        // Absen pulang ditolak karena sesi terjadwal belum selesai jurnalnya.
        // Dua kelompok dibedakan: "belum diisi" (tautan Isi) dan "menunggu
        // validasi" (jurnalnya sudah ada — tautan Lihat, bukan Isi).
        function showJurnalGate(payload) {
            const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const data = Array.isArray(payload) ? { sesi_belum_dijurnal: payload } : (payload || {});
            const belum = Array.isArray(data.sesi_belum_dijurnal) ? data.sesi_belum_dijurnal : [];
            const menunggu = Array.isArray(data.sesi_menunggu_validasi) ? data.sesi_menunggu_validasi : [];
            const petugas = Array.isArray(data.petugas_validasi) ? data.petugas_validasi : [];

            const metaSesi = function (s) {
                const jamKe = esc(String(s.jam_ke || '').trim());
                const dari = String(s.dari || '').trim();
                const sampai = String(s.sampai || '').trim();
                const rentang = esc(sampai ? (dari + '–' + sampai) : dari);
                return [jamKe ? 'Jam ' + jamKe : '', rentang].filter(Boolean).join(' · ');
            };
            const judul = function (s) {
                return esc((s.nama_kelas || 'Kelas') + ' · ' + (s.nama_mapel || 'Mapel'));
            };
            const rowIsi = function (s) {
                const idJadwal = parseInt(s.id_jadwal, 10) || 0;
                const href = BASE + '/guru/jurnal/create' + (idJadwal > 0 ? '?id_jadwal=' + idJadwal + '&kembali=absen' : '?kembali=absen');

                return `
                    <a href="${href}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;margin-bottom:8px;text-decoration:none;">
                        <span style="min-width:0;">
                            <span style="display:block;font-size:13px;font-weight:800;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${judul(s)}</span>
                            ${metaSesi(s) ? `<span style="display:block;font-size:11px;color:#64748b;">${metaSesi(s)}</span>` : ''}
                        </span>
                        <span style="flex-shrink:0;font-size:11px;font-weight:800;color:#4f46e5;"><i class="bi bi-pencil-square mr-1"></i> Isi</span>
                    </a>`;
            };
            const rowValidasi = function (s) {
                const idJurnal = parseInt(s.id_jurnal, 10) || 0;
                const href = idJurnal > 0 ? BASE + '/guru/jurnal/detail/' + idJurnal : BASE + '/guru/jurnal';
                const ditolak = String(s.validasi_status || '').toUpperCase() === 'REJECTED';
                const warna = ditolak ? '#e11d48' : '#d97706';
                const label = ditolak ? 'Perbaiki' : 'Lihat';

                return `
                    <a href="${href}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;margin-bottom:8px;text-decoration:none;">
                        <span style="min-width:0;">
                            <span style="display:block;font-size:13px;font-weight:800;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${judul(s)}</span>
                            <span style="display:block;font-size:11px;color:${warna};font-weight:700;">${ditolak ? 'Jurnal ditolak — perlu diperbaiki' : 'Menunggu validasi piket'}${metaSesi(s) ? ' · ' + metaSesi(s) : ''}</span>
                        </span>
                        <span style="flex-shrink:0;font-size:11px;font-weight:800;color:${warna};"><i class="bi bi-eye mr-1"></i> ${label}</span>
                    </a>`;
            };

            const judulMain = menunggu.length
                ? (belum.length ? 'Jurnal Mengajar Belum Lengkap' : 'Jurnal Menunggu Validasi')
                : 'Jurnal Mengajar Belum Lengkap';
            const subjudul = menunggu.length && !belum.length
                ? 'Jurnal sudah diisi; absen pulang terbuka setelah piket menyetujui.'
                : (menunggu.length ? 'Isi yang belum terisi, lalu minta validasi untuk yang sudah diisi.' : 'Isi jurnal sesi berikut, lalu ulangi absen pulang.');

            const namaPetugas = petugas.map((p) => String(p && p.nama ? p.nama : '').trim()).filter(Boolean);
            const catatan = menunggu.length
                ? (namaPetugas.length
                    ? `<i class="bi bi-person-check"></i> Validasi oleh guru piket hari ini: ${esc(namaPetugas.slice(0, 3).join(' / '))}${namaPetugas.length > 3 ? ' dan ' + (namaPetugas.length - 3) + ' guru piket lainnya' : ''}.`
                    : '<i class="bi bi-exclamation-triangle"></i> Belum ada guru piket terjadwal hari ini sebagai penanggung jawab validasi — hubungi admin presensi.')
                : '<i class="bi bi-info-circle"></i> Setelah jurnal tersimpan, ulangi absen pulang.';

            const bagian = [];
            if (belum.length) {
                bagian.push(`<div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.03em;margin:2px 0 6px;">Belum diisi (${belum.length})</div>${belum.map(rowIsi).join('')}`);
            }
            if (menunggu.length) {
                bagian.push(`<div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.03em;margin:10px 0 6px;">Menunggu validasi (${menunggu.length})</div>${menunggu.map(rowValidasi).join('')}`);
            }

            Swal.fire({
                html: `
                    <div style="text-align:left;padding:0 2px;">
                        <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px;">
                            <div style="flex-shrink:0;width:44px;height:44px;background:#eef2ff;color:#4f46e5;border-radius:14px;display:flex;align-items:center;justify-content:center;">
                                <i class="bi bi-journal-text" style="font-size:22px;"></i>
                            </div>
                            <div>
                                <h5 style="font-size:16px;font-weight:800;color:#1e293b;margin:0;">${judulMain}</h5>
                                <p style="font-size:11px;color:#64748b;margin:0;">${subjudul}</p>
                            </div>
                        </div>
                        <div style="margin-top:12px;">${bagian.join('')}</div>
                        <p style="font-size:11px;color:#94a3b8;margin:0;">${catatan}</p>
                    </div>`,
                showConfirmButton: true,
                confirmButtonText: 'Tutup',
                buttonsStyling: false,
                customClass: {
                    popup: 'rounded-3xl border-0 shadow-lg px-2 py-3',
                    confirmButton: '{{ $btnDasar }} bg-slate-50 text-slate-700 border-slate-200 w-full mt-2',
                    actions: 'flex flex-column w-100 px-3 mt-2'
                }
            });
        }
        function distM(a, b, c, d) {
            const R = 6371000, t = Math.PI / 180;
            const h = Math.sin((c - a) * t / 2) ** 2 + Math.cos(a * t) * Math.cos(c * t) * Math.sin((d - b) * t / 2) ** 2;
            return 2 * R * Math.asin(Math.sqrt(h));
        }
        // Jarak ramah dibaca: 850 m, 1,2 km, 5,5 km.
        function formatJarak(m) {
            m = Math.max(0, Number(m) || 0);
            if (m < 1000) return Math.round(m) + ' m';
            return (m / 1000).toFixed(1).replace('.', ',') + ' km';
        }
        function stopStream() {
            if (S.detectTimer) { clearInterval(S.detectTimer); S.detectTimer = null; }
            if (S.stream) { S.stream.getTracks().forEach((t) => t.stop()); S.stream = null; }
        }
        function resetUI() {
            hideError();
            setProgress(0);
            const m = $('facescan-modal');
            if (m) m.dataset.state = 'idle';
            const cancel = $('facescan-cancel');
            if (cancel) cancel.textContent = 'Batalkan';
            const retry = $('facescan-retry');
            if (retry) {
                retry.className = RETRY_PRIMARY;
                retry.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Pindai Ulang';
                retry.onclick = function () { if (!S.busy) start(); };
            }
            $('facescan-success').classList.add('hidden');
            $('facescan-ring').dataset.state = '';
            const v = $('facescan-video');
            v.classList.add('hidden'); v.srcObject = null;
            $('facescan-fallback').classList.remove('hidden');
            $('facescan-fallback').classList.add('flex');
            applyTargetBadge();
            setStep('Menyiapkan...');
            setStatus('Menyiapkan pemindai...');
            setHint('Posisikan wajah & tatap kamera.');
            setViewportState('idle', 'Kamera belum aktif', 'Pemindaian dimulai otomatis');
            $('facescan-loc-name').textContent = 'Mendeteksi GPS...';
            $('facescan-loc-dist').textContent = '—';
            $('facescan-loc-dist').dataset.tone = '';
        }
        function applyTargetBadge() {
            const b = $('facescan-target-badge');
            const masuk = S.target === 'MASUK';
            b.textContent = masuk ? 'Absen Masuk' : 'Absen Pulang';
            b.dataset.state = masuk ? 'masuk' : 'pulang';
            $('facescan-explainer').textContent = masuk
                ? 'Terdeteksi: Anda belum melakukan Absen Masuk'
                : 'Terdeteksi: Anda siap melakukan Absen Pulang';
            aturPanelMode();
        }

        // Isi panel opsi mengikuti target absen. Saat MASUK hanya Mode Dinas /
        // WFH yang berguna; saat PULANG hanya Pulang Awal, karena status
        // dinas/WFH pulang dibaca server dari catatan absen masuk — dua sakelar
        // itu tidak berpengaruh apa pun dan hanya membuat guru ragu.
        function aturPanelMode() {
            const pulang = S.target === 'PULANG';
            const pasang = function (id, tampil) {
                const el = $(id);
                if (el) el.classList.toggle('hidden', !tampil);
            };
            pasang('dinasRow', !pulang);
            pasang('wfhCheckContainer', !pulang);
            pasang('izinPulangContainer', pulang);
            const judul = $('fsModePanelTitle');
            if (judul) judul.textContent = pulang ? 'Izin pulang awal' : 'Opsi dinas / WFH';

            // Pilihan pulang awal yang tertinggal dari sesi lain tidak boleh
            // ikut terkirim saat absen masuk.
            if (!pulang) {
                const cb = $('izinPulangAwalCheck');
                if (cb && cb.checked) {
                    cb.checked = false;
                    const ket = $('izinPulangKeterangan');
                    if (ket) ket.value = '';
                }
            }
        }

        async function teguranGate() {
            let list = [];
            try {
                const res = await getJson(BASE + '/presensi/surat-saya');
                list = (res && res.status && Array.isArray(res.data)) ? res.data : [];
            } catch (e) { list = []; }
            if (!list.length) return true;
            return await showTeguranModal(list);
        }

        /**
         * Modal komitmen surat teguran. Non-dismissable: hanya tertutup setelah
         * frasa persis diketik dan /presensi/surat-ack berhasil menyimpan.
         * Setelah konfirmasi, pemanggil boleh melanjutkan absen seperti biasa.
         */
        async function showTeguranModal(list) {
            if (!list || !list.length) return true;
            const ids = list.map((L) => L.id);
            const items = list.map((L) => (
                '<div style="display:flex;align-items:center;gap:10px;text-align:left;background:#fff;border:1px solid #fecdd3;border-left:4px solid var(--brand-600);border-radius:12px;padding:8px 10px;margin-bottom:8px;">' +
                '<div style="flex:1;min-width:0;"><div style="font-size:12px;font-weight:800;color:#1e293b;">' + String(L.level_text || '').replace(/[<>&"']/g, '') + '</div>' +
                '<div style="font-size:10.5px;color:#64748b;">' + String(L.bulan_text || '') + ' ' + String(L.tahun || '') + '</div></div>' +
                '<a href="' + String(L.download_url || '#') + '" target="_blank" style="flex-shrink:0;width:38px;height:38px;border-radius:12px;background:var(--primary-50);color:var(--primary-600);display:flex;align-items:center;justify-content:center;font-size:17px;text-decoration:none;"><i class="bi bi-file-earmark-pdf"></i></a></div>'
            )).join('');
            const r = await Swal.fire({
                html: '<div style="text-align:center;margin-bottom:10px;"><div style="display:inline-flex;width:52px;height:52px;border-radius:18px;background:#fee2e2;color:#dc2626;align-items:center;justify-content:center;font-size:24px;"><i class="bi bi-envelope-exclamation-fill"></i></div>' +
                    '<div style="font-size:16px;font-weight:800;color:#1e293b;margin-top:8px;">Surat Teguran</div>' +
                    '<p style="font-size:12px;color:#64748b;margin:4px 0 0;">Anda memiliki <b style="color:#b91c1c;">' + list.length + ' surat</b> yang wajib dibaca sebelum absen.</p></div>' +
                    '<div style="max-height:26vh;overflow-y:auto;">' + items + '</div>' +
                    '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:12px;margin-top:6px;">' +
                    '<div style="font-size:11.5px;font-weight:700;color:#334155;">Ketik persis kalimat berikut:</div>' +
                    '<div style="background:#fff;border:1px dashed var(--brand-300);border-radius:10px;padding:8px 10px;margin:8px 0 10px;font-size:13px;font-weight:800;color:var(--brand-600);">ya, saya akan meningkatkan disiplin</div>' +
                    '<input id="facescan-teguran-frasa" class="swal2-input" style="margin:0;width:100%;text-align:center;" placeholder="ketik di sini..." autocomplete="off"></div>',
                width: '26rem', allowOutsideClick: false, allowEscapeKey: false,
                showCancelButton: false, confirmButtonText: 'Konfirmasi & Lanjutkan Absen', confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                didOpen: () => {
                    const btn = Swal.getConfirmButton(), input = document.getElementById('facescan-teguran-frasa');
                    btn.disabled = true; btn.style.opacity = 0.5;
                    input.addEventListener('input', () => {
                        const ok = input.value.trim().toLowerCase() === TEGURAN_FRASA;
                        btn.disabled = !ok; btn.style.opacity = ok ? 1 : 0.5;
                    });
                    setTimeout(() => input.focus(), 300);
                },
                preConfirm: () => {
                    const val = (document.getElementById('facescan-teguran-frasa').value || '');
                    if (val.trim().toLowerCase() !== TEGURAN_FRASA) {
                        Swal.showValidationMessage('Teks belum tepat.');
                        return false;
                    }
                    const data = { ids: ids, konfirmasi: val };
                    data[CSRF_NAME] = CSRF_HASH;
                    return postForm(BASE + '/presensi/surat-ack', data).then((res) => {
                        if (res && res.status) return true;
                        Swal.showValidationMessage((res && res.message) || 'Gagal menyimpan konfirmasi.');
                        return false;
                    }).catch(() => { Swal.showValidationMessage('Gagal terhubung ke server.'); return false; });
                }
            });
            return !!(r && r.isConfirmed && r.value);
        }

        function gpsStage() {
            setStep('Cek Lokasi');
            setStatus('Memeriksa koordinat GPS...'); setProgress(8);
            setHint('Pastikan GPS aktif dan Anda berada di area sekolah.');
            bunyi('tik');
            return new Promise((resolve, reject) => {
                if (!navigator.geolocation) return reject({ code: 'NO_GPS', msg: 'Perangkat tidak mendukung GPS', legacy: true });
                navigator.geolocation.getCurrentPosition((pos) => {
                    S.lat = pos.coords.latitude; S.lng = pos.coords.longitude; S.acc = pos.coords.accuracy || 0;
                    let best = null, bd = Infinity;
                    (LOCATIONS || []).forEach((l) => {
                        const d = distM(S.lat, S.lng, parseFloat(l.lat), parseFloat(l.lng));
                        if (d < bd) { bd = d; best = l; }
                    });
                    if (!best) {
                        $('facescan-loc-name').textContent = 'Lokasi belum disetting';
                        $('facescan-loc-dist').textContent = '—';
                        $('facescan-loc-dist').dataset.tone = '';
                        return reject({ code: 'NO_LOC', msg: 'Titik lokasi belum disetting admin. Hubungi admin sekolah.' });
                    }
                    const r = parseFloat(best.radius_meter) || 0;
                    S.locName = best.nama_lokasi || 'Lokasi Kantor';
                    S.locDist = Math.round(bd);
                    S.inRange = r > 0 ? bd <= r : true;
                    $('facescan-loc-name').textContent = S.locName;
                    const dd = $('facescan-loc-dist');
                    dd.textContent = formatJarak(S.locDist) + ' · ' + (S.inRange ? 'Dalam radius' : 'Di luar radius');
                    dd.dataset.tone = S.inRange ? 'ok' : 'far';
                    setProgress(30);
                    if (!S.inRange) {
                        // Mode Dinas / WFH membuat radius tidak lagi menjadi penghalang,
                        // jadi mode dibaca di sini — bukan dengan melempar guru ke
                        // pemindai lama seperti sebelumnya.
                        const mode = modeAbsenDipilih();
                        if (mode.is_dinas || mode.is_wfh) {
                            if (mode.is_dinas && !mode.keterangan) {
                                bukaModePanel();
                                return reject({
                                    code: 'INPUT',
                                    msg: 'Mode Dinas wajib diisi alasannya. Isi kolom "Alasan tugas luar", lalu tekan Pindai Ulang.'
                                });
                            }
                            setHint('Mode ' + (mode.is_dinas ? 'Dinas' : 'WFH') + ' aktif. Menyiapkan kamera...');
                            return resolve();
                        }
                        bukaModePanel();
                        return reject({
                            code: 'OUT_OF_RANGE',
                            msg: 'Jarak ' + formatJarak(S.locDist) + ' — melebihi batas ' + formatJarak(r) + '. Bila Anda bertugas di luar, pilih Mode Dinas di bawah, isi alasannya, lalu tekan Pindai Ulang.'
                        });
                    }
                    setHint('Lokasi sesuai. Menyiapkan kamera...');
                    resolve();
                }, (err) => {
                    // err.message dari browser berbahasa Inggris ("User denied
                    // Geolocation") dan tidak dipahami guru — terjemahkan
                    // berdasarkan kode agar langsung tahu yang harus dilakukan.
                    const gpsMsg = {
                        1: 'Izin lokasi ditolak. Ketuk ikon gembok di address bar browser, izinkan akses lokasi, lalu ulangi.',
                        2: 'Sinyal GPS tidak terdeteksi. Coba bergerak ke tempat terbuka, atau matikan-nyalakan GPS.',
                        3: 'GPS terlalu lama merespons. Pastikan GPS aktif, lalu ulangi.'
                    }[err && err.code] || 'GPS gagal dideteksi. Pastikan GPS aktif dan izin lokasi diberikan, lalu ulangi.';
                    reject({ code: 'NO_GPS', msg: gpsMsg, legacy: true });
                },
                { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
            });
        }

        async function ensureModels() {
            if (S.modelsLoaded || (window.faceapi && window.faceapi.nets && window.faceapi.nets.tinyFaceDetector.isLoaded)) {
                S.modelsLoaded = true; return;
            }
            if (!window.faceapi) await muatFaceApi();
            if (!window.faceapi) throw { code: 'NO_MODEL', msg: 'Library AI wajah belum termuat. Muat ulang halaman.' };
            const loads = (u) => Promise.all([
                faceapi.nets.tinyFaceDetector.loadFromUri(u),
                faceapi.nets.faceLandmark68Net.loadFromUri(u),
                faceapi.nets.faceRecognitionNet.loadFromUri(u)
            ]);
            await loads(MODEL_LOCAL);
            S.modelsLoaded = true;
        }

        function faceStage() {
            setStep('Pindai Wajah');
            setStatus('Menyiapkan kamera...'); setProgress(36);
            setHint('Menyiapkan kamera dan AI wajah...');
            bunyi('tik');
            return (async () => {
                const video = $('facescan-video');
                try {
                    S.stream = await navigator.mediaDevices.getUserMedia({
                        video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false
                    });
                    video.srcObject = S.stream;
                    video.classList.remove('hidden');
                    $('facescan-fallback').classList.add('hidden');
                    $('facescan-fallback').classList.remove('flex');
                    setViewportState('scanning');
                    await video.play().catch(() => {});
                } catch (e) {
                    if (FOTO_WAJIB !== 1) {
                        S.foto = null;
                        setStatus('Kamera dilewati (foto tidak wajib)', true);
                        setHint('Foto tidak wajib. Melanjutkan verifikasi presensi.');
                        setViewportState('idle', 'Kamera dilewati', 'Foto tidak wajib untuk absensi ini');
                        setProgress(70);
                        return;
                    }
                    // Nama error browser (NotAllowedError, dst.) tidak dipahami
                    // guru — terjemahkan ke penyebab yang bisa ditindaklanjuti.
                    const namaErr = String((e && e.name) || '');
                    const kameraMsg =
                        (namaErr === 'NotAllowedError' || namaErr === 'PermissionDeniedError')
                            ? 'Izin kamera ditolak. Ketuk ikon gembok di address bar browser, izinkan kamera, lalu tekan Pindai Ulang.'
                        : (namaErr === 'NotFoundError' || namaErr === 'DevicesNotFoundError')
                            ? 'Kamera tidak ditemukan di perangkat ini. Gunakan perangkat yang memiliki kamera, atau absen melalui admin.'
                        : (namaErr === 'NotReadableError' || namaErr === 'TrackStartError')
                            ? 'Kamera sedang dipakai aplikasi lain (mis. Zoom / Google Meet). Tutup aplikasi tersebut, lalu tekan Pindai Ulang.'
                            : 'Kamera tidak bisa diakses. Pastikan kamera tidak diblokir browser, lalu tekan Pindai Ulang.';
                    throw { code: 'CAMERA_DENIED', msg: kameraMsg, legacy: true };
                }
                setStatus('Memuat AI wajah...');
                setHint('Memuat model verifikasi wajah...');
                await ensureModels().catch(() => {
                    throw { code: 'NO_MODEL', msg: 'Gagal memuat AI wajah. Periksa koneksi.', legacy: FOTO_WAJIB !== 1 };
                });
                setStatus('Posisikan wajah di dalam lingkaran...'); setProgress(44);
                setHint('Tatap kamera dan tahan posisi hingga verifikasi selesai.');
                const opts = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.25 });
                S.stable = 0; S.descriptor = null;
                const t0 = Date.now();
                await new Promise((resolve, reject) => {
                    S.detectTimer = setInterval(async () => {
                        if (!S.stream) { clearInterval(S.detectTimer); S.detectTimer = null; return reject({ code: 'ABORTED', msg: 'Dibatalkan' }); }
                        if (Date.now() - t0 > 25000) {
                            clearInterval(S.detectTimer); S.detectTimer = null;
                            return reject({ code: 'NO_FACE', msg: 'Wajah tidak terdeteksi. Coba lagi di tempat terang.', legacy: FOTO_WAJIB !== 1 });
                        }
                        try {
                            const det = await faceapi.detectSingleFace(video, opts).withFaceLandmarks().withFaceDescriptor();
                            if (det && det.descriptor) {
                                S.stable++;
                                S.descriptor = Array.from(det.descriptor);
                                const pct = 44 + Math.min(24, Math.round((S.stable / 6) * 24));
                                setProgress(pct);
                                setStatus('Wajah terdeteksi (' + Math.min(S.stable, 6) + '/6)');
                                if (S.stable >= 6) {
                                    clearInterval(S.detectTimer); S.detectTimer = null;
                                    // Capture frame
                                    const cv = $('facescan-canvas');
                                    cv.width = video.videoWidth || 640; cv.height = video.videoHeight || 480;
                                    cv.getContext('2d').drawImage(video, 0, 0, cv.width, cv.height);
                                    S.foto = cv.toDataURL('image/jpeg', 0.8);
                                    $('facescan-ring').dataset.state = 'ok';
                                    bunyi('tik');
                                    setProgress(70);
                                    setHint('Wajah terverifikasi. Mengirim presensi...');
                                    return resolve();
                                }
                            } else {
                                S.stable = 0;
                                setStatus('Posisikan wajah di dalam lingkaran...');
                            }
                        } catch (e) { /* abaikan frame gagal */ }
                    }, 300);
                });
            })();
        }

        // ── Outbox offline: antrean presensi saat koneksi putus ──
        // Server hanya menerima timestamp ±5 menit, jadi item kedaluwarsa
        // setelah 4 menit dan wajib dikirim ulang manual bila terlewat.
        const Outbox = (function () {
            const KEY = 'presensi_outbox_v1';
            const MAX_ITEMS = 3;
            const MAX_AGE_MS = 4 * 60 * 1000;
            // Server membandingkan timestamp dengan jam server (WITA), jadi
            // kirim jam WITA — bukan waktu lokal perangkat (selisih 1-2 jam di
            // WIB/WIT pasti ditolak) dan bukan UTC (toISOString, selisih ±8 jam).
            function localStamp(d) {
                const p = (n) => String(n).padStart(2, '0');
                return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
                    + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
            }
            function load() {
                try {
                    const arr = JSON.parse(localStorage.getItem(KEY) || '[]');
                    return Array.isArray(arr) ? arr : [];
                } catch (e) { return []; }
            }
            function save(arr) {
                try { localStorage.setItem(KEY, JSON.stringify(arr)); } catch (e) {}
            }
            function prune(arr) {
                const now = Date.now();
                return arr.filter(it => it && (now - (it.ts || 0)) < MAX_AGE_MS);
            }
            return {
                enqueue: function (url, data) {
                    let arr = prune(load());
                    if (arr.length >= MAX_ITEMS) arr.shift();
                    const payload = Object.assign({}, data, {
                        timestamp: localStamp(witaNow())
                    });
                    payload[CSRF_NAME] = CSRF_HASH;
                    arr.push({ url: url, data: payload, ts: Date.now() });
                    save(arr);
                    return true;
                },
                flush: async function () {
                    let arr = prune(load());
                    if (!arr.length) { save(arr); return; }
                    if (typeof navigator !== 'undefined' && navigator.onLine === false) return;
                    // Token item antrean bisa basi (disimpan sebelum refresh):
                    // segarkan sekali lalu tulis ulang token semua item. Tanpa
                    // ini tiap replay menjawab 403 dan mengotori log server.
                    if (!(await refreshCsrf(true))) { save(arr); return; } // sesi habis — jangan kirim token basi
                    arr.forEach(function (it) {
                        if (it && it.data) {
                            it.data[CSRF_NAME] = CSRF_HASH;
                            delete it.data._csrfRetried;
                        }
                    });
                    const gagalKirim = [];
                    const ditolakServer = [];
                    let settled = 0;
                    const total = arr.length;
                    function settle() {
                        settled++;
                        if (settled < total) return;
                        // Item yang ditolak server tidak ada gunanya dikirim ulang
                        // (alasannya tidak berubah dalam hitungan detik), jadi hanya
                        // item dengan kegagalan transport yang dipertahankan.
                        save(prune(gagalKirim));
                        if (typeof Swal === 'undefined') return;
                        if (!gagalKirim.length && !ditolakServer.length) {
                            Swal.fire({ icon: 'success', title: 'Presensi Terkirim', text: total + ' presensi offline berhasil dikirim.', timer: 2500, showConfirmButton: false });
                            bunyi('masuk');
                            try { location.reload(); } catch (e) {}
                            return;
                        }
                        // HTTP 200 belum berarti presensi tersimpan: server bisa
                        // membalas status:false (belum waktunya pulang, jurnal
                        // belum lengkap, radius, dsb). Mengaku "berhasil" di sini
                        // membuat guru tidak pernah tahu absennya ditolak.
                        const alasan = ditolakServer.concat(gagalKirim.map(() => 'Presensi tidak terkirim karena gangguan jaringan.'))
                            .map(d => rapikanPesan((tebakPesanServer(d.msg) || { msg: d.msg }).msg))
                            .filter(Boolean);
                        const unik = Array.from(new Set(alasan));
                        const teks = unik.length
                            ? (total > 1 ? unik.map((a, i) => (i + 1) + '. ' + a).join('\n') : unik[0])
                            : 'Presensi belum berhasil dikirim. Coba absen manual.';
                        bunyi(ditolakServer.length ? 'gagal' : 'peringatan');
                        Swal.fire({
                            icon: 'warning',
                            title: ditolakServer.length ? 'Presensi Ditolak Server' : 'Presensi Belum Terkirim',
                            text: teks + (ditolakServer.length ? '\n\nPresensi yang ditolak tidak dikirim ulang. Absen manual lewat admin bila masih perlu.' : ''),
                            confirmButtonText: 'Mengerti'
                        }).then(function () {
                            try { location.reload(); } catch (e) {}
                        });
                    }
                    arr.forEach(function (it) {
                        postForm(it.url, it.data)
                            .done(function (res) {
                                if (res && res.status) return settle();
                                ditolakServer.push({ msg: (res && res.message) || 'Presensi ditolak server.' });
                                settle();
                            })
                            .fail(function (xhr) {
                                // Jangan buang item saat 403: antrean kedaluwarsa
                                // otomatis (4 menit) dan dibuang hanya setelah
                                // gagal. Menghapus di sini bisa menghilangkan
                                // presensi tanpa jejak.
                                gagalKirim.push(it);
                                settle();
                            });
                    });
                }
            };
        })();
        if (typeof window !== 'undefined') {
            window.addEventListener('online', function () { try { Outbox.flush(); } catch (e) {} });
        }

        // ── Opsi dinas / WFH ─────────────────────────────────────────────
        // Dulu kedua sakelar ini hanya hiasan: submitStage selalu mengirim
        // is_dinas:0, is_wfh:0, keterangan:'' sehingga guru yang benar-benar
        // tugas luar tercatat telat/di luar radius, dan WFH tidak pernah
        // mengikuti jadwal serta kuota WFH di server.
        function modeAbsenDipilih() {
            const dinasEl = $('dinasCheck'), wfhEl = $('wfhCheck'), ketEl = $('dinasKeterangan');
            const isDinas = !!(dinasEl && dinasEl.checked);
            const isWfh = !!(wfhEl && wfhEl.checked);
            const ket = isDinas ? String((ketEl && ketEl.value) || '').trim().slice(0, 200) : '';

            return { is_dinas: isDinas ? 1 : 0, is_wfh: isWfh ? 1 : 0, keterangan: ket };
        }

        // Mode pulang: hanya opsi izin pulang awal (sakit/berhalangan).
        // Server menahan denda sampai admin memutuskan — bukan pembebasan
        // langsung, karena alasan masih self-declared.
        function modePulangDipilih() {
            const el = $('izinPulangAwalCheck'), ketEl = $('izinPulangKeterangan');
            const aktif = !!(el && el.checked);
            const ket = aktif ? String((ketEl && ketEl.value) || '').trim().slice(0, 200) : '';

            return { is_dinas: 0, is_wfh: 0, keterangan: ket, izin_pulang_awal: aktif ? 1 : 0 };
        }

        (function bindModeAbsen() {
            const dinasEl = $('dinasCheck'), wfhEl = $('wfhCheck'), ketWrap = $('dinasKetContainer'), ketEl = $('dinasKeterangan');
            if (!dinasEl || !wfhEl) return;
            const sync = function () {
                // Server menolak dinas + WFH sekaligus; lebih baik dibersihkan
                // di tempat daripada guru menerima error setelah memindai wajah.
                if (wfhEl.checked && dinasEl.checked) {
                    dinasEl.checked = false;
                    if (ketEl) ketEl.value = '';
                }
                if (ketWrap) ketWrap.classList.toggle('hidden', !dinasEl.checked);
            };
            dinasEl.addEventListener('change', sync);
            wfhEl.addEventListener('change', sync);
            sync();
        })();

        async function confirmPeringatanAbsen(message) {
            const r = await Swal.fire({
                title: 'Peringatan Kehadiran',
                text: rapikanPesan(message) || 'Absensi Anda perlu konfirmasi.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, lanjutkan absen',
                cancelButtonText: 'Batal',
                confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                cancelButtonColor: '#64748b',
            });

            return !!(r && r.isConfirmed);
        }

        async function submitStage() {
            setStep('Verifikasi');
            setStatus('Mengirim presensi...'); setProgress(85);
            setHint('Mengirim data presensi ke server...');
            bunyi('tik');
            await refreshCsrf(false);
            const url = BASE + (S.target === 'MASUK' ? '/presensi/check-in' : '/presensi/check-out');
            // Pulang TIDAK mengambil mode dari client: server membaca status
            // dinas/WFH dari record check-in (Attendance::checkOut), jadi flag
            // di sini hanya akan menimpa keterangan pulang dengan alasan dinas.
            const mode = (S.target === 'MASUK') ? modeAbsenDipilih() : modePulangDipilih();
            if (mode.is_dinas && mode.keterangan === '') {
                throw { code: 'INPUT', msg: 'Mode dinas wajib diisi alasannya. Buka "Opsi dinas / WFH" lalu isi Keterangan.' };
            }
            if (mode.izin_pulang_awal && mode.keterangan === '') {
                throw { code: 'INPUT', msg: 'Izin pulang awal wajib diisi alasannya (sakit / berhalangan). Tekan tombol Pulang Awal lalu isi alasannya.' };
            }

            const data = {
                lat: S.lat, lng: S.lng, foto: S.foto,
                is_dinas: mode.is_dinas, is_wfh: mode.is_wfh,
                accuracy: S.acc, confirm: 0, keterangan: mode.keterangan
            };
            if (mode.izin_pulang_awal) {
                data.izin_pulang_awal = 1;
            }
            if (S.descriptor) data.face_descriptor = JSON.stringify(S.descriptor);
            data[CSRF_NAME] = CSRF_HASH;

            // Payload peringatan dari server selalu membawa token CSRF baru;
            // dipakai ulang supaya kiriman konfirmasi tidak kena 403.
            const serapCsrf = function (r) {
                if (!r) return;
                const sumber = (r.data && r.data[CSRF_NAME]) ? r.data : r;
                if (sumber && sumber[CSRF_NAME]) CSRF_HASH = String(sumber[CSRF_NAME]);
            };
            const kirim = async function () {
                data[CSRF_NAME] = CSRF_HASH;
                const r = await postForm(url, data);
                serapCsrf(r);
                return r;
            };
            const perluAck = function (r) {
                return !!(r && !r.status && ((r.data && r.data.require_confirm) || r.require_confirm));
            };

            let res = null;
            try { res = await kirim(); }
            catch (xhr) {
                // Gate surat teguran dikembalikan sebagai HTTP 403, jadi branching
                // ini juga harus membaca responseJSON dari error jQuery.
                const body = (xhr && xhr.responseJSON) || null;
                if (body && body.data && body.data.require_teguran_ack) {
                    const okAck = await showTeguranModal(body.data.letters || []);
                    if (!okAck) throw { code: 'TEGURAN', msg: 'Konfirmasi surat teguran dibatalkan.' };
                    res = await kirim();
                } else if (xhr && xhr.status === 403 && !data._csrfRetried) {
                    // Token CSRF basi: ambil token segar sekali lalu ulangi
                    // submit. Bila refresh gagal, berarti sesi habis — minta
                    // login ulang, bukan error misterius.
                    if (await refreshCsrf(true)) {
                        data._csrfRetried = 1;
                        setStatus('Memperbarui sesi, mengirim ulang...');
                        res = await kirim();
                    } else {
                        throw { code: 'SESI', msg: 'Sesi kedaluwarsa. Muat ulang halaman lalu login kembali.' };
                    }
                } else {
                    // Koneksi putus (status 0 / offline): simpan ke outbox, kirim otomatis
                    // saat online kembali. Server hanya menerima timestamp ±5 menit,
                    // jadi antrean kedaluwarsa otomatis setelah ~4 menit.
                    const offline = (typeof navigator !== 'undefined' && navigator.onLine === false) || (xhr && xhr.status === 0);
                    if (offline) {
                        // Antrean offline tidak bisa menampilkan dialog, jadi
                        // peringatan kehadiran tidak dapat diakui di sini.
                        // Presensi tetap disimpan (catatannya yang penting —
                        // status & verifikasinya masih diputuskan server),
                        // dan Outbox.flush() di bawah tidak lagi mengaku
                        // "sukses" bila server menolak.
                        data.confirm = 1;
                        if (Outbox.enqueue(url, data)) {
                            throw { code: 'QUEUED', msg: 'Koneksi terputus. Presensi tersimpan di HP dan akan dikirim otomatis saat online.' };
                        }
                    }
                    const m = (body && body.message) || 'Server tidak merespons. Periksa koneksi internet Anda, lalu ulangi.';
                    throw { code: 'SERVER', msg: m };
                }
            }

            // Acknowledgement: server menahan absen guru dengan alpha >= 3 hari
            // berturut-turut / 3 / 7 / 10 hari dan membalas HTTP 200 dengan
            // status false + require_confirm. Selama submitStage selalu
            // mengirim confirm:1, peringatan itu tidak pernah dilihat guru —
            // dan absen >= 10 hari berubah jadi PENDING_VERIFICATION diam-diam.
            for (let ulangi = 0; ulangi < 3; ulangi++) {
                if (res && !res.status && res.data && res.data.require_teguran_ack) {
                    const okAck = await showTeguranModal(res.data.letters || []);
                    if (!okAck) throw { code: 'TEGURAN', msg: 'Konfirmasi surat teguran dibatalkan.' };
                    res = await kirim();
                    continue;
                }
                if (perluAck(res)) {
                    const lanjut = await confirmPeringatanAbsen(res.message);
                    if (!lanjut) throw { code: 'BATAL', msg: 'Absen dibatalkan — peringatan belum Anda akui.' };
                    data.confirm = 1;
                    res = await kirim();
                    continue;
                }
                break;
            }

            if (res && !res.status && res.data && ((Array.isArray(res.data.sesi_belum_dijurnal) && res.data.sesi_belum_dijurnal.length > 0)
                    || (Array.isArray(res.data.sesi_menunggu_validasi) && res.data.sesi_menunggu_validasi.length > 0))) {
                throw { code: 'JURNAL', msg: (res.message || 'Jurnal mengajar belum lengkap.'), data: res.data };
            }
            if (!(res && res.status)) throw { code: 'SERVER', msg: (res && res.message) || 'Presensi belum tersimpan. Silakan ulangi beberapa saat lagi.' };
            if ($('facescan-modal').classList.contains('hidden')) return;
            tampilSukses(res, {
                masuk: S.target === 'MASUK',
                dinas: mode.is_dinas === 1,
                wfh: mode.is_wfh === 1,
                offline: /offline/i.test(String(res.message || '')),
                lokasi: S.locName
            });
        }

        // Struk keberhasilan. Server sudah mengirim is_late / telat_menit /
        // status_pulang / pulang_cepat_menit / sapaan / nama_depan, tapi modal
        // FaceScan dulu membuang semuanya dan hanya menulis "Absen Masuk
        // Berhasil!" — guru tidak tahu ia tercatat telat sampai membuka rekap.
        function tampilSukses(res, ctx) {
            setProgress(100);
            $('facescan-modal').dataset.state = 'success';
            aturVisibilitas('success');
            const d = (res && res.data) || {};
            const menit = Math.max(0, parseInt(ctx.masuk ? d.telat_menit : d.pulang_cepat_menit, 10) || 0);
            const perluVerif = String(d.status_masuk || '').toUpperCase() === 'PENDING_VERIFICATION';
            const bukanMode = !ctx.dinas && !ctx.wfh;
            const telat = ctx.masuk && bukanMode && (d.is_late === true || menit > 0);
            const cepat = !ctx.masuk && bukanMode && (String(d.status_pulang || '').toUpperCase() === 'EARLY' || menit > 0);
            // Izin pulang awal belum final: denda ditahan sampai admin memutuskan.
            const izinPending = !ctx.masuk && d.izin_pulang_pending === true;
            // Status dinas / WFH pulang dibaca server dari catatan absen masuk,
            // jadi ctx.wfh selalu 0 di sini — pakai status_pulang dari server.
            const wfhPulang = !ctx.masuk && String(d.status_pulang || '').toUpperCase() === 'WFH';

            let ton = 'ok', teks = ctx.masuk ? 'Tepat Waktu' : 'Pulang Tepat Waktu';
            // Kalimat yang dibacakan. Default = judul struk, tapi untuk hasil
            // 'info' membacakan "berhasil" saat layarnya bilang "menunggu
            // verifikasi" justru membingungkan, jadi ucapannya ikut menyesuaikan.
            let ucapan = ctx.masuk ? 'Absen Masuk Berhasil' : 'Absen Pulang Berhasil';
            if (ctx.dinas) { ton = 'info'; teks = 'Tugas Luar · Menunggu Verifikasi'; ucapan = 'Pengajuan tugas luar terkirim, menunggu verifikasi admin'; }
            else if (ctx.wfh) { ton = 'info'; teks = 'WFH Tercatat'; ucapan = 'Absen WFH tercatat'; }
            else if (wfhPulang) { ton = 'info'; teks = 'Pulang WFH'; ucapan = 'Absen pulang WFH tercatat'; }
            else if (izinPending) { ton = 'info'; teks = 'Pulang Awal · Menunggu Verifikasi'; ucapan = 'Izin pulang awal terkirim, menunggu verifikasi admin'; }
            else if (perluVerif) { ton = 'info'; teks = 'Menunggu Verifikasi Admin'; ucapan = 'Presensi tercatat, menunggu verifikasi admin'; }
            else if (telat) { ton = 'warn'; teks = 'Terlambat ' + menit + ' Menit'; }
            else if (cepat) { ton = 'warn'; teks = 'Pulang ' + menit + ' Menit Lebih Awal'; }
            else if (ctx.offline) { ton = 'info'; teks = 'Tersimpan Offline'; ucapan = 'Presensi tersimpan, akan terkirim saat jaringan pulih'; }

            $('facescan-success-title').textContent = ctx.masuk ? 'Absen Masuk Berhasil' : 'Absen Pulang Berhasil';

            const pill = $('facescan-success-pill');
            pill.dataset.state = ton;
            pill.textContent = '';
            const ikonPill = document.createElement('i');
            ikonPill.className = 'bi ' + (ton === 'warn' ? 'bi-exclamation-circle-fill'
                : (ton === 'info' ? 'bi-info-circle-fill' : 'bi-check-circle-fill'));
            const teksPill = document.createElement('span');
            teksPill.textContent = teks;
            pill.appendChild(ikonPill);
            pill.appendChild(teksPill);

            const ic = $('facescan-success-icon');
            ic.className = 'rounded-full flex items-center justify-center text-white animate-[facescanPop_.4s_cubic-bezier(.34,1.56,.64,1)_forwards] motion-reduce:animate-none '
                + (ton === 'warn' ? 'bg-amber-500' : (ton === 'info' ? 'bg-sky-500' : 'bg-emerald-500'));

            const nama = [d.sapaan, d.nama_depan].filter(Boolean).join(' ').trim();
            let catatan = '';
            if (nama) {
                if (telat) catatan = 'Catat, ' + nama + ' — terlambat ' + menit + ' menit. Besok lebih awal, ya.';
                else if (cepat) catatan = 'Catat, ' + nama + ' — pulang ' + menit + ' menit lebih awal.';
                else catatan = 'Terima kasih, ' + nama + '. ' + (ctx.masuk ? 'Selamat bertugas.' : 'Hati-hati di jalan.');
            } else if (ctx.dinas) {
                catatan = 'Pengajuan tugas luar Anda dikirim ke admin untuk diverifikasi.';
            } else if (izinPending) {
                catatan = 'Izin pulang awal Anda tercatat dan menunggu verifikasi admin.';
            } else if (perluVerif) {
                catatan = 'Presensi Anda tercatat dan menunggu verifikasi admin.';
            }
            $('facescan-success-note').textContent = catatan;

            const baris = [['Pukul', witaHM() + ' WITA']];
            if (ctx.lokasi) baris.push(['Lokasi', ctx.lokasi]);
            const kotak = $('facescan-success-meta');
            kotak.textContent = '';
            baris.forEach(function (b) {
                const p = document.createElement('div');
                const ikon = document.createElement('i');
                ikon.className = 'bi ' + (b[0] === 'Pukul' ? 'bi-clock' : 'bi-geo-alt');
                const label = document.createElement('span');
                label.textContent = b[0] + ' ';
                const nilai = document.createElement('b');
                nilai.textContent = b[1];
                p.appendChild(ikon); p.appendChild(label); p.appendChild(nilai);
                kotak.appendChild(p);
            });

            $('facescan-success').classList.remove('hidden');
            setStatus('Berhasil', true);
            setHint(ton === 'warn' ? 'Presensi tersimpan — lihat statusnya di atas.' : 'Presensi tersimpan.');

            bunyi(ctx.masuk ? 'masuk' : 'pulang');
            if (ton === 'warn') setTimeout(() => bunyi('catatan'), 540);
            // Bacakan hasil setelah nada bel selesai agar tidak bertumpuk.
            ucapHasil(ucapan, ton === 'warn' ? 900 : 720);
            if (ton === 'ok' && typeof confetti === 'function') {
                try { confetti({ particleCount: 80, spread: 70, origin: { y: 0.6 } }); } catch (e) {}
            }
            if (S.dwellTimer) clearTimeout(S.dwellTimer);
            S.dwellTimer = setTimeout(() => { selesai(); }, 6000);
        }

        // Tutup struk lalu muat ulang agar kartu hari ini ikut diperbarui.
        function selesai() {
            if (S.sudahMuatUlang) return;
            S.sudahMuatUlang = true;
            if (S.dwellTimer) { clearTimeout(S.dwellTimer); S.dwellTimer = null; }
            closeModal();
            location.reload();
        }

        async function start() {
            if (S.busy) return;
            S.busy = true;
            resetUI();
            setStatus('Memulai pemindaian...'); setProgress(4);
            try {
                await gpsStage();
                await faceStage();
                await submitStage();
            } catch (e) {
                tanganiGagal(e);
            } finally {
                S.busy = false;
            }
        }

        // Satu tempat untuk semua kegagalan alur absen, dipakai jalur pindai
        // biasa maupun kirim ulang pulang awal.
        function tanganiGagal(e) {
            stopStream();
            const err = (e && e.msg) ? e : { code: 'UNKNOWN', msg: String((e && e.message) || e) };
            if (err.code === 'QUEUED') {
                showError(rapikanPesan(err.msg), false, 'QUEUED');
                setProgress(0);
                bunyi('catatan');
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Tersimpan di Perangkat',
                        text: 'Belum terkirim karena tidak ada koneksi. Jangan tutup aplikasi ini — presensi akan terkirim otomatis begitu online kembali.',
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#2563eb'
                    });
                }
            } else if (err.code === 'JURNAL') {
                bunyi('peringatan');
                closeModal();
                showJurnalGate(err.data || err.sessions || []);
                setProgress(0);
            } else if (err.code === 'BATAL' || err.code === 'TEGURAN') {
                // Guru membatalkan sendiri (tidak mengakui peringatan /
                // menutup modal teguran): ini bukan kegagalan sistem —
                // jangan tampilkan bingkai merah "Gagal memindai" yang
                // membuatnya mengira absensi error.
                closeModal();
                bunyi('tik');
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Absen Belum Dikirim',
                        text: err.msg + ' Ketuk tombol Absen lagi bila ingin melanjutkan.',
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#2563eb'
                    });
                }
            } else {
                tampilkanPenolakan(err);
            }
        }

        let scrollLocked = false;
        let hideTimer = null;
        function lockBody() {
            if (scrollLocked) return;
            scrollLocked = true;
            document.documentElement.style.overflow = 'hidden';
            document.body.style.overflow = 'hidden';
        }
        function unlockBody() {
            if (!scrollLocked) return;
            scrollLocked = false;
            document.documentElement.style.overflow = '';
            document.body.style.overflow = '';
        }
        function openModal() {
            const m = $('facescan-modal');
            if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
            lockBody();
            m.classList.remove('hidden');
            m.classList.add('flex');
            requestAnimationFrame(() => requestAnimationFrame(() => {
                m.classList.remove('opacity-0');
                m.classList.add('opacity-100');
                const c = $('facescan-cancel');
                if (c) c.focus({ preventScroll: true });
            }));
            requestAnimationFrame(() => {
                const card = $('facescan-modal-card');
                card.classList.remove('translate-y-6');
                card.classList.add('translate-y-0');
            });
        }
        function closeModal() {
            const m = $('facescan-modal');
            stopStream();
            unlockBody();
            m.classList.remove('opacity-100');
            m.classList.add('opacity-0');
            const card = $('facescan-modal-card');
            card.classList.add('translate-y-6');
            card.classList.remove('translate-y-0');
            if (hideTimer) clearTimeout(hideTimer);
            hideTimer = setTimeout(() => {
                hideTimer = null;
                m.classList.add('hidden');
                m.classList.remove('flex');
            }, 300);
        }
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (window.Swal && Swal.isVisible && Swal.isVisible()) return;
            if (!$('facescan-modal').classList.contains('hidden')) {
                e.preventDefault();
                if ($('facescan-modal').dataset.state === 'success') selesai();
                else closeModal();
            }
        });

        async function open() {
            if (TARGET0 === 'DONE') {
                Swal.fire({ icon: 'info', title: 'Selesai', text: 'Anda sudah menyelesaikan absensi hari ini.' });
                return;
            }
            S.target = TARGET0;
            resetUI();
            openModal();
            setStatus('Menyiapkan...');
            const okT = await teguranGate();
            if (!okT) { closeModal(); return; }
            if (IS_HOLIDAY && S.target === 'MASUK') {
                const c = await Swal.fire({
                    title: 'Konfirmasi Hari Libur',
                    html: '<p>' + HOLIDAY_REASON + '</p><small style="color:#64748b;">Yakin tetap absen?</small>',
                    icon: 'question', showCancelButton: true,
                    confirmButtonColor: '#f59e0b', confirmButtonText: 'Ya, Lanjutkan', cancelButtonText: 'Batal'
                });
                if (!c.isConfirmed) { closeModal(); return; }
            }
            applyTargetBadge();
            start();
        }

        // Alihkan tombol Absen (aplikasi & navbar) ke modal FaceScan
        document.addEventListener('click', function (e) {
            const trigger = e.target.closest('#btn-absen, #nav-btn-absen');
            if (!trigger) return;
            e.preventDefault();
            open();
        });

        // Coba kirim antrean offline saat halaman dibuka
        try { Outbox.flush(); } catch (e) {}
        sinkronTombolSuara();

        return {
            open: open,
            close: closeModal,
            selesai: selesai,
            restart: () => { if (!S.busy) start(); },
            toggleSound: toggleSuara,
            legacy: () => { bukaModePanel(); }
        };
    })();
</script>
