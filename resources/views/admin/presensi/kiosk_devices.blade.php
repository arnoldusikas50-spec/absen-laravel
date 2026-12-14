@extends('layouts.main')

@section('content')

@php
    $totalPerangkat = count($devices);

    $formatWaktu = function ($value): string {
        if (empty($value)) {
            return '—';
        }

        $ts = strtotime((string) $value);

        return $ts ? date('d-m-Y H:i', $ts) : (string) $value;
    };
@endphp

<div class="space-y-4 px-4 pt-4 pb-6 md:px-6 md:pt-6">

    <x-ui.page-header
        :title="$judul ?? 'Perangkat Kiosk'"
        icon="bi-phone"
        tone="blue"
        subtitle="Token per perangkat untuk scanner publik. Token asli hanya tampil sekali saat dibuat."
        :crumbs="['Presensi', 'Perangkat Kiosk']">
        <x-slot:actions>
            <a href="{{ route('admin.presensi.kiosk-perangkat.index') }}"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 no-underline shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-arrow-clockwise"></i> Muat Ulang
            </a>
            <button type="button" @click="$store.modals.open('#modalKioskDevice')"
                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                <i class="bi bi-plus-lg"></i> Tambah Perangkat
            </button>
        </x-slot:actions>
    </x-ui.page-header>

    @if (session('error'))
        <div class="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-800">
            <i class="bi bi-exclamation-triangle-fill mt-0.5 shrink-0 text-rose-500"></i>
            <div class="leading-relaxed">{{ session('error') }}</div>
        </div>
    @endif
    @if (session('success'))
        <div class="flex items-start gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800">
            <i class="bi bi-check-circle-fill mt-0.5 shrink-0 text-emerald-500"></i>
            <div class="leading-relaxed">{{ session('success') }}</div>
        </div>
    @endif

    @if (session('token_baru'))
        <div x-data="{ tersalin: false, token: @js(session('token_baru')) }"
            class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex min-w-0 items-start gap-2.5">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
                        <i class="bi bi-key-fill"></i>
                    </span>
                    <div class="min-w-0">
                        <h3 class="m-0 text-sm font-bold text-amber-900">Token perangkat baru — salin sekarang</h3>
                        <p class="mt-0.5 text-[11px] leading-relaxed text-amber-800/90">
                            Token tidak akan ditampilkan lagi. Daftarkan perangkat lewat
                            <code class="rounded bg-amber-100 px-1 font-mono">/scanner?k=&lt;TOKEN&gt;</code> atau
                            <code class="rounded bg-amber-100 px-1 font-mono">/kiosk?k=&lt;TOKEN&gt;</code>.
                        </p>
                    </div>
                </div>
                <button type="button"
                    @click="navigator.clipboard.writeText(token).then(() => { tersalin = true; setTimeout(() => tersalin = false, 2000); })"
                    class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-xl border border-amber-300 bg-white px-3.5 py-2 text-[11px] font-bold text-amber-800 transition-colors hover:bg-amber-100">
                    <i class="bi" :class="tersalin ? 'bi-check2' : 'bi-copy'"></i>
                    <span x-text="tersalin ? 'Tersalin' : 'Salin Token'"></span>
                </button>
            </div>
            <code class="mt-3 block select-all break-all rounded-xl border border-amber-200 bg-white px-3.5 py-2.5 font-mono text-sm text-slate-800">{{ session('token_baru') }}</code>
        </div>
    @endif

    <x-ui.card title="Daftar Perangkat" icon="bi-phone" tone="blue"
        subtitle="Nonaktifkan perangkat yang hilang tanpa mematikan kiosk lain." body-class="p-0">
        <x-slot:actions>
            <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[11px] font-semibold text-slate-600">
                {{ $totalPerangkat }} perangkat
            </span>
        </x-slot:actions>

        @if ($totalPerangkat === 0)
            <div class="p-5">
                <x-ui.empty icon="bi-phone" title="Belum ada perangkat kiosk"
                    description="Buat token perangkat pertama, atau pakai token bersama dari Pengaturan → Presensi.">
                    <button type="button" @click="$store.modals.open('#modalKioskDevice')"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                        <i class="bi bi-plus-lg"></i> Buat Token Perangkat
                    </button>
                </x-ui.empty>
            </div>
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3">Perangkat</th>
                    <th class="w-28 px-3 py-3 text-center">Status</th>
                    <th class="px-4 py-3">Terakhir Dipakai</th>
                    <th class="w-64 px-4 py-3 text-right">Aksi</th>
                </x-slot:head>

                @foreach ($devices as $device)
                    <tr class="transition-colors hover:bg-slate-50/60">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600">
                                    <i class="bi bi-phone"></i>
                                </span>
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-bold text-slate-800">{{ $device->nama }}</div>
                                    <div class="text-[11px] text-slate-400">Dibuat {{ $formatWaktu($device->created_at ?? null) }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-3 text-center">
                            @if (! empty($device->aktif))
                                <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold text-emerald-700">Aktif</span>
                            @else
                                <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-500">Nonaktif</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <span class="inline-flex items-center gap-1.5 text-xs text-slate-500">
                                <i class="bi bi-clock-history text-slate-400"></i>
                                {{ $formatWaktu($device->last_used_at ?? null) }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1.5">
                                <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.toggle', $device->id) }}" class="m-0">
                                    @csrf
                                    @if (! empty($device->aktif))
                                        <button type="submit"
                                            class="inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-[11px] font-bold text-slate-600 transition-colors hover:bg-slate-100">
                                            <i class="bi bi-shield-lock"></i> Nonaktifkan
                                        </button>
                                    @else
                                        <button type="submit"
                                            class="inline-flex items-center gap-1 rounded-xl border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-[11px] font-bold text-emerald-700 transition-colors hover:bg-emerald-100">
                                            <i class="bi bi-check2"></i> Aktifkan
                                        </button>
                                    @endif
                                </form>
                                <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.delete', $device->id) }}"
                                    onsubmit="return confirm('Hapus perangkat ini beserta tokennya?')" class="m-0">
                                    @csrf
                                    <button type="submit" title="Hapus perangkat" aria-label="Hapus perangkat {{ $device->nama }}"
                                        class="inline-flex items-center gap-1 rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] font-bold text-rose-600 transition-colors hover:bg-rose-100">
                                        <i class="bi bi-trash"></i> Hapus
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            <x-slot:footer>
                <div class="flex items-center gap-1.5 text-xs text-slate-400">
                    <i class="bi bi-info-circle shrink-0"></i>
                    <span>Perangkat yang dinonaktifkan langsung menolak token. Hapus hanya untuk perangkat yang tidak dipakai lagi.</span>
                </div>
            </x-slot:footer>
        @endif
    </x-ui.card>

    <x-ui.modal id="modalKioskDevice" title="Tambah Perangkat Kiosk" icon="bi-phone" tone="blue" size="max-w-lg">
        <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.store') }}" autocomplete="off" class="flex min-h-0 flex-col">
            @csrf

            <div class="space-y-4 overflow-y-auto p-5">
                <div class="rounded-xl border border-blue-200/70 bg-blue-50/70 px-3.5 py-3 text-[11px] leading-relaxed text-blue-900/80">
                    <i class="bi bi-shield-check mr-1"></i>
                    Server hanya menyimpan hash token. Token asli tampil sekali setelah perangkat dibuat.
                </div>

                <div>
                    <label for="kioskNama" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                        Nama Perangkat <span class="text-rose-500">*</span>
                    </label>
                    <input id="kioskNama" type="text" name="nama" required maxlength="100" autocomplete="off"
                        placeholder="mis. Tablet Lobby Utama"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                    <p class="mt-1.5 text-[11px] text-slate-400">Pakai nama lokasi agar mudah dikenali saat mencabut token.</p>
                </div>
            </div>

            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3.5">
                <button type="button" @click="$store.modals.close('#modalKioskDevice')"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 transition-colors hover:bg-slate-100">Batal</button>
                <button type="submit"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                    <i class="bi bi-key-fill"></i> Buat Token
                </button>
            </div>
        </form>
    </x-ui.modal>
</div>
@endsection
