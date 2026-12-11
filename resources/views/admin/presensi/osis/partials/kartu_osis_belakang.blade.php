<?php
// Partial sisi BELAKANG kartu anggota OSIS portrait (CR80 54×85.6mm).
// Satu tema dengan sisi depan "referensi": latar biru kusut dengan tepi
// sobek di kanan (strip putih dan teks vertikal), panel putih untuk data
// dan hak & kewajiban, pengesahan Pembina OSIS, serta kartu putih di dasar
// berisi QR absen (kiri) dan barcode No. Anggota (kanan).
/** @var object $k */
$siswa = $k->siswa;
$tglPengesahan = \Carbon\Carbon::now()->locale('id')->isoFormat('D MMMM Y');
$periode = $k->anggota->nama_periode ?? ($k->periode_nama ?? '');
$pembina = $periode_aktif->pembina ?? $setting->kepsek ?? 'Pembina OSIS';
$nipPembina = $periode_aktif->nip_pembina ?? $setting->nip ?? '-';
$qrAbsenVal = trim((string) ($siswa->qr_value ?? ''));
$barcodeVal = trim((string) ($siswa->barcode_value ?? ($k->no_anggota ?? $qrAbsenVal)));
?>
<div class="card-dp card-dp-back card-osis osis-back">
    <!-- Latar biru dengan tepi sobek di sisi kanan -->
    <div class="osis-back-bg"></div>
    <div class="osis-back-period">KARTU ANGGOTA OSIS</div>

    <!-- Judul -->
    <div class="osis-back-head">
        <div class="osis-back-title">DATA ANGGOTA</div>
        <div class="osis-back-title-bar"></div>
    </div>

    <!-- Panel identitas -->
    <div class="osis-back-panel">
        <div class="osis-back-panel-title">IDENTITAS ANGGOTA</div>
        <table class="osis-back-table">
            <tr>
                <td class="osis-back-lbl">Nama</td>
                <td class="osis-back-sep">:</td>
                <td class="osis-back-val" title="{{ $siswa->nama }}">{{ $siswa->nama }}</td>
            </tr>
            <tr>
                <td class="osis-back-lbl">Jabatan</td>
                <td class="osis-back-sep">:</td>
                <td class="osis-back-val" title="{{ $k->jabatan ?? 'Anggota' }}">{{ $k->jabatan ?? 'Anggota' }}</td>
            </tr>
            <tr>
                <td class="osis-back-lbl">No. Anggota</td>
                <td class="osis-back-sep">:</td>
                <td class="osis-back-val">{{ $k->no_anggota ?? '-' }}</td>
            </tr>
            <tr>
                <td class="osis-back-lbl">Periode</td>
                <td class="osis-back-sep">:</td>
                <td class="osis-back-val">{{ $periode !== '' ? $periode : '-' }}</td>
            </tr>
            <tr>
                <td class="osis-back-lbl">TTL</td>
                <td class="osis-back-sep">:</td>
                <td class="osis-back-val" title="{{ $k->ttl ?? '-' }}">{{ $k->ttl ?? '-' }}</td>
            </tr>
        </table>
    </div>

    <!-- Panel hak & kewajiban -->
    <div class="osis-back-panel">
        <div class="osis-back-panel-title">HAK &amp; KEWAJIBAN ANGGOTA</div>
        <div class="osis-back-rules">
            <div class="osis-back-rule">
                <span class="osis-back-rule-num">1</span>
                <span class="osis-back-rule-text">Mematuhi AD/ART OSIS dan tata tertib sekolah.</span>
            </div>
            <div class="osis-back-rule">
                <span class="osis-back-rule-num">2</span>
                <span class="osis-back-rule-text">Aktif mengikuti kegiatan OSIS dan rapat pengurus.</span>
            </div>
            <div class="osis-back-rule">
                <span class="osis-back-rule-num">3</span>
                <span class="osis-back-rule-text">Menjaga nama baik OSIS dan sekolah.</span>
            </div>
            <div class="osis-back-rule">
                <span class="osis-back-rule-num">4</span>
                <span class="osis-back-rule-text">Wajib membawa kartu saat kegiatan OSIS.</span>
            </div>
        </div>
    </div>

    <!-- Pengesahan Pembina OSIS -->
    <div class="osis-back-sign">
        <div class="osis-back-sign-meta">{{ $setting->kota ?? 'Kupang' }}, {{ $tglPengesahan }}</div>
        <div class="osis-back-sign-role">Pembina OSIS,</div>
        <div class="osis-back-sign-name">{{ $pembina }}</div>
        <div class="osis-back-sign-nip">NIP. {{ $nipPembina }}</div>
    </div>

    <!-- QR absen + barcode No. Anggota (dibedakan dengan label masing-masing) -->
    <div class="osis-back-scanbar">
        <div class="osis-back-qr">
            <div class="qr-print-box osis-back-qr-box" data-code="{{ $qrAbsenVal }}" data-size="256" role="img" aria-label="QR absen {{ $siswa->nama }}"></div>
            <span class="osis-back-qr-label">SCAN UNTUK ABSEN</span>
            <span class="osis-back-qr-code">{{ $qrAbsenVal !== '' ? $qrAbsenVal : '-' }}</span>
        </div>
        <div class="osis-back-scan-divider"></div>
        <div class="osis-back-barcode">
            <span class="osis-back-barcode-label">NO. ANGGOTA</span>
            <svg class="barcode-svg osis-back-barcode-svg" data-barcode="{{ $barcodeVal }}"></svg>
            <span class="osis-back-barcode-text">{{ $barcodeVal }}</span>
        </div>
    </div>
</div>
