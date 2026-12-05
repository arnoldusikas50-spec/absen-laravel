@extends('layouts.main')

@section('content')

<?php
$fmtWaktu = function ($v, $tgl = null) {
    $s = trim((string) $v);
    if ($s === '' || $s === '0' || $s === 'null' || strtolower($s) === 'kosong') {
        return null;
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2}) (.+)$/', $s, $m)) {
        return ($tgl && $m[1] === substr($tgl, 0, 10)) ? substr($m[2], 0, 5) : $m[2];
    }
    return strlen($s) > 5 ? substr($s, 0, 5) : $s;
};
$tone = [
    'badge-success' => 'border-emerald-200 bg-emerald-50 text-emerald-700',
    'badge-danger' => 'border-rose-200 bg-rose-50 text-rose-700',
    'badge-warning' => 'border-amber-200 bg-amber-50 text-amber-700',
    'badge-info' => 'border-sky-200 bg-sky-50 text-sky-700',
    'badge-primary' => 'border-blue-200 bg-blue-50 text-blue-700',
    'badge-secondary' => 'border-slate-200 bg-slate-100 text-slate-600',
];
$statusPulangMap = [
    'ONTIME' => ['Tepat', 'badge-success'],
    'EARLY' => ['Pulang Awal', 'badge-warning'],
    'WFH' => ['WFH', 'badge-primary'],
];
$jumlahStatus = ['approved' => 0, 'rejected' => 0];
foreach (($history ?? []) as $hh) {
    if (($hh->izin_pulang_status ?? '') === 'approved') {
        $jumlahStatus['approved']++;
    } elseif (($hh->izin_pulang_status ?? '') === 'rejected') {
        $jumlahStatus['rejected']++;
    }
}
$pageConfig = [
    'csrf' => csrf_token(),
    'urls' => [
        'approve' => url('admin/presensi/izin-pulang/approve'),
        'reject' => url('admin/presensi/izin-pulang/reject'),
    ],
];
?>

<div x-data="izinPulangPage()"
    data-config="{{ json_encode($pageConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
    class="px-4 pb-6 pt-4 md:px-6 md:pt-6">

    <x-ui.page-header
        title="Izin Pulang Awal"
        icon="bi-box-arrow-right"
        tone="amber"
        subtitle="Verifikasi pengajuan pulang sebelum jam selesai dari guru yang sakit / berhalangan."
        :crumbs="['Presensi', 'Izin Pulang Awal']">
        <x-slot:actions>
            <a href="{{ url('admin/presensi/izin') }}"
                class="inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3.5 py-2 text-xs font-semibold text-slate-700 no-underline transition-colors hover:bg-slate-200">
                <i class="bi bi-file-earmark-medical text-cyan-600"></i> Verifikasi Izin/Sakit
            </a>
            <a href="{{ url('admin/presensi/koreksi') }}"
                class="inline-flex items-center gap-1.5 rounded-xl bg-slate-100 px-3.5 py-2 text-xs font-semibold text-slate-700 no-underline transition-colors hover:bg-slate-200">
                <i class="bi bi-pencil-square text-cyan-600"></i> Koreksi Absen
            </a>
            <a href="{{ url('admin/presensi') }}"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 no-underline shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="mt-4 space-y-5">

        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
            <div class="flex gap-2.5">
                <i class="bi bi-info-circle-fill mt-0.5 text-amber-500"></i>
                <div class="text-[11px] leading-relaxed text-amber-800">
                    Saat guru mengajukan izin pulang awal, <strong>denda &amp; poin pulang awal ditahan</strong> (belum dihitung).
                    <strong>Setujui</strong> = pembebasan permanen; <strong>Tolak</strong> = denda &amp; poin pulang awal langsung diterapkan.
                </div>
            </div>
        </div>

        <!-- Ringkasan -->
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="flex items-center gap-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-500">
                    <i class="bi bi-hourglass-split text-lg"></i>
                </span>
                <div>
                    <div class="text-xs font-semibold text-slate-500">Menunggu</div>
                    <div class="text-lg font-extrabold tabular-nums text-slate-900">{{ count($pending) }} <span class="text-xs font-normal text-slate-400">pengajuan</span></div>
                </div>
            </div>
            <div class="flex items-center gap-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                    <i class="bi bi-check-circle text-lg"></i>
                </span>
                <div>
                    <div class="text-xs font-semibold text-slate-500">Disetujui</div>
                    <div class="text-lg font-extrabold tabular-nums text-slate-900">{{ $jumlahStatus['approved'] }} <span class="text-xs font-normal text-slate-400">keputusan</span></div>
                </div>
            </div>
            <div class="flex items-center gap-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-600">
                    <i class="bi bi-x-circle text-lg"></i>
                </span>
                <div>
                    <div class="text-xs font-semibold text-slate-500">Ditolak</div>
                    <div class="text-lg font-extrabold tabular-nums text-slate-900">{{ $jumlahStatus['rejected'] }} <span class="text-xs font-normal text-slate-400">keputusan</span></div>
                </div>
            </div>
        </div>

        <!-- Daftar pengajuan -->
        @if (empty($pending))
            <x-ui.card bodyClass="p-5">
                <x-ui.empty icon="bi-check2-circle" title="Tidak ada pengajuan menunggu"
                    description="Semua klaim izin pulang awal telah diputuskan." />
            </x-ui.card>
        @else
            <x-ui.card title="Pengajuan Menunggu" icon="bi-list-check" tone="amber"
                subtitle="Nilai jam & alasan seperti yang tercatat saat absen pulang" bodyClass="p-0">
                <x-ui.table class="min-w-[960px]">
                    <x-slot:head>
                        <th class="w-10 px-4 py-3">#</th>
                        <th class="px-3 py-3">Tanggal</th>
                        <th class="px-3 py-3">Guru</th>
                        <th class="px-3 py-3 text-center">Masuk</th>
                        <th class="px-3 py-3 text-center">Pulang</th>
                        <th class="px-3 py-3 text-center">Pulang Awal</th>
                        <th class="min-w-[220px] px-3 py-3">Alasan</th>
                        <th class="px-4 py-3 text-right">Aksi</th>
                    </x-slot:head>

                    @foreach ($pending as $p)
                        @php
                            $jamIn = $fmtWaktu($p->jam_masuk ?? null, $p->tgl ?? null);
                            $jamOut = $fmtWaktu($p->jam_pulang ?? null, $p->tgl ?? null);
                            [$stPulangLbl, $stPulangCls] = $statusPulangMap[strtoupper((string) ($p->status_pulang ?? ''))] ?? ['—', 'badge-secondary'];
                            $searchTxt = implode(' ', array_filter([
                                $p->nama_guru ?? '',
                                $p->username ?? '',
                                ! empty($p->tgl) ? date('d/m/Y', strtotime($p->tgl)) : '',
                                $p->izin_pulang_keterangan ?? '',
                                $p->keterangan ?? '',
                            ]));
                        @endphp
                        <tr data-search="{{ $searchTxt }}" class="transition-colors hover:bg-slate-50/60">
                            <td class="px-4 py-3"><span class="tabular-nums text-xs text-slate-400">{{ $loop->iteration }}</span></td>
                            <td class="whitespace-nowrap px-3 py-3 text-xs font-semibold text-slate-800">{{ ! empty($p->tgl) ? date('d/m/Y', strtotime($p->tgl)) : '-' }}</td>
                            <td class="px-3 py-3">
                                <div class="text-xs font-semibold text-slate-800">{{ $p->nama_guru ?? 'Guru #' . ($p->user_id ?? '-') }}</div>
                                <div class="text-[11px] text-slate-400">{{ $p->username ?? '-' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-center font-mono text-xs text-slate-600">{{ $jamIn ?: '-' }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-center">
                                <span class="font-mono text-xs font-semibold text-slate-700">{{ $jamOut ?: '-' }}</span>
                                <span class="mt-0.5 inline-flex items-center rounded-full border px-1.5 py-px text-[10px] font-bold {{ $tone[$stPulangCls] ?? $tone['badge-secondary'] }}">{{ $stPulangLbl }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-center">
                                <span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold tabular-nums text-amber-700">
                                    {{ (int) ($p->pulang_cepat_menit ?? 0) }} mnt
                                </span>
                            </td>
                            <td class="px-3 py-3">
                                <span class="line-clamp-2 max-w-[260px] text-xs italic text-slate-500" title="{{ $p->izin_pulang_keterangan ?? ($p->keterangan ?? '-') }}">"{{ $p->izin_pulang_keterangan ?: ($p->keterangan ?? '-') }}"</span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-end gap-2">
                                    <button type="button" @click="approve({{ (int) $p->id }})"
                                        :disabled="busy === {{ (int) $p->id }}"
                                        title="Setujui — denda pulang awal dibebaskan"
                                        class="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1.5 text-[11px] font-bold text-white transition-colors hover:bg-emerald-700 disabled:opacity-40">
                                        <i class="bi bi-check-lg"></i>Setujui
                                    </button>
                                    <button type="button" @click="reject({{ (int) $p->id }})"
                                        :disabled="busy === {{ (int) $p->id }}"
                                        title="Tolak — denda & poin pulang awal diterapkan"
                                        class="inline-flex items-center gap-1 rounded-lg bg-rose-600 px-2.5 py-1.5 text-[11px] font-bold text-white transition-colors hover:bg-rose-700 disabled:opacity-40">
                                        <i class="bi bi-x-lg"></i>Tolak
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            </x-ui.card>
        @endif

        <!-- Riwayat keputusan -->
        <x-ui.card title="Riwayat Keputusan" icon="bi-clock-history" tone="slate"
            subtitle="100 keputusan terakhir" bodyClass="p-0">
            @if (empty($history))
                <div class="p-5">
                    <x-ui.empty icon="bi-inbox" title="Belum ada riwayat"
                        description="Keputusan izin pulang awal akan tampil di sini." />
                </div>
            @else
                <x-ui.table class="min-w-[860px] text-xs">
                    <x-slot:head>
                        <th class="px-4 py-3">Tanggal Absen</th>
                        <th class="px-3 py-3">Guru</th>
                        <th class="px-3 py-3 text-center">Pulang</th>
                        <th class="px-3 py-3 text-center">Pulang Awal</th>
                        <th class="px-3 py-3">Alasan</th>
                        <th class="px-3 py-3 text-center">Status</th>
                        <th class="px-3 py-3">Diputuskan</th>
                    </x-slot:head>
                    @foreach ($history as $h)
                        @php
                            $approved = ($h->izin_pulang_status ?? '') === 'approved';
                        @endphp
                        <tr class="transition-colors hover:bg-slate-50/60">
                            <td class="whitespace-nowrap px-4 py-3 text-xs font-semibold text-slate-800">{{ ! empty($h->tgl) ? date('d/m/Y', strtotime($h->tgl)) : '-' }}</td>
                            <td class="px-3 py-3 text-xs font-bold text-slate-800">{{ $h->nama_guru ?? '-' }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-center font-mono text-xs text-slate-600">{{ $fmtWaktu($h->jam_pulang ?? null, $h->tgl ?? null) ?: '-' }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-center">
                                <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold tabular-nums {{ $tone['badge-warning'] }}">{{ (int) ($h->pulang_cepat_menit ?? 0) }} mnt</span>
                            </td>
                            <td class="max-w-[240px] px-3 py-3 text-xs italic text-slate-500" title="{{ $h->izin_pulang_keterangan ?? '' }}">{{ $h->izin_pulang_keterangan ?: '—' }}</td>
                            <td class="px-3 py-3 text-center">
                                <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-bold {{ $approved ? $tone['badge-success'] : $tone['badge-danger'] }}">
                                    {{ $approved ? 'Disetujui' : 'Ditolak' }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-[11px] text-slate-400">
                                {{ ! empty($h->izin_pulang_decided_at) ? date('d/m/Y H:i', strtotime($h->izin_pulang_decided_at)) : '-' }}
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    </div>
</div>
@endsection

@section('scripts')
<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('izinPulangPage', () => ({
        config: { csrf: '', urls: {} },
        busy: null,

        init() {
            const cfg = JSON.parse(this.$el.dataset.config || '{}');
            this.config = { csrf: cfg.csrf || '', urls: cfg.urls || {} };
        },

        async post(url, alasan) {
            const body = new URLSearchParams();
            body.append('_token', this.config.csrf);
            if (alasan !== undefined) {
                body.append('alasan', alasan || '');
            }

            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-TOKEN': this.config.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body,
            });

            let result = null;
            try { result = await response.json(); } catch (e) { result = null; }
            if (!response.ok) {
                throw new Error((result && (result.message || result.msg)) || 'Terjadi kesalahan komunikasi dengan server.');
            }
            return result;
        },

        async approve(id) {
            if (this.busy === id) return;
            const konfirmasi = await Swal.fire({
                title: 'Setujui Izin Pulang Awal?',
                text: 'Denda & poin pulang awal untuk hari ini dibebaskan secara permanen.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Setujui',
                cancelButtonText: 'Batal',
                reverseButtons: true,
            });
            if (!konfirmasi.isConfirmed) return;

            this.busy = id;
            try {
                const result = await this.post(this.config.urls.approve + '/' + id);
                if (result && result.status) {
                    await Swal.fire({ title: 'Berhasil!', text: result.message || '', icon: 'success', timer: 1400, showConfirmButton: false });
                    window.location.reload();
                    return;
                }
                Swal.fire('Gagal', (result && result.message) || '', 'error');
            } catch (error) {
                Swal.fire('Gagal', error.message || 'Terjadi kesalahan komunikasi dengan server.', 'error');
            } finally {
                this.busy = null;
            }
        },

        async reject(id) {
            if (this.busy === id) return;
            const konfirmasi = await Swal.fire({
                title: 'Tolak Izin Pulang Awal?',
                input: 'textarea',
                inputLabel: 'Alasan Penolakan (Opsional)',
                inputPlaceholder: 'mis. Tidak ada bukti sakit / berhalangan tidak jelas...',
                inputAttributes: { 'aria-label': 'Alasan Penolakan', maxlength: '500' },
                showCancelButton: true,
                confirmButtonText: 'Tolak & Terapkan Denda',
                cancelButtonText: 'Batal',
                reverseButtons: true,
            });
            if (!konfirmasi.isConfirmed) return;

            this.busy = id;
            try {
                const result = await this.post(this.config.urls.reject + '/' + id, (konfirmasi.value || '').trim());
                if (result && result.status) {
                    await Swal.fire({ title: 'Ditolak', text: result.message || '', icon: 'success', timer: 1400, showConfirmButton: false });
                    window.location.reload();
                    return;
                }
                Swal.fire('Gagal', (result && result.message) || '', 'error');
            } catch (error) {
                Swal.fire('Gagal', error.message || 'Terjadi kesalahan komunikasi dengan server.', 'error');
            } finally {
                this.busy = null;
            }
        },
    }));
});
</script>
@endsection
