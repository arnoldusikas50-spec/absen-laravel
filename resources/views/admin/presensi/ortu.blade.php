@extends('layouts.main')

@section('content')

@php
    $stats = $stats ?? ['akun' => 0, 'tautan' => 0, 'pending' => 0];

    $anakPerUser = [];
    foreach ($tautan as $t) {
        $anakPerUser[(int) $t->user_id][] = $t;
    }

    $statusBadge = function (string $status): array {
        return match ($status) {
            'approved' => ['label' => 'Disetujui', 'class' => 'border-emerald-200 bg-emerald-50 text-emerald-700'],
            'rejected' => ['label' => 'Ditolak', 'class' => 'border-rose-200 bg-rose-50 text-rose-700'],
            default => ['label' => 'Pending', 'class' => 'border-amber-200 bg-amber-50 text-amber-700'],
        };
    };
@endphp

<div x-data="{ lihatPassword: false }" class="space-y-4 px-4 pt-4 pb-6 md:px-6 md:pt-6">

    <x-ui.page-header
        :title="$judul ?? 'Akun Orang Tua'"
        icon="bi-people-fill"
        tone="blue"
        subtitle="Kelola akun orang tua/wali, tautan anak, dan persetujuan izin/sakit dari portal orang tua."
        :crumbs="['Presensi', 'Akun Orang Tua']">
        <x-slot:actions>
            <a href="{{ route('admin.ortu.index') }}"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 no-underline shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-arrow-clockwise"></i> Muat Ulang
            </a>
            <button type="button" @click="$store.modals.open('#modalAkunOrtu')"
                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                <i class="bi bi-person-plus-fill"></i> Tambah Akun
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

    <div class="grid grid-cols-1 gap-3 md:gap-4 sm:grid-cols-3">
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-xl text-blue-600">
                    <i class="bi bi-people-fill"></i>
                </span>
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Akun Orang Tua</p>
                    <p class="mt-0.5 text-2xl font-extrabold tabular-nums text-slate-900">{{ number_format((int) ($stats['akun'] ?? 0), 0, ',', '.') }}</p>
                    <p class="mt-0.5 text-[11px] text-slate-400">Terdaftar di grup ortu</p>
                </div>
            </div>
        </x-ui.card>
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-violet-50 text-xl text-violet-600">
                    <i class="bi bi-mortarboard-fill"></i>
                </span>
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Anak Tertaut</p>
                    <p class="mt-0.5 text-2xl font-extrabold tabular-nums text-slate-900">{{ number_format((int) ($stats['tautan'] ?? 0), 0, ',', '.') }}</p>
                    <p class="mt-0.5 text-[11px] text-slate-400">Tautan akun ke siswa</p>
                </div>
            </div>
        </x-ui.card>
        <x-ui.card body-class="p-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-xl text-amber-600">
                    <i class="bi bi-hourglass-split"></i>
                </span>
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Pengajuan Menunggu</p>
                    <p class="mt-0.5 text-2xl font-extrabold tabular-nums text-amber-600">{{ number_format((int) ($stats['pending'] ?? 0), 0, ',', '.') }}</p>
                    <p class="mt-0.5 text-[11px] text-slate-400">Izin/sakit perlu verifikasi</p>
                </div>
            </div>
        </x-ui.card>
    </div>

    <x-ui.card title="Akun Orang Tua" icon="bi-people" tone="blue"
        subtitle="Akun baru wajib mengganti password awal saat login pertama." body-class="p-0">
        <x-slot:actions>
            <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[11px] font-semibold text-slate-600">
                {{ count($users) }} akun
            </span>
        </x-slot:actions>

        @if (count($users) === 0)
            <div class="p-5">
                <x-ui.empty icon="bi-people" title="Belum ada akun orang tua"
                    description="Buat akun orang tua/wali dan tautkan ke NIS anak agar portal orang tua bisa dipakai.">
                    <button type="button" @click="$store.modals.open('#modalAkunOrtu')"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                        <i class="bi bi-person-plus-fill"></i> Tambah Akun Pertama
                    </button>
                </x-ui.empty>
            </div>
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3">Pengguna</th>
                    <th class="px-4 py-3">Anak Tertaut</th>
                    <th class="w-24 px-3 py-3 text-center">Status</th>
                    <th class="w-64 px-4 py-3">Tambah Anak</th>
                </x-slot:head>

                @foreach ($users as $u)
                    @php
                        $namaOrtu = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
                        $namaOrtu = $namaOrtu !== '' ? $namaOrtu : (string) ($u->username ?? '');
                        $daftarAnak = $anakPerUser[(int) $u->id] ?? [];
                    @endphp

                    <tr class="align-top transition-colors hover:bg-slate-50/60">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2.5">
                                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-blue-500 to-indigo-600 text-xs font-bold text-white">
                                    {{ strtoupper(mb_substr($namaOrtu, 0, 1)) }}
                                </div>
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-bold text-slate-800">{{ $namaOrtu }}</div>
                                    <div class="truncate text-[11px] text-slate-400">
                                        {{ $u->username }} &middot; {{ $u->email ?? 'tanpa email' }}
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            @if ($daftarAnak === [])
                                <span class="text-xs text-slate-400">Belum ada anak tertaut</span>
                            @else
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($daftarAnak as $t)
                                        <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] text-slate-600">
                                            <i class="bi bi-mortarboard text-slate-400"></i>
                                            <span class="font-semibold text-slate-700">{{ $t->nama_siswa }}</span>
                                            <span class="text-slate-400">NIS {{ $t->nis }}</span>
                                            @if (! empty($t->hubungan))
                                                <span class="text-slate-400">&middot; {{ $t->hubungan }}</span>
                                            @endif
                                            <form method="POST" action="{{ route('admin.ortu.anak.hapus', $u->id) }}"
                                                onsubmit="return confirm('Cabut tautan anak ini?')" class="m-0">
                                                @csrf
                                                <input type="hidden" name="id_siswa" value="{{ (int) $t->id_siswa }}">
                                                <button type="submit" title="Cabut tautan" aria-label="Cabut tautan {{ $t->nama_siswa }}"
                                                    class="inline-flex h-4 w-4 items-center justify-center rounded-full border-0 bg-transparent p-0 text-slate-400 transition-colors hover:bg-rose-50 hover:text-rose-600">
                                                    <i class="bi bi-x-lg text-[10px]"></i>
                                                </button>
                                            </form>
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td class="px-3 py-3 text-center">
                            @if (! empty($u->active))
                                <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold text-emerald-700">Aktif</span>
                            @else
                                <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-500">Nonaktif</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <form method="POST" action="{{ route('admin.ortu.anak.tambah', $u->id) }}" class="flex items-center gap-1.5">
                                @csrf
                                <input type="text" name="nis" required placeholder="NIS anak" aria-label="NIS anak untuk {{ $namaOrtu }}"
                                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                                <button type="submit" title="Tautkan anak"
                                    class="inline-flex shrink-0 items-center gap-1 rounded-xl border border-blue-200 bg-blue-50 px-2.5 py-1.5 text-[11px] font-bold text-blue-700 transition-colors hover:bg-blue-100">
                                    <i class="bi bi-plus-lg"></i> Tautkan
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            @if ($users instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $users->hasPages())
                <x-slot:footer>
                    {{ $users->appends(request()->query())->links() }}
                </x-slot:footer>
            @endif
        @endif
    </x-ui.card>

    <x-ui.card title="Pengajuan Izin/Sakit dari Portal Orang Tua" icon="bi-file-earmark-medical" tone="blue"
        subtitle="Setujui untuk mengisi presensi pada rentang tanggal terkait." body-class="p-0">
        <x-slot:actions>
            <span class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700">
                {{ (int) ($stats['pending'] ?? 0) }} menunggu
            </span>
        </x-slot:actions>

        @if (count($pengajuan) === 0)
            <div class="p-5">
                <x-ui.empty icon="bi-check2-circle" title="Belum ada pengajuan"
                    description="Pengajuan izin/sakit yang dikirim orang tua lewat portal akan muncul di sini." />
            </div>
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3">Siswa (Orang Tua)</th>
                    <th class="px-4 py-3">Tanggal</th>
                    <th class="px-4 py-3">Jenis &amp; Keterangan</th>
                    <th class="w-28 px-3 py-3 text-center">Status</th>
                    <th class="w-72 px-4 py-3 text-right">Keputusan</th>
                </x-slot:head>

                @foreach ($pengajuan as $p)
                    @php
                        $badge = $statusBadge((string) $p->status);
                        $isSakit = strtoupper((string) $p->jenis) === 'SAKIT';
                    @endphp

                    <tr class="align-top transition-colors hover:bg-slate-50/60">
                        <td class="px-4 py-3">
                            <div class="text-sm font-bold text-slate-800">{{ $p->nama_siswa }}</div>
                            <div class="text-[11px] text-slate-400">oleh {{ $p->username_ortu ?? '—' }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600">
                                    <i class="bi bi-calendar-range text-xs"></i>
                                </span>
                                <div>
                                    <div class="text-xs font-bold text-slate-700">{{ date('d-m-Y', strtotime((string) $p->tgl_mulai)) }}</div>
                                    <div class="text-[11px] text-slate-400">s/d {{ date('d-m-Y', strtotime((string) $p->tgl_selesai)) }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <span class="mb-1 inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-bold {{ $isSakit ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-blue-200 bg-blue-50 text-blue-700' }}">
                                {{ strtoupper((string) $p->jenis) }}
                            </span>
                            <p class="max-w-[280px] text-xs text-slate-500">{{ $p->keterangan ?: '—' }}</p>
                            @if (! empty($p->bukti))
                                <a href="{{ route('ortu.izin.bukti', $p->id) }}" target="_blank" rel="noopener"
                                    class="mt-1 inline-flex items-center gap-1 text-[11px] font-bold text-blue-600 no-underline hover:text-blue-700">
                                    <i class="bi bi-image"></i> Lihat bukti
                                </a>
                            @endif
                        </td>
                        <td class="px-3 py-3 text-center">
                            <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-bold {{ $badge['class'] }}">
                                {{ $badge['label'] }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            @if ($p->status === 'pending')
                                <div class="flex flex-col items-stretch gap-2 sm:items-end">
                                    <form method="POST" action="{{ route('admin.ortu.pengajuan.approve', $p->id) }}" class="m-0">
                                        @csrf
                                        <button type="submit"
                                            class="inline-flex w-full items-center justify-center gap-1 rounded-xl bg-emerald-600 px-3 py-1.5 text-[11px] font-bold text-white transition-colors hover:bg-emerald-700">
                                            <i class="bi bi-check-circle-fill"></i> Setujui
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ortu.pengajuan.reject', $p->id) }}" class="flex w-full items-center gap-1.5">
                                        @csrf
                                        <input type="text" name="admin_note" maxlength="500" placeholder="Alasan menolak (opsional)"
                                            aria-label="Alasan menolak pengajuan {{ $p->nama_siswa }}"
                                            class="w-full min-w-0 rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs outline-hidden transition-all focus:border-rose-400 focus:bg-white focus:ring-2 focus:ring-rose-500/20">
                                        <button type="submit" title="Tolak pengajuan"
                                            class="inline-flex shrink-0 items-center gap-1 rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] font-bold text-rose-600 transition-colors hover:bg-rose-100">
                                            <i class="bi bi-x-circle"></i> Tolak
                                        </button>
                                    </form>
                                </div>
                            @else
                                <div class="text-right">
                                    <span class="text-[11px] font-semibold text-slate-400">Sudah diproses</span>
                                    @if (! empty($p->admin_note))
                                        <div class="mt-0.5 text-[11px] text-slate-400">{{ $p->admin_note }}</div>
                                    @endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            @if ($pengajuan instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $pengajuan->hasPages())
                <x-slot:footer>
                    {{ $pengajuan->appends(request()->query())->links() }}
                </x-slot:footer>
            @endif
        @endif
    </x-ui.card>

    <x-ui.modal id="modalAkunOrtu" title="Tambah Akun Orang Tua" icon="bi-person-plus-fill" tone="blue" size="max-w-2xl">
        <form method="POST" action="{{ route('admin.ortu.store') }}" autocomplete="off" class="flex min-h-0 flex-col">
            @csrf

            <div class="space-y-4 overflow-y-auto p-5">
                <div class="rounded-xl border border-blue-200/70 bg-blue-50/70 px-3.5 py-3 text-[11px] leading-relaxed text-blue-900/80">
                    <i class="bi bi-info-circle mr-1"></i>
                    Password awal ditetapkan admin. Pemilik akun wajib menggantinya saat login pertama.
                    Minimal satu NIS/NISN anak harus cocok, jika tidak akun tidak dibuat.
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="ortuUsername" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            Username <span class="text-rose-500">*</span>
                        </label>
                        <input id="ortuUsername" type="text" name="username" required autocomplete="off"
                            placeholder="Contoh: ortu.ahmad"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                        <p class="mt-1.5 text-[11px] text-slate-400">3–50 karakter: huruf, angka, titik, garis bawah, tanda hubung.</p>
                    </div>

                    <div>
                        <label for="ortuPassword" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            Password Awal <span class="text-rose-500">*</span>
                        </label>
                        <div class="relative">
                            <input id="ortuPassword" :type="lihatPassword ? 'text' : 'password'" name="password" required
                                minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter"
                                class="w-full rounded-xl border border-slate-200 bg-slate-50 py-2 pl-3.5 pr-10 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                            <button type="button" @click="lihatPassword = !lihatPassword"
                                :aria-label="lihatPassword ? 'Sembunyikan password' : 'Tampilkan password'"
                                :title="lihatPassword ? 'Sembunyikan password' : 'Tampilkan password'"
                                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-400 transition-colors hover:text-slate-600">
                                <i class="bi" :class="lihatPassword ? 'bi-eye-slash' : 'bi-eye'"></i>
                            </button>
                        </div>
                        <p class="mt-1.5 text-[11px] text-slate-400">Sampaikan password ini ke orang tua lewat jalur aman.</p>
                    </div>

                    <div>
                        <label for="ortuNama" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            Nama Orang Tua
                        </label>
                        <input id="ortuNama" type="text" name="nama" autocomplete="off" placeholder="Contoh: Ahmad Sutrisno"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                    </div>

                    <div>
                        <label for="ortuEmail" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            Email (opsional)
                        </label>
                        <input id="ortuEmail" type="email" name="email" autocomplete="off" placeholder="ortu@contoh.com"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                        <p class="mt-1.5 text-[11px] text-slate-400">Dipakai untuk reset password.</p>
                    </div>

                    <div>
                        <label for="ortuHubungan" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            Hubungan
                        </label>
                        <input id="ortuHubungan" type="text" name="hubungan" maxlength="30" autocomplete="off"
                            placeholder="Ayah / Ibu / Wali"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                    </div>

                    <div>
                        <label for="ortuNisList" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700">
                            NIS/NISN Anak <span class="text-rose-500">*</span>
                        </label>
                        <textarea id="ortuNisList" name="nis_list" rows="2" required
                            placeholder="Contoh: 12345, 54321"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm outline-hidden transition-all focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20"></textarea>
                        <p class="mt-1.5 text-[11px] text-slate-400">Pisahkan koma, spasi, atau baris baru.</p>
                    </div>
                </div>
            </div>

            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3.5">
                <button type="button" @click="$store.modals.close('#modalAkunOrtu')"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 transition-colors hover:bg-slate-100">Batal</button>
                <button type="submit"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                    <i class="bi bi-check2-circle"></i> Buat Akun
                </button>
            </div>
        </form>
    </x-ui.modal>
</div>
@endsection
