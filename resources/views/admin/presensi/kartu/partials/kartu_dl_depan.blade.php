<?php
// Partial sisi DEPAN kartu siswa landscape (CR80 85.6×54mm).
// Dipakai bersama oleh tata letak lembar berdampingan, grid bolak-balik,
// dan cetak langsung ukuran KTP agar desainnya selalu identik.
$isLaki = ($s->jenis_kelamin ?? 'L') === 'L';
$nisnClean = \App\Services\KartuSiswaFormatter::nomorSiswa($s);
$ttlClean = \App\Services\KartuSiswaFormatter::ttl($s);
?>
<div class="card-dl card-dl-front">
    <!-- Header: logo + nama sekolah + aksen gelombang emas -->
    <div class="dl-header">
        <div class="dl-header-logo">
            <img src="{{ $logo_url }}" alt="Logo" onerror="this.src='{{ asset('assets/img/logo.png') }}'">
        </div>
        <div class="dl-header-divider"></div>
        <div class="dl-header-titles">
            <div class="dl-header-title">{{ $setting->sekolah ?? 'SMA NEGERI 2 AMFOANG TIMUR' }}</div>
            <div class="dl-header-subtitle">Kartu Siswa</div>
        </div>
        <svg class="dl-header-wave" viewBox="0 0 324 44" preserveAspectRatio="none">
            <path d="M0,0 L324,0 L324,20 Q260,44 180,28 Q100,12 0,30 Z" fill="rgba(255,255,255,0.10)" />
            <path d="M0,30 Q100,12 180,28 Q260,44 324,20 L324,44 L0,44 Z" fill="#fbbf24" />
            <path d="M0,34 Q90,18 170,32 Q250,46 324,24 L324,44 L0,44 Z" fill="#38bdf8" />
        </svg>
    </div>

    <!-- Body -->
    <div class="dl-body">
        <!-- Dekorasi ombak halus di atas body -->
        <svg class="dl-body-wave-top" viewBox="0 0 324 28" preserveAspectRatio="none">
            <path d="M0,0 Q80,20 160,10 Q240,0 324,14 L324,0 Z" fill="#e0f2fe" />
        </svg>

        <!-- Kolom Foto -->
        <div class="dl-photo-col">
            <div class="dl-photo-frame">
                <img src="{{ $s->foto_url }}" alt="{{ $s->nama }}" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <div class="dl-photo-placeholder" style="display:none;">
                    <i class="bi bi-person-fill"></i>
                </div>
            </div>
        </div>

        <!-- Kolom Identitas -->
        <div class="dl-info-col">
            <div class="dl-name" title="{{ $s->nama }}">{{ $s->nama }}</div>
            <div class="dl-divider"><span></span><span></span></div>
            <div class="dl-info-list">
                <div class="dl-info-row">
                    <span class="dl-info-label">NISN</span>
                    <span class="dl-info-sep">:</span>
                    <span class="dl-info-value">{{ $nisnClean }}</span>
                </div>
                <div class="dl-info-row">
                    <span class="dl-info-label">JK</span>
                    <span class="dl-info-sep">:</span>
                    <span class="dl-info-value">{{ $isLaki ? 'Laki-laki' : 'Perempuan' }}</span>
                </div>
                <div class="dl-info-row">
                    <span class="dl-info-label">TTL</span>
                    <span class="dl-info-sep">:</span>
                    <span class="dl-info-value ttl-wrap" title="{{ $ttlClean }}">{{ $ttlClean }}</span>
                </div>
                <div class="dl-info-row">
                    <span class="dl-info-label">ALAMAT</span>
                    <span class="dl-info-sep">:</span>
                    <span class="dl-info-value ttl-wrap" title="{{ $s->alamat ?? '-' }}">{{ $s->alamat ?? '-' }}</span>
                </div>
            </div>
        </div>

        <!-- Kolom QR -->
        <div class="dl-qr-col">
            <div class="dl-qr-card">
                <div class="dl-qr-box qr-print-box" data-code="{{ $s->qr_value }}" data-size="72"></div>
            </div>
            <div class="dl-scan-btn">
                <i class="bi bi-qr-code-scan"></i> SCAN PRESENSI
            </div>
        </div>

        <!-- Dekorasi ombak di bawah body -->
        <svg class="dl-body-wave-bottom" viewBox="0 0 324 24" preserveAspectRatio="none">
            <path d="M0,24 Q90,4 170,14 Q250,24 324,6 L324,24 Z" fill="#0c4a9c" />
            <path d="M0,24 Q100,10 180,18 Q260,24 324,10 L324,24 Z" fill="#fbbf24" />
        </svg>
    </div>
</div>
