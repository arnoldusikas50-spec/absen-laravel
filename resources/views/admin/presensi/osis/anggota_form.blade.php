@extends('layouts.main')

@section('styles')
<style>
    .siswa-pick-item.selected {
        background: #eff6ff;
        box-shadow: inset 0 0 0 1px #bfdbfe;
    }
    .siswa-pick-item.selected .siswa-pick-check {
        opacity: 1;
    }
</style>
@endsection

@section('content')

@php
    $isEdit = isset($anggota);
    $labelClass = 'mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700';
    $inputClass = 'w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20';
    $btnPrimary = 'inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700 disabled:opacity-60';
    $btnSecondary = 'inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50';
@endphp

<div class="px-4 pt-4 md:px-6 md:pt-6">
    <x-ui.page-header
        :title="$judul ?? ($isEdit ? 'Edit Anggota OSIS' : 'Tambah Anggota OSIS')"
        icon="{{ $isEdit ? 'bi-pencil-fill' : 'bi-person-plus-fill' }}"
        tone="blue"
        :subtitle="$isEdit ? ($anggota->nama ?? '') . ' · ' . (! empty($anggota->nama_jabatan) ? $anggota->nama_jabatan : 'Anggota OSIS') : 'Pilih siswa, lalu lengkapi jabatan dan periode bakti'"
        :crumbs="['Presensi Siswa', 'Kartu Anggota OSIS', $isEdit ? 'Edit Anggota' : 'Tambah Anggota']" />
</div>

<div class="mt-4 space-y-4 px-4 pb-6 md:px-6">

    @include('admin.presensi.osis.partials.navigasi', ['active' => 'anggota'])

    <div class="mx-auto w-full max-w-3xl">
        <x-ui.card :title="$isEdit ? 'Data Anggota' : 'Pilih Siswa dan Data Keanggotaan'" icon="{{ $isEdit ? 'bi-person-gear' : 'bi-person-plus-fill' }}" tone="blue"
            :subtitle="$isEdit ? 'Perubahan jabatan, periode, dan status anggota' : 'Siswa yang sudah menjadi anggota pada periode yang sama tidak dapat dipilih dua kali'">

            <form method="post"
                action="{{ $isEdit ? route('admin.osis.anggota.update', $anggota->id_anggota) : route('admin.osis.anggota.store') }}"
                data-osis-ajax data-redirect="{{ route('admin.osis.index') }}">
                @csrf
                @if ($isEdit) @method('PUT') @endif

                @if (! $isEdit)
                    <!-- Pilih siswa -->
                    <div>
                        <span class="{{ $labelClass }}">Pilih Siswa <span class="text-rose-500">*</span></span>

                        <div class="relative mb-2.5">
                            <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-sm text-slate-400">
                                <i class="bi bi-search"></i>
                            </span>
                            <input type="search" id="search-siswa" placeholder="Cari nama siswa, NIS, atau NISN..."
                                aria-label="Cari siswa" autocomplete="off"
                                class="w-full rounded-xl border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-10 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                            <button type="button" id="clear-search-siswa" hidden
                                class="absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 transition-colors hover:text-slate-600"
                                aria-label="Hapus pencarian">
                                <i class="bi bi-x-circle-fill text-sm"></i>
                            </button>
                        </div>

                        @if (! empty($siswa_list))
                            <div class="max-h-72 space-y-1 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5" id="siswa-list" role="radiogroup" aria-label="Daftar siswa">
                                @foreach ($siswa_list as $s)
                                    <label class="siswa-pick-item flex cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2 transition-colors hover:bg-slate-50"
                                        data-nama="{{ mb_strtolower(trim(($s->nama ?? '') . ' ' . ($s->nis ?? '') . ' ' . ($s->nisn ?? ''))) }}">
                                        <input type="radio" name="id_siswa" value="{{ $s->id_siswa }}" class="sr-only" required>
                                        <img src="{{ \App\Http\Controllers\Admin\KartuSiswaController::resolveFotoUrl(null, $s->nis) }}"
                                            alt="" class="h-9 w-9 shrink-0 rounded-lg border border-slate-200 object-cover">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-semibold leading-tight text-slate-800">{{ $s->nama }}</span>
                                            <span class="mt-0.5 block truncate font-mono text-[11px] text-slate-400">NIS {{ $s->nis ?: '-' }} · NISN {{ $s->nisn ?: '-' }}</span>
                                        </span>
                                        <i class="bi bi-check-circle-fill siswa-pick-check shrink-0 text-base text-blue-600 opacity-0 transition-opacity"></i>
                                    </label>
                                @endforeach
                            </div>
                            <p id="siswa-empty" hidden class="rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-4 py-6 text-center text-xs font-medium text-slate-400">
                                <i class="bi bi-search mr-1"></i> Tidak ada siswa yang cocok dengan pencarian.
                            </p>
                            <p id="siswa-terpilih" class="mt-2 text-xs font-medium text-slate-400" aria-live="polite">
                                Belum ada siswa dipilih — klik satu baris untuk memilih.
                            </p>
                        @else
                            <div class="rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-4 py-8 text-center">
                                <p class="m-0 text-xs font-medium text-slate-400">Belum ada data siswa yang dapat dipilih.</p>
                            </div>
                        @endif
                    </div>
                @else
                    <!-- Mode edit: siswa tidak dapat diganti -->
                    <div>
                        <span class="{{ $labelClass }}">Siswa</span>
                        <div class="flex items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-3">
                            <img src="{{ \App\Http\Controllers\Admin\KartuSiswaController::resolveFotoUrl($anggota->foto, $anggota->nis) }}"
                                alt="" class="h-10 w-10 shrink-0 rounded-lg border border-slate-200 object-cover">
                            <div class="min-w-0">
                                <p class="m-0 truncate text-sm font-semibold leading-tight text-slate-800">{{ $anggota->nama }}</p>
                                <p class="m-0 mt-0.5 truncate font-mono text-[11px] text-slate-400">NIS {{ $anggota->nis ?: '-' }} · NISN {{ $anggota->nisn ?: '-' }}</p>
                            </div>
                            <span class="ml-auto hidden shrink-0 items-center gap-1 text-[11px] font-medium text-slate-400 sm:inline-flex">
                                <i class="bi bi-lock-fill"></i> Tidak dapat diganti
                            </span>
                        </div>
                    </div>
                @endif

                <div class="mt-5 grid grid-cols-1 gap-4 border-t border-slate-100 pt-5 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <label for="anggota-no" class="{{ $labelClass }}">No. Anggota</label>
                        <input type="text" id="anggota-no" name="no_anggota" class="{{ $inputClass }}"
                            value="{{ $anggota->no_anggota ?? '' }}"
                            @unless ($isEdit) readonly placeholder="Otomatis" @endunless>
                        @unless ($isEdit)
                            <p class="mt-1 text-[11px] text-slate-400">Dibuat otomatis saat anggota disimpan.</p>
                        @endunless
                    </div>
                    <div>
                        <label for="anggota-jabatan" class="{{ $labelClass }}">Jabatan</label>
                        <select id="anggota-jabatan" name="id_jabatan" class="{{ $inputClass }}">
                            <option value="0">— Pilih jabatan —</option>
                            @foreach ($jabatan_list ?? [] as $j)
                                <option value="{{ (int) $j->id_jabatan }}"
                                    @selected($isEdit && (int) $anggota->id_jabatan === (int) $j->id_jabatan)>
                                    {{ $j->nama_jabatan }}
                                </option>
                            @endforeach
                        </select>
                        @if (empty($jabatan_list ?? []))
                            <p class="mt-1 text-[11px] text-slate-400">Belum ada jabatan — <a href="{{ route('admin.osis.jabatan') }}" class="font-semibold text-blue-600 hover:text-blue-700">tambah jabatan dulu</a>.</p>
                        @endif
                    </div>
                    <div>
                        <label for="anggota-periode" class="{{ $labelClass }}">Periode Bakti</label>
                        <select id="anggota-periode" name="id_periode" class="{{ $inputClass }}">
                            <option value="0">— Pilih periode —</option>
                            @foreach ($periode_list ?? [] as $p)
                                <option value="{{ (int) $p->id_periode }}"
                                    @selected($isEdit && (int) $anggota->id_periode === (int) $p->id_periode)>
                                    {{ $p->nama_periode ?: trim(($p->tahun_mulai ?? '') . ' / ' . ($p->tahun_selesai ?? ''), ' /') }}
                                </option>
                            @endforeach
                        </select>
                        @if (empty($periode_list ?? []))
                            <p class="mt-1 text-[11px] text-slate-400">Belum ada masa bakti — <a href="{{ route('admin.osis.periode') }}" class="font-semibold text-blue-600 hover:text-blue-700">tambah masa bakti dulu</a>.</p>
                        @endif
                    </div>
                    <div>
                        <label for="anggota-tgl-bergabung" class="{{ $labelClass }}">Tanggal Bergabung</label>
                        <input type="date" id="anggota-tgl-bergabung" name="tanggal_bergabung" class="{{ $inputClass }}"
                            value="{{ $anggota->tanggal_bergabung ?? now()->toDateString() }}">
                    </div>
                    @if ($isEdit)
                        <div>
                            <label for="anggota-tgl-selesai" class="{{ $labelClass }}">Tanggal Selesai</label>
                            <input type="date" id="anggota-tgl-selesai" name="tanggal_selesai" class="{{ $inputClass }}"
                                value="{{ $anggota->tanggal_selesai }}">
                        </div>
                    @endif
                    <div>
                        <label for="anggota-status" class="{{ $labelClass }}">Status</label>
                        <select id="anggota-status" name="status" class="{{ $inputClass }}">
                            <option value="aktif" @selected($isEdit && $anggota->status === 'aktif')>Aktif</option>
                            <option value="nonaktif" @selected($isEdit && $anggota->status === 'nonaktif')>Nonaktif</option>
                            <option value="alumni" @selected($isEdit && $anggota->status === 'alumni')>Alumni</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <label for="anggota-catatan" class="{{ $labelClass }}">Catatan</label>
                        <textarea id="anggota-catatan" name="catatan" class="{{ $inputClass }}" rows="2" maxlength="500"
                            placeholder="Catatan tambahan (opsional)">{{ $anggota->catatan ?? '' }}</textarea>
                    </div>
                </div>

                <div class="mt-6 flex flex-wrap items-center justify-end gap-2 border-t border-slate-100 pt-4">
                    <a href="{{ route('admin.osis.index') }}" class="{{ $btnSecondary }}">
                        <i class="bi bi-arrow-left"></i> Kembali
                    </a>
                    <button type="submit" class="{{ $btnPrimary }}">
                        <i class="bi bi-save"></i> {{ $isEdit ? 'Update Anggota' : 'Simpan Anggota' }}
                    </button>
                </div>
            </form>
        </x-ui.card>
    </div>
</div>

@endsection

@section('scripts')
    @include('admin.presensi.osis.partials._skrip_form')
<script>
(function () {
    var searchInput = document.getElementById('search-siswa');
    var clearButton = document.getElementById('clear-search-siswa');
    var emptyNote = document.getElementById('siswa-empty');
    var selectedNote = document.getElementById('siswa-terpilih');
    var items = Array.prototype.slice.call(document.querySelectorAll('.siswa-pick-item'));

    if (!searchInput || !items.length) {
        return;
    }

    function filterSiswa() {
        var query = searchInput.value.trim().toLowerCase();
        var visible = 0;

        items.forEach(function (item) {
            var cocok = (item.getAttribute('data-nama') || '').indexOf(query) !== -1;
            item.style.display = cocok ? '' : 'none';
            if (cocok) visible++;
        });

        if (emptyNote) {
            emptyNote.hidden = visible !== 0;
        }
        if (clearButton) {
            clearButton.hidden = query === '';
        }
    }

    searchInput.addEventListener('input', filterSiswa);

    if (clearButton) {
        clearButton.addEventListener('click', function () {
            searchInput.value = '';
            filterSiswa();
            searchInput.focus();
        });
    }

    items.forEach(function (item) {
        item.addEventListener('click', function () {
            items.forEach(function (other) {
                other.classList.remove('selected');
            });
            item.classList.add('selected');

            var radio = item.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
            }

            if (selectedNote) {
                var nameEl = item.querySelector('.font-semibold');
                var label = nameEl ? nameEl.textContent.trim() : '';
                selectedNote.innerHTML = '<i class="bi bi-check-circle-fill text-emerald-500"></i> Terpilih: <span class="font-semibold text-slate-600"></span>';
                selectedNote.querySelector('span').textContent = label;
            }
        });
    });
})();
</script>
@endsection
