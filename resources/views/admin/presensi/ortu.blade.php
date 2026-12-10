@extends('layouts.main')

@section('content')
<div class="max-w-6xl mx-auto px-4 py-6">
    <h1 class="text-xl font-bold text-slate-800 mb-1">Akun Orang Tua &amp; Pengajuan Izin Siswa</h1>
    <p class="text-sm text-slate-500 mb-6">
        Buat akun orang tua/wali, tautkan ke anak berdasarkan NIS, lalu verifikasi pengajuan izin/sakit
        dari portal orang tua. Akun baru wajib mengganti password awal saat login pertama.
    </p>

    @if (session('error'))
        <div class="rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-4">{{ session('error') }}</div>
    @endif
    @if (session('success'))
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm px-4 py-3 mb-4">{{ session('success') }}</div>
    @endif

    <form method="POST" action="{{ route('admin.ortu.store') }}" class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 mb-6">
        @csrf
        <div class="grid sm:grid-cols-2 gap-3">
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="username">Username</label>
                <input id="username" type="text" name="username" required class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="password">Password Awal (min. 8)</label>
                <input id="password" type="password" name="password" required minlength="8" class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="nama">Nama Orang Tua</label>
                <input id="nama" type="text" name="nama" class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="email">Email (opsional, untuk reset password)</label>
                <input id="email" type="email" name="email" class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="hubungan">Hubungan</label>
                <input id="hubungan" type="text" name="hubungan" maxlength="30" placeholder="Ayah / Ibu / Wali" class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold uppercase tracking-wide text-slate-500 mb-1.5" for="nis_list">NIS/NISN Anak (pisahkan koma/baris baru)</label>
                <textarea id="nis_list" name="nis_list" rows="2" required class="w-full rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm"></textarea>
            </div>
        </div>
        <button type="submit" class="mt-4 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold px-4 py-2.5">Buat Akun Orang Tua</button>
    </form>

    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden mb-8">
        <div class="px-4 py-3 border-b border-slate-200 font-bold text-slate-700 text-sm">Akun Orang Tua</div>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs uppercase tracking-wide text-slate-500 border-b border-slate-200">
                    <th class="px-4 py-3">Pengguna</th>
                    <th class="px-4 py-3">Anak Tertaut</th>
                    <th class="px-4 py-3">Aktif</th>
                    <th class="px-4 py-3">Tambah Anak (NIS)</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($users as $u)
                    <tr class="border-b border-slate-100 last:border-0 align-top">
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-700">{{ trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: $u->username }}</div>
                            <div class="text-xs text-slate-400">{{ $u->username }} · {{ $u->email ?? '—' }}</div>
                        </td>
                        <td class="px-4 py-3">
                            @php $anakUser = array_values(array_filter($tautan, fn ($t) => (int) $t->user_id === (int) $u->id)); @endphp
                            @forelse ($anakUser as $t)
                                <div class="flex items-center gap-2 mb-1">
                                    <span>{{ $t->nama_siswa }} <span class="text-slate-400">(NIS {{ $t->nis }})</span></span>
                                    <form method="POST" action="{{ route('admin.ortu.anak.hapus', $u->id) }}" onsubmit="return confirm('Cabut tautan anak ini?')">
                                        @csrf
                                        <input type="hidden" name="id_siswa" value="{{ (int) $t->id_siswa }}">
                                        <button type="submit" class="text-red-600 text-xs font-bold">Cabut</button>
                                    </form>
                                </div>
                            @empty
                                <span class="text-slate-400">—</span>
                            @endforelse
                        </td>
                        <td class="px-4 py-3">{{ ! empty($u->active) ? 'Ya' : 'Tidak' }}</td>
                        <td class="px-4 py-3">
                            <form method="POST" action="{{ route('admin.ortu.anak.tambah', $u->id) }}" class="flex gap-2">
                                @csrf
                                <input type="text" name="nis" required placeholder="NIS anak" class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm w-36">
                                <button type="submit" class="rounded-lg bg-blue-600 text-white px-3 py-1.5 text-xs font-bold">Tautkan</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">Belum ada akun orang tua.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="px-4 py-3">{{ $users->appends(request()->query())->links() }}</div>
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-200 font-bold text-slate-700 text-sm">Pengajuan Izin/Sakit Siswa dari Portal Orang Tua</div>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs uppercase tracking-wide text-slate-500 border-b border-slate-200">
                    <th class="px-4 py-3">Siswa (Orang Tua)</th>
                    <th class="px-4 py-3">Tanggal</th>
                    <th class="px-4 py-3">Jenis &amp; Keterangan</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Keputusan</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($pengajuan as $p)
                    <tr class="border-b border-slate-100 last:border-0 align-top">
                        <td class="px-4 py-3">
                            <div class="font-bold text-slate-700">{{ $p->nama_siswa }}</div>
                            <div class="text-xs text-slate-400">oleh {{ $p->username_ortu ?? '—' }}</div>
                        </td>
                        <td class="px-4 py-3">{{ $p->tgl_mulai }} s.d. {{ $p->tgl_selesai }}</td>
                        <td class="px-4 py-3">{{ ucfirst($p->jenis) }}<div class="text-slate-500 text-xs mt-0.5">{{ $p->keterangan }}</div>@if (! empty($p->bukti))<a href="{{ route('ortu.izin.bukti', $p->id) }}" target="_blank" rel="noopener" class="text-blue-600 text-xs font-bold">Lihat bukti</a>@endif</td>
                        <td class="px-4 py-3">
                            @if ($p->status === 'pending')
                                <span class="inline-flex rounded-full bg-amber-50 text-amber-700 px-2.5 py-1 text-[11px] font-bold">Pending</span>
                            @elseif ($p->status === 'approved')
                                <span class="inline-flex rounded-full bg-emerald-50 text-emerald-700 px-2.5 py-1 text-[11px] font-bold">Disetujui</span>
                            @else
                                <span class="inline-flex rounded-full bg-red-50 text-red-700 px-2.5 py-1 text-[11px] font-bold">Ditolak</span>
                                @if (! empty($p->admin_note))<div class="text-xs text-slate-400 mt-1">{{ $p->admin_note }}</div>@endif
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if ($p->status === 'pending')
                                <div class="flex flex-col gap-2">
                                    <form method="POST" action="{{ route('admin.ortu.pengajuan.approve', $p->id) }}">
                                        @csrf
                                        <button type="submit" class="rounded-lg bg-emerald-600 text-white px-3 py-1.5 text-xs font-bold">Setujui</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ortu.pengajuan.reject', $p->id) }}" class="flex gap-2">
                                        @csrf
                                        <input type="text" name="admin_note" maxlength="500" placeholder="Alasan menolak (opsional)" class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm w-44">
                                        <button type="submit" class="rounded-lg border border-red-300 text-red-600 px-3 py-1.5 text-xs font-bold">Tolak</button>
                                    </form>
                                </div>
                            @else
                                <span class="text-slate-400 text-xs">Sudah diproses</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-6 text-center text-slate-400">Belum ada pengajuan dari portal orang tua.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="px-4 py-3">{{ $pengajuan->appends(request()->query())->links() }}</div>
    </div>
</div>
@endsection
