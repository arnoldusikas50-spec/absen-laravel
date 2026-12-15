@extends('layouts.main')

@section('content')

<?php
$isHariSekolah = $is_hari_sekolah ?? true;
$piketTanggal = $piket_tanggal_label ?? date('d M Y');
$piketHariLabel = $piket_hari_label ?? ($hari_ini_indo ?? '');

$miniStats = [
    ['label' => 'Tamu', 'value' => $stats_hari_ini['tamu'] ?? 0, 'icon' => 'bi-people-fill', 'soft' => 'bg-emerald-50 text-emerald-600', 'num' => 'text-emerald-600'],
    ['label' => 'Kejadian', 'value' => $stats_hari_ini['kejadian'] ?? 0, 'icon' => 'bi-exclamation-triangle-fill', 'soft' => 'bg-amber-50 text-amber-500', 'num' => 'text-amber-500'],
    ['label' => 'Absen Siswa', 'value' => $stats_hari_ini['siswa_absen'] ?? 0, 'icon' => 'bi-person-x-fill', 'soft' => 'bg-rose-50 text-rose-500', 'num' => 'text-rose-500'],
];

$jadwalMap = [];
foreach (($hari_list ?? []) as $h) {
    $jadwalMap[$h] = array_values(array_map(static function ($row) {
        return [
            'id' => (int) $row->id,
            'id_guru' => (int) $row->id_guru,
            'nama_guru' => (string) ($row->nama_guru ?? ''),
            'keterangan' => (string) ($row->keterangan ?? ''),
            'urutan' => (int) ($row->urutan ?? 0),
        ];
    }, $jadwal[$h] ?? []));
}

$pageConfig = [
    'csrf' => csrf_token(),
    'urls' => [
        'save' => url('admin/piket/save_jadwal'),
        'generate' => url('admin/piket/generate-jadwal'),
        'delete' => url('admin/piket/delete_jadwal'),
        'reorder' => url('admin/piket/reorder-jadwal'),
    ],
    'hariList' => array_values($hari_list ?? []),
    'piketHariLabel' => $piketHariLabel,
    'isHariSekolah' => (bool) $isHariSekolah,
    'jadwal' => $jadwalMap,
];
?>

<div x-data="piketJadwalPage()"
    data-config="{{ json_encode($pageConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">

    <!-- Content Header -->
    <div class="px-4 pt-4 md:px-6 md:pt-6">
        <x-ui.page-header
            :title="$judul ?? 'Jadwal Piket'"
            icon="bi-calendar-week"
            tone="blue"
            :subtitle="'Tahun Pelajaran ' . ($tp_active->tahun ?? '-') . ' · Semester ' . ($smt_active->smt ?? '-')"
            :crumbs="['Piket', 'Jadwal Mingguan']">
            <x-slot:actions>
                <a href="{{ url('admin/piket/monitoring') }}"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-sky-200 bg-sky-50 px-3.5 py-2 text-xs font-semibold text-sky-700 no-underline shadow-xs transition-colors hover:bg-sky-100">
                    <i class="bi bi-eye"></i> Monitoring Harian
                </a>
                <button type="button" @click="openGenerate()"
                    class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs font-semibold text-emerald-700 shadow-xs transition-colors hover:bg-emerald-100">
                    <i class="bi bi-magic"></i> Generate Otomatis
                </button>
                <button type="button" @click="openAdd()"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700">
                    <i class="bi bi-plus-lg"></i> Tambah Petugas
                </button>
            </x-slot:actions>
        </x-ui.page-header>
    </div>

    <div class="mt-4 space-y-4 px-4 pb-6 md:px-6">

        <!-- Petugas hari ini + statistik -->
        <div class="grid grid-cols-1 gap-4 xl:grid-cols-5">
            <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs xl:col-span-2">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-[10px] font-bold tracking-wider text-slate-400 uppercase">
                        Petugas Piket {{ $isHariSekolah ? 'Hari Ini' : 'Hari Sekolah Berikutnya' }}
                    </p>
                    @if (! $isHariSekolah)
                        <span class="inline-flex shrink-0 items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-700">
                            <i class="bi bi-calendar-x"></i> Libur
                        </span>
                    @endif
                </div>
                <p class="mt-1 text-xs font-bold text-slate-700">{{ $piketTanggal }}</p>

                @if (! $isHariSekolah)
                    <p class="mt-1 text-[10px] leading-relaxed text-amber-600">
                        Hari ini {{ $libur_keterangan ?? 'libur' }}. Jadwal di bawah untuk {{ $piketHariLabel }} berikutnya.
                    </p>
                @endif

                <div class="mt-2.5">
                    <template x-if="(jadwal[config.piketHariLabel] || []).length === 0">
                        <span class="text-sm text-slate-400 italic">
                            {{ $isHariSekolah ? 'Belum ada jadwal.' : 'Belum ada jadwal untuk hari sekolah berikutnya.' }}
                        </span>
                    </template>
                    <div x-show="(jadwal[config.piketHariLabel] || []).length > 0" class="flex flex-wrap gap-2">
                        <template x-for="(petugas, pIdx) in (jadwal[config.piketHariLabel] || [])" :key="petugas.id">
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-blue-100 bg-blue-50 px-3 py-1.5 text-xs font-bold text-blue-700">
                                <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-blue-600 text-[10px] font-extrabold text-white"
                                    x-text="pIdx + 1"></span>
                                <span x-text="petugas.nama_guru"></span>
                            </span>
                        </template>
                    </div>
                </div>
            </div>

            @foreach ($miniStats as $stat)
                <div class="flex items-center gap-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-lg {{ $stat['soft'] }}">
                        <i class="bi {{ $stat['icon'] }}"></i>
                    </div>
                    <div class="min-w-0">
                        <p class="text-[10px] font-bold tracking-wider text-slate-400 uppercase">{{ $stat['label'] }}</p>
                        <p class="text-xl leading-tight font-extrabold {{ $stat['num'] }}">{{ (int) $stat['value'] }}</p>
                    </div>
                </div>
            @endforeach
        </div>

        <!-- Jadwal mingguan -->
        <x-ui.card title="Jadwal Guru Piket Mingguan" icon="bi-calendar-week" tone="blue"
            subtitle="Seret kartu petugas untuk memindahkan hari atau mengubah urutan piket" bodyClass="p-0">
            <x-slot:actions>
                <div x-show="reordering" x-cloak
                    class="inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-[11px] font-semibold text-blue-700">
                    <span class="inline-block h-3 w-3 animate-spin rounded-full border-2 border-blue-600 border-t-transparent"></span>
                    Menyimpan urutan...
                </div>
                <span x-show="!reordering"
                    class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1 text-[11px] font-medium text-slate-500">
                    <i class="bi bi-grip-vertical text-slate-400"></i> Drag &amp; drop antar hari / urutan
                </span>
            </x-slot:actions>

            <x-ui.table class="min-w-[840px] table-fixed">
                <x-slot:head>
                    @foreach ($hari_list as $hari)
                        @php $isTodayCol = ($hari === $piketHariLabel); @endphp
                        <th class="px-3 py-3 text-left {{ $isTodayCol ? 'bg-blue-50/70 text-blue-700' : '' }}">
                            <div class="flex items-center justify-between gap-1.5">
                                <div class="flex min-w-0 items-center gap-1.5">
                                    <span class="truncate font-bold">{{ $hari }}</span>
                                    @if ($isTodayCol)
                                        <span class="rounded-full bg-blue-600 px-1.5 py-0.5 text-[9px] font-bold tracking-normal text-white normal-case">
                                            {{ $isHariSekolah ? 'Hari Ini' : 'Berikutnya' }}
                                        </span>
                                    @endif
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    <span class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-slate-200/80 px-1.5 text-[10px] font-bold text-slate-600"
                                        x-text="(jadwal['{{ $hari }}'] || []).length"></span>
                                    <button type="button" @click="openAdd('{{ $hari }}')"
                                        title="Tambah petugas hari {{ $hari }}"
                                        class="inline-flex h-5 w-5 items-center justify-center rounded-full text-slate-400 transition-colors hover:bg-blue-100 hover:text-blue-600">
                                        <i class="bi bi-plus-lg text-xs"></i>
                                    </button>
                                </div>
                            </div>
                        </th>
                    @endforeach
                </x-slot:head>

                <tr>
                    @foreach ($hari_list as $hari)
                        @php $isTodayCol = ($hari === $piketHariLabel); @endphp
                        <td @dragover.prevent="onColumnDragOver($event, '{{ $hari }}')"
                            @dragleave="onColumnDragLeave($event, '{{ $hari }}')"
                            @drop.prevent="onDrop($event, '{{ $hari }}')"
                            :class="{
                                'bg-blue-50/80 ring-2 ring-inset ring-blue-400': dragOverHari === '{{ $hari }}',
                                'bg-blue-50/25': dragOverHari !== '{{ $hari }}' && {{ $isTodayCol ? 'true' : 'false' }},
                                'bg-slate-50/60': dragOverHari !== '{{ $hari }}' && {{ $isTodayCol ? 'false' : 'true' }}
                            }"
                            class="border-t border-slate-100 p-2.5 align-top transition-colors">
                            <div class="flex min-h-[180px] flex-col gap-2">
                                <template x-for="(item, idx) in (jadwal['{{ $hari }}'] || [])" :key="item.id">
                                    <div draggable="true"
                                        @dragstart="onDragStart($event, item, '{{ $hari }}')"
                                        @dragover.prevent.stop="onCardDragOver($event, item, '{{ $hari }}')"
                                        @drop.prevent.stop="onDrop($event, '{{ $hari }}')"
                                        @dragend="onDragEnd()"
                                        :class="{
                                            'opacity-40 scale-[0.98] border-blue-400 border-dashed': dragState && dragState.id === item.id,
                                            'border-t-2 border-t-blue-600 ring-1 ring-blue-200': dragOverId === item.id && dropPosition === 'before',
                                            'border-b-2 border-b-blue-600 ring-1 ring-blue-200': dragOverId === item.id && dropPosition === 'after',
                                            'border-slate-200 hover:border-blue-300 hover:shadow-sm': !(dragState && dragState.id === item.id) && dragOverId !== item.id
                                        }"
                                        class="group relative cursor-grab rounded-xl border bg-white p-2.5 shadow-xs transition-all select-none active:cursor-grabbing">

                                        <div class="flex items-start gap-2">
                                            <div class="mt-0.5 flex shrink-0 items-center gap-1 text-slate-300 group-hover:text-slate-500">
                                                <i class="bi bi-grip-vertical text-sm"></i>
                                                <span class="inline-flex h-4 w-4 items-center justify-center rounded-md bg-slate-100 text-[10px] font-bold text-slate-600"
                                                    x-text="idx + 1"></span>
                                            </div>

                                            <div class="min-w-0 flex-1 pr-5">
                                                <div class="truncate text-[13px] font-bold text-slate-800" x-text="item.nama_guru" :title="item.nama_guru"></div>
                                                <template x-if="item.keterangan">
                                                    <div class="mt-1 border-t border-slate-100 pt-1 text-[11px] leading-snug text-slate-400 italic"
                                                        x-text="item.keterangan"></div>
                                                </template>
                                            </div>
                                        </div>

                                        <!-- Quick actions: reorder (touch/keyboard friendly) & delete -->
                                        <div class="mt-2 flex items-center justify-between border-t border-slate-100/80 pt-1.5 sm:opacity-0 sm:transition-opacity sm:group-hover:opacity-100 sm:focus-within:opacity-100">
                                            <div class="flex items-center gap-1">
                                                <button type="button" @click="moveItem('{{ $hari }}', idx, -1)"
                                                    :disabled="idx === 0 || reordering"
                                                    title="Naikkan urutan"
                                                    class="inline-flex h-5 w-5 items-center justify-center rounded-md border border-slate-200 bg-slate-50 text-[10px] text-slate-500 transition-colors hover:bg-blue-50 hover:text-blue-600 disabled:cursor-not-allowed disabled:opacity-35">
                                                    <i class="bi bi-chevron-up"></i>
                                                </button>
                                                <button type="button" @click="moveItem('{{ $hari }}', idx, 1)"
                                                    :disabled="idx >= (jadwal['{{ $hari }}'] || []).length - 1 || reordering"
                                                    title="Turunkan urutan"
                                                    class="inline-flex h-5 w-5 items-center justify-center rounded-md border border-slate-200 bg-slate-50 text-[10px] text-slate-500 transition-colors hover:bg-blue-50 hover:text-blue-600 disabled:cursor-not-allowed disabled:opacity-35">
                                                    <i class="bi bi-chevron-down"></i>
                                                </button>
                                            </div>
                                            <button type="button" @click="removeJadwal(item.id)" title="Hapus petugas"
                                                class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[10px] font-semibold text-rose-500 transition-colors hover:bg-rose-50 hover:text-rose-600">
                                                <i class="bi bi-trash3"></i> Hapus
                                            </button>
                                        </div>

                                        <button type="button" @click="removeJadwal(item.id)" title="Hapus"
                                            class="absolute top-2 right-2 inline-flex h-5 w-5 items-center justify-center rounded-full text-slate-300 transition-colors hover:bg-rose-50 hover:text-rose-500 sm:group-hover:hidden">
                                            <i class="bi bi-x-circle-fill text-xs"></i>
                                        </button>
                                    </div>
                                </template>

                                <template x-if="(jadwal['{{ $hari }}'] || []).length === 0">
                                    <div :class="dragOverHari === '{{ $hari }}' ? 'border-blue-400 bg-blue-50/70 text-blue-600' : 'border-slate-200 text-slate-400'"
                                        class="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed px-3 py-8 text-center transition-colors">
                                        <i class="bi text-xl" :class="dragOverHari === '{{ $hari }}' ? 'bi-box-arrow-in-down' : 'bi-person-dash'"></i>
                                        <span class="mt-1 text-[11px] font-medium"
                                            x-text="dragOverHari === '{{ $hari }}' ? 'Lepas di sini' : 'Belum ada petugas'"></span>
                                        <button type="button" x-show="dragOverHari !== '{{ $hari }}'" @click="openAdd('{{ $hari }}')"
                                            class="mt-2 inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-600 transition-colors hover:border-blue-300 hover:text-blue-600">
                                            <i class="bi bi-plus-lg"></i> Tambah
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </td>
                    @endforeach
                </tr>
            </x-ui.table>
        </x-ui.card>
    </div>

    <!-- Modal Tambah Petugas -->
    <x-ui.modal id="modalAddJadwal" title="Tambah Petugas Piket" icon="bi-person-plus-fill" tone="blue" size="max-w-lg">
        <form @submit.prevent="saveJadwal()" class="flex min-h-0 flex-col">
            <div class="space-y-4 overflow-y-auto p-5">
                <div>
                    <label for="jadwal-hari" class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">Hari</label>
                    <select id="jadwal-hari" x-model="form.hari" required
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                        @foreach ($hari_list as $hari)
                            <option value="{{ $hari }}">{{ $hari }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="jadwal-guru" class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">Guru</label>
                    <select id="jadwal-guru" x-model="form.id_guru" required
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                        <option value="">-- Pilih Guru --</option>
                        @foreach ($guru_list as $guru)
                            <option value="{{ (int) $guru->id_guru }}">{{ $guru->nama_guru }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="jadwal-ket" class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">
                        Keterangan <span class="font-normal text-slate-400 normal-case">(opsional)</span>
                    </label>
                    <input type="text" id="jadwal-ket" x-model="form.keterangan" maxlength="500"
                        placeholder="Contoh: Shift Pagi (07:00 - 12:00)"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20">
                </div>
            </div>

            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3.5">
                <button type="button" @click="$store.modals.close('#modalAddJadwal')"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 transition-colors hover:bg-slate-100">Batal</button>
                <button type="submit" :disabled="saving"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700 disabled:opacity-60">
                    <span x-show="saving" x-cloak class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white/70 border-t-transparent"></span>
                    <i x-show="!saving" class="bi bi-check-lg"></i> Simpan
                </button>
            </div>
        </form>
    </x-ui.modal>

    <!-- Modal Generate Otomatis -->
    <x-ui.modal id="modalGenerateJadwal" title="Generate Petugas Piket" icon="bi-magic" tone="emerald" size="max-w-lg">
        <form @submit.prevent="generateJadwal()" class="flex min-h-0 flex-col">
            <div class="space-y-4 overflow-y-auto p-5">
                <div class="flex items-start gap-3 rounded-2xl border border-amber-200/80 bg-amber-50/90 p-3.5 text-xs text-amber-800">
                    <i class="bi bi-shield-exclamation mt-0.5 shrink-0 text-lg text-amber-600"></i>
                    <div>
                        <strong class="font-bold text-amber-900">Pengecualian Khusus Kepala Sekolah</strong>
                        <p class="mt-0.5 leading-relaxed text-amber-700">
                            Kepala Sekolah <strong>({{ $setting->kepsek ?? 'Kepala Sekolah' }})</strong> otomatis dikecualikan dari jadwal petugas piket.
                        </p>
                    </div>
                </div>

                <div>
                    <label for="gen-jumlah" class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">Jumlah Guru Piket per Hari</label>
                    <div class="relative">
                        <input type="number" id="gen-jumlah" x-model.number="generate.jumlah_per_hari" min="1" max="10" required
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 pr-24 text-sm font-bold text-slate-800 transition-all outline-hidden focus:border-emerald-500 focus:bg-white focus:ring-2 focus:ring-emerald-500/20">
                        <span class="absolute top-1/2 right-3.5 -translate-y-1/2 text-xs font-medium text-slate-400">guru / hari</span>
                    </div>
                    <p class="mt-1 text-[11px] text-slate-400">Disarankan 2 - 3 guru per hari sesuai kebutuhan sekolah.</p>
                </div>

                <div>
                    <div class="mb-1.5 flex items-center justify-between">
                        <span class="text-xs font-semibold tracking-wider text-slate-700 uppercase">Hari yang Dijadwalkan</span>
                        <button type="button" @click="toggleAllDays()"
                            class="text-[11px] font-semibold text-emerald-600 transition-colors hover:text-emerald-700"
                            x-text="allDaysSelected ? 'Batal Semua' : 'Pilih Semua'"></button>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach ($hari_list as $hari)
                            <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-200 bg-slate-50/60 p-2.5 text-xs font-semibold text-slate-700 transition-colors hover:bg-slate-100">
                                <input type="checkbox" value="{{ $hari }}" x-model="generate.hari"
                                    class="h-4 w-4 rounded text-emerald-600 focus:ring-emerald-500">
                                <span>{{ $hari }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div>
                    <span class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">Metode Generate</span>
                    <div class="space-y-2">
                        <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-slate-200 bg-white p-3 text-xs text-slate-700 transition-all hover:border-emerald-400">
                            <input type="radio" value="replace" x-model="generate.mode"
                                class="mt-0.5 text-emerald-600 focus:ring-emerald-500">
                            <div>
                                <span class="block font-bold text-slate-800">Ganti Jadwal Lama (Disarankan)</span>
                                <span class="text-[11px] text-slate-500">Hapus jadwal pada hari yang dipilih dan acak ulang seluruh pembagian tugas secara merata dari awal.</span>
                            </div>
                        </label>
                        <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-slate-200 bg-white p-3 text-xs text-slate-700 transition-all hover:border-emerald-400">
                            <input type="radio" value="append" x-model="generate.mode"
                                class="mt-0.5 text-emerald-600 focus:ring-emerald-500">
                            <div>
                                <span class="block font-bold text-slate-800">Lengkapi Slot Kosong Saja</span>
                                <span class="text-[11px] text-slate-500">Pertahankan petugas yang sudah ada dan hanya tambahkan guru hingga target per hari terpenuhi.</span>
                            </div>
                        </label>
                    </div>
                </div>

                <div>
                    <label for="gen-keterangan" class="mb-1.5 block text-xs font-semibold tracking-wider text-slate-700 uppercase">
                        Keterangan Label <span class="font-normal text-slate-400 normal-case">(opsional)</span>
                    </label>
                    <input type="text" id="gen-keterangan" x-model="generate.keterangan" maxlength="255"
                        placeholder="Contoh: Petugas Piket"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-emerald-500 focus:bg-white focus:ring-2 focus:ring-emerald-500/20">
                </div>
            </div>

            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3.5">
                <button type="button" @click="$store.modals.close('#modalGenerateJadwal')"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 transition-colors hover:bg-slate-100">Batal</button>
                <button type="submit" :disabled="saving"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-emerald-500/20 transition-colors hover:bg-emerald-700 disabled:opacity-60">
                    <span x-show="saving" x-cloak class="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white/70 border-t-transparent"></span>
                    <i x-show="!saving" class="bi bi-magic"></i> Mulai Generate
                </button>
            </div>
        </form>
    </x-ui.modal>
</div>
@endsection

@section('scripts')
<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('piketJadwalPage', () => ({
        config: { csrf: '', urls: {}, hariList: [], piketHariLabel: '', isHariSekolah: true, jadwal: {} },

        jadwal: {},
        saving: false,
        reordering: false,

        dragState: null,
        dragOverHari: null,
        dragOverId: null,
        dropPosition: 'end',

        form: { hari: '', id_guru: '', keterangan: '' },
        generate: { jumlah_per_hari: 2, hari: [], mode: 'replace', keterangan: 'Petugas Piket' },

        init() {
            const cfg = JSON.parse(this.$el.dataset.config || '{}');
            this.config = Object.assign({ csrf: '', urls: {}, hariList: [], piketHariLabel: '', isHariSekolah: true, jadwal: {} }, cfg);
            this.config.urls = cfg.urls || {};
            this.config.hariList = cfg.hariList || [];

            const initialJadwal = {};
            this.config.hariList.forEach((h) => {
                initialJadwal[h] = Array.isArray(cfg.jadwal && cfg.jadwal[h]) ? [...cfg.jadwal[h]] : [];
            });
            this.jadwal = initialJadwal;

            this.form.hari = this.config.hariList[0] || '';
            this.generate.hari = [...this.config.hariList];
        },

        get allDaysSelected() {
            return this.config.hariList.length > 0 && this.generate.hari.length === this.config.hariList.length;
        },

        openAdd(hari = null) {
            this.form = {
                hari: hari || this.config.hariList[0] || '',
                id_guru: '',
                keterangan: '',
            };
            this.$store.modals.open('#modalAddJadwal');
        },

        openGenerate() {
            this.generate = {
                jumlah_per_hari: 2,
                hari: [...this.config.hariList],
                mode: 'replace',
                keterangan: 'Petugas Piket',
            };
            this.$store.modals.open('#modalGenerateJadwal');
        },

        toggleAllDays() {
            this.generate.hari = this.allDaysSelected ? [] : [...this.config.hariList];
        },

        async post(url, entries) {
            const body = new URLSearchParams();
            body.append('_token', this.config.csrf);

            entries.forEach(([key, value]) => body.append(key, value ?? ''));

            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-TOKEN': this.config.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body,
            });

            let result = null;

            try {
                result = await response.json();
            } catch (error) {
                result = null;
            }

            if (!response.ok) {
                const err = new Error((result && (result.message || result.msg)) || 'Gagal menghubungi server');
                err.result = result;
                throw err;
            }

            return result;
        },

        async saveJadwal() {
            if (this.saving) return;

            if (!this.form.hari || !this.form.id_guru) {
                Swal.fire({ icon: 'warning', title: 'Perhatian', text: 'Pilih hari dan guru terlebih dahulu.' });
                return;
            }

            this.saving = true;

            try {
                const result = await this.post(this.config.urls.save, [
                    ['hari', this.form.hari],
                    ['id_guru', this.form.id_guru],
                    ['keterangan', this.form.keterangan],
                ]);

                if (result && result.status) {
                    this.$store.modals.close('#modalAddJadwal');
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil!',
                        text: result.message || 'Jadwal tersimpan.',
                        timer: 1500,
                        showConfirmButton: false,
                    }).then(() => window.location.reload());
                    return;
                }

                Swal.fire({ icon: 'error', title: 'Gagal', text: (result && result.message) || 'Gagal menyimpan jadwal' });
            } catch (error) {
                Swal.fire({ icon: 'error', title: 'Error', text: error.message || 'Gagal menghubungi server' });
            } finally {
                this.saving = false;
            }
        },

        async generateJadwal() {
            if (this.saving) return;

            if (this.generate.hari.length === 0) {
                Swal.fire({ icon: 'warning', title: 'Perhatian', text: 'Pilih minimal satu hari untuk dijadwalkan' });
                return;
            }

            const konfirmasi = await Swal.fire({
                title: 'Generate Jadwal Piket?',
                text: this.generate.mode === 'replace'
                    ? 'Jadwal lama pada hari terpilih akan digantikan dengan pembagian tugas baru. Lanjutkan generate otomatis?'
                    : 'Sistem akan menambahkan guru ke slot yang masih kurang. Lanjutkan?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#059669',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Generate!',
                cancelButtonText: 'Batal',
                reverseButtons: true,
            });

            if (!konfirmasi.isConfirmed) return;

            this.saving = true;

            try {
                const entries = [
                    ['jumlah_per_hari', this.generate.jumlah_per_hari],
                    ['mode', this.generate.mode],
                    ['keterangan', this.generate.keterangan],
                ];

                this.generate.hari.forEach((hari) => entries.push(['hari[]', hari]));

                const result = await this.post(this.config.urls.generate, entries);

                if (result && result.status) {
                    this.$store.modals.close('#modalGenerateJadwal');
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil!',
                        text: result.message || 'Jadwal piket berhasil digenerate.',
                    }).then(() => window.location.reload());
                    return;
                }

                Swal.fire({ icon: 'error', title: 'Gagal', text: (result && result.message) || 'Gagal generate jadwal' });
            } catch (error) {
                Swal.fire({ icon: 'error', title: 'Error', text: error.message || 'Gagal menghubungi server' });
            } finally {
                this.saving = false;
            }
        },

        async removeJadwal(id) {
            if (this.saving) return;

            const konfirmasi = await Swal.fire({
                title: 'Hapus petugas ini dari jadwal?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Hapus',
                cancelButtonText: 'Batal',
                reverseButtons: true,
            });

            if (!konfirmasi.isConfirmed) return;

            this.saving = true;

            try {
                const result = await this.post(this.config.urls.delete, [['id', id]]);

                if (result && result.status) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Terhapus!',
                        timer: 1200,
                        showConfirmButton: false,
                    }).then(() => window.location.reload());
                    return;
                }

                Swal.fire({ icon: 'error', title: 'Gagal', text: (result && result.message) || 'Gagal menghapus' });
            } catch (error) {
                Swal.fire({ icon: 'error', title: 'Error', text: error.message || 'Gagal menghubungi server' });
            } finally {
                this.saving = false;
            }
        },

        cloneJadwal() {
            const copy = {};
            Object.keys(this.jadwal).forEach((h) => {
                copy[h] = (this.jadwal[h] || []).map((item) => ({ ...item }));
            });
            return copy;
        },

        toast(icon, title) {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon,
                title,
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true,
            });
        },

        onDragStart(event, item, sourceHari) {
            if (this.reordering) {
                event.preventDefault();
                return;
            }
            this.dragState = {
                id: item.id,
                id_guru: item.id_guru,
                nama_guru: item.nama_guru,
                sourceHari,
            };
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', String(item.id));
            }
        },

        onColumnDragOver(event, targetHari) {
            if (!this.dragState) return;
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
            this.dragOverHari = targetHari;
            this.dragOverId = null;
            this.dropPosition = 'end';
        },

        onColumnDragLeave(event, targetHari) {
            if (event.currentTarget && event.relatedTarget && event.currentTarget.contains(event.relatedTarget)) {
                return;
            }
            if (this.dragOverHari === targetHari) {
                this.dragOverHari = null;
                this.dragOverId = null;
                this.dropPosition = 'end';
            }
        },

        onCardDragOver(event, targetItem, targetHari) {
            if (!this.dragState) return;
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
            const rect = event.currentTarget.getBoundingClientRect();
            const isTopHalf = (event.clientY - rect.top) < (rect.height / 2);

            this.dragOverHari = targetHari;
            this.dragOverId = targetItem.id;
            this.dropPosition = isTopHalf ? 'before' : 'after';
        },

        onDragEnd() {
            this.dragState = null;
            this.dragOverHari = null;
            this.dragOverId = null;
            this.dropPosition = 'end';
        },

        async onDrop(event, targetHari) {
            if (!this.dragState || this.reordering) {
                this.onDragEnd();
                return;
            }

            const { id, id_guru, nama_guru, sourceHari } = this.dragState;
            const hoverId = this.dragOverId;
            const pos = this.dropPosition;
            this.onDragEnd();

            const sourceList = this.jadwal[sourceHari] || [];
            const sourceIndex = sourceList.findIndex((item) => item.id === id);
            if (sourceIndex === -1) return;

            if (sourceHari !== targetHari) {
                const targetList = this.jadwal[targetHari] || [];
                const duplicate = targetList.some((item) => item.id_guru === id_guru);
                if (duplicate) {
                    this.toast('warning', `${nama_guru} sudah terjadwal piket hari ${targetHari}`);
                    return;
                }
            }

            const snapshot = this.cloneJadwal();
            const [movedItem] = this.jadwal[sourceHari].splice(sourceIndex, 1);
            const targetList = this.jadwal[targetHari] || (this.jadwal[targetHari] = []);

            let insertIndex = targetList.length;
            if (hoverId !== null) {
                const targetIdx = targetList.findIndex((item) => item.id === hoverId);
                if (targetIdx !== -1) {
                    insertIndex = pos === 'before' ? targetIdx : targetIdx + 1;
                }
            }

            targetList.splice(insertIndex, 0, movedItem);

            // Jika urutan tidak berubah sama sekali, tidak perlu kirim request
            if (sourceHari === targetHari) {
                const sameOrder = (snapshot[sourceHari] || []).every((item, i) => item.id === targetList[i]?.id);
                if (sameOrder) return;
            }

            const affectedDays = sourceHari === targetHari ? [targetHari] : [sourceHari, targetHari];
            await this.persistOrders(affectedDays, snapshot);
        },

        async moveItem(hari, index, delta) {
            if (this.reordering) return;
            const list = this.jadwal[hari] || [];
            const newIndex = index + delta;
            if (newIndex < 0 || newIndex >= list.length) return;

            const snapshot = this.cloneJadwal();
            const [item] = list.splice(index, 1);
            list.splice(newIndex, 0, item);

            await this.persistOrders([hari], snapshot);
        },

        async persistOrders(affectedDays, snapshot) {
            const orders = {};
            affectedDays.forEach((hari) => {
                orders[hari] = (this.jadwal[hari] || []).map((item) => item.id);
            });

            this.reordering = true;
            try {
                const response = await fetch(this.config.urls.reorder, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.config.csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        _token: this.config.csrf,
                        orders,
                    }),
                });

                const result = await response.json().catch(() => null);
                if (!response.ok || !result || !result.status) {
                    throw new Error((result && result.message) || 'Gagal menyimpan urutan jadwal');
                }

                this.toast('success', result.message || 'Urutan jadwal piket diperbarui');
            } catch (error) {
                this.jadwal = snapshot;
                this.toast('error', error.message || 'Gagal menyimpan urutan jadwal');
            } finally {
                this.reordering = false;
            }
        },
    }));
});
</script>
@endsection
