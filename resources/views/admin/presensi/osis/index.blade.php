@extends('layouts.main')

@section('content')

@php
    $anggotaRows = $anggota_list ?? [];
    $countAktif = collect($anggotaRows)->where('status', 'aktif')->count();
    $countNonaktif = collect($anggotaRows)->where('status', 'nonaktif')->count();
    $countAlumni = collect($anggotaRows)->where('status', 'alumni')->count();

    $labelPeriodeAktif = $periode_aktif
        ? ($periode_aktif->nama_periode ?: trim(($periode_aktif->tahun_mulai ?? '') . ' / ' . ($periode_aktif->tahun_selesai ?? ''), ' /'))
        : null;

    $qsCetak = '';
    if ($id_periode > 0) {
        $qsCetak .= 'id_periode=' . $id_periode;
    }
    if ($id_jabatan > 0) {
        $qsCetak .= ($qsCetak !== '' ? '&' : '') . 'id_jabatan=' . $id_jabatan;
    }
    $urlCetak = route('admin.osis.cetak') . ($qsCetak !== '' ? '?' . $qsCetak : '');

    $statusStyle = [
        'aktif' => ['label' => 'Aktif', 'icon' => 'bi-check-circle-fill', 'class' => 'border-emerald-100 bg-emerald-50 text-emerald-700'],
        'nonaktif' => ['label' => 'Nonaktif', 'icon' => 'bi-x-circle-fill', 'class' => 'border-rose-100 bg-rose-50 text-rose-700'],
        'alumni' => ['label' => 'Alumni', 'icon' => 'bi-mortarboard-fill', 'class' => 'border-violet-100 bg-violet-50 text-violet-700'],
    ];

    $jabatanStyle = static function ($nama) {
        $slug = strtolower((string) $nama);

        return match (true) {
            str_contains($slug, 'wakil') => 'border-blue-100 bg-blue-50 text-blue-700',
            str_contains($slug, 'ketua') => 'border-amber-100 bg-amber-50 text-amber-700',
            str_contains($slug, 'sekretaris'), str_contains($slug, 'sekre') => 'border-emerald-100 bg-emerald-50 text-emerald-700',
            str_contains($slug, 'bendahara') => 'border-rose-100 bg-rose-50 text-rose-700',
            default => 'border-slate-200 bg-slate-50 text-slate-600',
        };
    };

    $selectClass = 'rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 outline-hidden transition-colors focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20';
@endphp

<div class="px-4 pt-4 md:px-6 md:pt-6">
    <x-ui.page-header
        :title="$judul ?? 'Kartu Anggota OSIS'"
        icon="bi-card-id"
        tone="blue"
        :subtitle="$labelPeriodeAktif ? 'Masa Bakti ' . $labelPeriodeAktif . (! empty($periode_aktif->motto) ? ' · “' . $periode_aktif->motto . '”' : '') : 'Belum ada periode bakti yang aktif'"
        :crumbs="['Presensi Siswa', 'Kartu Anggota OSIS']">
        <x-slot:actions>
            <a href="{{ $urlCetak }}" target="_blank" rel="noopener"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-printer-fill"></i> Cetak Kartu
            </a>
            <a href="{{ route('admin.osis.anggota.create') }}"
                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                <i class="bi bi-plus-lg"></i> Tambah Anggota
            </a>
        </x-slot:actions>
    </x-ui.page-header>
</div>

<div class="mt-4 space-y-4 px-4 pb-6 md:px-6">

    @include('admin.presensi.osis.partials.navigasi', [
        'active' => 'anggota',
        'badge_anggota' => count($anggotaRows),
    ])

    @unless ($periode_aktif)
        <div class="flex flex-wrap items-center gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800">
            <i class="bi bi-exclamation-triangle-fill text-sm text-amber-500"></i>
            <p class="m-0 flex-1 font-semibold leading-relaxed">Belum ada masa bakti yang aktif. Atur periode bakti terlebih dahulu agar anggota terdaftar otomatis masuk periode tersebut.</p>
            <a href="{{ route('admin.osis.periode') }}"
                class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-white px-3 py-1.5 text-[11px] font-bold text-amber-700 no-underline transition-colors hover:bg-amber-50">
                <i class="bi bi-calendar-check"></i> Atur Masa Bakti
            </a>
        </div>
    @endunless

    <!-- Statistik -->
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="text-[11px] font-bold text-slate-400 uppercase">Total Anggota</div>
            <div class="text-2xl font-extrabold text-slate-900">{{ number_format(count($anggotaRows)) }}</div>
            <div class="text-[11px] text-slate-400">Sesuai filter periode &amp; jabatan</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="text-[11px] font-bold text-slate-400 uppercase">Aktif</div>
            <div class="text-2xl font-extrabold text-emerald-600">{{ number_format($countAktif) }}</div>
            <div class="text-[11px] text-slate-400">Anggota yang masih menjabat</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="text-[11px] font-bold text-slate-400 uppercase">Nonaktif</div>
            <div class="text-2xl font-extrabold text-rose-600">{{ number_format($countNonaktif) }}</div>
            <div class="text-[11px] text-slate-400">Tidak sedang menjabat</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="text-[11px] font-bold text-slate-400 uppercase">Alumni</div>
            <div class="text-2xl font-extrabold text-violet-600">{{ number_format($countAlumni) }}</div>
            <div class="text-[11px] text-slate-400">Sudah menyelesaikan masa bakti</div>
        </div>
    </div>

    <x-ui.card title="Daftar Anggota OSIS" icon="bi-people-fill" tone="blue"
        subtitle="Kelola keanggotaan OSIS per periode bakti" :body-class="'p-0'"
        x-data="dataTable({ perPage: 10 })">

        <x-slot:toolbar>
            <form method="get" action="{{ route('admin.osis.index') }}" class="flex flex-wrap items-end gap-3">
                <div>
                    <label for="filter-periode" class="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-400">Periode Bakti</label>
                    <select id="filter-periode" name="id_periode" onchange="this.form.submit()" class="{{ $selectClass }}">
                        <option value="0">{{ $periode_aktif ? 'Periode Aktif' : 'Semua Periode' }}</option>
                        @foreach ($periode_list ?? [] as $p)
                            <option value="{{ (int) $p->id_periode }}" @selected($id_periode === (int) $p->id_periode)>
                                {{ $p->nama_periode ?: trim(($p->tahun_mulai ?? '') . ' / ' . ($p->tahun_selesai ?? ''), ' /') }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-jabatan" class="mb-1 block text-[11px] font-bold uppercase tracking-wider text-slate-400">Jabatan</label>
                    <select id="filter-jabatan" name="id_jabatan" onchange="this.form.submit()" class="{{ $selectClass }}">
                        <option value="0">Semua Jabatan</option>
                        @foreach ($jabatan_list ?? [] as $j)
                            <option value="{{ (int) $j->id_jabatan }}" @selected($id_jabatan === (int) $j->id_jabatan)>
                                {{ $j->nama_jabatan }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @if ($id_jabatan > 0)
                    <a href="{{ route('admin.osis.index') }}"
                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-600 no-underline transition-colors hover:bg-slate-50">
                        <i class="bi bi-arrow-counterclockwise"></i> Reset
                    </a>
                @endif
            </form>
        </x-slot:toolbar>

        @if (empty($anggotaRows))
            <div class="p-5">
                <x-ui.empty icon="bi-people" title="Belum ada anggota OSIS"
                    description="{{ $id_jabatan > 0 ? 'Tidak ada anggota pada filter jabatan ini. Ubah filter atau tambahkan anggota baru.' : 'Tambahkan anggota dari data siswa untuk mulai mengelola kepengurusan OSIS.' }}">
                    <a href="{{ route('admin.osis.anggota.create') }}"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 no-underline transition-colors hover:bg-blue-700">
                        <i class="bi bi-plus-lg"></i> Tambah Anggota
                    </a>
                </x-ui.empty>
            </div>
        @else
            <div class="flex flex-col justify-between gap-2 border-b border-slate-100 px-5 py-3 sm:flex-row sm:items-center">
                <div class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                    <label for="osis-per-page">Tampilkan</label>
                    <select id="osis-per-page" x-model.number="perPage" @change="page = 1; refresh()"
                        aria-label="Jumlah data per halaman"
                        class="rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 outline-hidden focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20">
                        <option value="10">10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                    <span>data</span>
                </div>

                <div class="relative w-full sm:w-64">
                    <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-xs text-slate-400">
                        <i class="bi bi-search"></i>
                    </span>
                    <input type="search" x-model="query" placeholder="Cari nama, NIS, atau jabatan..." aria-label="Cari anggota OSIS"
                        class="w-full rounded-xl border border-slate-200 bg-white py-2 pl-8 pr-8 text-xs outline-hidden transition-all focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20">
                    <button type="button" x-show="query.length > 0" x-cloak @click="query = ''"
                        class="absolute inset-y-0 right-0 flex items-center pr-2.5 text-slate-400 hover:text-slate-600"
                        aria-label="Hapus pencarian">
                        <i class="bi bi-x-circle-fill text-xs"></i>
                    </button>
                </div>
            </div>

            <x-ui.table>
                <x-slot:head>
                    <th class="w-12 px-3 py-3 text-center">No.</th>
                    <th class="px-4 py-3">Nama Anggota</th>
                    <th class="hidden px-4 py-3 md:table-cell">No. Anggota</th>
                    <th class="hidden px-4 py-3 sm:table-cell">Jabatan</th>
                    <th class="w-24 px-3 py-3 text-center">Status</th>
                    <th class="w-24 px-3 py-3 text-center">Aksi</th>
                </x-slot:head>

                @foreach ($anggotaRows as $num => $a)
                    @php
                        $statusInfo = $statusStyle[$a->status ?? ''] ?? $statusStyle['nonaktif'];
                        $namaJabatan = $a->nama_jabatan ?: 'Anggota';
                        $namaTampil = \App\Models\OsisModel::namaKartu($a);
                    @endphp
                    <tr class="transition-colors hover:bg-slate-50/60"
                        data-search="{{ mb_strtolower(trim(($a->nama ?? '') . ' ' . ($a->nama_tampilan ?? '') . ' ' . ($a->nis ?? '') . ' ' . ($a->nisn ?? '') . ' ' . ($a->no_anggota ?? '') . ' ' . $namaJabatan)) }}">
                        <td class="px-3 py-2.5 text-center font-mono text-xs text-slate-400" data-rownum>{{ $num + 1 }}</td>
                        <td class="px-4 py-2.5">
                            <div class="flex items-center gap-2.5">
                                <img src="{{ \App\Models\OsisModel::resolveFotoProfilUrl($a) }}"
                                    alt="" class="h-9 w-9 shrink-0 rounded-lg border border-slate-200 object-cover">
                                <div class="min-w-0">
                                    <p class="max-w-[220px] truncate font-semibold leading-tight text-slate-800" title="{{ $namaTampil }}">{{ $namaTampil }}</p>
                                    <p class="mt-0.5 truncate font-mono text-[11px] text-slate-400">@if ($namaTampil !== ($a->nama ?? ''))Asli: {{ $a->nama }} · @endif NIS {{ $a->nis ?: '-' }} · NISN {{ $a->nisn ?: '-' }}</p>
                                    <p class="mt-0.5 truncate text-[11px] text-slate-400 sm:hidden">{{ $namaJabatan }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="hidden px-4 py-2.5 md:table-cell">
                            <span class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-600">{{ $a->no_anggota ?: '-' }}</span>
                        </td>
                        <td class="hidden px-4 py-2.5 sm:table-cell">
                            <span class="inline-flex items-center whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $jabatanStyle($namaJabatan) }}">{{ $namaJabatan }}</span>
                        </td>
                        <td class="px-3 py-2.5 text-center">
                            <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $statusInfo['class'] }}">
                                <i class="bi {{ $statusInfo['icon'] }} text-[9px]"></i> {{ $statusInfo['label'] }}
                            </span>
                        </td>
                        <td class="px-3 py-2.5">
                            <div class="flex justify-center gap-1">
                                <a href="{{ route('admin.osis.anggota.edit', $a->id_anggota) }}" title="Edit"
                                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600 shadow-xs transition-colors hover:bg-blue-100">
                                    <i class="bi bi-pencil text-sm"></i>
                                </a>
                                <form method="post" action="{{ route('admin.osis.anggota.destroy', $a->id_anggota) }}"
                                    data-osis-delete data-nama="{{ $a->nama }}" class="inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" title="Hapus"
                                        class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-rose-50 text-rose-600 shadow-xs transition-colors hover:bg-rose-100">
                                        <i class="bi bi-trash3 text-sm"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            <div class="flex flex-col justify-between gap-3 border-t border-slate-100 px-5 py-3.5 sm:flex-row sm:items-center">
                <div class="text-xs font-medium text-slate-500" aria-live="polite"
                    x-text="total === 0 ? 'Tidak ada anggota yang cocok dengan pencarian' : 'Menampilkan ' + from + '–' + to + ' dari ' + total + ' anggota'"></div>
                <div class="flex items-center gap-2" x-show="pages > 1" x-cloak>
                    <button type="button" @click="prev()" :disabled="page <= 1" aria-label="Halaman sebelumnya"
                        class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 bg-white text-xs text-slate-600 transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <span class="text-xs font-semibold text-slate-500" x-text="'Halaman ' + page + ' / ' + pages"></span>
                    <button type="button" @click="next()" :disabled="page >= pages" aria-label="Halaman berikutnya"
                        class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 bg-white text-xs text-slate-600 transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        @endif
    </x-ui.card>
</div>

@endsection

@section('scripts')
    @include('admin.presensi.osis.partials._skrip_form')
@endsection
