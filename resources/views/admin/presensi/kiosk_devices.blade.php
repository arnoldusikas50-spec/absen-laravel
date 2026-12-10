@extends('layouts.main')

@section('content')
<div class="max-w-4xl mx-auto px-4 py-6">
    <h1 class="text-xl font-bold text-slate-800 mb-1">Perangkat Kiosk</h1>
    <p class="text-sm text-slate-500 mb-6">
        Setiap tablet/scanner publik dapat memakai tokennya sendiri. Token asli hanya ditampilkan
        sekali saat dibuat — yang tersimpan di server hanyalah hash-nya. Perangkat yang hilang cukup
        dinonaktifkan di sini tanpa mematikan kiosk lain. Token bersama lama (Pengaturan → Presensi)
        tetap berfungsi sebagai kredensial warisan.
    </p>

    @if (session('error'))
        <div class="rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-4">{{ session('error') }}</div>
    @endif
    @if (session('success'))
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm px-4 py-3 mb-4">{{ session('success') }}</div>
    @endif
    @if (session('token_baru'))
        <div class="rounded-xl bg-amber-50 border border-amber-300 text-amber-900 text-sm px-4 py-3 mb-4">
            <div class="font-bold mb-1">Token perangkat baru — salin sekarang:</div>
            <code class="block break-all font-mono text-base select-all">{{ session('token_baru') }}</code>
            <div class="mt-1">Daftarkan perangkat lewat <code>/scanner?k=&lt;TOKEN&gt;</code> atau <code>/kiosk?k=&lt;TOKEN&gt;</code>.</div>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.store') }}" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 mb-6 flex flex-col sm:flex-row gap-3 sm:items-end">
        @csrf
        <div class="flex-1">
            <label for="nama" class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5">Nama Perangkat</label>
            <input id="nama" type="text" name="nama" required maxlength="100" placeholder="mis. Tablet Lobby Utama"
                class="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-700 shadow-xs outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20">
        </div>
        <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold px-4 py-2.5">Buat Token Perangkat</button>
    </form>

    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs uppercase tracking-wide text-slate-500 border-b border-slate-200">
                    <th class="px-4 py-3">Perangkat</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Terakhir Dipakai</th>
                    <th class="px-4 py-3 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($devices as $device)
                    <tr class="border-b border-slate-100 last:border-0">
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-700">{{ $device->nama }}</div>
                            <div class="text-xs text-slate-400">Dibuat {{ $device->created_at }}</div>
                        </td>
                        <td class="px-4 py-3">
                            @if (! empty($device->aktif))
                                <span class="inline-flex rounded-full bg-emerald-50 text-emerald-700 px-2.5 py-1 text-[11px] font-bold">Aktif</span>
                            @else
                                <span class="inline-flex rounded-full bg-slate-100 text-slate-500 px-2.5 py-1 text-[11px] font-bold">Nonaktif</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-slate-500">{{ $device->last_used_at ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.toggle', $device->id) }}">
                                    @csrf
                                    <button type="submit" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50">
                                        {{ ! empty($device->aktif) ? 'Nonaktifkan' : 'Aktifkan' }}
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.presensi.kiosk-perangkat.delete', $device->id) }}"
                                      onsubmit="return confirm('Hapus perangkat ini beserta tokennya?')">
                                    @csrf
                                    <button type="submit" class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-600 hover:bg-red-50">Hapus</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-4 py-6 text-center text-slate-400">Belum ada perangkat kiosk. Buat token pertama di atas, atau pakai token bersama dari Pengaturan → Presensi.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
