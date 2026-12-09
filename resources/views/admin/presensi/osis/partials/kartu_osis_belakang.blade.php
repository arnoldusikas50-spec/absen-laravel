<?php
// Partial sisi BELAKANG kartu anggota OSIS portrait (CR80 54×85.6mm).
// Mengikuti pola kartu_dp_belakang kartu siswa: header biru, ombak tipis +
// garis emas, watermark logo, tabel data anggota, pil hak & kewajiban,
// barcode, pengesahan Pembina OSIS, dan ombak bawah dengan motto OSIS.
/** @var object $k */
$siswa = $k->siswa;
$tglPengesahan = \Carbon\Carbon::now()->locale('id')->isoFormat('D MMMM Y');
$periode = $k->anggota->nama_periode ?? ($k->periode_nama ?? '');
$motto = $k->motto ?? 'Belajar, Berprestasi, Berakhlak Mulia';
$pembina = $periode_aktif->pembina ?? $setting->kepsek ?? 'Pembina OSIS';
$nipPembina = $periode_aktif->nip_pembina ?? $setting->nip ?? '-';
$barcodeVal = $siswa->qr_value;
?>
<div class="card-dp card-dp-back card-osis">
    <!-- Kop: judul sisi belakang -->
    <div class="dp-back-header osis-back-header">
        <h4 class="dp-back-title">DATA ANGGOTA OSIS</h4>
    </div>
    <!-- Dekorasi: ombak biru muda + garis emas, menjorok tipis di bawah header -->
    <svg class="dp-wave-top dp-wave-top-back" viewBox="0 0 204 14" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0,0 L204,0 L204,2 C160,11 108,3 64,8 C38,11 16,12 0,13.5 Z" fill="#8ecbf5"/>
        <path d="M0,0 L204,0 L204,1 C156,8 100,1.5 56,6 C30,9 12,9.5 0,11" fill="none" stroke="#f0b429" stroke-width="2.5"/>
    </svg>

    <!-- Watermark -->
    <div class="dp-back-watermark">
        <img src="{{ $logo_url }}" alt="Watermark" onerror="this.src='{{ asset('assets/img/logo.png') }}'">
    </div>

    <div class="dp-back-body">
        <!-- Data Anggota -->
        <table class="dp-info-table">
            <tr>
                <td class="dp-lbl">Nama</td>
                <td class="dp-sep">:</td>
                <td class="dp-val" title="{{ $siswa->nama }}">{{ $siswa->nama }}</td>
            </tr>
            <tr>
                <td class="dp-lbl">Jabatan</td>
                <td class="dp-sep">:</td>
                <td class="dp-val" title="{{ $k->jabatan ?? 'Anggota' }}">{{ $k->jabatan ?? 'Anggota' }}</td>
            </tr>
            <tr>
                <td class="dp-lbl">No. Anggota</td>
                <td class="dp-sep">:</td>
                <td class="dp-val">{{ $k->no_anggota ?? '-' }}</td>
            </tr>
            <tr>
                <td class="dp-lbl">Periode</td>
                <td class="dp-sep">:</td>
                <td class="dp-val">{{ $periode !== '' ? $periode : '-' }}</td>
            </tr>
            <tr>
                <td class="dp-lbl">TTL</td>
                <td class="dp-sep">:</td>
                <td class="dp-val ttl-wrap" title="{{ $k->ttl ?? '-' }}">{{ $k->ttl ?? '-' }}</td>
            </tr>
        </table>

        <!-- Garis biru -->
        <div class="dp-info-divider"></div>

        <!-- Hak & Kewajiban -->
        <div class="dp-rules-section">
            <div class="dp-rules-pill">HAK &amp; KEWAJIBAN ANGGOTA</div>
            <div class="dp-rules-list">
                <div class="dp-rule-item">
                    <span class="dp-rule-num">1.</span>
                    <span class="dp-rule-text">Mematuhi AD/ART OSIS dan tata tertib sekolah.</span>
                </div>
                <div class="dp-rule-item">
                    <span class="dp-rule-num">2.</span>
                    <span class="dp-rule-text">Aktif mengikuti kegiatan OSIS dan rapat pengurus.</span>
                </div>
                <div class="dp-rule-item">
                    <span class="dp-rule-num">3.</span>
                    <span class="dp-rule-text">Menjaga nama baik OSIS dan sekolah.</span>
                </div>
                <div class="dp-rule-item">
                    <span class="dp-rule-num">4.</span>
                    <span class="dp-rule-text">Wajib membawa kartu saat kegiatan OSIS.</span>
                </div>
            </div>
        </div>

        <!-- Pengesahan Pembina OSIS (tata tengah khas kartu portrait) -->
        <div class="dp-sign">
            <div class="dp-sign-date">{{ $setting->kota ?? 'Kupang' }}, {{ $tglPengesahan }}</div>
            <div class="dp-sign-area">
                @if (! empty($stampel_url))
                    <img class="dp-sign-stamp" src="{{ $stampel_url }}" alt="Cap Sekolah">
                @endif
                <div class="dp-sign-role">Pembina OSIS,</div>
                <div class="dp-sign-name">{{ $pembina }}</div>
                <div class="dp-sign-nip">NIP. {{ $nipPembina }}</div>
            </div>
        </div>

        <!-- Barcode -->
        <div class="dp-barcode-wrap">
            <svg class="barcode-svg dp-barcode-svg" data-barcode="{{ $barcodeVal }}"></svg>
            <span class="dp-barcode-text">{{ $barcodeVal }}</span>
        </div>
    </div>

    <!-- Ombak bawah + motto OSIS -->
    <div class="dp-back-footer-wave-wrap">
        <svg class="dp-back-footer-wave" viewBox="0 0 204 30" preserveAspectRatio="none" aria-hidden="true">
            <path d="M0,10 C50,0 120,2 204,10 L204,30 L0,30 Z" fill="#0b3d91"/>
            <path d="M0,9 C50,-1 120,1 204,9" fill="none" stroke="#f0b429" stroke-width="2.5"/>
        </svg>
        <div class="dp-footer-motto" title="{{ $motto }}">{{ $motto }}</div>
    </div>
</div>
