<?php
// Partial sisi BELAKANG kartu siswa landscape (CR80 85.6×54mm).
$isLaki = ($s->jenis_kelamin ?? 'L') === 'L';
$nisnClean = \App\Services\KartuSiswaFormatter::nomorSiswa($s);
$ttlClean = \App\Services\KartuSiswaFormatter::ttl($s);
$barcodeVal = $s->qr_value;
$tglPengesahan = \Carbon\Carbon::now()->locale('id')->isoFormat('D MMMM Y');
?>
<div class="card-dl card-dl-back">
    <!-- Header Back -->
    <div class="dl-back-header">
        <div class="dl-back-title">DATA PESERTA DIDIK</div>
    </div>

    <!-- Body -->
    <div class="dl-back-body">
        <!-- Kolom Kiri: Identitas Siswa + Barcode -->
        <div class="dl-back-col-left">
            <div class="dl-back-section-title light">
                <i class="bi bi-person-fill"></i> IDENTITAS SISWA
            </div>
            <table class="dl-back-table">
                <tr>
                    <td class="b-lbl">NAMA</td>
                    <td class="b-sep">:</td>
                    <td class="b-val ttl-wrap" title="{{ $s->nama }}">{{ $s->nama }}</td>
                </tr>
                <tr>
                    <td class="b-lbl">JK</td>
                    <td class="b-sep">:</td>
                    <td class="b-val">{{ $isLaki ? 'Laki-laki' : 'Perempuan' }}</td>
                </tr>
                <tr>
                    <td class="b-lbl">TTL</td>
                    <td class="b-sep">:</td>
                    <td class="b-val ttl-wrap" title="{{ $ttlClean }}">{{ $ttlClean }}</td>
                </tr>
                <tr>
                    <td class="b-lbl">NISN</td>
                    <td class="b-sep">:</td>
                    <td class="b-val">{{ $nisnClean }}</td>
                </tr>
                <tr>
                    <td class="b-lbl">ALAMAT</td>
                    <td class="b-sep">:</td>
                    <td class="b-val ttl-wrap" title="{{ $s->alamat ?? '-' }}">{{ $s->alamat ?? '-' }}</td>
                </tr>
            </table>

            <div class="dl-barcode-box">
                <svg class="barcode-svg" data-barcode="{{ $barcodeVal }}"></svg>
                <span class="dl-barcode-text">{{ $barcodeVal }}</span>
            </div>
        </div>

        <!-- Kolom Kanan: Tata Tertib + Pengesahan -->
        <div class="dl-back-col-right">
            <div class="dl-back-rules-box">
                <div class="dl-back-section-title dark">
                    TATA TERTIB SISWA
                </div>
                <div class="dl-back-rules">
                    <div class="dl-rule-item">
                        <span class="dl-rule-num">1</span>
                        <span class="dl-rule-text">Wajib membawa kartu saat KBM & presensi.</span>
                    </div>
                    <div class="dl-rule-item">
                        <span class="dl-rule-num">2</span>
                        <span class="dl-rule-text">Menjepitkan identitas resmi siswa di sekolah.</span>
                    </div>
                    <div class="dl-rule-item">
                        <span class="dl-rule-num">3</span>
                        <span class="dl-rule-text">Jika kartu hilang, segera lapor ke sekolah.</span>
                    </div>
                    <div class="dl-rule-item">
                        <span class="dl-rule-num">4</span>
                        <span class="dl-rule-text">Kartu tidak boleh dipindahtangankan.</span>
                    </div>
                </div>
            </div>

            <!-- Pengesahan Kepala Sekolah -->
            <div class="dl-back-sign">
                <!-- Cap/Stempel sekolah: menempel di kiri area tanda tangan -->
                @if (!empty($stampel_url))
                    <img class="dl-back-stamp" src="{{ $stampel_url }}" alt="Cap Sekolah">
                @else
                    <div class="dl-back-stamp-fallback">
                        <img src="{{ $logo_url }}" alt="Logo" onerror="this.src='{{ asset('assets/img/logo.png') }}'">
                    </div>
                @endif
                <div class="dl-sign-meta">
                    {{ $setting->kota ?? 'Kupang' }}, {{ $tglPengesahan }}
                </div>
                <div class="dl-sign-role">Kepala Sekolah,</div>
                <div class="dl-sign-name">{{ $setting->kepsek ?? 'Kepala Sekolah' }}</div>
                <div class="dl-sign-nip">NIP. {{ $setting->nip ?? '-' }}</div>
            </div>
        </div>
    </div>

    <!-- Footer dengan ombak dan motto -->
    <div class="dl-back-footer">
        <svg class="dl-footer-wave" viewBox="0 0 324 22" preserveAspectRatio="none">
            <path d="M0,22 Q90,2 170,12 Q250,22 324,4 L324,22 Z" fill="#0c4a9c" />
            <path d="M0,22 Q100,8 180,16 Q260,22 324,8 L324,22 Z" fill="#fbbf24" />
        </svg>
        <div class="dl-footer-motto">Belajar, Berprestasi, Berakhlak Mulia</div>
    </div>
</div>
