@extends('layouts.main')

@section('content')

@php
    $periodeRows = $periode_list ?? [];
    $periodeAktifRow = collect($periodeRows)->firstWhere('status', 'aktif');
    $labelPeriodeAktif = $periodeAktifRow
        ? ($periodeAktifRow->nama_periode ?: trim(($periodeAktifRow->tahun_mulai ?? '') . ' / ' . ($periodeAktifRow->tahun_selesai ?? ''), ' /'))
        : null;

    $labelClass = 'mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-700';
    $inputClass = 'w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm transition-all outline-hidden focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20';
    $btnPrimary = 'inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-xs shadow-blue-500/20 transition-colors hover:bg-blue-700 disabled:opacity-60';
    $btnSecondary = 'inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-600 shadow-xs transition-colors hover:bg-slate-50';
@endphp

<div class="px-4 pt-4 md:px-6 md:pt-6">
    <x-ui.page-header
        :title="$judul ?? 'Masa Bakti OSIS'"
        icon="bi-calendar-check-fill"
        tone="blue"
        :subtitle="count($periodeRows) . ' masa bakti terdaftar' . ($labelPeriodeAktif ? ' · aktif: ' . $labelPeriodeAktif : '')"
        :crumbs="['Presensi Siswa', 'Kartu Anggota OSIS', 'Masa Bakti']">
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
        'active' => 'periode',
        'badge_periode' => count($periodeRows),
    ])

    <!-- Form Tambah Periode -->
    <x-ui.card title="Tambah Masa Bakti OSIS" icon="bi-plus-lg" tone="blue"
        subtitle="Satu masa bakti aktif dalam satu waktu — yang lain otomatis nonaktif">
        <form method="post" action="{{ route('admin.osis.periode.store') }}" data-osis-ajax>
            @csrf
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-12">
                <div class="lg:col-span-4">
                    <label for="periode-nama" class="{{ $labelClass }}">Nama Periode</label>
                    <input type="text" id="periode-nama" name="nama_periode" class="{{ $inputClass }}"
                        placeholder="mis. Bakti 2025/2026" maxlength="100" autocomplete="off">
                </div>
                <div class="lg:col-span-2">
                    <label for="periode-tahun-mulai" class="{{ $labelClass }}">Tahun Mulai <span class="text-rose-500">*</span></label>
                    <input type="text" id="periode-tahun-mulai" name="tahun_mulai" class="{{ $inputClass }}"
                        placeholder="2025" required maxlength="9" inputmode="numeric" autocomplete="off">
                </div>
                <div class="lg:col-span-2">
                    <label for="periode-tahun-selesai" class="{{ $labelClass }}">Tahun Selesai <span class="text-rose-500">*</span></label>
                    <input type="text" id="periode-tahun-selesai" name="tahun_selesai" class="{{ $inputClass }}"
                        placeholder="2026" required maxlength="9" inputmode="numeric" autocomplete="off">
                </div>
                <div class="lg:col-span-2">
                    <label for="periode-tgl-mulai" class="{{ $labelClass }}">Tgl Mulai</label>
                    <input type="date" id="periode-tgl-mulai" name="tanggal_mulai" class="{{ $inputClass }}">
                </div>
                <div class="lg:col-span-2">
                    <label for="periode-tgl-selesai" class="{{ $labelClass }}">Tgl Selesai</label>
                    <input type="date" id="periode-tgl-selesai" name="tanggal_selesai" class="{{ $inputClass }}">
                </div>

                <div class="lg:col-span-3">
                    <label for="periode-pembina" class="{{ $labelClass }}">Pembina OSIS</label>
                    <input type="text" id="periode-pembina" name="pembina" class="{{ $inputClass }}"
                        placeholder="Nama pembina" maxlength="100" autocomplete="off">
                </div>
                <div class="lg:col-span-3">
                    <label for="periode-nip" class="{{ $labelClass }}">NIP Pembina</label>
                    <input type="text" id="periode-nip" name="nip_pembina" class="{{ $inputClass }}"
                        placeholder="NIP" maxlength="50" autocomplete="off">
                </div>
                <div class="lg:col-span-3">
                    <label for="periode-ketua" class="{{ $labelClass }}">Ketua Umum</label>
                    <input type="text" id="periode-ketua" name="ketua_umum" class="{{ $inputClass }}"
                        placeholder="Nama ketua umum" maxlength="100" autocomplete="off">
                </div>
                <div class="lg:col-span-3">
                    <label for="periode-status" class="{{ $labelClass }}">Status</label>
                    <select id="periode-status" name="status" class="{{ $inputClass }}">
                        <option value="aktif">Aktif</option>
                        <option value="nonaktif">Nonaktif</option>
                    </select>
                </div>

                <div class="sm:col-span-2 lg:col-span-12">
                    <label for="periode-motto" class="{{ $labelClass }}">Motto / Visi OSIS</label>
                    <input type="text" id="periode-motto" name="motto" class="{{ $inputClass }}"
                        placeholder="Motto OSIS periode ini" maxlength="255" autocomplete="off">
                </div>
            </div>

            <div class="mt-5 flex justify-end border-t border-slate-100 pt-4">
                <button type="submit" class="{{ $btnPrimary }}">
                    <i class="bi bi-save"></i> Simpan Periode
                </button>
            </div>
        </form>
    </x-ui.card>

    <!-- Daftar Periode -->
    @if (empty($periodeRows))
        <x-ui.card>
            <x-ui.empty icon="bi-calendar-x" title="Belum ada masa bakti"
                description="Tambahkan periode bakti OSIS pada formulir di atas agar anggota dapat dikelola per kepengurusan." />
        </x-ui.card>
    @else
        <div class="space-y-3">
            @foreach ($periodeRows as $p)
                @php
                    $isAktif = ($p->status ?? '') === 'aktif';
                    $labelPeriode = $p->nama_periode ?: trim(($p->tahun_mulai ?? '') . ' / ' . ($p->tahun_selesai ?? ''), ' /');
                    $labelNamaKartu = trim(($p->nama_periode ?? '') . ' ' . ($p->tahun_mulai ?? '') . ' ' . ($p->tahun_selesai ?? ''));
                @endphp
                <div class="flex flex-col gap-4 rounded-2xl border bg-white p-4 shadow-xs transition-colors sm:flex-row sm:items-center sm:p-5 {{ $isAktif ? 'border-emerald-200 ring-4 ring-emerald-500/10' : 'border-slate-200/80' }}">
                    <div class="flex h-16 w-16 shrink-0 flex-col items-center justify-center rounded-xl bg-blue-600 text-white shadow-xs">
                        <span class="text-[10px] font-bold opacity-80">{{ $p->tahun_mulai ?: '--' }}</span>
                        <span class="text-base font-extrabold leading-none">{{ $p->tahun_selesai ? substr((string) $p->tahun_selesai, -2) : '--' }}</span>
                    </div>

                    <div class="min-w-0 flex-1">
                        <h3 class="m-0 truncate text-sm font-bold text-slate-800">
                            {{ $labelPeriode }}
                            @if (! empty($p->motto))
                                <span class="ml-1 text-xs font-medium italic text-slate-400">&ldquo;{{ $p->motto }}&rdquo;</span>
                            @endif
                        </h3>
                        <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                            @if (! empty($p->pembina))
                                <span><strong class="font-semibold text-slate-600">Pembina:</strong> {{ $p->pembina }}@if (! empty($p->nip_pembina)) <span class="font-mono text-[11px] text-slate-400">(NIP {{ $p->nip_pembina }})</span> @endif</span>
                            @endif
                            @if (! empty($p->ketua_umum))
                                <span><strong class="font-semibold text-slate-600">Ketua Umum:</strong> {{ $p->ketua_umum }}</span>
                            @endif
                            <span class="inline-flex items-center gap-1">
                                <i class="bi bi-calendar3 text-slate-400"></i>
                                {{ ! empty($p->tanggal_mulai) ? \Carbon\Carbon::parse($p->tanggal_mulai)->format('d/m/Y') : '?' }}
                                &rarr;
                                {{ ! empty($p->tanggal_selesai) ? \Carbon\Carbon::parse($p->tanggal_selesai)->format('d/m/Y') : '?' }}
                            </span>
                        </div>
                    </div>

                    <span class="inline-flex w-fit shrink-0 items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $isAktif ? 'border-emerald-100 bg-emerald-50 text-emerald-700' : 'border-rose-100 bg-rose-50 text-rose-700' }}">
                        <i class="bi {{ $isAktif ? 'bi-check-circle-fill' : 'bi-x-circle-fill' }} text-[9px]"></i> {{ $isAktif ? 'Aktif' : 'Nonaktif' }}
                    </span>

                    <div class="flex shrink-0 items-center gap-1">
                        @unless ($isAktif)
                            <form method="post" action="{{ route('admin.osis.periode.update', $p->id_periode) }}" data-osis-ajax class="inline">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="status" value="aktif">
                                <input type="hidden" name="nama_periode" value="{{ $p->nama_periode ?? '' }}">
                                <input type="hidden" name="tahun_mulai" value="{{ $p->tahun_mulai ?? '' }}">
                                <input type="hidden" name="tahun_selesai" value="{{ $p->tahun_selesai ?? '' }}">
                                <input type="hidden" name="tanggal_mulai" value="{{ $p->tanggal_mulai ?? '' }}">
                                <input type="hidden" name="tanggal_selesai" value="{{ $p->tanggal_selesai ?? '' }}">
                                <input type="hidden" name="pembina" value="{{ $p->pembina ?? '' }}">
                                <input type="hidden" name="nip_pembina" value="{{ $p->nip_pembina ?? '' }}">
                                <input type="hidden" name="ketua_umum" value="{{ $p->ketua_umum ?? '' }}">
                                <input type="hidden" name="motto" value="{{ $p->motto ?? '' }}">
                                <button type="submit" title="Aktifkan periode ini"
                                    class="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-50 px-2.5 text-[11px] font-bold text-emerald-700 shadow-xs transition-colors hover:bg-emerald-100 disabled:opacity-60">
                                    <i class="bi bi-check-circle-fill text-xs"></i> Aktifkan
                                </button>
                            </form>
                        @endunless
                        <button type="button" title="Edit" onclick="editPeriode(@js($p))"
                            class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600 shadow-xs transition-colors hover:bg-blue-100">
                            <i class="bi bi-pencil text-sm"></i>
                        </button>
                        <form method="post" action="{{ route('admin.osis.periode.destroy', $p->id_periode) }}"
                            data-osis-delete data-nama="{{ $labelNamaKartu ?: $labelPeriode }}" class="inline">
                            @csrf
                            @method('DELETE')
                            <button type="submit" title="Hapus"
                                class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-rose-50 text-rose-600 shadow-xs transition-colors hover:bg-rose-100">
                                <i class="bi bi-trash3 text-sm"></i>
                            </button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>

<!-- Modal Edit Periode -->
<x-ui.modal id="modalEditPeriode" title="Edit Masa Bakti" icon="bi-calendar-check-fill" tone="blue" size="max-w-2xl">
    <form id="formEditPeriode" method="post" action="" data-osis-ajax class="flex min-h-0 flex-col">
        @csrf
        @method('PUT')

        <div class="overflow-y-auto p-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="ep-nama" class="{{ $labelClass }}">Nama Periode</label>
                    <input type="text" id="ep-nama" name="nama_periode" class="{{ $inputClass }}" maxlength="100" autocomplete="off">
                </div>
                <div>
                    <label for="ep-tm" class="{{ $labelClass }}">Tahun Mulai <span class="text-rose-500">*</span></label>
                    <input type="text" id="ep-tm" name="tahun_mulai" class="{{ $inputClass }}" required maxlength="9" inputmode="numeric" autocomplete="off">
                </div>
                <div>
                    <label for="ep-ts" class="{{ $labelClass }}">Tahun Selesai <span class="text-rose-500">*</span></label>
                    <input type="text" id="ep-ts" name="tahun_selesai" class="{{ $inputClass }}" required maxlength="9" inputmode="numeric" autocomplete="off">
                </div>
                <div>
                    <label for="ep-dm" class="{{ $labelClass }}">Tgl Mulai</label>
                    <input type="date" id="ep-dm" name="tanggal_mulai" class="{{ $inputClass }}">
                </div>
                <div>
                    <label for="ep-ds" class="{{ $labelClass }}">Tgl Selesai</label>
                    <input type="date" id="ep-ds" name="tanggal_selesai" class="{{ $inputClass }}">
                </div>
                <div>
                    <label for="ep-pembina" class="{{ $labelClass }}">Pembina OSIS</label>
                    <input type="text" id="ep-pembina" name="pembina" class="{{ $inputClass }}" maxlength="100" autocomplete="off">
                </div>
                <div>
                    <label for="ep-nip" class="{{ $labelClass }}">NIP Pembina</label>
                    <input type="text" id="ep-nip" name="nip_pembina" class="{{ $inputClass }}" maxlength="50" autocomplete="off">
                </div>
                <div>
                    <label for="ep-ketua" class="{{ $labelClass }}">Ketua Umum</label>
                    <input type="text" id="ep-ketua" name="ketua_umum" class="{{ $inputClass }}" maxlength="100" autocomplete="off">
                </div>
                <div>
                    <label for="ep-status" class="{{ $labelClass }}">Status</label>
                    <select id="ep-status" name="status" class="{{ $inputClass }}">
                        <option value="aktif">Aktif</option>
                        <option value="nonaktif">Nonaktif</option>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label for="ep-motto" class="{{ $labelClass }}">Motto / Visi OSIS</label>
                    <input type="text" id="ep-motto" name="motto" class="{{ $inputClass }}" maxlength="255" autocomplete="off">
                </div>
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
function editPeriode(data) {
    document.getElementById('formEditPeriode').action = '{{ url('admin/osis/periode') }}/' + data.id_periode;
    document.getElementById('ep-nama').value = data.nama_periode || '';
    document.getElementById('ep-tm').value = data.tahun_mulai || '';
    document.getElementById('ep-ts').value = data.tahun_selesai || '';
    document.getElementById('ep-dm').value = data.tanggal_mulai || '';
    document.getElementById('ep-ds').value = data.tanggal_selesai || '';
    document.getElementById('ep-pembina').value = data.pembina || '';
    document.getElementById('ep-nip').value = data.nip_pembina || '';
    document.getElementById('ep-ketua').value = data.ketua_umum || '';
    document.getElementById('ep-status').value = data.status || 'aktif';
    document.getElementById('ep-motto').value = data.motto || '';

    if (window.Alpine && window.Alpine.store('modals')) {
        window.Alpine.store('modals').open('#modalEditPeriode');
    }
}
</script>
@endsection
