{{--
    Navigasi sub-modul Kartu Anggota OSIS (tab gaya proyek: pill bg-slate-100).

    @param string $active  anggota | jabatan | periode | cetak
    @param int|null $badge_anggota   opsional, badge jumlah di tab Anggota
    @param int|null $badge_jabatan   opsional, badge jumlah di tab Struktur Jabatan
    @param int|null $badge_periode   opsional, badge jumlah di tab Masa Bakti
--}}
@php
    $osisNavItems = [
        ['key' => 'anggota', 'label' => 'Anggota', 'icon' => 'bi-people-fill', 'url' => route('admin.osis.index'), 'badge' => $badge_anggota ?? null],
        ['key' => 'jabatan', 'label' => 'Struktur Jabatan', 'icon' => 'bi-diagram-3', 'url' => route('admin.osis.jabatan'), 'badge' => $badge_jabatan ?? null],
        ['key' => 'periode', 'label' => 'Masa Bakti', 'icon' => 'bi-calendar-check-fill', 'url' => route('admin.osis.periode'), 'badge' => $badge_periode ?? null],
        ['key' => 'cetak', 'label' => 'Cetak Kartu', 'icon' => 'bi-printer-fill', 'url' => route('admin.osis.cetak'), 'badge' => null],
    ];
@endphp

<nav aria-label="Sub menu Kartu Anggota OSIS">
    <div class="flex w-fit max-w-full items-center gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1">
        @foreach ($osisNavItems as $item)
            @php $isActive = ($active ?? '') === $item['key']; @endphp
            <a href="{{ $item['url'] }}" @if ($isActive) aria-current="page" @endif
                class="flex items-center gap-2 whitespace-nowrap rounded-lg px-4 py-2.5 text-sm font-semibold no-underline transition-colors {{ $isActive ? 'bg-white text-blue-600 shadow-sm' : 'text-slate-500 hover:text-slate-700' }}">
                <i class="bi {{ $item['icon'] }} {{ $isActive ? 'text-blue-500' : 'text-slate-400' }}"></i>
                {{ $item['label'] }}
                @if ($item['badge'] !== null)
                    <span class="inline-flex h-[18px] min-w-[18px] items-center justify-center rounded-full px-1 text-[10px] font-extrabold {{ $isActive ? 'bg-blue-100 text-blue-700' : 'bg-slate-200/80 text-slate-600' }}">{{ $item['badge'] }}</span>
                @endif
            </a>
        @endforeach
    </div>
</nav>
