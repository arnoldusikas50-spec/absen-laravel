@extends('layouts.main')

@section('content')
<div class="fade-in-up space-y-4 px-4 pb-8 pt-4 md:px-6 md:pt-6">

    <x-ui.page-header
        :title="$judul"
        icon="bi-bell-fill"
        tone="indigo"
        subtitle="Kelola jadwal bel otomatis, sinkronisasi dari jadwal KBM, dan uji bunyi bel dengan Web Audio + TTS."
        :crumbs="['Data Akademik', 'Bel Sekolah']">
        <x-slot:actions>
            <button type="button" onclick="sinkronBelDariJadwal(false)"
                class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs font-bold text-emerald-700 hover:bg-emerald-100">
                <i class="bi bi-arrow-repeat"></i> Sinkron dari Jadwal KBM
            </button>
            <a href="{{ url('admin/bel/player') }}" target="_blank"
                class="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3.5 py-2 text-xs font-bold text-white no-underline hover:bg-indigo-700">
                <i class="bi bi-display"></i> Buka Display Bel
            </a>
            <button type="button" onclick="bukaModalBel()"
                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-bold text-white hover:bg-blue-700">
                <i class="bi bi-plus-lg"></i> Tambah Bel
            </button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($is_libur)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-800">
            <i class="bi bi-calendar-x mr-1"></i>
            Hari ini berstatus libur ({{ $alasan_libur ?: 'Libur Sekolah' }}). Bel otomatis tidak akan berbunyi.
        </div>
    @endif

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <!-- Ringkasan Hari Ini -->
        <x-ui.card title="Status Bel Hari Ini" icon="bi-broadcast" tone="emerald" class="lg:col-span-1">
            <div class="space-y-3 text-xs">
                <div class="rounded-xl bg-slate-900 px-4 py-4 text-center text-white">
                    <div id="bel-clock" class="font-mono text-3xl font-extrabold tracking-widest">{{ date('H:i:s') }}</div>
                    <div class="mt-1 text-[11px] text-slate-300">{{ date('d/m/Y') }}</div>
                </div>
                <div class="flex items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                    <span class="text-slate-500">Total bel aktif hari ini</span>
                    <span class="font-bold text-slate-800">{{ count($bells_today) }} jadwal</span>
                </div>
                <button type="button" onclick="bunyikanBel('chime')"
                    class="w-full rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-100">
                    <i class="bi bi-volume-up-fill mr-1"></i> Uji Nada Chime Sekolah
                </button>
                <button type="button" onclick="bunyikanBel('classic')"
                    class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">
                    <i class="bi bi-bell mr-1"></i> Uji Nada Bel Klasik
                </button>
                <p class="m-0 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-[11px] font-medium text-emerald-800">
                    <i class="bi bi-shield-check mr-1"></i> Mode audio aman aktif (HTML5 WAV) — tanpa <code>speechSynthesis</code> agar browser tidak menutup otomatis.
                </p>
                <p class="m-0 text-[11px] leading-relaxed text-slate-500">
                    Gunakan tombol <strong>Buka Display Bel</strong> di komputer speaker/ruang piket agar bel berbunyi otomatis mengikuti waktu server.
                </p>
            </div>
        </x-ui.card>

        <!-- Daftar Semua Jadwal Bel -->
        <x-ui.card title="Daftar Jadwal Bel" icon="bi-list-ul" tone="blue" bodyClass="p-0" class="lg:col-span-2"
            subtitle="Semua jadwal bel sekolah (harian maupun khusus per hari).">
            @if (empty($bells))
                <div class="p-6">
                    <x-ui.empty icon="bi-bell-slash" title="Belum Ada Jadwal Bel"
                        description="Klik 'Sinkron dari Jadwal KBM' untuk membuat jadwal bel otomatis dari jam pelajaran, atau tambahkan manual." />
                </div>
            @else
                <div class="overflow-x-auto">
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 text-left">Hari</th>
                            <th class="px-4 py-3 text-center">Jam</th>
                            <th class="px-4 py-3 text-left">Nama &amp; Jenis</th>
                            <th class="px-4 py-3 text-center">Nada</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </x-slot:head>
                        @foreach ($bells as $b)
                            <tr class="transition-colors hover:bg-slate-50/70">
                                <td class="whitespace-nowrap px-4 py-3 text-xs font-semibold text-slate-700">
                                    {{ $hari_list[(int) $b->hari] ?? ('Hari #'.$b->hari) }}
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-center font-mono text-xs font-bold text-indigo-700">
                                    {{ $b->jam }}
                                </td>
                                <td class="px-4 py-3">
                                    <div class="text-xs font-bold text-slate-800">{{ $b->nama }}</div>
                                    <div class="text-[11px] text-slate-500">{{ $jenis_list[$b->jenis] ?? $b->jenis }}</div>
                                    @if (!empty($b->pesan_tts))
                                        <div class="mt-0.5 line-clamp-1 text-[10px] italic text-slate-400">"{{ $b->pesan_tts }}"</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-center text-[11px] text-slate-600">
                                    {{ $nada_list[$b->nada] ?? $b->nada }}
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <button type="button" onclick="toggleBel({{ (int) $b->id }})"
                                        class="rounded-full px-2.5 py-0.5 text-[10px] font-bold {{ (int) $b->aktif === 1 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-500 border border-slate-200' }}">
                                        {{ (int) $b->aktif === 1 ? 'Aktif' : 'Nonaktif' }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">
                                    <button type="button"
                                        data-nada="{{ $b->nada }}"
                                        onclick="bunyikanBel(this.dataset.nada)"
                                        title="Tes bunyi"
                                        class="rounded-lg bg-indigo-50 px-2 py-1 text-xs text-indigo-600 hover:bg-indigo-100">
                                        <i class="bi bi-volume-up"></i>
                                    </button>
                                    <button type="button"
                                        onclick='editBel(@json($b))'
                                        title="Edit"
                                        class="rounded-lg bg-amber-50 px-2 py-1 text-xs text-amber-600 hover:bg-amber-100">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <button type="button" onclick="hapusBel({{ (int) $b->id }})"
                                        title="Hapus"
                                        class="rounded-lg bg-rose-50 px-2 py-1 text-xs text-rose-600 hover:bg-rose-100">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </div>
            @endif
        </x-ui.card>
    </div>
</div>

<!-- Modal Tambah/Edit Bel -->
<div id="modal-bel" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl">
        <div class="mb-3 flex items-center justify-between">
            <h3 id="modal-bel-title" class="text-sm font-bold text-slate-800">Tambah Jadwal Bel</h3>
            <button type="button" onclick="tutupModalBel()" class="text-slate-400 hover:text-slate-600"><i class="bi bi-x-lg"></i></button>
        </div>
        <form id="form-bel" onsubmit="simpanBel(event)" class="space-y-3 text-xs">
            <input type="hidden" name="id" id="bel-id">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Nama Bel *</label>
                    <input type="text" name="nama" id="bel-nama" required placeholder="Contoh: Masuk Jam Ke-1"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Jam (HH:MM) *</label>
                    <input type="time" name="jam" id="bel-jam" required
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                </div>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Hari</label>
                    <select name="hari" id="bel-hari" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($hari_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Jenis</label>
                    <select name="jenis" id="bel-jenis" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($jenis_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Nada</label>
                    <select name="nada" id="bel-nada" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($nada_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div>
                <label class="mb-1 block font-bold text-slate-700">Pesan Pengumuman Suara (TTS, opsional)</label>
                <textarea name="pesan_tts" id="bel-tts" rows="2" placeholder="Akan dibacakan otomatis setelah bunyi bel"
                    class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2"></textarea>
            </div>
            <div class="flex items-center justify-between pt-2">
                <label class="flex items-center gap-2 font-semibold text-slate-700">
                    <input type="checkbox" name="aktif" id="bel-aktif" value="1" checked> Aktif
                </label>
                <div class="flex gap-2">
                    <button type="button" onclick="tutupModalBel()" class="rounded-xl border border-slate-200 px-3.5 py-2 font-bold text-slate-600">Batal</button>
                    <button type="submit" class="rounded-xl bg-blue-600 px-3.5 py-2 font-bold text-white hover:bg-blue-700">Simpan</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
const BEL_CSRF = @json(csrf_token());

setInterval(() => {
    const el = document.getElementById('bel-clock');
    if (el) el.textContent = new Date().toLocaleTimeString('id-ID', { hour12: false });
}, 1000);

const belWavCache = {};
let belAudioEl = null;

function buatWavBel(nada) {
    if (belWavCache[nada]) return belWavCache[nada];
    const patterns = {
        chime: [[523.25, 0, 0.35], [659.25, 0.35, 0.35], [783.99, 0.7, 0.55]],
        classic: [[880, 0, 0.25], [880, 0.32, 0.25], [880, 0.64, 0.5]],
        soft: [[440, 0, 0.5], [554.37, 0.5, 0.65]],
        urgent: [[987.77, 0, 0.2], [783.99, 0.22, 0.2], [987.77, 0.44, 0.2], [783.99, 0.66, 0.4]],
    };
    const seq = patterns[nada] || patterns.chime;
    const sampleRate = 22050;
    const totalSec = Math.max(...seq.map(([, o, d]) => o + d)) + 0.1;
    const numSamples = Math.floor(sampleRate * totalSec);
    const buffer = new ArrayBuffer(44 + numSamples * 2);
    const view = new DataView(buffer);

    const writeStr = (off, s) => { for (let i = 0; i < s.length; i++) view.setUint8(off + i, s.charCodeAt(i)); };
    writeStr(0, 'RIFF');
    view.setUint32(4, 36 + numSamples * 2, true);
    writeStr(8, 'WAVE');
    writeStr(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true); // PCM
    view.setUint16(22, 1, true); // mono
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
                const env = Math.min(1, lt / 0.02) * Math.exp(-3.2 * (lt / dur));
                sample += Math.sin(2 * Math.PI * freq * lt) * env * 0.45;
            }
        }
        const clamped = Math.max(-1, Math.min(1, sample));
        view.setInt16(44 + i * 2, clamped * 32767, true);
    }

    const blob = new Blob([buffer], { type: 'audio/wav' });
    const url = URL.createObjectURL(blob);
    belWavCache[nada] = url;
    return url;
}

function bunyikanBel(nada) {
    try {
        const url = buatWavBel(nada || 'chime');
        if (!belAudioEl) {
            belAudioEl = new Audio();
        }
        belAudioEl.pause();
        belAudioEl.src = url;
        belAudioEl.currentTime = 0;
        const p = belAudioEl.play();
        if (p && typeof p.catch === 'function') {
            p.catch(() => {
                alert('Browser memblokir pemutaran audio otomatis. Klik halaman sekali lalu coba lagi.');
            });
        }
    } catch (e) {
        alert('Browser gagal memutar audio bel.');
    }
}

function bukaModalBel() {
    document.getElementById('modal-bel-title').textContent = 'Tambah Jadwal Bel';
    document.getElementById('form-bel').reset();
    document.getElementById('bel-id').value = '';
    document.getElementById('bel-aktif').checked = true;
    const m = document.getElementById('modal-bel');
    m.classList.remove('hidden'); m.classList.add('flex');
}
function editBel(b) {
    document.getElementById('modal-bel-title').textContent = 'Edit Jadwal Bel';
    document.getElementById('bel-id').value = b.id || '';
    document.getElementById('bel-nama').value = b.nama || '';
    document.getElementById('bel-jam').value = (b.jam || '').slice(0, 5);
    document.getElementById('bel-hari').value = String(b.hari ?? 0);
    document.getElementById('bel-jenis').value = b.jenis || 'ganti_jam';
    document.getElementById('bel-nada').value = b.nada || 'chime';
    document.getElementById('bel-tts').value = b.pesan_tts || '';
    document.getElementById('bel-aktif').checked = Number(b.aktif ?? 1) === 1;
    const m = document.getElementById('modal-bel');
    m.classList.remove('hidden'); m.classList.add('flex');
}
function tutupModalBel() {
    const m = document.getElementById('modal-bel');
    m.classList.add('hidden'); m.classList.remove('flex');
}
async function simpanBel(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('_token', BEL_CSRF);
    if (!document.getElementById('bel-aktif').checked) fd.set('aktif', '0');
    const res = await fetch('{{ url('admin/bel/store') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    if (res.ok && json && json.status) { window.location.reload(); } else { alert((json && json.message) || 'Gagal menyimpan'); }
}
async function toggleBel(id) {
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    const res = await fetch('{{ url('admin/bel') }}/' + id + '/toggle', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (res.ok) window.location.reload();
}
async function hapusBel(id) {
    if (!confirm('Hapus jadwal bel ini?')) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    const res = await fetch('{{ url('admin/bel') }}/' + id + '/delete', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (res.ok) window.location.reload();
}
async function sinkronBelDariJadwal(replace) {
    if (!confirm('Buat jadwal bel otomatis dari jadwal pelajaran KBM aktif?')) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    fd.append('replace', replace ? '1' : '0');
    const res = await fetch('{{ url('admin/bel/generate') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    alert((json && json.message) || 'Selesai');
    if (res.ok && json && json.status) window.location.reload();
}
</script>
@endsection
