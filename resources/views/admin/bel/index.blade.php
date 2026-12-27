@extends('layouts.main')

@section('content')
@php
    $stats = $stats ?? ['total' => 0, 'aktif_hari_ini' => 0, 'sudah_berbunyi' => 0, 'menunggu' => 0, 'audio_kustom' => 0];
    $jenisBadge = [
        'masuk' => 'border-emerald-200 bg-emerald-50 text-emerald-700',
        'upacara' => 'border-amber-200 bg-amber-50 text-amber-700',
        'ganti_jam' => 'border-blue-200 bg-blue-50 text-blue-700',
        'istirahat' => 'border-purple-200 bg-purple-50 text-purple-700',
        'pulang' => 'border-rose-200 bg-rose-50 text-rose-700',
        'lainnya' => 'border-slate-200 bg-slate-100 text-slate-600',
    ];
@endphp

<div class="fade-in-up space-y-5 px-4 pb-10 pt-4 md:px-6 md:pt-6" x-data="belManager()">

    <x-ui.page-header
        :title="$judul"
        icon="bi-bell-fill"
        tone="indigo"
        subtitle="Pusat kendali bel sekolah otomatis dengan dukungan audio rekaman (MP3/WAV/OGG) dan nada sintesis aman."
        :crumbs="['Data Akademik', 'Bel Sekolah']">
        <x-slot:actions>
            <button type="button" onclick="sinkronBelDariJadwal(false)" title="Tambahkan bel dari jadwal KBM tanpa menghapus jadwal bel yang ada"
                class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs font-bold text-emerald-700 transition hover:bg-emerald-100">
                <i class="bi bi-arrow-repeat"></i> Sinkron Jadwal KBM
            </button>
            <button type="button" onclick="sinkronBelDariJadwal(true)" title="Hapus semua jadwal bel (beserta audio kustomnya), lalu buat ulang dari jadwal KBM"
                class="inline-flex items-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2 text-xs font-bold text-rose-700 transition hover:bg-rose-100">
                <i class="bi bi-arrow-counterclockwise"></i> Ganti Semua
            </button>
            <a href="{{ url('admin/bel/player') }}" target="_blank"
                class="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3.5 py-2 text-xs font-bold text-white no-underline shadow-sm shadow-indigo-500/20 transition hover:bg-indigo-700">
                <i class="bi bi-display"></i> Display Bel Live
            </a>
            <button type="button" onclick="bukaModalBel()"
                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-bold text-white shadow-sm shadow-blue-500/20 transition hover:bg-blue-700">
                <i class="bi bi-plus-lg"></i> Tambah Jadwal
            </button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($is_libur)
        <div class="flex items-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900">
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
                <i class="bi bi-calendar-x-fill"></i>
            </span>
            <div>
                <p class="m-0 font-bold">Hari ini berstatus libur ({{ $alasan_libur ?: 'Libur Sekolah' }})</p>
                <p class="m-0 text-[11px] font-normal text-amber-800/80">Bel otomatis tidak akan berbunyi pada Display Bel. Uji suara manual tetap tersedia.</p>
            </div>
        </div>
    @endif

    <!-- KPI Row -->
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Total Jadwal</span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600"><i class="bi bi-bell"></i></span>
            </div>
            <div class="mt-2 text-2xl font-black text-slate-800 tabular-nums">{{ (int) $stats['total'] }}</div>
            <div class="text-[11px] text-slate-500">{{ (int) $stats['audio_kustom'] }} memakai audio kustom</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Aktif Hari Ini</span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-50 text-blue-600"><i class="bi bi-calendar-day"></i></span>
            </div>
            <div class="mt-2 text-2xl font-black text-blue-700 tabular-nums">{{ (int) $stats['aktif_hari_ini'] }}</div>
            <div class="text-[11px] text-slate-500">{{ $hari_ini_nama ?? '' }}</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Sudah Berbunyi</span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600"><i class="bi bi-check2-circle"></i></span>
            </div>
            <div class="mt-2 text-2xl font-black text-emerald-700 tabular-nums">{{ (int) $stats['sudah_berbunyi'] }}</div>
            <div class="text-[11px] text-slate-500">Tercatat hari ini</div>
        </div>
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Menunggu</span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-50 text-amber-600"><i class="bi bi-hourglass-split"></i></span>
            </div>
            <div class="mt-2 text-2xl font-black text-amber-700 tabular-nums">{{ (int) $stats['menunggu'] }}</div>
            <div class="text-[11px] text-slate-500">Jadwal tersisa hari ini</div>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
        <!-- Studio Panel Kiri -->
        <div class="space-y-4 lg:col-span-4">
            <div class="overflow-hidden rounded-2xl bg-gradient-to-br from-slate-900 via-slate-800 to-indigo-950 p-5 text-white shadow-lg">
                <div class="flex items-center justify-between">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-bold text-emerald-300 border border-emerald-400/30">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span> Audio Aman (HTML5)
                    </span>
                    <span class="text-[11px] text-slate-400">{{ $hari_ini_nama ?? '' }}</span>
                </div>
                <div id="bel-clock" class="mt-3 text-center font-mono text-4xl font-black tracking-widest">{{ date('H:i:s') }}</div>
                <div class="mt-1 text-center text-xs text-slate-300">{{ date('d M Y') }}</div>

                <div class="mt-4 space-y-2 border-t border-white/10 pt-3">
                    <div class="flex items-center justify-between text-[11px] text-slate-300">
                        <span><i class="bi bi-volume-up mr-1"></i> Master Volume Uji</span>
                        <span id="master-vol-label" class="font-mono font-bold text-white">85%</span>
                    </div>
                    <input type="range" id="master-volume" min="10" max="100" value="85"
                        oninput="document.getElementById('master-vol-label').textContent = this.value + '%'"
                        class="w-full accent-indigo-400">
                </div>
            </div>

            <!-- Panel Trigger Manual -->
            @php
                $manualAudio = $manual_audio ?? [];
                $manualStyles = [
                    'chime' => ['btn' => 'border-indigo-200 bg-indigo-50 text-indigo-700 hover:bg-indigo-100', 'icon' => 'bi-music-note-beamed'],
                    'classic' => ['btn' => 'border-blue-200 bg-blue-50 text-blue-700 hover:bg-blue-100', 'icon' => 'bi-bell-fill'],
                    'soft' => ['btn' => 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100', 'icon' => 'bi-soundwave'],
                    'urgent' => ['btn' => 'border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100', 'icon' => 'bi-exclamation-triangle-fill'],
                ];
            @endphp
            <x-ui.card title="Bel Manual / Darurat" icon="bi-broadcast" tone="rose"
                subtitle="Bunyikan nada bel secara langsung untuk pengumuman atau kondisi khusus.">
                <x-slot:actions>
                    <button type="button" onclick="bukaModalAudioManual()"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-bold text-slate-700 hover:bg-slate-50">
                        <i class="bi bi-sliders"></i> Atur Audio
                    </button>
                </x-slot:actions>
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($manualStyles as $mk => $ms)
                        @php
                            $mItem = $manualAudio[$mk] ?? ['label' => $nada_list[$mk] ?? $mk, 'volume' => 85, 'audio_url' => null];
                        @endphp
                        <button type="button"
                            data-nada="{{ $mk }}"
                            data-audio="{{ $mItem['audio_url'] ?? '' }}"
                            data-vol="{{ (int) ($mItem['volume'] ?? 85) }}"
                            onclick="bunyikanBel(this.dataset.nada, this.dataset.audio || null, Math.round((Number(this.dataset.vol || 85) * getMasterVol()) / 100))"
                            class="relative rounded-xl border px-3 py-2.5 text-left text-xs font-bold transition {{ $ms['btn'] }}">
                            <div class="flex items-center gap-1.5 truncate">
                                <i class="bi {{ $ms['icon'] }}"></i>
                                <span class="truncate">{{ $mItem['label'] }}</span>
                            </div>
                            <div class="mt-0.5 text-[9px] font-semibold opacity-75">
                                {{ !empty($mItem['audio_url']) ? 'Audio Kustom' : 'Nada Sistem' }} &bull; {{ (int) ($mItem['volume'] ?? 85) }}%
                            </div>
                        </button>
                    @endforeach
                </div>
                <button type="button" onclick="hentikanBel()"
                    class="mt-2.5 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-600 transition hover:bg-slate-100">
                    <i class="bi bi-stop-circle mr-1"></i> Hentikan Suara
                </button>
                <p class="mt-3 mb-0 text-[11px] leading-relaxed text-slate-500">
                    Klik <strong>Atur Audio</strong> untuk mengganti label, volume, atau mengunggah rekaman <strong>MP3 / WAV / OGG / M4A</strong> bagi setiap tombol manual di atas. File ini juga otomatis dipakai sebagai suara default jadwal yang memakai nada tersebut.
                </p>
            </x-ui.card>
        </div>

        <!-- Tabel Jadwal Bel Kanan -->
        <x-ui.card title="Daftar Jadwal Bel" icon="bi-list-ul" tone="blue" bodyClass="p-0" class="lg:col-span-8"
            subtitle="Filter per hari dan kelola jadwal bunyi bel beserta file audionya.">
            <!-- Filter Bar -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                <div class="flex flex-wrap gap-1">
                    @foreach (['all' => 'Semua', '0' => 'Harian', '1' => 'Sen', '2' => 'Sel', '3' => 'Rab', '4' => 'Kam', '5' => 'Jum', '6' => 'Sab', '7' => 'Min'] as $fk => $fl)
                        <button type="button" @click="filterHari = '{{ $fk }}'"
                            :class="filterHari === '{{ $fk }}' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'"
                            class="rounded-lg border px-2.5 py-1 text-[11px] font-bold transition">
                            {{ $fl }}
                        </button>
                    @endforeach
                </div>
                <input type="text" x-model="search" placeholder="Cari nama bel..."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs sm:w-44 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>

            @if (empty($bells))
                <div class="p-8">
                    <x-ui.empty icon="bi-bell-slash" title="Belum Ada Jadwal Bel"
                        description="Klik 'Sinkron Jadwal KBM' untuk membuat jadwal bel otomatis dari jam pelajaran aktif, atau klik 'Tambah Jadwal'." />
                </div>
            @else
                <div class="overflow-x-auto">
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 text-left">Hari &amp; Jam</th>
                            <th class="px-4 py-3 text-left">Nama &amp; Jenis</th>
                            <th class="px-4 py-3 text-center">Sumber Audio</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </x-slot:head>
                        @foreach ($bells as $b)
                            <tr x-show="cocokFilter('{{ (int) $b->hari }}', @js(strtolower($b->nama)))"
                                class="transition-colors hover:bg-slate-50/70">
                                <td class="whitespace-nowrap px-4 py-3">
                                    <div class="font-mono text-sm font-black text-indigo-700">{{ $b->jam }}</div>
                                    <div class="text-[10px] font-semibold text-slate-500">{{ $hari_list[(int) $b->hari] ?? ('Hari #'.$b->hari) }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="text-xs font-bold text-slate-800">{{ $b->nama }}</span>
                                        <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-bold {{ $jenisBadge[$b->jenis] ?? $jenisBadge['lainnya'] }}">
                                            {{ $jenis_list[$b->jenis] ?? $b->jenis }}
                                        </span>
                                    </div>
                                    @if (!empty($b->keterangan))
                                        <div class="mt-0.5 text-[11px] text-slate-400">{{ $b->keterangan }}</div>
                                    @endif
                                    @if (($b->last_rung_date ?? null) === date('Y-m-d'))
                                        <div class="mt-0.5 text-[10px] font-semibold text-emerald-600">
                                            <i class="bi bi-check-all"></i> Berbunyi hari ini{{ !empty($b->last_rung_at) ? ' ('.substr($b->last_rung_at, 11, 5).')' : '' }}
                                        </div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-center">
                                    @if (!empty($b->audio_url))
                                        <span class="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700">
                                            <i class="bi bi-file-earmark-music-fill"></i> Audio Kustom
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                                            <i class="bi bi-music-note"></i> {{ $nada_list[$b->nada] ?? $b->nada }}
                                        </span>
                                    @endif
                                    <div class="mt-0.5 text-[10px] text-slate-400">Vol {{ (int) ($b->volume ?? 85) }}%</div>
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <button type="button" onclick="toggleBel({{ (int) $b->id }})"
                                        class="rounded-full px-2.5 py-0.5 text-[10px] font-bold transition {{ (int) $b->aktif === 1 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100' : 'bg-slate-100 text-slate-500 border border-slate-200 hover:bg-slate-200' }}">
                                        {{ (int) $b->aktif === 1 ? 'Aktif' : 'Nonaktif' }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button"
                                            data-nada="{{ $b->nada }}"
                                            data-audio="{{ $b->audio_url ?? '' }}"
                                            data-vol="{{ (int) ($b->volume ?? 85) }}"
                                            onclick="bunyikanBel(this.dataset.nada, this.dataset.audio || null, Number(this.dataset.vol || 85))"
                                            title="Putar / Tes bunyi"
                                            class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 hover:bg-indigo-100">
                                            <i class="bi bi-play-fill"></i>
                                        </button>
                                        <button type="button"
                                            onclick='editBel(@json($b))'
                                            title="Edit"
                                            class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-amber-50 text-amber-600 hover:bg-amber-100">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <button type="button" onclick="hapusBel({{ (int) $b->id }})"
                                            title="Hapus"
                                            class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-100">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </div>
            @endif
        </x-ui.card>
    </div>
</div>

<!-- Modal Pengaturan Audio Manual -->
<div id="modal-audio-manual" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[1px]">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-2xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-100 pb-3">
            <div>
                <h3 class="m-0 text-sm font-bold text-slate-800">Pengaturan Audio Manual</h3>
                <p class="m-0 text-[11px] text-slate-500">Sesuaikan label, volume, dan file MP3/WAV/OGG/M4A untuk setiap tombol bel manual.</p>
            </div>
            <button type="button" onclick="tutupModalAudioManual()" class="text-slate-400 hover:text-slate-600"><i class="bi bi-x-lg"></i></button>
        </div>

        <div class="space-y-3">
            @foreach ($nada_list as $mk => $mDefault)
                @php
                    $mItem = ($manual_audio ?? [])[$mk] ?? ['label' => $mDefault, 'volume' => 85, 'audio_url' => null];
                @endphp
                <form onsubmit="simpanAudioManual(event, '{{ $mk }}')" enctype="multipart/form-data"
                    class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 text-xs">
                    <input type="hidden" name="key" value="{{ $mk }}">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <span class="font-bold text-slate-800">Preset: {{ $mDefault }}</span>
                        <div class="flex items-center gap-1.5">
                            @if (!empty($mItem['audio_url']))
                                <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700">Audio Kustom</span>
                                <button type="button" onclick="resetAudioManual('{{ $mk }}')"
                                    class="rounded-lg border border-rose-200 bg-rose-50 px-2 py-0.5 text-[10px] font-bold text-rose-600 hover:bg-rose-100">
                                    Reset Nada
                                </button>
                            @else
                                <span class="rounded-full border border-slate-200 bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-500">Nada Sistem</span>
                            @endif
                            <button type="button"
                                data-nada="{{ $mk }}"
                                data-audio="{{ $mItem['audio_url'] ?? '' }}"
                                data-vol="{{ (int) ($mItem['volume'] ?? 85) }}"
                                onclick="bunyikanBel(this.dataset.nada, this.dataset.audio || null, Number(this.dataset.vol || 85))"
                                class="rounded-lg bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-indigo-700 hover:bg-indigo-100">
                                <i class="bi bi-play-fill"></i> Tes
                            </button>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block text-[10px] font-bold uppercase text-slate-500">Label Tombol</label>
                            <input type="text" name="label" value="{{ $mItem['label'] }}" maxlength="60"
                                class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block text-[10px] font-bold uppercase text-slate-500">Volume (%)</label>
                            <input type="number" name="volume" min="10" max="100" value="{{ (int) ($mItem['volume'] ?? 85) }}"
                                class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs">
                        </div>
                        <div>
                            <label class="mb-1 block text-[10px] font-bold uppercase text-slate-500">Upload Audio (Maks 10 MB)</label>
                            <input type="file" name="audio_file" accept=".mp3,.wav,.ogg,.m4a"
                                class="w-full text-[10px] text-slate-600 file:mr-2 file:rounded file:border-0 file:bg-indigo-600 file:px-2 file:py-1 file:text-[10px] file:font-bold file:text-white">
                        </div>
                    </div>
                    <div class="mt-2.5 flex justify-end">
                        <button type="submit" class="rounded-lg bg-blue-600 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-blue-700">
                            Simpan {{ $mDefault }}
                        </button>
                    </div>
                </form>
            @endforeach
        </div>
    </div>
</div>

<!-- Modal Tambah/Edit Bel -->
<div id="modal-bel" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[1px]">
    <div class="w-full max-w-xl rounded-2xl bg-white p-5 shadow-2xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-100 pb-3">
            <h3 id="modal-bel-title" class="text-sm font-bold text-slate-800">Tambah Jadwal Bel</h3>
            <button type="button" onclick="tutupModalBel()" class="text-slate-400 hover:text-slate-600"><i class="bi bi-x-lg"></i></button>
        </div>
        <form id="form-bel" onsubmit="simpanBel(event)" class="space-y-3 text-xs" enctype="multipart/form-data">
            <input type="hidden" name="id" id="bel-id">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Nama Bel *</label>
                    <input type="text" name="nama" id="bel-nama" required placeholder="Contoh: Masuk Jam Ke-1"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Jam Bunyi (HH:MM) *</label>
                    <input type="time" name="jam" id="bel-jam" required
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </div>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Hari</label>
                    <select name="hari" id="bel-hari" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($hari_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Jenis</label>
                    <select name="jenis" id="bel-jenis" onchange="isiNamaOtomatis(this.value)" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($jenis_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Nada Default</label>
                    <select name="nada" id="bel-nada" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        @foreach ($nada_list as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Volume (<span id="bel-vol-label">85</span>%)</label>
                    <input type="range" name="volume" id="bel-volume" min="10" max="100" value="85"
                        oninput="document.getElementById('bel-vol-label').textContent = this.value"
                        class="w-full accent-indigo-600">
                </div>
                <div>
                    <label class="mb-1 block font-bold text-slate-700">Catatan / Keterangan</label>
                    <input type="text" name="keterangan" id="bel-keterangan" placeholder="Opsional"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                </div>
            </div>
            <div>
                <label class="mb-1 block font-bold text-slate-700">Pesan Pengumuman Suara (TTS)</label>
                <textarea name="pesan_tts" id="bel-pesan-tts" rows="2" maxlength="255"
                    placeholder="Contoh: Bel masuk berbunyi. Seluruh siswa harap masuk kelas."
                    class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
                <p class="mt-1 mb-0 text-[10px] text-slate-500">Dibunyikan sebagai pengumuman suara sesudah nada bel bila "Umumkan Suara" dinyalakan di Display Bel. Kosongkan bila hanya nada.</p>
            </div>
            <div class="rounded-xl border border-indigo-100 bg-indigo-50/60 p-3">
                <label class="mb-1 block font-bold text-indigo-900">
                    <i class="bi bi-file-earmark-music mr-1"></i> Upload Audio Rekaman Kustom (MP3 / WAV / OGG / M4A)
                </label>
                <input type="file" name="audio_file" id="bel-audio-file" accept=".mp3,.wav,.ogg,.m4a"
                    class="w-full text-[11px] text-slate-600 file:mr-2 file:rounded-lg file:border-0 file:bg-indigo-600 file:px-3 file:py-1.5 file:text-xs file:font-bold file:text-white hover:file:bg-indigo-700">
                <div id="bel-audio-existing" class="mt-2 hidden items-center justify-between rounded-lg border border-emerald-200 bg-white px-2.5 py-1.5 text-[11px]">
                    <span class="font-semibold text-emerald-700"><i class="bi bi-check-circle-fill mr-1"></i> Audio kustom terpasang</span>
                    <button type="button" onclick="hapusAudioKustom()" class="font-bold text-rose-600 hover:underline">Hapus Audio</button>
                </div>
                <p class="mt-1 mb-0 text-[10px] text-slate-500">Maksimal 10 MB. Jika dikosongkan, sistem otomatis memutar nada sintesis HTML5 WAV yang dipilih.</p>
            </div>
            <div class="flex items-center justify-between border-t border-slate-100 pt-3">
                <label class="flex items-center gap-2 font-semibold text-slate-700">
                    <input type="checkbox" name="aktif" id="bel-aktif" value="1" checked class="rounded border-slate-300 text-indigo-600">
                    Jadwal Aktif
                </label>
                <div class="flex gap-2">
                    <button type="button" onclick="tutupModalBel()" class="rounded-xl border border-slate-200 px-3.5 py-2 font-bold text-slate-600 hover:bg-slate-50">Batal</button>
                    <button type="submit" class="rounded-xl bg-blue-600 px-4 py-2 font-bold text-white hover:bg-blue-700">Simpan Jadwal</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
const BEL_CSRF = @json(csrf_token());
const belWavCache = {};
let belAudioEl = null;

function belManager() {
    return {
        filterHari: 'all',
        search: '',
        cocokFilter(hari, nama) {
            const matchHari = this.filterHari === 'all' || String(hari) === String(this.filterHari);
            const q = (this.search || '').trim().toLowerCase();
            const matchText = q === '' || (nama || '').includes(q);
            return matchHari && matchText;
        },
    };
}

function getMasterVol() {
    const el = document.getElementById('master-volume');
    return el ? Number(el.value || 85) : 85;
}

setInterval(() => {
    const el = document.getElementById('bel-clock');
    if (el) el.textContent = new Date().toLocaleTimeString('id-ID', { hour12: false });
}, 1000);

function buatWavBel(nada) {
    if (belWavCache[nada]) return belWavCache[nada];
    const patterns = {
        chime: [[523.25, 0, 0.45], [659.25, 0.42, 0.45], [783.99, 0.84, 0.7], [1046.5, 1.35, 0.9]],
        classic: [[880, 0, 0.25], [880, 0.34, 0.25], [880, 0.68, 0.65]],
        soft: [[440, 0, 0.55], [554.37, 0.5, 0.6], [659.25, 1.0, 0.8]],
        urgent: [[987.77, 0, 0.2], [783.99, 0.22, 0.2], [987.77, 0.44, 0.2], [783.99, 0.66, 0.2], [987.77, 0.88, 0.45]],
    };
    const seq = patterns[nada] || patterns.chime;
    const sampleRate = 22050;
    const totalSec = Math.max(...seq.map(([, o, d]) => o + d)) + 0.15;
    const numSamples = Math.floor(sampleRate * totalSec);
    const buffer = new ArrayBuffer(44 + numSamples * 2);
    const view = new DataView(buffer);
    const writeStr = (off, s) => { for (let i = 0; i < s.length; i++) view.setUint8(off + i, s.charCodeAt(i)); };
    writeStr(0, 'RIFF');
    view.setUint32(4, 36 + numSamples * 2, true);
    writeStr(8, 'WAVE');
    writeStr(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * 2, true);
    view.setUint16(32, 2, true);
    view.setUint16(34, 16, true);
    writeStr(36, 'data');
    view.setUint32(40, numSamples * 2, true);
    for (let i = 0; i < numSamples; i++) {
        const t = i / sampleRate;
        let sample = 0;
        for (const [freq, off, dur] of seq) {
            if (t >= off && t < off + dur) {
                const lt = t - off;
                const env = Math.min(1, lt / 0.015) * Math.exp(-3.0 * (lt / dur));
                // Tambah harmonik lembut agar terdengar seperti lonceng sekolah
                sample += (Math.sin(2 * Math.PI * freq * lt) * 0.72 + Math.sin(4 * Math.PI * freq * lt) * 0.22 + Math.sin(6 * Math.PI * freq * lt) * 0.06) * env * 0.55;
            }
        }
        view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, sample)) * 32767, true);
    }
    const url = URL.createObjectURL(new Blob([buffer], { type: 'audio/wav' }));
    belWavCache[nada] = url;
    return url;
}

function bunyikanBel(nada, audioUrl = null, volumePct = 85) {
    try {
        belAudioEl = belAudioEl || new Audio();
        belAudioEl.pause();
        belAudioEl.src = audioUrl || buatWavBel(nada || 'chime');
        belAudioEl.volume = Math.max(0.1, Math.min(1, Number(volumePct || 85) / 100));
        belAudioEl.currentTime = 0;
        const p = belAudioEl.play();
        if (p && typeof p.catch === 'function') {
            p.catch(() => {
                if (window.Swal) {
                    Swal.fire('Audio Diblokir', 'Klik area halaman sekali lalu tekan tombol putar kembali.', 'info');
                }
            });
        }
    } catch (e) {}
}

function hentikanBel() {
    if (belAudioEl) {
        belAudioEl.pause();
        belAudioEl.currentTime = 0;
    }
}

function bukaModalBel() {
    document.getElementById('modal-bel-title').textContent = 'Tambah Jadwal Bel';
    document.getElementById('form-bel').reset();
    document.getElementById('bel-id').value = '';
    document.getElementById('bel-volume').value = '85';
    document.getElementById('bel-vol-label').textContent = '85';
    document.getElementById('bel-aktif').checked = true;
    const ex = document.getElementById('bel-audio-existing');
    ex.classList.add('hidden'); ex.classList.remove('flex');
    const m = document.getElementById('modal-bel');
    m.classList.remove('hidden'); m.classList.add('flex');
}

function editBel(b) {
    document.getElementById('modal-bel-title').textContent = 'Edit Jadwal Bel';
    document.getElementById('bel-id').value = b.id || '';
    document.getElementById('bel-nama').value = b.nama || '';
    document.getElementById('bel-jam').value = (b.jam || '').slice(0, 5);
    document.getElementById('bel-hari').value = String(b.hari ?? 0);
    document.getElementById('bel-jenis').value = b.jenis || 'ganti_jam';
    document.getElementById('bel-nada').value = b.nada || 'chime';
    document.getElementById('bel-volume').value = String(b.volume ?? 85);
    document.getElementById('bel-vol-label').textContent = String(b.volume ?? 85);
    document.getElementById('bel-keterangan').value = b.keterangan || '';
    document.getElementById('bel-pesan-tts').value = b.pesan_tts || '';
    document.getElementById('bel-audio-file').value = '';
    document.getElementById('bel-aktif').checked = Number(b.aktif ?? 1) === 1;
    const ex = document.getElementById('bel-audio-existing');
    if (b.audio_url) {
        ex.classList.remove('hidden'); ex.classList.add('flex');
    } else {
        ex.classList.add('hidden'); ex.classList.remove('flex');
    }
    const m = document.getElementById('modal-bel');
    m.classList.remove('hidden'); m.classList.add('flex');
}

function tutupModalBel() {
    const m = document.getElementById('modal-bel');
    m.classList.add('hidden'); m.classList.remove('flex');
}

async function simpanBel(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('_token', BEL_CSRF);
    if (!document.getElementById('bel-aktif').checked) fd.set('aktif', '0');
    const res = await fetch('{{ url('admin/bel/store') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    if (res.ok && json && json.status) {
        window.location.reload();
    } else if (window.Swal) {
        Swal.fire('Gagal', (json && json.message) || 'Gagal menyimpan jadwal bel.', 'error');
    } else {
        alert((json && json.message) || 'Gagal menyimpan jadwal bel.');
    }
}

async function hapusAudioKustom() {
    const id = document.getElementById('bel-id').value;
    if (!id || !confirm('Hapus audio kustom dan kembali ke nada sistem?')) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    const res = await fetch('{{ url('admin/bel') }}/' + id + '/hapus-audio', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (res.ok) window.location.reload();
}

async function toggleBel(id) {
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    const res = await fetch('{{ url('admin/bel') }}/' + id + '/toggle', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (res.ok) window.location.reload();
}

async function hapusBel(id) {
    if (!confirm('Hapus jadwal bel ini?')) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    const res = await fetch('{{ url('admin/bel') }}/' + id + '/delete', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (res.ok) window.location.reload();
}

function isiNamaOtomatis(jenis) {
    const input = document.getElementById('bel-nama');
    if (input && input.value.trim() === '') {
        const namaDefault = {
            masuk: 'Bel Masuk',
            upacara: 'Upacara Bendera',
            ganti_jam: 'Ganti Jam',
            istirahat: 'Waktu Istirahat',
            pulang: 'Bel Pulang',
            lainnya: '',
        };
        input.value = namaDefault[jenis] || '';
    }
}

async function sinkronBelDariJadwal(replace) {
    const pesan = replace
        ? 'PERINGATAN: Semua jadwal bel yang ada sekarang (termasuk audio kustom) akan dihapus, lalu dibuat ulang dari jadwal pelajaran KBM aktif. Lanjutkan?'
        : 'Sinkronkan jadwal bel otomatis dari jadwal pelajaran KBM aktif? Jadwal yang sudah ada tidak dihapus.';
    if (!confirm(pesan)) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    fd.append('replace', replace ? '1' : '0');
    const res = await fetch('{{ url('admin/bel/generate') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    if (window.Swal) {
        Swal.fire({ icon: (res.ok && json && json.status) ? 'success' : 'error', title: 'Sinkronisasi Bel', text: (json && json.message) || 'Selesai' })
            .then(() => { if (res.ok && json && json.status) window.location.reload(); });
    } else {
        alert((json && json.message) || 'Selesai');
        if (res.ok && json && json.status) window.location.reload();
    }
}

function bukaModalAudioManual() {
    const m = document.getElementById('modal-audio-manual');
    m.classList.remove('hidden'); m.classList.add('flex');
}

function tutupModalAudioManual() {
    const m = document.getElementById('modal-audio-manual');
    m.classList.add('hidden'); m.classList.remove('flex');
}

async function simpanAudioManual(e, key) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('_token', BEL_CSRF);
    fd.set('key', key);
    const res = await fetch('{{ url('admin/bel/manual-audio/save') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    if (res.ok && json && json.status) {
        if (window.Swal) {
            Swal.fire({ icon: 'success', title: 'Tersimpan', text: json.message }).then(() => window.location.reload());
        } else {
            alert(json.message); window.location.reload();
        }
    } else if (window.Swal) {
        Swal.fire('Gagal', (json && json.message) || 'Gagal menyimpan audio manual.', 'error');
    } else {
        alert((json && json.message) || 'Gagal menyimpan audio manual.');
    }
}

async function resetAudioManual(key) {
    if (!confirm('Hapus file audio kustom untuk preset ini dan kembali ke nada bawaan sistem?')) return;
    const fd = new FormData();
    fd.append('_token', BEL_CSRF);
    fd.append('key', key);
    const res = await fetch('{{ url('admin/bel/manual-audio/reset') }}', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const json = await res.json().catch(() => null);
    if (res.ok && json && json.status) {
        window.location.reload();
    } else {
        alert((json && json.message) || 'Gagal mereset audio manual.');
    }
}
</script>
@endsection
