<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $judul ?? 'Display Bel Sekolah' }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-950 text-white antialiased">
    <div class="mx-auto flex min-h-screen max-w-5xl flex-col justify-between p-6 md:p-10">
        <!-- Header -->
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <p class="text-xs font-bold uppercase tracking-widest text-indigo-400">Sistem Bel Sekolah Otomatis</p>
                <h1 class="text-xl font-extrabold text-white md:text-2xl">{{ $setting->nama_sekolah ?? 'Sekolah' }}</h1>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" id="btn-enable-audio" onclick="aktifkanAudio()"
                    class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-500">
                    Aktifkan Audio Otomatis
                </button>
                <a href="{{ url('admin/bel') }}"
                    class="rounded-xl border border-slate-700 px-4 py-2 text-xs font-bold text-slate-300 no-underline hover:bg-slate-800">
                    Kembali
                </a>
            </div>
        </div>

        <!-- Clock Center -->
        <div class="my-8 text-center">
            <div id="live-date" class="mb-2 text-sm font-semibold uppercase tracking-widest text-slate-400">{{ date('d M Y') }}</div>
            <div id="live-clock" class="font-mono text-6xl font-black tracking-widest text-white md:text-8xl">{{ date('H:i:s') }}</div>
            <div id="status-banner" class="mt-5 inline-flex items-center gap-2 rounded-full border border-indigo-500/40 bg-indigo-500/10 px-5 py-2 text-sm font-semibold text-indigo-200">
                Menunggu sinkronisasi waktu server...
            </div>
        </div>

        <!-- Schedule Today -->
        <div class="rounded-3xl border border-slate-800 bg-slate-900/70 p-5">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-xs font-bold uppercase tracking-wider text-slate-400">Jadwal Bel Hari Ini</h2>
                <span id="next-bell-label" class="text-xs font-bold text-emerald-400">—</span>
            </div>
            <div id="bell-list" class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4">
                @forelse ($bells_today as $b)
                    <div class="rounded-2xl border border-slate-800 bg-slate-950/70 px-3 py-2.5">
                        <div class="font-mono text-lg font-extrabold text-indigo-300">{{ $b->jam }}</div>
                        <div class="truncate text-xs font-semibold text-slate-200">{{ $b->nama }}</div>
                    </div>
                @empty
                    <div class="col-span-full py-6 text-center text-xs text-slate-500">Tidak ada jadwal bel hari ini.</div>
                @endforelse
            </div>
        </div>
    </div>

    <script>
        const CSRF = @json(csrf_token());
        let audioCtx = null;
        let audioEnabled = false;
        const sudahBunyiLokal = new Set();

        function aktifkanAudio() {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            audioCtx = audioCtx || new AudioCtx();
            if (audioCtx.state === 'suspended') audioCtx.resume();
            audioEnabled = true;
            const btn = document.getElementById('btn-enable-audio');
            btn.textContent = 'Audio Aktif';
            btn.classList.remove('bg-emerald-600');
            btn.classList.add('bg-slate-700');
            putarNada('soft', 'Audio bel sekolah otomatis telah diaktifkan.');
        }

        function putarNada(nada, pesanTts) {
            if (!audioCtx) return;
            const patterns = {
                chime: [[523.25, 0, 0.35], [659.25, 0.35, 0.35], [783.99, 0.7, 0.6]],
                classic: [[880, 0, 0.25], [880, 0.32, 0.25], [880, 0.64, 0.55]],
                soft: [[440, 0, 0.5], [554.37, 0.5, 0.65]],
                urgent: [[987.77, 0, 0.2], [783.99, 0.22, 0.2], [987.77, 0.44, 0.2], [783.99, 0.66, 0.45]],
            };
            const seq = patterns[nada] || patterns.chime;
            const now = audioCtx.currentTime;
            seq.forEach(([freq, offset, dur]) => {
                const osc = audioCtx.createOscillator();
                const gain = audioCtx.createGain();
                osc.type = nada === 'soft' ? 'sine' : 'triangle';
                osc.frequency.setValueAtTime(freq, now + offset);
                gain.gain.setValueAtTime(0.001, now + offset);
                gain.gain.exponentialRampToValueAtTime(0.4, now + offset + 0.04);
                gain.gain.exponentialRampToValueAtTime(0.001, now + offset + dur);
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(now + offset);
                osc.stop(now + offset + dur + 0.05);
            });
            if (pesanTts && 'speechSynthesis' in window) {
                setTimeout(() => {
                    window.speechSynthesis.cancel();
                    const u = new SpeechSynthesisUtterance(pesanTts);
                    u.lang = 'id-ID';
                    u.rate = 0.95;
                    window.speechSynthesis.speak(u);
                }, 1450);
            }
        }

        async function pollBel() {
            try {
                const res = await fetch('{{ url('admin/bel/live-data') }}', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) return;
                const d = await res.json();
                document.getElementById('live-clock').textContent = d.server_time || '';
                document.getElementById('live-date').textContent = (d.hari_nama || '') + ', ' + (d.server_date || '');

                const banner = document.getElementById('status-banner');
                if (d.is_libur) {
                    banner.textContent = 'Hari Libur: ' + (d.alasan_libur || 'Libur Sekolah');
                    return;
                }

                if (d.next_bell) {
                    document.getElementById('next-bell-label').textContent = 'Berikutnya: ' + d.next_bell.jam + ' · ' + d.next_bell.nama;
                    banner.textContent = 'Bel berikutnya: ' + d.next_bell.nama + ' pukul ' + d.next_bell.jam;
                } else {
                    document.getElementById('next-bell-label').textContent = 'Semua bel hari ini selesai';
                    banner.textContent = 'Seluruh jadwal bel hari ini telah selesai.';
                }

                if (Array.isArray(d.due_now) && d.due_now.length > 0) {
                    for (const b of d.due_now) {
                        const key = d.server_date + ':' + b.id;
                        if (sudahBunyiLokal.has(key)) continue;
                        sudahBunyiLokal.add(key);
                        banner.textContent = 'BEL BERBUNYI: ' + b.nama + ' (' + b.jam + ')';
                        if (audioEnabled) {
                            putarNada(b.nada || 'chime', b.pesan_tts || b.nama);
                        }
                        const fd = new FormData();
                        fd.append('_token', CSRF);
                        fetch('{{ url('admin/bel') }}/' + b.id + '/mark-rung', { method: 'POST', body: fd });
                    }
                }
            } catch (e) {}
        }

        setInterval(pollBel, 5000);
        pollBel();
    </script>
</body>
</html>
