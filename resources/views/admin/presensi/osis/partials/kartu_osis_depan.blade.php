<?php
// Partial sisi DEPAN kartu anggota OSIS portrait (CR80 54×85.6mm).
// Desain mengikuti referensi kartu anggota: strip putih kiri dengan teks
// periode vertikal, tepi sobek ke latar biru, logo+nama sekolah kecil di
// kanan atas, judul ANGGOTA/OSIS besar, foto di tengah, pill jabatan,
// pita nama biru-emas di bagian bawah.
// Nomor anggota dan NISN hanya tercantum di sisi belakang kartu.
/** @var object $k */
$siswa = $k->siswa;
$jabatan = $k->jabatan ?? 'Anggota';

// Teks periode vertikal: utamakan rentang tahun masa bakti aktif.
$periodeVertikal = '';
if (! empty($periode_aktif->tahun_mulai) && ! empty($periode_aktif->tahun_selesai)) {
    $periodeVertikal = $periode_aktif->tahun_mulai . ' - ' . $periode_aktif->tahun_selesai;
} elseif (! empty($k->periode_nama)) {
    $periodeVertikal = $k->periode_nama;
}

// Nama untuk pita bawah: kata pertama miring, sisanya tegas kapital.
$pecahNama = preg_split('/\s+/', trim((string) $siswa->nama)) ?: [];
$namaDepan = $pecahNama[0] ?? '';
$sisaNama = count($pecahNama) > 1 ? implode(' ', array_slice($pecahNama, 1)) : '';
$namaBelakang = $sisaNama !== '' ? strtoupper($sisaNama) : strtoupper($namaDepan);
if ($sisaNama === '') {
    $namaDepan = '';
}
$panjangTotal = mb_strlen(trim($namaDepan . ' ' . $namaBelakang));
$ukuranBelakang = $panjangTotal <= 16 ? '17px' : ($panjangTotal <= 22 ? '15px' : ($panjangTotal <= 28 ? '12.5px' : '11px'));

// Nama sekolah di kanan atas dibagi dua baris yang seimbang panjangnya
// (mis. "SMA NEGERI 1" / "AMFOANG TIMUR"), bukan terpotong asal di batas
// lebar. Nama pendek atau satu kata tetap satu baris.
$namaSekolah = trim((string) ($setting->sekolah ?? ''));
if ($namaSekolah === '') {
    $namaSekolah = 'SEKOLAH';
}
$barisSekolah = [$namaSekolah];
$kataSekolah = preg_split('/\s+/', $namaSekolah) ?: [];
if (count($kataSekolah) >= 2 && mb_strlen($namaSekolah) > 13) {
    $totalKata = array_sum(array_map(static fn (string $w): int => mb_strlen($w), $kataSekolah));
    $splitDi = 1;
    $selisihTerkecil = PHP_INT_MAX;
    $terkumpul = 0;
    for ($i = 0; $i < count($kataSekolah) - 1; $i++) {
        $terkumpul += mb_strlen($kataSekolah[$i]);
        $selisih = abs(($totalKata - $terkumpul) - $terkumpul);
        if ($selisih < $selisihTerkecil) {
            $selisihTerkecil = $selisih;
            $splitDi = $i + 1;
        }
    }
    $barisSekolah = [
        implode(' ', array_slice($kataSekolah, 0, $splitDi)),
        implode(' ', array_slice($kataSekolah, $splitDi)),
    ];
}
?>
<div class="card-dp card-dp-front card-osis osis-front">
    <!-- Latar biru dengan tepi sobek -->
    <div class="osis-front-bg"></div>

    <!-- Teks periode vertikal di strip kiri -->
    @if ($periodeVertikal !== '')
        <div class="osis-front-period">PERIODE {{ $periodeVertikal }}</div>
    @endif

    <!-- Logo + nama sekolah kecil di kanan atas (dua baris seimbang) -->
    <div class="osis-front-school">
        <img src="{{ $logo_url }}" alt="Logo" onerror="this.src='{{ asset('assets/img/logo.png') }}'">
        <span class="osis-front-school-name" title="{{ $namaSekolah }}">@foreach ($barisSekolah as $baris)<span class="osis-front-school-line">{{ $baris }}</span>@endforeach</span>
    </div>

    <!-- Judul ANGGOTA OSIS -->
    <div class="osis-front-head">
        <div class="osis-front-anggota">ANGGOTA</div>
        <div class="osis-front-osis">OSIS</div>
    </div>

    <!-- Pill jabatan menempel di tepi atas foto -->
    <div class="osis-front-pill" title="{{ $jabatan }}">{{ $jabatan }}</div>

    <!-- Foto anggota -->
    <div class="osis-front-photo">
        <img src="{{ $siswa->foto_url }}" alt="{{ $siswa->nama }}" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
        <div class="osis-front-photo-placeholder" style="display:none;"><i class="bi bi-person-fill"></i></div>
    </div>

    <!-- Pita nama biru dengan aksen emas -->
    <div class="osis-ribbon-wrap">
        <div class="osis-ribbon">
            @if ($namaDepan !== '')
                <div class="osis-ribbon-first">{{ $namaDepan }}</div>
            @endif
            <div class="osis-ribbon-surname" style="--surname-size: {{ $ukuranBelakang }};" title="{{ $siswa->nama }}">{{ $namaBelakang }}</div>
        </div>
    </div>
</div>
