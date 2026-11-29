@extends('layouts.main')

@section('content')

<div class="fade-in-up p-4 md:p-6 space-y-6" x-data="editJabatan()">
    <!-- Header (pola kartu/dapodik/izin) -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white rounded-3xl p-6 border border-slate-200/80 shadow-xs">
        <div>
            <div class="inline-flex items-center gap-2 px-3 py-1 bg-blue-50 text-blue-700 rounded-full text-xs font-bold mb-2">
                <i class="bi bi-person-badge"></i> Penugasan Guru
            </div>
            <h1 class="text-2xl font-extrabold text-slate-900 tracking-tight">{{ $subjudul ?? 'Edit Jabatan Guru' }} — {{ $guru->nama_guru ?? '' }}</h1>
            <p class="text-xs text-slate-500 mt-1">Atur jabatan, wali kelas, dan mata pelajaran yang diampu · TP {{ $tp_active->tahun ?? '-' }} · {{ $smt_active->nama_smt ?? $smt_active->smt ?? '-' }}</p>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            <a href="{{ url('dataguru') }}" class="inline-flex items-center gap-2 px-4 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold transition-colors no-underline">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
            <button type="submit" form="editjabatan" :disabled="saving"
                class="inline-flex items-center gap-2 px-4 py-2.5 bg-blue-600 hover:bg-blue-700 disabled:opacity-60 text-white rounded-xl text-xs font-bold transition-colors shadow-sm shadow-blue-500/20">
                <i class="bi" :class="saving ? 'bi-arrow-repeat animate-spin' : 'bi-save'"></i>
                <span x-text="saving ? 'Menyimpan...' : 'Simpan'"></span>
            </button>
        </div>
    </div>

        <div class="flex flex-wrap gap-4">
            <div class="w-full">
                <div class="flex items-start gap-2.5 rounded-2xl border border-blue-200 bg-blue-50 px-4 py-3.5 text-xs leading-relaxed text-blue-900">
                    <i class="bi bi-info-circle-fill mt-0.5 shrink-0"></i>
                    <span>Tentukan jabatan dan mata pelajaran yang diampu oleh <b>{{ $guru->nama_guru ?? '-' }}</b>
                        pada tahun pelajaran <b>{{ $tp_active->tahun ?? '-' }}</b>
                        semester <b>{{ $smt_active->nama_smt ?? $smt_active->smt ?? '-' }}</b>.
                        Mapel yang sudah terpasang di jadwal tidak bisa dilepas dari guru ini; tugaskan guru pengganti
                        lewat halaman Edit Jabatan guru tersebut atau hapus slot jadwalnya lebih dulu.</span>
                </div>
            </div>

            <div class="w-full">
                <form id="editjabatan" @submit.prevent="simpan()">
                    @csrf
                    <input type="hidden" name="id_guru" value="{{ (int) $guru->id_guru }}">
                    <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs"><div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/60 px-5 py-4">
                            <h6 class="mb-0 text-sm font-bold text-slate-800">Edit Jabatan &amp; Mapel</h6>
                            <div class="ml-auto flex gap-2">
                                <a href="{{ url('dataguru') }}" class="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-1.5 text-[11px] font-bold text-slate-600 ring-1 ring-slate-200 transition-colors hover:bg-slate-50">
                                    <i class="bi bi-arrow-left mr-1"></i>
                                    <span class="hidden sm:inline">Kembali</span>
                                </a>
                                <button type="submit" :disabled="saving" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3 py-1.5 text-[11px] font-bold text-white shadow-sm shadow-blue-500/20 transition-colors hover:bg-blue-700 disabled:opacity-60">
                                    <i class="bi" :class="saving ? 'bi-arrow-repeat animate-spin' : 'bi-save'"></i> <span x-text="saving ? 'Menyimpan...' : 'Simpan'"></span>
                                </button>
                            </div>
                        </div>
                        <div class="p-5">
                            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                                <div class="lg:col-span-4 space-y-6">
                                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                                        <h6 class="mb-5 text-sm font-bold text-slate-800"><i class="bi bi-briefcase mr-2"></i>Jabatan Utama
                                        </h6>
                                        <div class="mb-6">
                                            <label class="mb-1.5 block text-xs font-bold text-slate-600">Jabatan</label>
                                            <select name="level" id="level" x-model="level" class="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-700 shadow-xs outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20" required>
@foreach($levels as $__k => $__v)
    <option value="{{ $__k }}"{{ (is_array($guru->id_level) ? in_array($__k, ($guru->id_level)) : $__k == ($guru->id_level)) ? ' selected' : '' }}>{{ $__v }}</option>
@endforeach
</select>
                                        </div>
                                        <div id="div-wali" x-show="level == '4'" x-cloak>
                                            <label class="mb-1.5 block text-xs font-bold text-slate-600">Wali
                                                Kelas</label>
                                            <select name="kelas_wali" id="kelas_wali" x-model="kelasWali" class="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-700 shadow-xs outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20">
@foreach($kelass as $__k => $__v)
    <option value="{{ $__k }}"{{ (is_array($guru->id_kelas) ? in_array($__k, ($guru->id_kelas)) : $__k == ($guru->id_kelas)) ? ' selected' : '' }}>{{ $__v }}</option>
@endforeach
</select>
                                        </div>
                                    </div>

                                    <div class="rounded-2xl border border-slate-200 bg-white p-4">
                                        <h6 class="mb-5 text-sm font-bold text-slate-800"><i class="bi bi-book mr-2"></i>Mata Pelajaran &
                                            Ekstra</h6>

                                        {{-- Picker Mata Pelajaran --}}
                                        <div class="mb-6" x-data="{ open: false }">
                                            <label class="mb-1.5 block text-xs font-bold text-slate-600">Mata Pelajaran
                                                yang Diampu</label>
                                            <div class="relative">
                                                <div class="flex min-h-[42px] w-full flex-wrap items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 shadow-xs focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-500/20">
                                                    <template x-for="id in selectedMapels" :key="'chip-m' + id">
                                                        <span class="inline-flex items-center gap-1 rounded-lg bg-blue-50 px-2 py-0.5 text-[11px] font-bold text-blue-700">
                                                            <span x-text="optionName(mapelOptions, id)"></span>
                                                            <button type="button" @click="toggleMapel(id)" class="text-blue-400 hover:text-blue-700" aria-label="Hapus">
                                                                <i class="bi bi-x text-xs"></i>
                                                            </button>
                                                        </span>
                                                    </template>
                                                    <input type="text" x-model="mapelQuery" @focus="open = true" @click.outside="open = false"
                                                        placeholder="Ketik untuk cari mapel..."
                                                        class="min-w-[120px] flex-1 bg-transparent px-1 py-1 text-sm text-slate-700 outline-none">
                                                </div>
                                                <div x-show="open" x-cloak
                                                    class="absolute z-30 mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-lg">
                                                    <template x-for="opt in filteredMapels" :key="'opt-m' + opt.id">
                                                        <label class="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                                                            <input type="checkbox" class="h-4 w-4 accent-blue-600"
                                                                :checked="isMapelSelected(opt.id)" @change="toggleMapel(opt.id)">
                                                            <span x-text="opt.name"></span>
                                                        </label>
                                                    </template>
                                                    <p x-show="filteredMapels.length === 0" class="px-3 py-3 text-center text-xs text-slate-400">Tidak ada mapel yang cocok.</p>
                                                </div>
                                            </div>
                                            <template x-for="id in selectedMapels" :key="'hid-m' + id">
                                                <input type="hidden" name="mapel[]" :value="id">
                                            </template>
                                        </div>

                                        {{-- Picker Ekstrakurikuler --}}
                                        <div x-data="{ open: false }">
                                            <label class="mb-1.5 block text-xs font-bold text-slate-600">Ekstrakurikuler
                                                yang Diampu</label>
                                            <div class="relative">
                                                <div class="flex min-h-[42px] w-full flex-wrap items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 shadow-xs focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-500/20">
                                                    <template x-for="id in selectedEkstras" :key="'chip-e' + id">
                                                        <span class="inline-flex items-center gap-1 rounded-lg bg-violet-50 px-2 py-0.5 text-[11px] font-bold text-violet-700">
                                                            <span x-text="optionName(ekstraOptions, id)"></span>
                                                            <button type="button" @click="toggleEkstra(id)" class="text-violet-400 hover:text-violet-700" aria-label="Hapus">
                                                                <i class="bi bi-x text-xs"></i>
                                                            </button>
                                                        </span>
                                                    </template>
                                                    <input type="text" x-model="ekstraQuery" @focus="open = true" @click.outside="open = false"
                                                        placeholder="Ketik untuk cari ekstra..."
                                                        class="min-w-[120px] flex-1 bg-transparent px-1 py-1 text-sm text-slate-700 outline-none">
                                                </div>
                                                <div x-show="open" x-cloak
                                                    class="absolute z-30 mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-lg">
                                                    <template x-for="opt in filteredEkstras" :key="'opt-e' + opt.id">
                                                        <label class="flex cursor-pointer items-center gap-2.5 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                                                            <input type="checkbox" class="h-4 w-4 accent-violet-600"
                                                                :checked="isEkstraSelected(opt.id)" @change="toggleEkstra(opt.id)">
                                                            <span x-text="opt.name"></span>
                                                        </label>
                                                    </template>
                                                    <p x-show="filteredEkstras.length === 0" class="px-3 py-3 text-center text-xs text-slate-400">Tidak ada ekstra yang cocok.</p>
                                                </div>
                                            </div>
                                            <template x-for="id in selectedEkstras" :key="'hid-e' + id">
                                                <input type="hidden" name="ekstra[]" :value="id">
                                            </template>
                                        </div>
                                    </div>
                                </div>

                                <div class="lg:col-span-8">
                                    <div class="h-full rounded-2xl border border-slate-200 bg-white p-4">
                                        <h6 class="mb-5 text-sm font-bold text-slate-800"><i class="bi bi-ui-checks-grid mr-2"></i>Mapping
                                            Kelas</h6>
                                        <div id="mapping-container">
                                            <div class="mb-6 space-y-3">
                                                <template x-for="row in mapelRows" :key="'row-m' + row.id">
                                                    <div class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
                                                        <label class="mb-2 block text-xs font-bold text-slate-600">Mapel: <span x-text="row.name"></span></label>
                                                        <input type="hidden" :name="'nama_mapel' + row.id" :value="row.name">
                                                        <div class="grid max-h-56 grid-cols-2 gap-1.5 overflow-y-auto pr-1 sm:grid-cols-3">
                                                            <template x-for="k in kelasList" :key="'km-' + row.id + '-' + k.id">
                                                                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 transition hover:border-blue-300">
                                                                    <input type="checkbox" class="h-3.5 w-3.5 accent-blue-600"
                                                                        :name="'kelasmapel' + row.id + '[]'" :value="k.id"
                                                                        :checked="row.kelas.includes(String(k.id))"
                                                                        @change="toggleKelas(row, k.id)">
                                                                    <span x-text="k.name"></span>
                                                                </label>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>
                                            <div class="space-y-3">
                                                <template x-for="row in ekstraRows" :key="'row-e' + row.id">
                                                    <div class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
                                                        <label class="mb-2 block text-xs font-bold text-slate-600">Ekstra: <span x-text="row.name"></span></label>
                                                        <input type="hidden" :name="'nama_ekstra' + row.id" :value="row.name">
                                                        <div class="grid max-h-56 grid-cols-2 gap-1.5 overflow-y-auto pr-1 sm:grid-cols-3">
                                                            <template x-for="k in kelasList" :key="'ke-' + row.id + '-' + k.id">
                                                                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 transition hover:border-violet-300">
                                                                    <input type="checkbox" class="h-3.5 w-3.5 accent-violet-600"
                                                                        :name="'kelasekstra' + row.id + '[]'" :value="k.id"
                                                                        :checked="row.kelas.includes(String(k.id))"
                                                                        @change="toggleKelas(row, k.id)">
                                                                    <span x-text="k.name"></span>
                                                                </label>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>
                                            <div id="empty-mapping" x-show="mapelRows.length === 0 && ekstraRows.length === 0" x-cloak class="text-center text-slate-400 py-12">
                                                <i class="bi bi-layers text-5xl block mb-2"></i>
                                                <span class="text-sm">Pilih mata pelajaran atau ekstra di samping untuk mengatur
                                                    kelas.</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('scripts')
<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('editJabatan', () => {
            const kelassRaw = {!! json_script($kelass) !!};
            const mapelsRaw = {!! json_script($mapels) !!};
            const ekskulRaw = {!! json_script($ekskul) !!};
            const initialMapels = Array.isArray({!! json_script($guru->mapel_kelas) !!}) ? {!! json_script($guru->mapel_kelas) !!} : [];
            const initialEkstras = Array.isArray({!! json_script($guru->ekstra_kelas) !!}) ? {!! json_script($guru->ekstra_kelas) !!} : [];

            // Key objek angka selalu dienumerasi naik oleh JavaScript, sehingga urutan
            // nama kelas dari server harus dipulihkan secara eksplisit.
            const kelasCollator = new Intl.Collator('id', { numeric: true, sensitivity: 'base' });

            const toOptions = (map) => Object.entries(map || {}).map(([id, name]) => ({ id: String(id), name: String(name ?? '') }));

            return {
                saving: false,
                level: @json(is_array($guru->id_level) ? ($guru->id_level[0] ?? '') : ($guru->id_level ?? '')),
                kelasWali: @json(is_array($guru->id_kelas) ? ($guru->id_kelas[0] ?? '') : ($guru->id_kelas ?? '')),
                kelasList: toOptions(kelassRaw).sort((a, b) => kelasCollator.compare(a.name, b.name) || (Number(a.id) - Number(b.id))),
                mapelOptions: toOptions(mapelsRaw),
                ekstraOptions: toOptions(ekskulRaw),
                selectedMapels: [],
                selectedEkstras: [],
                mapelRows: [],
                ekstraRows: [],
                mapelQuery: '',
                ekstraQuery: '',

                init() {
                    this.selectedMapels = initialMapels.filter(m => m && m.id_mapel != null).map(m => String(m.id_mapel));
                    this.selectedEkstras = initialEkstras.filter(e => e && e.id_ekstra != null).map(e => String(e.id_ekstra));
                    this.rebuildRows();

                    // Samakan perilaku lama: wali kelas dikosongkan saat jabatan bukan Wali Kelas.
                    this.$watch('level', (value) => {
                        if (value != '4') {
                            this.kelasWali = '';
                        }
                    });
                },

                get filteredMapels() {
                    const q = this.mapelQuery.trim().toLowerCase();
                    return this.mapelOptions.filter(o => q === '' || o.name.toLowerCase().includes(q));
                },

                get filteredEkstras() {
                    const q = this.ekstraQuery.trim().toLowerCase();
                    return this.ekstraOptions.filter(o => q === '' || o.name.toLowerCase().includes(q));
                },

                optionName(options, id) {
                    const found = options.find(o => o.id === String(id));
                    return found ? found.name : String(id);
                },

                rebuildRows() {
                    this.mapelRows = initialMapels
                        .filter(m => m && m.id_mapel != null && this.selectedMapels.includes(String(m.id_mapel)))
                        .map(m => ({
                            id: String(m.id_mapel),
                            name: m.nama_mapel || this.optionName(this.mapelOptions, m.id_mapel),
                            kelas: Array.isArray(m.kelas_mapel) ? m.kelas_mapel.map(k => String(k.kelas)) : [],
                        }));
                    this.ekstraRows = initialEkstras
                        .filter(e => e && e.id_ekstra != null && this.selectedEkstras.includes(String(e.id_ekstra)))
                        .map(e => ({
                            id: String(e.id_ekstra),
                            name: e.nama_ekstra || this.optionName(this.ekstraOptions, e.id_ekstra),
                            kelas: Array.isArray(e.kelas_ekstra) ? e.kelas_ekstra.map(k => String(k.kelas)) : [],
                        }));
                    // Mapel/ekstra yang dipilih tapi belum punya data awal tetap dapat row kosong.
                    this.selectedMapels.forEach(id => {
                        if (!this.mapelRows.some(r => r.id === id)) {
                            this.mapelRows.push({ id, name: this.optionName(this.mapelOptions, id), kelas: [] });
                        }
                    });
                    this.selectedEkstras.forEach(id => {
                        if (!this.ekstraRows.some(r => r.id === id)) {
                            this.ekstraRows.push({ id, name: this.optionName(this.ekstraOptions, id), kelas: [] });
                        }
                    });
                },

                toggleMapel(id) {
                    id = String(id);
                    const i = this.selectedMapels.indexOf(id);
                    if (i >= 0) {
                        this.selectedMapels.splice(i, 1);
                    } else {
                        this.selectedMapels.push(id);
                    }
                    this.rebuildRows();
                },

                toggleEkstra(id) {
                    id = String(id);
                    const i = this.selectedEkstras.indexOf(id);
                    if (i >= 0) {
                        this.selectedEkstras.splice(i, 1);
                    } else {
                        this.selectedEkstras.push(id);
                    }
                    this.rebuildRows();
                },

                isMapelSelected(id) {
                    return this.selectedMapels.includes(String(id));
                },

                isEkstraSelected(id) {
                    return this.selectedEkstras.includes(String(id));
                },

                toggleKelas(row, kelasId) {
                    kelasId = String(kelasId);
                    const i = row.kelas.indexOf(kelasId);
                    if (i >= 0) {
                        row.kelas.splice(i, 1);
                    } else {
                        row.kelas.push(kelasId);
                    }
                },

                async simpan() {
                    if (this.saving) {
                        return;
                    }
                    const result = await Swal.fire({
                        title: 'Simpan?',
                        text: 'Jabatan dan mapel guru akan diperbarui',
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: '#2563eb',
                        confirmButtonText: 'Ya, Simpan',
                        cancelButtonText: 'Batal'
                    });
                    if (!result.isConfirmed) {
                        return;
                    }

                    this.saving = true;
                    try {
                        const form = document.getElementById('editjabatan');
                        const response = await fetch('{{ url('dataguru/saveJabatan') }}', {
                            method: 'POST',
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                            body: new FormData(form),
                        });
                        const res = await response.json();
                        if (res && res.status) {
                            Swal.fire('Berhasil', res.message || 'Tersimpan.', 'success');
                        } else {
                            Swal.fire('Gagal', (res && res.message) || 'Gagal menyimpan.', 'error');
                        }
                    } catch (e) {
                        Swal.fire('Error', 'Terjadi kesalahan sistem.', 'error');
                    } finally {
                        this.saving = false;
                    }
                },
            };
        });
    });
</script>
@endsection
