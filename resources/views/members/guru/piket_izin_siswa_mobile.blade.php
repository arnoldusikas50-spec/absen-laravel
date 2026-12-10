@extends('layouts.mobile_tw')

@section('styles')
<style>
    .top-app-bar {
        background: #ffffff;
        padding-top: calc(14px + var(--safe-area-inset-top, 0px));
        padding-bottom: 12px;
    }
</style>
@endsection

@section('content')
<?php
$listPengajuan = $pengajuan ?? [];
$pendingCount = 0;
foreach ($listPengajuan as $p) {
    if (($p->status ?? '') === 'pending') {
        $pendingCount++;
    }
}
?>

<div class="top-app-bar px-4 flex items-center justify-between border-b border-slate-100 sticky top-0 z-30">
    <div class="flex items-center gap-2.5">
        <a href="{{ url('guru/piket') }}" class="w-9 h-9 flex items-center justify-center rounded-full hover:bg-slate-100 text-slate-700 transition-colors -ml-1 no-underline" title="Kembali">
            <i class="bi bi-arrow-left text-lg"></i>
        </a>
        <div>
            <h1 class="text-base font-extrabold text-slate-800 m-0 leading-tight">Izin Siswa Orang Tua</h1>
            <p class="text-[11px] font-semibold text-slate-500 m-0 leading-none">Verifikasi Petugas Piket</p>
        </div>
    </div>
    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[11px] font-extrabold">
        <i class="bi bi-hourglass-split"></i> {{ $pendingCount }}
    </span>
</div>

<div class="px-4 py-4 space-y-3">
    @forelse ($listPengajuan as $p)
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <div class="font-extrabold text-slate-800 text-sm">{{ $p->nama_siswa }}</div>
                    <div class="text-[11px] text-slate-400">
                        NIS {{ $p->nis ?? '-' }} · oleh {{ $p->username_ortu ?? 'orang tua' }}
                        @if (! empty($p->bukti))
                            · <a href="{{ route('ortu.izin.bukti', $p->id) }}" target="_blank" rel="noopener" class="text-blue-600 font-bold">Lihat bukti</a>
                        @endif
                    </div>
                </div>
                @if ($p->status === 'pending')
                    <span class="inline-flex rounded-full bg-amber-50 text-amber-700 px-2.5 py-1 text-[11px] font-extrabold">Pending</span>
                @elseif ($p->status === 'approved')
                    <span class="inline-flex rounded-full bg-emerald-50 text-emerald-700 px-2.5 py-1 text-[11px] font-extrabold">Disetujui</span>
                @else
                    <span class="inline-flex rounded-full bg-red-50 text-red-600 px-2.5 py-1 text-[11px] font-extrabold">Ditolak</span>
                @endif
            </div>

            <div class="text-sm text-slate-600 mt-2">
                <span class="font-bold">{{ ucfirst($p->jenis) }}</span> · {{ $p->tgl_mulai }} s.d. {{ $p->tgl_selesai }}
            </div>
            <p class="text-sm text-slate-500 mt-1 mb-0">{{ $p->keterangan }}</p>
            @if (! empty($p->admin_note))
                <p class="text-xs text-slate-400 mt-1 mb-0">Catatan pemeriksa: {{ $p->admin_note }}</p>
            @endif

            @if ($p->status === 'pending')
                <div class="flex gap-2 mt-3">
                    <form method="POST" action="{{ url('guru/piket/izin-siswa/'.$p->id.'/approve') }}" class="flex-1">
                        @csrf
                        <button type="submit" class="w-full rounded-xl bg-emerald-600 text-white text-sm font-bold py-2.5">Setujui</button>
                    </form>
                    <form method="POST" action="{{ url('guru/piket/izin-siswa/'.$p->id.'/reject') }}" class="flex flex-1 gap-2" onsubmit="return confirm('Tolak pengajuan ini?')">
                        @csrf
                        <input type="text" name="admin_note" maxlength="500" placeholder="Alasan (opsional)" class="flex-1 min-w-0 rounded-xl border border-slate-300 px-3 py-2 text-sm">
                        <button type="submit" class="rounded-xl border border-red-300 text-red-600 text-sm font-bold px-4 py-2.5 bg-white">Tolak</button>
                    </form>
                </div>
            @endif
        </div>
    @empty
        <div class="text-center text-slate-400 text-sm py-10">Belum ada pengajuan izin siswa dari orang tua.</div>
    @endforelse
</div>
@endsection
