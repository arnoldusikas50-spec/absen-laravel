<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $judul ?? 'Display Bel Sekolah Otomatis' }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        @keyframes pulseRing {
            0% { transform: scale(0.95); opacity: 0.7; }
            70% { transform: scale(1.15); opacity: 0; }
            100% { transform: scale(0.95); opacity: 0; }
        }
        .ring-active::before {
            content: '';
            position: absolute;
            inset: -12px;
            border-radius: 9999px;
            border: 3px solid rgba(99, 102, 241, 0.7);
            animation: pulseRing 1.4s ease-out infinite;
        }
    </style>
</head>
<body class="min-h-screen bg-gradient-to-br from-slate-950 via-slate-900 to-indigo-950 text-white antialiased">
    <div class="mx-auto flex min-h-screen max-w-6xl flex-col justify-between p-5 md:p-8">
        <!-- Header -->
        <header class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-white/10 bg-white/5 px-5 py-3.5 backdrop-blur">
            <div class="flex items-center gap-3">
                <div class="relative flex h-11 w-11 items-center justify-center rounded-full bg-indigo-600 text-lg shadow-lg shadow-indigo-500/30" id="bell-icon-wrap">
                    <i class="bi bi-bell-fill"></i>
                </div>
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-indigo-300">Sistem Bel Sekolah Otomatis</p>
                    <h1 class="text-base font-extrabold text-white md:text-xl">{{ $setting->nama_sekolah ?? 'Sekolah' }}</h1>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-2 rounded-xl border border-white/10 bg-slate-900/60 px-3 py-1.5 text-xs">
                    <i class="bi bi-volume-up text-indigo-300"></i>
                    <input type="range" id="player-vol" min="10" max="100" value="90" class="w-20 accent-indigo-400">
                </div>
                <button type="button" id="btn-enable-audio" onclick="aktifkanAudio()"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-emerald-500">
                    <i class="bi bi-volume-up-fill"></i> Aktifkan Audio
                </button>
                <button type="button" onclick="tesSuara()" title="Putar nada uji untuk memastikan speaker berfungsi"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs font-bold text-slate-200 transition hover:bg-white/10">
                    <i class="bi bi-play-fill"></i> Tes Suara
                </button>
                <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-xl border border-white/10 bg-slate-900/60 px-3 py-2 text-xs font-semibold text-slate-200" title="Bunyikan teks Pesan Pengumuman (TTS) sesudah nada bel pada jadwal yang punya pesan">
                    <input type="checkbox" id="tts-toggle" class="accent-indigo-400"> Umumkan Suara
                </label>
                <button type="button" onclick="toggleFullscreen()"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-white/10 bg-white/5 text-slate-300 transition hover:bg-white/10" title="Layar penuh">
                    <i class="bi bi-arrows-fullscreen"></i>
                </button>
                <a href="{{ url('admin/bel') }}"
                    class="inline-flex items-center gap-1 rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs font-bold text-slate-300 no-underline transition hover:bg-white/10">
                    <i class="bi bi-arrow-left"></i> Panel
                </a>
            </div>
        </header>

        <div id="audio-peringatan" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-400/40 bg-amber-500/15 px-5 py-3 text-sm font-semibold text-amber-100">
            <span><i class="bi bi-exclamation-triangle-fill mr-1.5 text-amber-300"></i> Audio belum diaktifkan — bel hanya tampil di layar dan <b>tidak akan berbunyi</b>.</span>
            <button type="button" onclick="aktifkanAudio()" class="rounded-xl bg-emerald-600 px-3.5 py-1.5 text-xs font-bold text-white transition hover:bg-emerald-500">Aktifkan Audio Sekarang</button>
        </div>

        <!-- Hero Clock & Countdown -->
        <main class="my-6 grid grid-cols-1 items-center gap-6 lg:grid-cols-12">
            <div class="text-center lg:col-span-7">
                <div id="live-date" class="mb-2 text-xs font-bold uppercase tracking-[0.25em] text-indigo-300">{{ $hari_ini_nama ?? '' }}, {{ date('d M Y') }}</div>
                <div id="live-clock" class="font-mono text-6xl font-black tracking-wider text-white sm:text-7xl md:text-8xl tabular-nums">{{ date('H:i:s') }}</div>

                <div id="status-banner" class="mt-5 inline-flex items-center gap-2 rounded-full border border-indigo-400/30 bg-indigo-500/15 px-5 py-2 text-sm font-semibold text-indigo-100">
                    <i class="bi bi-broadcast"></i> Memuat jadwal dari server...
                </div>

                <!-- Day Progress -->
                <div class="mx-auto mt-6 max-w-md">
                    <div class="mb-1.5 flex justify-between text-[11px] font-semibold text-slate-400">
                        <span>Progres Bel Hari Ini</span>
                        <span id="progress-label" class="font-mono text-slate-200">0%</span>
                    </div>
                    <div class="h-2.5 overflow-hidden rounded-full bg-white/10">
                        <div id="progress-bar" class="h-full rounded-full bg-gradient-to-r from-indigo-500 via-blue-400 to-emerald-400 transition-all duration-700" style="width: 0%"></div>
                    </div>
                </div>
            </div>

            <!-- Next Bell Card -->
            <div class="rounded-3xl border border-indigo-400/20 bg-white/5 p-6 text-center backdrop-blur lg:col-span-5">
                <p class="text-[11px] font-bold uppercase tracking-[0.2em] text-slate-400">Bel Berikutnya</p>
                <div id="next-bell-name" class="mt-2 text-2xl font-extrabold text-white">—</div>
                <div id="next-bell-time" class="mt-1 font-mono text-xl font-bold text-indigo-300">--:--</div>
                <div class="mt-4 rounded-2xl bg-slate-950/60 px-4 py-3">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-slate-500">Hitung Mundur</p>
                    <div id="countdown" class="mt-1 font-mono text-4xl font-black tracking-widest text-emerald-400 tabular-nums">--:--:--</div>
                </div>
            </div>
        </main>

        <!-- Today's Timeline -->
        <section class="rounded-3xl border border-white/10 bg-white/5 p-5 backdrop-blur">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xs font-bold uppercase tracking-widest text-slate-300">
                    <i class="bi bi-calendar-check mr-1 text-indigo-400"></i> Jadwal Bel Hari Ini
                </h2>
                <span class="text-[11px] font-semibold text-slate-400">Mode Audio Aman (HTML5 WAV / MP3)</span>
            </div>
            <div id="bell-list" class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
                @forelse ($bells_today as $b)
                    <div class="rounded-2xl border border-white/10 bg-slate-950/60 px-3 py-2.5">
                        <div class="font-mono text-lg font-extrabold text-indigo-300">{{ $b->jam }}</div>
                        <div class="truncate text-xs font-semibold text-slate-200">{{ $b->nama }}</div>
                    </div>
                @empty
                    <div class="col-span-full py-6 text-center text-xs text-slate-400">Tidak ada jadwal bel hari ini.</div>
                @endforelse
            </div>
        </section>
    </div>

    <script>
        const CSRF = @json(csrf_token());
        const wavCache = {};
        let audioEl = null;
        let audioEnabled = false;
        let wakeLock = null;
        let antrianBel = [];
        let belSedangPutar = false;
        let lastNextBellJam = null;
        let serverDateStr = @json(date('Y-m-d'));
        let clockOffsetMs = 0;
        const sudahBunyiLokal = new Set();

        function buatWavBel(nada) {
            if (wavCache[nada]) return wavCache[nada];
            const patterns = {
                chime: [[523.25, 0, 0.45], [659.25, 0.42, 0.45], [783.99, 0.84, 0.7], [1046.5, 1.35, 0.9]],
                classic: [[880, 0, 0.25], [880, 0.34, 0.25], [880, 0.68, 0.65]],
                soft: [[440, 0, 0.55], [554.37, 0.5, 0.6], [659.25, 1.0, 0.8]],
                urgent: [[987.77, 0, 0.2], [783.99, 0.22, 0.2], [987.77, 0.44, 0.2], [783.99, 0.66, 0.2], [987.77, 0.88, 0.45]],
            };
            const seq = patterns[nada] || patterns.chime;
            const sampleRate = 22050;
            const totalSec = Math.max(...seq.map(([, o, d]) => o + d)) + 0.15;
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
                        const env = Math.min(1, lt / 0.015) * Math.exp(-3.0 * (lt / dur));
                        sample += (Math.sin(2 * Math.PI * freq * lt) * 0.72 + Math.sin(4 * Math.PI * freq * lt) * 0.22 + Math.sin(6 * Math.PI * freq * lt) * 0.06) * env * 0.55;
                    }
                }
                view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, sample)) * 32767, true);
            }
            const url = URL.createObjectURL(new Blob([buffer], { type: 'audio/wav' }));
            wavCache[nada] = url;
            return url;
        }

        // Cegah layar PC display tidur sehingga bel tidak terlewat.
        async function mintaWakeLock() {
            try {
                if ('wakeLock' in navigator && document.visibilityState === 'visible') {
                    wakeLock = await navigator.wakeLock.request('screen');
                    wakeLock.addEventListener('release', () => { wakeLock = null; });
                }
            } catch (e) {}
        }

        function aktifkanAudio() {
            audioEl = audioEl || new Audio();
            audioEnabled = true;
            const btn = document.getElementById('btn-enable-audio');
            btn.innerHTML = '<i class="bi bi-check-circle-fill"></i> Audio Aktif';
            btn.classList.remove('bg-emerald-600', 'hover:bg-emerald-500');
            btn.classList.add('bg-indigo-600');
            const peringatan = document.getElementById('audio-peringatan');
            if (peringatan) peringatan.classList.add('hidden');
            mintaWakeLock();
            putarNada('soft', null, 70);
        }

        function tesSuara() {
            if (!audioEnabled) {
                aktifkanAudio();
            } else {
                putarNada('classic', null, 90);
            }
        }

        // Pengumuman suara (TTS) opsional: hanya bila sakelar "Umumkan Suara" dinyalakan.
        function speakPesan(text, onDone) {
            const selesai = () => { if (typeof onDone === 'function') onDone(); };
            const toggle = document.getElementById('tts-toggle');
            if (!toggle || !toggle.checked || !text || typeof text !== 'string' || !('speechSynthesis' in window)) {
                selesai();
                return;
            }
            try {
                window.speechSynthesis.cancel();
                const u = new SpeechSynthesisUtterance(text.trim());
                u.lang = 'id-ID';
                u.rate = 1;
                let dipanggil = false;
                const sekali = () => { if (!dipanggil) { dipanggil = true; selesai(); } };
                u.onend = sekali;
                u.onerror = sekali;
                window.speechSynthesis.speak(u);
                setTimeout(sekali, Math.max(4000, text.trim().split(/\s+/).length * 450));
            } catch (e) {
                selesai();
            }
        }

        // Putar bel-berikunya secara berurutan bila lebih dari satu jatuh tempo sekaligus.
        function prosesAntrianBel() {
            if (belSedangPutar) return;
            const b = antrianBel.shift();
            if (!b) return;
            belSedangPutar = true;
            putarNada(b.nada || 'chime', b.audio_url || null, b.volume || 90, () => {
                speakPesan(b.pesan_tts || '', () => {
                    belSedangPutar = false;
                    prosesAntrianBel();
                });
            });
        }

        function toggleFullscreen() {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen?.();
            } else {
                document.exitFullscreen?.();
            }
        }

        function putarNada(nada, audioUrl = null, volumePct = 90, onDone = null) {
            let selesaiDipanggil = false;
            const selesai = () => {
                if (selesaiDipanggil) return;
                selesaiDipanggil = true;
                if (typeof onDone === 'function') onDone();
            };
            try {
                audioEl = audioEl || new Audio();
                audioEl.pause();
                audioEl.onended = selesai;
                audioEl.onerror = selesai;
                audioEl.src = audioUrl || buatWavBel(nada || 'chime');
                const master = Number((document.getElementById('player-vol') || {}).value || 90) / 100;
                audioEl.volume = Math.max(0.1, Math.min(1, (Number(volumePct || 90) / 100) * master));
                audioEl.currentTime = 0;

                const iconWrap = document.getElementById('bell-icon-wrap');
                if (iconWrap) {
                    iconWrap.classList.add('ring-active');
                    setTimeout(() => iconWrap.classList.remove('ring-active'), 4000);
                }

                const p = audioEl.play();
                if (p && typeof p.catch === 'function') p.catch(selesai);
                setTimeout(selesai, 60000); // jaga-jaga bila event ended tidak terpicu (audio panjang tetap aman)
            } catch (e) {
                selesai();
            }
        }

        function tickClock() {
            const now = new Date(Date.now() + clockOffsetMs);
            const pad = (n) => String(n).padStart(2, '0');
            document.getElementById('live-clock').textContent = pad(now.getHours()) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds());

            if (lastNextBellJam) {
                const [hh, mm] = lastNextBellJam.split(':').map(Number);
                const target = new Date(now.getTime());
                target.setHours(hh, mm, 0, 0);
                const diff = Math.max(0, Math.floor((target - now) / 1000));
                document.getElementById('countdown').textContent =
                    pad(Math.floor(diff / 3600)) + ':' + pad(Math.floor((diff % 3600) / 60)) + ':' + pad(diff % 60);
            } else {
                document.getElementById('countdown').textContent = '--:--:--';
            }
        }

        function renderList(bells, serverHm) {
            const wrap = document.getElementById('bell-list');
            if (!Array.isArray(bells) || bells.length === 0) {
                wrap.innerHTML = '<div class="col-span-full py-6 text-center text-xs text-slate-400">Tidak ada jadwal bel hari ini.</div>';
                document.getElementById('progress-bar').style.width = '0%';
                document.getElementById('progress-label').textContent = '0%';
                return;
            }
            let doneCount = 0;
            let nextFound = false;
            wrap.innerHTML = bells.map(b => {
                const rung = (b.last_rung_date === serverDateStr) || (b.jam < serverHm);
                if (rung) doneCount++;
                const isNext = !rung && !nextFound;
                if (isNext) nextFound = true;
                const cls = rung
                    ? 'border-emerald-500/30 bg-emerald-500/10'
                    : (isNext ? 'border-indigo-400 bg-indigo-500/20 shadow-lg shadow-indigo-500/20' : 'border-white/10 bg-slate-950/60');
                const tag = rung
                    ? '<span class="text-[9px] font-bold uppercase text-emerald-400">Selesai</span>'
                    : (isNext ? '<span class="text-[9px] font-bold uppercase text-indigo-300">Berikutnya</span>' : '<span class="text-[9px] text-slate-500">Terjadwal</span>');
                return `<div class="rounded-2xl border ${cls} px-3 py-2.5 transition">
                    <div class="flex items-center justify-between">
                        <span class="font-mono text-base font-black text-white">${b.jam}</span>
                        ${tag}
                    </div>
                    <div class="mt-0.5 truncate text-xs font-semibold text-slate-200">${b.nama}</div>
                </div>`;
            }).join('');
            const pct = Math.round((doneCount / bells.length) * 100);
            document.getElementById('progress-bar').style.width = pct + '%';
            document.getElementById('progress-label').textContent = pct + '% (' + doneCount + '/' + bells.length + ')';
        }

        async function pollBel() {
            try {
                const res = await fetch('{{ url('admin/bel/live-data') }}', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) return;
                // Sesi admin habis: fetch mengikuti redirect ke halaman login (HTML) — beri tahu dengan jelas.
                const contentType = res.headers.get('content-type') || '';
                if (res.redirected || contentType.includes('text/html')) {
                    document.getElementById('status-banner').innerHTML = '<i class="bi bi-exclamation-octagon-fill text-rose-300"></i> Sesi admin berakhir. Silakan login ulang, lalu buka kembali Display Bel ini.';
                    return;
                }
                const d = await res.json();
                if (d.server_ts) {
                    clockOffsetMs = (d.server_ts * 1000) - Date.now();
                }
                serverDateStr = d.server_date || serverDateStr;
                document.getElementById('live-date').textContent = (d.hari_nama || '') + ', ' + serverDateStr;

                const banner = document.getElementById('status-banner');
                if (d.is_libur) {
                    lastNextBellJam = null;
                    banner.innerHTML = '<i class="bi bi-calendar-x"></i> Hari Libur: ' + (d.alasan_libur || 'Libur Sekolah');
                    document.getElementById('next-bell-name').textContent = 'Libur';
                    document.getElementById('next-bell-time').textContent = '—';
                    renderList([], d.server_hm || '00:00');
                    return;
                }

                if (d.next_bell) {
                    lastNextBellJam = d.next_bell.jam;
                    document.getElementById('next-bell-name').textContent = d.next_bell.nama;
                    document.getElementById('next-bell-time').textContent = 'Pukul ' + d.next_bell.jam;
                    banner.innerHTML = '<i class="bi bi-broadcast"></i> Siaga · Berikutnya: ' + d.next_bell.nama + ' (' + d.next_bell.jam + ')';
                } else {
                    lastNextBellJam = null;
                    document.getElementById('next-bell-name').textContent = 'Selesai';
                    document.getElementById('next-bell-time').textContent = 'Semua jadwal hari ini berbunyi';
                    banner.innerHTML = '<i class="bi bi-check-circle-fill text-emerald-400"></i> Seluruh jadwal bel hari ini telah selesai.';
                }

                renderList(d.bells_today || [], d.server_hm || '00:00');

                if (Array.isArray(d.due_now) && d.due_now.length > 0) {
                    for (const b of d.due_now) {
                        const key = serverDateStr + ':' + b.id;
                        if (sudahBunyiLokal.has(key)) continue;
                        sudahBunyiLokal.add(key);
                        banner.innerHTML = '<i class="bi bi-bell-fill text-amber-300"></i> BEL BERBUNYI: ' + b.nama + ' (' + b.jam + ')';
                        if (audioEnabled) {
                            antrianBel.push(b);
                            prosesAntrianBel();
                        } else {
                            speakPesan(b.pesan_tts || '');
                        }
                        const fd = new FormData();
                        fd.append('_token', CSRF);
                        fetch('{{ url('admin/bel') }}/' + b.id + '/mark-rung', { method: 'POST', body: fd });
                    }
                }
            } catch (e) {}
        }

        // Ingat pilihan "Umumkan Suara" antar sesi tampil.
        const ttsToggle = document.getElementById('tts-toggle');
        if (ttsToggle) {
            ttsToggle.checked = localStorage.getItem('bel_display_tts') === '1';
            ttsToggle.addEventListener('change', () => {
                localStorage.setItem('bel_display_tts', ttsToggle.checked ? '1' : '0');
            });
        }

        // Tab kembali terlihat (baru dibuka / bangun dari sleep): segera cek bel, minta Wake Lock lagi.
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                if (audioEnabled) mintaWakeLock();
                pollBel();
            }
        });

        setInterval(tickClock, 1000);
        setInterval(pollBel, 5000);
        pollBel();
    </script>
</body>
</html>
