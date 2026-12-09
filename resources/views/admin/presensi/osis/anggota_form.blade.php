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

    // Normalisasi tanggal ke format Y-m-d untuk input type="date".
    $tglBergabung = $isEdit && ! empty($anggota->tanggal_bergabung)
        ? substr((string) $anggota->tanggal_bergabung, 0, 10)
        : now()->toDateString();
    $tglSelesai = $isEdit && ! empty($anggota->tanggal_selesai)
        ? substr((string) $anggota->tanggal_selesai, 0, 10)
        : '';
@endphp

<div class="px-4 pt-4 md:px-6 md:pt-6">
    <x-ui.page-header
        :title="$judul ?? ($isEdit ? 'Edit Anggota OSIS' : 'Tambah Anggota OSIS')"
        icon="{{ $isEdit ? 'bi-pencil-fill' : 'bi-person-plus-fill' }}"
        tone="blue"
        :subtitle="$isEdit ? ($anggota->nama ?? '') . ' · ' . (! empty($anggota->nama_jabatan) ? $anggota->nama_jabatan : 'Anggota OSIS') : 'Pilih siswa, lalu lengkapi jabatan dan periode bakti'"
        :crumbs="['Presensi Siswa', 'Kartu Anggota OSIS', $isEdit ? 'Edit Anggota' : 'Tambah Anggota']">
        <x-slot:actions>
            <a href="{{ route('admin.osis.index') }}"
                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
        </x-slot:actions>
    </x-ui.page-header>
</div>

<div class="mt-4 space-y-4 px-4 pb-6 md:px-6">

    @include('admin.presensi.osis.partials.navigasi', ['active' => 'anggota'])

    <div class="w-full">
        <x-ui.card :title="$isEdit ? 'Data Anggota' : 'Pilih Siswa dan Data Keanggotaan'" icon="{{ $isEdit ? 'bi-person-gear' : 'bi-person-plus-fill' }}" tone="blue"
            :subtitle="$isEdit ? 'Perubahan jabatan, periode, dan status anggota' : 'Siswa yang sudah menjadi anggota pada periode yang sama tidak dapat dipilih dua kali'">

            <form method="post" enctype="multipart/form-data"
                action="{{ $isEdit ? route('admin.osis.anggota.update', $anggota->id_anggota) : route('admin.osis.anggota.store') }}"
                data-osis-ajax data-redirect="{{ route('admin.osis.index') }}">
                @csrf
                @if ($isEdit) @method('PUT') @endif

                <!-- Seksi: Data Siswa -->
                <div>
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[9px] bg-blue-50 text-[13px] text-blue-600"><i class="bi bi-person"></i></span>
                        <div class="min-w-0">
                            <h3 class="text-[13px] font-extrabold text-slate-900">Data Siswa</h3>
                            <p class="text-[11px] text-slate-400">{{ $isEdit ? 'Siswa tidak dapat diganti setelah terdaftar' : 'Pilih satu siswa dari daftar di bawah' }}</p>
                        </div>
                    </div>

                    <div class="mt-3">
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
                            <div class="max-h-72 space-y-1 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 [contain:layout_paint]" id="siswa-list" role="radiogroup" aria-label="Daftar siswa">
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
                            <img src="{{ \App\Models\OsisModel::resolveFotoProfilUrl($anggota) }}"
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
                    </div>
                </div>

                <!-- Seksi: Kustomisasi Kartu -->
                <div class="mt-6 border-t border-slate-100 pt-5">
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[9px] bg-violet-50 text-[13px] text-violet-600"><i class="bi bi-person-badge"></i></span>
                        <div class="min-w-0">
                            <h3 class="text-[13px] font-extrabold text-slate-900">Kustomisasi Kartu</h3>
                            <p class="text-[11px] text-slate-400">Nama tampilan dan foto khusus untuk kartu anggota OSIS</p>
                        </div>
                    </div>

                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="anggota-nama-tampilan" class="{{ $labelClass }}">Nama Tampilan di Kartu</label>
                        <input type="text" id="anggota-nama-tampilan" name="nama_tampilan" class="{{ $inputClass }}"
                            value="{{ $anggota->nama_tampilan ?? '' }}" maxlength="100" autocomplete="off"
                            placeholder="{{ $isEdit ? ($anggota->nama ?? 'Nama asli siswa') : 'mis. Claudia Alves' }}">
                        <p class="mt-1 text-[11px] leading-relaxed text-slate-400">Nama ini yang dicetak pada kartu. Kosongkan untuk memakai nama asli siswa.</p>
                    </div>
                    <div x-data="osisFotoCrop(@js($isEdit ? \App\Models\OsisModel::resolveFotoProfilUrl($anggota) : \App\Http\Controllers\Admin\KartuSiswaController::resolveFotoUrl(null, null)))">
                        <span class="{{ $labelClass }}">Foto Profil Khusus OSIS</span>
                        <div class="flex items-center gap-3">
                            <img id="foto-profil-preview"
                                src="{{ $isEdit ? \App\Models\OsisModel::resolveFotoProfilUrl($anggota) : \App\Http\Controllers\Admin\KartuSiswaController::resolveFotoUrl(null, null) }}"
                                alt="" class="h-14 w-14 shrink-0 rounded-xl border border-slate-200 object-cover">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="button" @click="openFotoModal()"
                                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50">
                                        <i class="bi bi-camera"></i> Pilih &amp; Atur Foto
                                    </button>
                                    <button type="button" id="foto-profil-clear" @click="clearFoto()" hidden
                                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-[11px] font-bold text-rose-600 transition-colors hover:bg-rose-50">
                                        <i class="bi bi-x-lg"></i> Hapus Pilihan
                                    </button>
                                </div>
                                <p id="foto-profil-name" hidden class="mt-1.5 break-all font-mono text-[11px] font-bold text-blue-700"></p>
                                <p class="mt-1 text-[11px] leading-relaxed text-slate-400">Bisa diatur crop-nya. Hanya untuk kartu OSIS — foto profil siswa tidak diubah.</p>
                            </div>
                        </div>
                        <input type="file" x-ref="foto" name="foto_profil" accept="image/jpeg,image/png" class="hidden">
                        @if ($isEdit && ! empty($anggota->foto_profil ?? null))
                            <input type="hidden" name="hapus_foto_profil" x-ref="hapusFlag" value="0">
                            <div class="mt-2">
                                <button type="button" @click="toggleHapusFoto()"
                                    :class="hapusFoto ? 'border-rose-300 bg-rose-50 text-rose-700 hover:bg-rose-100' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                                    class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-[11px] font-bold shadow-xs transition-colors">
                                    <i class="bi" :class="hapusFoto ? 'bi-arrow-counterclockwise' : 'bi-trash3'"></i>
                                    <span x-text="hapusFoto ? 'Batal Hapus Foto' : 'Hapus Foto Profil'"></span>
                                </button>
                                <p x-show="hapusFoto" x-cloak class="mt-1 text-[11px] font-medium text-rose-600">
                                    Foto khusus akan dihapus saat disimpan — kartu kembali memakai foto siswa.
                                </p>
                            </div>
                        @endif

                        <!-- Modal Atur Foto OSIS -->
                        <x-ui.modal id="modalFotoOsis" title="Atur Foto Profil OSIS" icon="bi-camera" size="max-w-md">
                            <div class="min-h-0 flex-1 overflow-y-auto p-5">
                                <div x-show="!cropVisible">
                                    <div role="button" tabindex="0" @click="pickFoto()" @keydown.enter.prevent="pickFoto()" @keydown.space.prevent="pickFoto()"
                                        @dragover.prevent="dzOver = true" @dragenter.prevent="dzOver = true"
                                        @dragleave.prevent="dzOver = false" @drop.prevent="onFotoDrop($event)"
                                        class="cursor-pointer rounded-xl border-2 border-dashed p-5 text-center transition-colors"
                                        :class="dzOver ? 'border-blue-500 bg-blue-50' : 'border-slate-300 hover:border-blue-500 hover:bg-blue-50'">
                                        <img :src="fotoSrc" alt="Preview foto"
                                            class="mx-auto mb-3 block h-[180px] w-[180px] rounded-2xl border object-cover shadow-sm">
                                        <p class="mb-0.5 text-xs font-bold text-slate-600">Seret &amp; letakkan foto di sini, atau <span class="text-blue-600 underline">klik untuk memilih</span></p>
                                    </div>
                                </div>

                                <div x-show="cropVisible" x-cloak class="mt-1">
                                    <div class="mb-2 flex items-center justify-center gap-2">
                                        <span class="text-[11px] text-slate-500">Ukuran</span>
                                        <div class="inline-flex gap-0.5 rounded-full bg-slate-100 p-1" role="group" aria-label="Ukuran foto">
                                            <button type="button" @click="setRatio('4x6')" :aria-pressed="ratio === '4x6' ? 'true' : 'false'"
                                                :class="ratio === '4x6' ? 'bg-white text-blue-600 shadow-sm' : 'text-slate-500'"
                                                class="rounded-full px-3 py-1 text-xs font-bold transition-all">4 × 6</button>
                                            <button type="button" @click="setRatio('3x4')" :aria-pressed="ratio === '3x4' ? 'true' : 'false'"
                                                :class="ratio === '3x4' ? 'bg-white text-blue-600 shadow-sm' : 'text-slate-500'"
                                                class="rounded-full px-3 py-1 text-xs font-bold transition-all">3 × 4</button>
                                        </div>
                                    </div>

                                    <div x-ref="viewport" @pointerdown="startDrag($event)" @pointermove="drag($event)"
                                        @pointerup="endDrag()" @pointercancel="endDrag()" @wheel.prevent="wheelZoom($event)"
                                        class="relative mx-auto max-w-[210px] cursor-grab touch-none overflow-hidden rounded-2xl bg-slate-900"
                                        :style="'width:100%; aspect-ratio: ' + (ratio === '4x6' ? '2 / 3' : '3 / 4') + ';'">
                                        <img x-ref="cropImg" alt="Pratinjau crop" draggable="false" @load="onCropLoad()" :src="cropSrc"
                                            class="pointer-events-none absolute left-1/2 top-1/2 max-w-none select-none"
                                            :style="cropImgStyle">
                                        <div class="pointer-events-none absolute inset-1 rounded border-2 border-dashed border-white/80"></div>
                                    </div>

                                    <div class="mx-auto mt-2 flex max-w-[250px] items-center gap-2">
                                        <button type="button" @click="resetCrop()" title="Atur ulang crop" aria-label="Atur ulang crop"
                                            class="inline-flex h-8 w-8 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-500 hover:bg-slate-50 hover:text-slate-800">
                                            <i class="bi bi-arrow-counterclockwise"></i>
                                        </button>
                                        <i class="bi bi-zoom-out text-xs text-slate-400"></i>
                                        <input type="range" min="1" max="3" step="0.01" x-model.number="zoom" @input="renderCrop()"
                                            class="w-full" aria-label="Zoom foto">
                                        <i class="bi bi-zoom-in text-xs text-slate-400"></i>
                                    </div>
                                    <p class="mt-1 text-center text-[11px] text-slate-400">Geser foto atau atur zoom.</p>
                                    <div class="mt-2 flex items-center justify-between gap-2">
                                        <button type="button" @click="pickFoto()"
                                            class="rounded-xl bg-slate-100 px-3 py-1 text-xs font-bold text-slate-700 hover:bg-slate-200">Ganti Foto</button>
                                        <button type="button" @click="applyCrop()"
                                            class="inline-flex items-center gap-1 rounded-xl bg-blue-600 px-3 py-1 text-xs font-bold text-white hover:bg-blue-700">
                                            <i class="bi bi-check2"></i> Gunakan Foto
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3">
                                <button type="button" @click="$store.modals.close('#modalFotoOsis'); resetFotoTemp()"
                                    class="rounded-xl bg-slate-200 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-300">Batal</button>
                            </div>
                        </x-ui.modal>
                    </div>
                </div>
                </div>

                <!-- Seksi: Data Keanggotaan -->
                <div class="mt-6 border-t border-slate-100 pt-5">
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[9px] bg-emerald-50 text-[13px] text-emerald-600"><i class="bi bi-diagram-3"></i></span>
                        <div class="min-w-0">
                            <h3 class="text-[13px] font-extrabold text-slate-900">Data Keanggotaan</h3>
                            <p class="text-[11px] text-slate-400">Jabatan, periode bakti, tanggal, dan status anggota</p>
                        </div>
                    </div>

                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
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
                            value="{{ $tglBergabung }}">
                    </div>
                    @if ($isEdit)
                        <div>
                            <label for="anggota-tgl-selesai" class="{{ $labelClass }}">Tanggal Selesai</label>
                            <input type="date" id="anggota-tgl-selesai" name="tanggal_selesai" class="{{ $inputClass }}"
                                value="{{ $tglSelesai }}">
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
    // Halaman dipulihkan dari bfcache (tombol Back) bisa berisi form lama
    // sebelum fitur foto/crop ditambahkan — muat ulang agar selalu terbaru.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.location.reload();
        }
    });
</script>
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
<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('osisFotoCrop', (initialSrc = '') => ({
        fotoSrc: initialSrc,
        fotoFile: null,
        cropVisible: false,
        cropSrc: '',
        cropUrl: '',
        dzOver: false,
        ratio: '3x4',
        zoom: 1,
        panX: 0,
        panY: 0,
        natW: 0,
        natH: 0,
        hapusFoto: false,
        viewW: 210,
        viewH: 280,
        baseScale: 1,
        dragging: false,
        dragX: 0,
        dragY: 0,

        init() {
            // Cadangan: dengarkan change langsung pada input file agar
            // pemilihan foto tetap memicu crop walau binding @change gagal.
            if (this.$refs.foto) {
                this.$refs.foto.addEventListener('change', (event) => {
                    this.onFotoPicked(event.target.files && event.target.files[0]);
                });
            }
        },

        openFotoModal() {
            this.resetFotoTemp();
            this.$store.modals.open('#modalFotoOsis');
        },

        pickFoto() {
            this.$refs.foto.click();
        },

        resetFotoTemp() {
            this.cropVisible = false;
            this.dzOver = false;
            this.revokeCropUrl();
        },

        revokeCropUrl() {
            if (this.cropUrl) {
                URL.revokeObjectURL(this.cropUrl);
                this.cropUrl = '';
            }
        },

        onFotoDrop(event) {
            this.dzOver = false;
            const files = event.dataTransfer && event.dataTransfer.files;

            if (files && files.length) {
                this.onFotoPicked(files[0]);
            }
        },

        toggleHapusFoto() {
            this.hapusFoto = ! this.hapusFoto;

            const flag = this.$refs.hapusFlag;
            if (flag) {
                flag.value = this.hapusFoto ? '1' : '0';
            }

            const preview = document.getElementById('foto-profil-preview');
            if (preview) {
                preview.classList.toggle('opacity-40', this.hapusFoto);
                preview.classList.toggle('grayscale', this.hapusFoto);
            }
        },

        resetHapusFoto() {
            if (! this.hapusFoto) {
                return;
            }

            this.hapusFoto = false;

            const flag = this.$refs.hapusFlag;
            if (flag) {
                flag.value = '0';
            }

            const preview = document.getElementById('foto-profil-preview');
            if (preview) {
                preview.classList.remove('opacity-40', 'grayscale');
            }
        },

        onFotoPicked(file) {
            if (! file) {
                return;
            }

            this.resetHapusFoto();

            if (! /jpe?g|png/i.test(file.type + ' ' + file.name)) {
                Swal.fire('Format Salah', 'Foto harus JPG/PNG.', 'warning');
                return;
            }

            if (file.size > 15 * 1024 * 1024) {
                Swal.fire('Terlalu Besar', 'Ukuran file asli maksimal 15MB.', 'warning');
                return;
            }

            this.revokeCropUrl();
            this.cropUrl = URL.createObjectURL(file);
            this.cropSrc = this.cropUrl;
            this.cropVisible = true;
            this.ratio = '3x4';
            this.zoom = 1;
            this.panX = 0;
            this.panY = 0;
        },

        onCropLoad() {
            const image = this.$refs.cropImg;
            const viewport = this.$refs.viewport;

            if (! image || ! viewport) {
                return;
            }

            this.natW = image.naturalWidth || 1;
            this.natH = image.naturalHeight || 1;
            this.measureViewport();
        },

        measureViewport() {
            const viewport = this.$refs.viewport;

            if (! viewport) {
                return;
            }

            this.viewW = viewport.clientWidth || 210;
            this.viewH = viewport.clientHeight || this.viewW * (this.ratio === '4x6' ? 1.5 : 1.333);
            this.baseScale = Math.max(this.viewW / this.natW, this.viewH / this.natH);
        },

        get cropImgStyle() {
            if (! this.natW) {
                return 'display:none';
            }

            const scale = this.baseScale * this.zoom;

            return 'width:' + (this.natW * scale) + 'px;height:' + (this.natH * scale)
                + 'px;transform:translate(-50%,-50%) translate(' + this.panX + 'px,' + this.panY + 'px);';
        },

        renderCrop() {
            this.clampPan();
        },

        clampPan() {
            const scale = this.baseScale * this.zoom;
            const maxX = Math.max(0, (this.natW * scale - this.viewW) / 2);
            const maxY = Math.max(0, (this.natH * scale - this.viewH) / 2);

            this.panX = Math.min(maxX, Math.max(-maxX, this.panX));
            this.panY = Math.min(maxY, Math.max(-maxY, this.panY));
        },

        setRatio(key) {
            this.ratio = key;
            this.$nextTick(() => {
                this.zoom = 1;
                this.panX = 0;
                this.panY = 0;
                this.measureViewport();
                this.clampPan();
            });
        },

        resetCrop() {
            this.zoom = 1;
            this.panX = 0;
            this.panY = 0;
        },

        startDrag(event) {
            if (! this.natW) {
                return;
            }

            this.dragging = true;
            this.dragX = event.clientX;
            this.dragY = event.clientY;
            event.currentTarget.setPointerCapture?.(event.pointerId);
        },

        drag(event) {
            if (! this.dragging) {
                return;
            }

            this.panX += event.clientX - this.dragX;
            this.panY += event.clientY - this.dragY;
            this.dragX = event.clientX;
            this.dragY = event.clientY;
            this.clampPan();
        },

        endDrag() {
            this.dragging = false;
        },

        wheelZoom(event) {
            if (! this.natW) {
                return;
            }

            this.zoom = Math.min(3, Math.max(1, this.zoom - event.deltaY * 0.0015));
            this.clampPan();
        },

        applyCrop() {
            if (! this.natW) {
                return;
            }

            const scale = this.baseScale * this.zoom;
            const cropWidth = this.viewW / scale;
            const cropHeight = this.viewH / scale;
            const sourceX = (this.natW - cropWidth) / 2 - this.panX / scale;
            const sourceY = (this.natH - cropHeight) / 2 - this.panY / scale;
            const maxDim = 800;
            const ratio = this.ratio === '4x6' ? { width: 2, height: 3 } : { width: 3, height: 4 };
            const outputHeight = Math.floor(maxDim / ratio.height) * ratio.height;
            const outputWidth = outputHeight * ratio.width / ratio.height;

            const canvas = document.createElement('canvas');
            canvas.width = outputWidth;
            canvas.height = outputHeight;

            const context = canvas.getContext('2d');
            context.imageSmoothingQuality = 'high';
            // Latar transparan dipertahankan (output PNG) agar foto
            // hasil crop menyatu dengan latar kartu.
            context.drawImage(this.$refs.cropImg, sourceX, sourceY, cropWidth, cropHeight, 0, 0, outputWidth, outputHeight);

            canvas.toBlob((blob) => {
                if (! blob) {
                    Swal.fire('Gagal', 'Crop tidak bisa diproses. Coba foto lain.', 'error');
                    return;
                }

                this.fotoFile = new File([blob], 'foto-profil-osis.png', { type: 'image/png' });

                const transfer = new DataTransfer();
                transfer.items.add(this.fotoFile);
                if (this.$refs.foto) {
                    this.$refs.foto.files = transfer.files;
                }

                const preview = document.getElementById('foto-profil-preview');
                if (preview) {
                    preview.src = URL.createObjectURL(blob);
                }

                const nameEl = document.getElementById('foto-profil-name');
                if (nameEl) {
                    nameEl.textContent = 'foto-profil-osis.png · ' + Math.max(1, Math.round(blob.size / 1024)) + ' KB';
                    nameEl.hidden = false;
                }

                const clearBtn = document.getElementById('foto-profil-clear');
                if (clearBtn) {
                    clearBtn.hidden = false;
                }

                this.cropVisible = false;
                this.revokeCropUrl();
                this.$store.modals.close('#modalFotoOsis');
                this.resetFotoTemp();
            }, 'image/png');
        },

        clearFoto() {
            this.fotoFile = null;

            if (this.$refs.foto) {
                const transfer = new DataTransfer();
                this.$refs.foto.files = transfer.files;
            }

            const preview = document.getElementById('foto-profil-preview');
            if (preview) {
                preview.src = this.fotoSrc;
            }

            const nameEl = document.getElementById('foto-profil-name');
            if (nameEl) {
                nameEl.hidden = true;
                nameEl.textContent = '';
            }

            const clearBtn = document.getElementById('foto-profil-clear');
            if (clearBtn) {
                clearBtn.hidden = true;
            }
        },
    }));
});
</script>
@endsection
