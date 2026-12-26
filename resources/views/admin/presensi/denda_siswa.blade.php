@extends('layouts.main')

@section('content')
@php
    $totalTagihan = 0.0;
    $totalDibayar = 0.0;
    $totalSisa = 0.0;
    foreach ($tagihanBaris as $b) {
        $totalTagihan += (float) $b['total_denda'];
        $totalDibayar += (float) $b['sudah_dibayar'];
        $totalSisa += (float) $b['sisa'];
    }
    $jumlahRiwayatAktif = 0;
    foreach ($pembayaran as $p) {
        if ((string) ($p->status ?? '') !== 'batal') {
            $jumlahRiwayatAktif++;
        }
    }
@endphp

<div class="space-y-4 px-4 pt-4 pb-6 md:px-6 md:pt-6"
     x-data="dendaSiswaPage({
        csrf: @js(csrf_token()),
        urls: @js([
            'bayar' => url('admin/presensi/denda-siswa/bayar'),
            'batal' => url('admin/presensi/denda-siswa/batal'),
        ]),
     })">

    <x-ui.page-header
        title="{{ $judul }}"
        icon="bi-cash-coin"
        tone="emerald"
        subtitle="Daftar sisa denda per siswa per bulan dan riwayat pembayarannya."
        :crumbs="['Presensi', 'Denda Siswa']">
        <x-slot:actions>
            <a href="{{ url('admin/presensi/rekap-siswa') }}"
               class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 no-underline transition-colors hover:bg-slate-100">
                <i class="bi bi-people-fill"></i> Rekap Siswa
            </a>
            <a href="{{ url('admin/presensi/denda') }}"
               class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 no-underline transition-colors hover:bg-slate-100">
                <i class="bi bi-cash-stack"></i> Denda Guru
            </a>
        </x-slot:actions>
    </x-ui.page-header>

    @if (! $siap)
        <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-sm text-amber-800">
            <i class="bi bi-exclamation-triangle-fill mt-0.5"></i>
            <div>Tabel pembayaran denda siswa belum ada. Jalankan migrasi terlebih dahulu.</div>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-lg text-rose-600">
                    <i class="bi bi-receipt-cutoff"></i>
                </span>
                <div class="min-w-0">
                    <span class="block text-[11px] font-bold uppercase tracking-wider text-slate-400">Total Tagihan</span>
                    <div class="text-lg font-extrabold leading-tight tabular-nums text-slate-800">Rp {{ number_format($totalTagihan, 0, ',', '.') }}</div>
                    <p class="mt-0.5 truncate text-[11px] text-slate-400">{{ count($tagihanBaris) }} tagihan belum lunas</p>
                </div>
            </div>
        </x-ui.card>
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-lg text-emerald-600">
                    <i class="bi bi-cash-stack"></i>
                </span>
                <div class="min-w-0">
                    <span class="block text-[11px] font-bold uppercase tracking-wider text-slate-400">Sudah Dibayar</span>
                    <div class="text-lg font-extrabold leading-tight tabular-nums text-emerald-600">Rp {{ number_format($totalDibayar, 0, ',', '.') }}</div>
                    <p class="mt-0.5 truncate text-[11px] text-slate-400">Termasuk kredit FIFO</p>
                </div>
            </div>
        </x-ui.card>
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-lg text-amber-600">
                    <i class="bi bi-hourglass-split"></i>
                </span>
                <div class="min-w-0">
                    <span class="block text-[11px] font-bold uppercase tracking-wider text-slate-400">Sisa Belum Lunas</span>
                    <div class="text-lg font-extrabold leading-tight tabular-nums text-rose-600">Rp {{ number_format($totalSisa, 0, ',', '.') }}</div>
                    <p class="mt-0.5 truncate text-[11px] text-slate-400">{{ $jumlahSiswaNunggak }} siswa masih menunggak</p>
                </div>
            </div>
        </x-ui.card>
    </div>

    {{-- Daftar sisa per siswa per bulan --}}
    <x-ui.card title="Sisa Denda per Siswa per Bulan" icon="bi-list-ul" tone="rose" bodyClass="p-0">
        <x-slot:toolbar>
            <form method="get" class="flex flex-wrap items-center gap-2">
                <span class="mr-1 flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                    <i class="bi bi-funnel text-sm text-rose-600"></i> Kelas:
                </span>
                <select name="id_kelas" aria-label="Kelas"
                        class="rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 focus:border-blue-400 focus:outline-none">
                    <option value="0" @selected((int) $idKelas === 0)>— Semua Kelas —</option>
                    @foreach ($kelases as $k)
                        <option value="{{ $k->id_kelas }}" @selected((int) $idKelas === (int) $k->id_kelas)>{{ $k->nama_kelas }}</option>
                    @endforeach
                </select>
                <button type="submit" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-1.5 text-xs font-bold text-white transition-colors hover:bg-blue-700">
                    <i class="bi bi-arrow-repeat"></i> Tampilkan
                </button>
            </form>
        </x-slot:toolbar>

        @if (empty($tagihanBaris))
            <div class="p-5">
                <x-ui.empty icon="bi-check-circle" title="Tidak ada tunggakan denda siswa."
                            description="Semua denda siswa pada filter ini sudah lunas atau belum ada tagihan." />
            </div>
        @else
            <div class="max-h-[56vh] overflow-auto">
                <table class="w-full border-collapse text-left text-[13px]">
                    <thead>
                        <tr>
                            <th class="sticky top-0 z-10 w-10 border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">No</th>
                            <th class="sticky top-0 z-10 min-w-[190px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Siswa</th>
                            <th class="sticky top-0 z-10 min-w-[110px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Bulan</th>
                            <th class="sticky top-0 z-10 min-w-[105px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-right text-[11px] font-bold uppercase tracking-wider text-slate-500">Total Denda</th>
                            <th class="sticky top-0 z-10 min-w-[105px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-right text-[11px] font-bold uppercase tracking-wider text-emerald-600">Dibayar</th>
                            <th class="sticky top-0 z-10 min-w-[105px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-right text-[11px] font-bold uppercase tracking-wider text-rose-500">Sisa</th>
                            <th class="sticky top-0 z-10 w-24 border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($tagihanBaris as $i => $b)
                            <tr class="transition-colors hover:bg-slate-50/80">
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center text-xs text-slate-400">{{ $i + 1 }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2">
                                    <div class="text-sm font-bold text-slate-800">{{ $b['nama'] }}</div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ $b['nama_kelas'] ?: '-' }} &middot; NIS {{ $b['nis'] ?: '-' }}
                                    </div>
                                </td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-xs font-semibold text-slate-700">{{ $b['label_bulan'] }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-right font-semibold tabular-nums text-slate-800">Rp {{ number_format($b['total_denda'], 0, ',', '.') }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-right tabular-nums {{ $b['sudah_dibayar'] > 0 ? 'font-semibold text-emerald-600' : 'text-slate-400' }}">
                                    {{ $b['sudah_dibayar'] > 0 ? 'Rp ' . number_format($b['sudah_dibayar'], 0, ',', '.') : '-' }}
                                </td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-right font-bold tabular-nums text-rose-500">Rp {{ number_format($b['sisa'], 0, ',', '.') }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center">
                                    <button type="button"
                                            @click="openBayar({
                                                id_siswa: {{ (int) $b['id_siswa'] }},
                                                nama: @js($b['nama']),
                                                bulan: {{ (int) $b['bulan'] }},
                                                tahun: {{ (int) $b['tahun'] }},
                                                label: @js($b['label_bulan']),
                                                sisa: {{ (float) $b['sisa'] }},
                                            })"
                                            class="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-xs font-bold text-white transition-colors hover:bg-emerald-700">
                                        <i class="bi bi-wallet2"></i>Bayar
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>

    {{-- Riwayat pembayaran --}}
    <x-ui.card title="Riwayat Pembayaran Denda Siswa" icon="bi-clock-history" tone="emerald" bodyClass="p-0">
        @if (empty($pembayaran))
            <div class="p-5">
                <x-ui.empty icon="bi-inbox" title="Belum ada pembayaran denda siswa."
                            description="Pembayaran yang dicatat lewat tombol Bayar akan muncul di sini." />
            </div>
        @else
            <div class="max-h-[56vh] overflow-auto">
                <table class="w-full border-collapse text-left text-[13px]">
                    <thead>
                        <tr>
                            <th class="sticky top-0 z-10 w-10 border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">No</th>
                            <th class="sticky top-0 z-10 min-w-[95px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Tgl Bayar</th>
                            <th class="sticky top-0 z-10 min-w-[180px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Siswa</th>
                            <th class="sticky top-0 z-10 min-w-[105px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Bulan</th>
                            <th class="sticky top-0 z-10 min-w-[105px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-right text-[11px] font-bold uppercase tracking-wider text-slate-500">Nominal</th>
                            <th class="sticky top-0 z-10 min-w-[85px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">Metode</th>
                            <th class="sticky top-0 z-10 min-w-[90px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="sticky top-0 z-10 min-w-[140px] border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Keterangan</th>
                            <th class="sticky top-0 z-10 w-24 border-b-2 border-slate-200 bg-slate-50 px-2.5 py-2 text-center text-[11px] font-bold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($pembayaran as $i => $p)
                            @php
                                $status = strtolower((string) ($p->status ?? ''));
                                $batal = $status === 'batal';
                                $blnLabel = ($namaBulan[(int) ($p->bulan ?? 0)] ?? ($p->bulan ?? '-')) . ' ' . ($p->tahun ?? '');
                            @endphp
                            <tr class="transition-colors hover:bg-slate-50/80 {{ $batal ? 'opacity-60' : '' }}">
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center text-xs text-slate-400">{{ $i + 1 }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-xs tabular-nums text-slate-600">
                                    {{ $p->tanggal_bayar ? \Carbon\Carbon::parse($p->tanggal_bayar)->format('d/m/Y') : '-' }}
                                </td>
                                <td class="border-b border-slate-100 px-2.5 py-2">
                                    <div class="text-sm font-bold text-slate-800">{{ $p->nama_siswa ?: ('Siswa #' . $p->id_siswa) }}</div>
                                    <div class="text-[11px] text-slate-400">{{ $p->nama_kelas ?: '-' }}</div>
                                </td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-xs font-semibold text-slate-700">{{ $blnLabel }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-right font-semibold tabular-nums text-slate-800">Rp {{ number_format((float) $p->nominal_bayar, 0, ',', '.') }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center text-xs text-slate-600">{{ $p->metode_bayar ?: '-' }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center">
                                    @if ($batal)
                                        <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-600">Batal</span>
                                    @elseif ($status === 'lunas')
                                        <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-700">Lunas</span>
                                    @else
                                        <span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-bold text-amber-700">Sebagian</span>
                                    @endif
                                </td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-xs text-slate-500">{{ $p->keterangan ?: '-' }}</td>
                                <td class="border-b border-slate-100 px-2.5 py-2 text-center">
                                    @if (! $batal)
                                        <button type="button"
                                                @click="batalBayar({
                                                    id: {{ (int) $p->id }},
                                                    nama: @js($p->nama_siswa ?: ('Siswa #' . $p->id_siswa)),
                                                    label: @js($blnLabel),
                                                    nominal: {{ (float) $p->nominal_bayar }},
                                                })"
                                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-bold text-rose-600 transition-colors hover:bg-rose-50">
                                            <i class="bi bi-x-circle"></i>Batal
                                        </button>
                                    @else
                                        <span class="text-xs text-slate-300">-</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>

    {{-- Modal Bayar --}}
    <div x-show="bayar.open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" style="display: none;">
        <div class="absolute inset-0 bg-slate-900/50" @click="if (!bayar.saving) bayar.open = false"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white p-5 shadow-xl">
            <h3 class="flex items-center gap-2 text-sm font-extrabold text-slate-800">
                <i class="bi bi-wallet2 text-emerald-600"></i> Catat Pembayaran Denda
            </h3>
            <p class="mt-1 text-xs text-slate-500">
                <span class="font-bold text-slate-700" x-text="bayar.nama"></span>
                &middot; <span x-text="bayar.label"></span>
                &middot; Sisa Rp <span class="font-bold text-rose-600" x-text="fmtNum(bayar.sisa)"></span>
            </p>

            <div class="mt-4 space-y-3">
                <div>
                    <label class="block text-xs font-bold text-slate-600">Nominal Bayar</label>
                    <input type="number" min="1" :max="bayar.sisa" x-model.number="bayar.nominal"
                           class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm tabular-nums focus:border-emerald-400 focus:outline-none">
                    <div class="mt-1 flex gap-1.5">
                        <button type="button" @click="bayar.nominal = bayar.sisa" class="rounded-lg border border-slate-200 px-2 py-0.5 text-[11px] font-bold text-emerald-700 hover:bg-emerald-50">Lunas (sisa)</button>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-600">Metode</label>
                        <select x-model="bayar.metode" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm focus:border-emerald-400 focus:outline-none">
                            <option value="TUNAI">Tunai</option>
                            <option value="TRANSFER">Transfer</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600">Tanggal Bayar</label>
                        <input type="date" x-model="bayar.tanggal" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-emerald-400 focus:outline-none">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-600">Keterangan (opsional)</label>
                    <input type="text" x-model="bayar.keterangan" maxlength="255"
                           class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-emerald-400 focus:outline-none">
                </div>
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" @click="bayar.open = false" :disabled="bayar.saving"
                        class="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-50">Batal</button>
                <button type="button" @click="simpanBayar()" :disabled="bayar.saving || bayar.nominal <= 0"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700 disabled:opacity-50">
                    <i class="bi bi-check-lg"></i>
                    <span x-text="bayar.saving ? 'Menyimpan...' : 'Simpan Pembayaran'"></span>
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
document.addEventListener('alpine:init', () => {
    const nonceBayar = () => {
        try {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID().replace(/-/g, '').slice(0, 32);
            }
        } catch (e) { /* fallback di bawah */ }

        const abjad = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        let hasil = '';
        for (let i = 0; i < 32; i++) {
            hasil += abjad.charAt(Math.floor(Math.random() * abjad.length));
        }
        return hasil;
    };

    const hariIni = () => new Date().toLocaleDateString('en-CA');

    Alpine.data('dendaSiswaPage', (config = {}) => ({
        csrf: config.csrf || '',
        urls: config.urls || {},
        bayar: { open: false, saving: false, id_siswa: null, nama: '', bulan: null, tahun: null, label: '', sisa: 0, nominal: '', metode: 'TUNAI', tanggal: '', keterangan: '' },

        fmtNum(value) {
            return new Intl.NumberFormat('id-ID').format(Number(value) || 0);
        },

        async post(url, data = {}) {
            const body = new FormData();
            Object.entries(data).forEach(([key, value]) => body.append(key, value ?? ''));
            body.append('_token', this.csrf);

            try {
                const res = await fetch(url, {
                    method: 'POST',
                    body,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                return await res.json();
            } catch (e) {
                if (window.Swal) Swal.fire('Error Sistem', 'Terjadi kesalahan sistem saat menghubungi server', 'error');
                return null;
            }
        },

        openBayar(row) {
            this.bayar = {
                open: true,
                saving: false,
                id_siswa: row.id_siswa,
                nama: row.nama,
                bulan: row.bulan,
                tahun: row.tahun,
                label: row.label,
                sisa: Number(row.sisa) || 0,
                nominal: Number(row.sisa) || 0,
                metode: 'TUNAI',
                tanggal: hariIni(),
                keterangan: '',
            };
        },

        async simpanBayar() {
            if (this.bayar.saving) return;
            const nominal = Number(this.bayar.nominal) || 0;
            if (nominal <= 0) {
                Swal.fire('Peringatan', 'Nominal bayar harus lebih dari 0.', 'warning');
                return;
            }
            if (nominal > this.bayar.sisa + 0.005) {
                Swal.fire('Peringatan', 'Nominal melebihi sisa denda.', 'warning');
                return;
            }
            this.bayar.saving = true;

            const res = await this.post(this.urls.bayar, {
                id_siswa: this.bayar.id_siswa,
                bulan: this.bayar.bulan,
                tahun: this.bayar.tahun,
                nominal_bayar: nominal,
                metode_bayar: this.bayar.metode,
                tanggal_bayar: this.bayar.tanggal,
                keterangan: this.bayar.keterangan,
                idempotency_key: nonceBayar(),
            });

            this.bayar.saving = false;
            if (!res) return;
            if (!res.status) {
                Swal.fire('Gagal Menyimpan', res.message || 'Terjadi kesalahan', 'error');
                return;
            }
            this.bayar.open = false;
            await Swal.fire({ icon: 'success', title: 'Berhasil!', text: res.message, timer: 1500, showConfirmButton: false });
            window.location.reload();
        },

        async batalBayar(row) {
            const konfirmasi = await Swal.fire({
                title: 'Batalkan Pembayaran?',
                html: '<div class="text-xs text-slate-600">Pembayaran <strong>Rp ' + this.fmtNum(row.nominal) + '</strong> untuk <strong>'
                    + row.nama + '</strong> (' + row.label + ') akan dibatalkan. Sisa denda akan kembali seperti semula.</div>',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Batalkan',
                cancelButtonText: 'Tutup',
                input: 'text',
                inputPlaceholder: 'Alasan pembatalan (opsional)',
                inputAttributes: { 'aria-label': 'Alasan pembatalan', maxlength: '500' },
            });
            if (!konfirmasi.isConfirmed) return;

            const res = await this.post(this.urls.batal, {
                id: row.id,
                alasan: konfirmasi.value || '',
            });
            if (!res) return;
            if (!res.status) {
                Swal.fire('Gagal Membatalkan', res.message || 'Terjadi kesalahan', 'error');
                return;
            }
            await Swal.fire({ icon: 'success', title: 'Dibatalkan!', text: res.message, timer: 1500, showConfirmButton: false });
            window.location.reload();
        },
    }));
});
</script>
@endsection
