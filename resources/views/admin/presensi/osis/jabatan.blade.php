@extends('layouts.main')

@section('content')

@php
    $jabatanRows = $jabatan_list ?? [];

    $labelClass = 'mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700';
    $inputClass = 'w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20';
    $btnPrimary = 'inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700 disabled:opacity-60';
    $btnSecondary = 'inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50';
@endphp

<div class="px-4 pt-4 md:px-6 md:pt-6">
    <x-ui.page-header
        :title="$judul ?? 'Struktur Jabatan OSIS'"
        icon="bi-diagram-3"
        tone="blue"
        :subtitle="count($jabatanRows) . ' jabatan terdaftar · urutan jabatan diatur lewat kolom Urutan'"
        :crumbs="['Presensi Siswa', 'Kartu Anggota OSIS', 'Struktur Jabatan']">
        <x-slot:actions>
            <a href="{{ route('admin.osis.index') }}"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
        </x-slot:actions>
    </x-ui.page-header>
</div>

<div class="mt-4 space-y-4 px-4 pb-6 md:px-6">

    @include('admin.presensi.osis.partials.navigasi', [
        'active' => 'jabatan',
        'badge_jabatan' => count($jabatanRows),
    ])

    <!-- Form Tambah Jabatan -->
    <x-ui.card title="Tambah Jabatan OSIS" icon="bi-plus-lg" tone="blue"
        subtitle="Jabatan akan muncul pada struktur pengurus dan pilihan anggota">
        <form method="post" action="{{ route('admin.osis.jabatan.store') }}" data-osis-ajax>
            @csrf
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-12">
                <div class="lg:col-span-4">
                    <label for="jabatan-nama" class="{{ $labelClass }}">Nama Jabatan <span class="text-rose-500">*</span></label>
                    <input type="text" id="jabatan-nama" name="nama_jabatan" class="{{ $inputClass }}"
                        placeholder="mis. Ketua OSIS" required maxlength="100" autocomplete="off">
                </div>
                <div class="lg:col-span-2">
                    <label for="jabatan-singkatan" class="{{ $labelClass }}">Singkatan</label>
                    <input type="text" id="jabatan-singkatan" name="singkatan" class="{{ $inputClass }}"
                        placeholder="mis. KET" maxlength="20" autocomplete="off">
                </div>
                <div class="lg:col-span-2">
                    <label for="jabatan-urutan" class="{{ $labelClass }}">Urutan</label>
                    <input type="number" id="jabatan-urutan" name="urutan" class="{{ $inputClass }}" value="0" min="0" max="999">
                </div>
                <div class="sm:col-span-2 lg:col-span-4">
                    <label for="jabatan-deskripsi" class="{{ $labelClass }}">Deskripsi</label>
                    <input type="text" id="jabatan-deskripsi" name="deskripsi" class="{{ $inputClass }}"
                        placeholder="Deskripsi singkat (opsional)" maxlength="255" autocomplete="off">
                </div>
            </div>

            <div class="mt-5 flex justify-end border-t border-slate-100 pt-4">
                <button type="submit" class="{{ $btnPrimary }}">
                    <i class="bi bi-save"></i> Simpan Jabatan
                </button>
            </div>
        </form>
    </x-ui.card>

    <!-- Tabel Jabatan -->
    <x-ui.card title="Daftar Jabatan OSIS" icon="bi-diagram-3" tone="blue" :body-class="'p-0'"
        x-data="dataTable({ perPage: 10 })">

        @if (empty($jabatanRows))
            <div class="p-5">
                <x-ui.empty icon="bi-diagram-3" title="Belum ada jabatan"
                    description="Tambahkan jabatan OSIS pada formulir di atas, misalnya Ketua, Wakil, Sekretaris, dan Bendahara." />
            </div>
        @else
            <div class="flex flex-col justify-between gap-2 border-b border-slate-100 px-5 py-3 sm:flex-row sm:items-center">
                <div class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                    <label for="jabatan-per-page">Tampilkan</label>
                    <select id="jabatan-per-page" x-model.number="perPage" @change="page = 1; refresh()"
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
                    <input type="search" x-model="query" placeholder="Cari jabatan..." aria-label="Cari jabatan OSIS"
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
                    <th class="px-4 py-3">Nama Jabatan</th>
                    <th class="hidden w-36 px-4 py-3 sm:table-cell">Singkatan</th>
                    <th class="w-24 px-3 py-3 text-center">Urutan</th>
                    <th class="w-24 px-3 py-3 text-center">Aksi</th>
                </x-slot:head>

                @foreach ($jabatanRows as $num => $j)
                    <tr class="transition-colors hover:bg-slate-50/60"
                        data-search="{{ mb_strtolower(trim(($j->nama_jabatan ?? '') . ' ' . ($j->singkatan ?? '') . ' ' . ($j->deskripsi ?? ''))) }}">
                        <td class="px-3 py-2.5 text-center font-mono text-xs text-slate-400" data-rownum>{{ $num + 1 }}</td>
                        <td class="px-4 py-2.5">
                            <p class="font-semibold leading-tight text-slate-800">{{ $j->nama_jabatan }}</p>
                            @if (! empty($j->deskripsi))
                                <p class="mt-0.5 max-w-md truncate text-[11px] text-slate-400" title="{{ $j->deskripsi }}">{{ $j->deskripsi }}</p>
                            @endif
                        </td>
                        <td class="hidden px-4 py-2.5 sm:table-cell">
                            @if (! empty($j->singkatan))
                                <span class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-600">{{ $j->singkatan }}</span>
                            @else
                                <span class="text-xs text-slate-400">-</span>
                            @endif
                        </td>
                        <td class="px-3 py-2.5 text-center font-mono text-xs text-slate-600">{{ $j->urutan }}</td>
                        <td class="px-3 py-2.5">
                            <div class="flex justify-center gap-1">
                                <button type="button" title="Edit" onclick="editJabatan(@js($j))"
                                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600 shadow-xs transition-colors hover:bg-blue-100">
                                    <i class="bi bi-pencil text-sm"></i>
                                </button>
                                <form method="post" action="{{ route('admin.osis.jabatan.destroy', $j->id_jabatan) }}"
                                    data-osis-delete data-nama="{{ $j->nama_jabatan }}" class="inline">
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
                    x-text="total === 0 ? 'Tidak ada jabatan yang cocok dengan pencarian' : 'Menampilkan ' + from + '–' + to + ' dari ' + total + ' jabatan'"></div>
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

<!-- Modal Edit Jabatan -->
<x-ui.modal id="modalEditJabatan" title="Edit Jabatan" icon="bi-diagram-3" tone="blue" size="max-w-lg">
    <form id="formEditJabatan" method="post" action="" data-osis-ajax class="flex min-h-0 flex-col">
        @csrf
        @method('PUT')

        <div class="space-y-4 overflow-y-auto p-5">
            <div>
                <label for="edit-nama" class="{{ $labelClass }}">Nama Jabatan <span class="text-rose-500">*</span></label>
                <input type="text" id="edit-nama" name="nama_jabatan" class="{{ $inputClass }}" required maxlength="100" autocomplete="off">
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label for="edit-singkatan" class="{{ $labelClass }}">Singkatan</label>
                    <input type="text" id="edit-singkatan" name="singkatan" class="{{ $inputClass }}" maxlength="20" autocomplete="off">
                </div>
                <div>
                    <label for="edit-urutan" class="{{ $labelClass }}">Urutan</label>
                    <input type="number" id="edit-urutan" name="urutan" class="{{ $inputClass }}" min="0" max="999">
                </div>
            </div>
            <div>
                <label for="edit-deskripsi" class="{{ $labelClass }}">Deskripsi</label>
                <input type="text" id="edit-deskripsi" name="deskripsi" class="{{ $inputClass }}" maxlength="255" autocomplete="off">
            </div>
        </div>

        <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3.5">
            <button type="button" data-ui-dismiss="modal" class="{{ $btnSecondary }}">Batal</button>
            <button type="submit" class="{{ $btnPrimary }}">
                <i class="bi bi-save"></i> Simpan
            </button>
        </div>
    </form>
</x-ui.modal>

@endsection

@section('scripts')
    @include('admin.presensi.osis.partials._skrip_form')
<script>
function editJabatan(data) {
    document.getElementById('formEditJabatan').action = '{{ url('admin/osis/jabatan') }}/' + data.id_jabatan;
    document.getElementById('edit-nama').value = data.nama_jabatan || '';
    document.getElementById('edit-singkatan').value = data.singkatan || '';
    document.getElementById('edit-urutan').value = data.urutan ?? 0;
    document.getElementById('edit-deskripsi').value = data.deskripsi || '';

    if (window.Alpine && window.Alpine.store('modals')) {
        window.Alpine.store('modals').open('#modalEditJabatan');
    }
}
</script>
@endsection
