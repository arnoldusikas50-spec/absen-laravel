@extends('layouts.mobile_tw')

@section('styles')
<style>
    .top-app-bar {
        background: #ffffff;
        padding-top: calc(14px + var(--safe-area-inset-top, 0px));
        padding-bottom: 12px;
    }
    .seg-wrap {
        display: flex; gap: 4px; padding: 4px;
        background: rgba(226,232,240,0.7); border-radius: 14px;
    }
    .seg-btn {
        flex: 1; padding: 8px 6px; border-radius: 10px;
        font-size: 12px; font-weight: 800; color: #64748b;
        border: none; background: transparent; cursor: pointer;
        transition: all 0.15s ease;
    }
    .seg-btn-active {
        background: #fff; color: #0f172a;
        box-shadow: 0 1px 4px rgba(0,0,0,0.10);
    }
</style>
@endsection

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
$pendingList = $pending ?? collect();
$historyList = $history ?? collect();
$currentUserId = (int) ($current_user_id ?? 0);
$isAdminPiket = (bool) ($is_admin_piket ?? false);
?>

<!-- ── Top App Bar ──────────────────────────────────────── -->
<div class="top-app-bar px-4 flex items-center justify-between border-b border-slate-100 sticky top-0 z-30">
    <div class="flex items-center gap-2.5">
        <a href="{{ url('guru/piket') }}" class="w-9 h-9 flex items-center justify-center rounded-full hover:bg-slate-100 text-slate-700 transition-colors -ml-1 no-underline" title="Kembali">
            <i class="bi bi-arrow-left text-lg"></i>
        </a>
        <div>
            <h1 class="text-base font-extrabold text-slate-800 m-0 leading-tight">Izin Pulang Awal</h1>
            <p class="text-[11px] font-semibold text-slate-500 m-0 leading-none">Verifikasi Petugas Piket</p>
        </div>
    </div>
    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[11px] font-extrabold">
        <i class="bi bi-hourglass-split"></i> {{ count($pendingList) }}
    </span>
</div>

<div class="px-4 py-4 space-y-4 pb-24" x-data="piketIzinPulang()">
    <!-- Info Ringkas -->
    <div class="flex items-start gap-2.5 rounded-2xl border border-amber-200 bg-amber-50/90 px-3.5 py-3">
        <i class="bi bi-info-circle-fill text-amber-500 text-sm mt-0.5 flex-shrink-0"></i>
        <p class="text-[11px] leading-relaxed text-amber-900 m-0">
            <strong>Setujui</strong> untuk membebaskan denda &amp; poin pulang awal secara permanen.
            <strong>Tolak</strong> untuk langsung menerapkan penalti pulang awal sesuai ketentuan.
        </p>
    </div>

    <!-- Segmented Tabs -->
    <div class="seg-wrap" role="tablist">
        <button type="button" role="tab" @click="tab = 'pending'"
            :class="tab === 'pending' ? 'seg-btn seg-btn-active' : 'seg-btn'">
            Menunggu ({{ count($pendingList) }})
        </button>
        <button type="button" role="tab" @click="tab = 'history'"
            :class="tab === 'history' ? 'seg-btn seg-btn-active' : 'seg-btn'">
            Riwayat ({{ count($historyList) }})
        </button>
    </div>

    <!-- Tab: Menunggu -->
    <div x-show="tab === 'pending'" class="space-y-3">
        @forelse ($pendingList as $p)
            @php
                $jamIn = $fmtWaktu($p->jam_masuk ?? null, $p->tgl ?? null);
                $jamOut = $fmtWaktu($p->jam_pulang ?? null, $p->tgl ?? null);
                $isSelf = ! $isAdminPiket && (int) ($p->user_id ?? 0) === $currentUserId;
            @endphp
            <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-4 space-y-3" id="izin-card-{{ $p->id }}">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h3 class="text-sm font-extrabold text-slate-800 m-0 truncate">{{ $p->nama_guru ?? $p->username ?? 'Guru' }}</h3>
                        <p class="text-[11px] font-semibold text-slate-400 m-0 mt-0.5">
                            <i class="bi bi-calendar3 mr-1"></i>{{ date('d M Y', strtotime((string) $p->tgl)) }}
                        </p>
                    </div>
                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[10px] font-extrabold flex-shrink-0">
                        <i class="bi bi-clock-history"></i> -{{ (int) ($p->pulang_cepat_menit ?? 0) }} mnt
                    </span>
                </div>

                <div class="grid grid-cols-2 gap-2 rounded-xl bg-slate-50 border border-slate-100 px-3 py-2 text-center">
                    <div>
                        <span class="block text-[10px] font-bold uppercase text-slate-400">Masuk</span>
                        <span class="text-xs font-extrabold text-slate-700 tabular-nums">{{ $jamIn ?? '—' }}</span>
                    </div>
                    <div class="border-l border-slate-200">
                        <span class="block text-[10px] font-bold uppercase text-slate-400">Pulang</span>
                        <span class="text-xs font-extrabold text-amber-600 tabular-nums">{{ $jamOut ?? '—' }}</span>
                    </div>
                </div>

                <div class="rounded-xl bg-slate-50/70 px-3 py-2">
                    <span class="block text-[10px] font-bold uppercase text-slate-400 mb-0.5">Alasan</span>
                    <p class="text-xs text-slate-700 m-0 leading-relaxed">{{ $p->izin_pulang_keterangan ?: '—' }}</p>
                </div>

                @if ($isSelf)
                    <div class="flex items-center gap-2 rounded-xl bg-slate-100 px-3 py-2 text-[11px] font-semibold text-slate-500">
                        <i class="bi bi-shield-lock"></i>
                        <span>Pengajuan milik sendiri harus diputuskan petugas lain / admin.</span>
                    </div>
                @else
                    <div class="flex gap-2 pt-1">
                        <button type="button" @click="openReject({{ (int) $p->id }}, {{ json_encode($p->nama_guru ?? $p->username ?? 'Guru') }})"
                            :disabled="busyId === {{ (int) $p->id }}"
                            class="flex-1 inline-flex items-center justify-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5 text-xs font-bold text-rose-700 hover:bg-rose-100 active:scale-[0.98] transition-all cursor-pointer disabled:opacity-50">
                            <i class="bi bi-x-lg"></i> Tolak
                        </button>
                        <button type="button" @click="approve({{ (int) $p->id }}, {{ json_encode($p->nama_guru ?? $p->username ?? 'Guru') }})"
                            :disabled="busyId === {{ (int) $p->id }}"
                            class="flex-1 inline-flex items-center justify-center gap-1.5 rounded-xl border border-emerald-600 bg-emerald-600 px-3 py-2.5 text-xs font-bold text-white shadow-xs hover:bg-emerald-700 active:scale-[0.98] transition-all cursor-pointer disabled:opacity-50">
                            <i class="bi bi-check2-circle"></i> Setujui
                        </button>
                    </div>
                @endif
            </div>
        @empty
            <div class="bg-white rounded-2xl border border-slate-200/80 p-8 text-center">
                <div class="w-12 h-12 rounded-2xl bg-emerald-50 text-emerald-500 inline-flex items-center justify-center text-xl mb-2">
                    <i class="bi bi-check2-all"></i>
                </div>
                <p class="text-sm font-extrabold text-slate-800 m-0">Tidak ada pengajuan menunggu</p>
                <p class="text-xs text-slate-400 m-0 mt-1">Semua pengajuan izin pulang awal sudah diputuskan.</p>
            </div>
        @endforelse
    </div>

    <!-- Tab: Riwayat -->
    <div x-show="tab === 'history'" x-cloak class="space-y-2.5">
        @forelse ($historyList as $h)
            @php
                $isApproved = ($h->izin_pulang_status ?? '') === 'approved';
                $jamOut = $fmtWaktu($h->jam_pulang ?? null, $h->tgl ?? null);
            @endphp
            <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-3.5 space-y-1.5">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h3 class="text-xs font-extrabold text-slate-800 m-0 truncate">{{ $h->nama_guru ?? $h->username ?? 'Guru' }}</h3>
                        <p class="text-[10px] font-semibold text-slate-400 m-0 mt-0.5">
                            {{ date('d M Y', strtotime((string) $h->tgl)) }}
                            @if ($jamOut) &middot; Pulang {{ $jamOut }} @endif
                            &middot; -{{ (int) ($h->pulang_cepat_menit ?? 0) }} mnt
                        </p>
                    </div>
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold border flex-shrink-0 {{ $isApproved ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' }}">
                        <i class="bi {{ $isApproved ? 'bi-check-circle-fill' : 'bi-x-circle-fill' }}"></i>
                        {{ $isApproved ? 'Disetujui' : 'Ditolak' }}
                    </span>
                </div>
                @if (! empty($h->izin_pulang_keterangan))
                    <p class="text-[11px] text-slate-600 m-0 leading-snug">{{ $h->izin_pulang_keterangan }}</p>
                @endif
            </div>
        @empty
            <div class="bg-white rounded-2xl border border-slate-200/80 p-8 text-center">
                <p class="text-xs font-semibold text-slate-400 m-0">Belum ada riwayat keputusan izin pulang awal.</p>
            </div>
        @endforelse
    </div>

    <!-- Modal Tolak -->
    <div class="tw-modal" id="modal-reject-piket">
        <div class="tw-modal-box p-5">
            <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-3">
                <div>
                    <h6 class="font-extrabold text-slate-900 text-sm m-0">Tolak Izin Pulang Awal</h6>
                    <p class="text-[11px] text-slate-400 m-0" x-text="rejectNama"></p>
                </div>
                <button type="button" class="w-8 h-8 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center border-0 cursor-pointer" onclick="twModalHide('#modal-reject-piket')">
                    <i class="bi bi-x-lg text-xs"></i>
                </button>
            </div>
            <div class="mb-4">
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Alasan Penolakan (opsional)</label>
                <textarea x-model="rejectAlasan" rows="3" placeholder="Misal: Tidak ada surat/bukti izin dari pimpinan..."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-800 outline-none focus:border-rose-400 focus:bg-white"></textarea>
            </div>
            <div class="flex gap-2">
                <button type="button" onclick="twModalHide('#modal-reject-piket')"
                    class="flex-1 rounded-xl border border-slate-200 bg-slate-50 py-2.5 text-xs font-bold text-slate-600 cursor-pointer">Batal</button>
                <button type="button" @click="submitReject()" :disabled="busyId === rejectId"
                    class="flex-1 rounded-xl border-0 bg-rose-600 py-2.5 text-xs font-bold text-white cursor-pointer disabled:opacity-50">
                    Tolak &amp; Terapkan Denda
                </button>
            </div>
        </div>
    </div>
</div>

@endsection

@section('scripts')
<script>
function piketIzinPulang() {
    const CSRF = '{{ csrf_token() }}';
    const APPROVE_URL = '{{ url('guru/piket/izin-pulang/approve') }}';
    const REJECT_URL = '{{ url('guru/piket/izin-pulang/reject') }}';

    return {
        tab: 'pending',
        busyId: null,
        rejectId: null,
        rejectNama: '',
        rejectAlasan: '',

        async approve(id, nama) {
            if (!confirm('Setujui izin pulang awal untuk ' + nama + '? Denda pulang awal akan dibebaskan.')) {
                return;
            }
            this.busyId = id;
            try {
                const res = await fetch(APPROVE_URL + '/' + id, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': CSRF,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({}),
                });
                const data = await res.json();
                alert(data.message || (data.status ? 'Berhasil disetujui.' : 'Gagal memproses.'));
                if (data.status) {
                    window.location.reload();
                }
            } catch (e) {
                alert('Gagal menghubungi server. Periksa koneksi internet.');
            } finally {
                this.busyId = null;
            }
        },

        openReject(id, nama) {
            this.rejectId = id;
            this.rejectNama = nama;
            this.rejectAlasan = '';
            twModalShow('#modal-reject-piket');
        },

        async submitReject() {
            if (!this.rejectId) return;
            const id = this.rejectId;
            this.busyId = id;
            try {
                const res = await fetch(REJECT_URL + '/' + id, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': CSRF,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ alasan: this.rejectAlasan }),
                });
                const data = await res.json();
                twModalHide('#modal-reject-piket');
                alert(data.message || (data.status ? 'Berhasil ditolak.' : 'Gagal memproses.'));
                if (data.status) {
                    window.location.reload();
                }
            } catch (e) {
                alert('Gagal menghubungi server. Periksa koneksi internet.');
            } finally {
                this.busyId = null;
            }
        },
    };
}
</script>
@endsection
