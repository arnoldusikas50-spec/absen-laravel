<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $judul ?? 'Cetak Kartu OSIS' }}</title>
@vite('resources/css/icons.css')
<style>
    @include('admin.presensi.osis.partials._css_portrait_screen')

    /* OSIS-specific tweaks (portrait) */
    .card-osis .dp-kop-address {
        white-space: normal;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        line-height: 1.25;
    }
    .dp-kop-subtitle {
        font-size: 8px;
        font-weight: 800;
        color: #b45309;
        letter-spacing: 1.4px;
        margin: 3px auto 0 auto;
        text-transform: uppercase;
        white-space: nowrap;
    }
    .dp-jabatan-pill {
        position: relative;
        z-index: 2;
        margin: 4px auto 0 auto;
        width: fit-content;
        max-width: 180px;
        background: linear-gradient(90deg, #fbbf24 0%, #f59e0b 100%);
        color: #78350f;
        font-size: 8.5px;
        font-weight: 900;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        padding: 3px 12px;
        border-radius: 999px;
        text-align: center;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        box-shadow: 0 2px 6px rgba(245,158,11,0.3);
    }
    .osis-back-header { border-bottom: 2px solid #f0b429 !important; }
    /* Front portrait OSIS punya subjudul kop + pill jabatan + meta 3 baris,
       jadi beberapa elemen depan diringkas agar muat dalam 324px. */
    .card-osis .dp-kop-logo { width: 26px; height: 26px; margin-bottom: 1px; }
    .card-osis .dp-photo-box { height: 60px; }
    .card-osis .dp-name-badge { margin-top: 4px; }
    .card-osis .dp-meta-table { margin-top: 3px; }
    .card-osis .dp-qr-box { width: 56px; height: 56px; }
    .card-osis .dp-qr-logo { width: 18px; height: 18px; }
    .card-osis .dp-qr-divider { height: 48px; }
    /* Cegah flex column kartu menyusutkan banner/pill bila konten pas 324px. */
    .card-osis .dp-kop,
    .card-osis .dp-photo-wrap,
    .card-osis .dp-name-badge,
    .card-osis .dp-jabatan-pill,
    .card-osis .dp-meta-table { flex-shrink: 0; }
    .dl-photo-placeholder {
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
        font-size: 32px;
        color: #94a3b8;
        background: #e2e8f0;
    }
</style>
<style>
    /* Print */
    @media print {
        @page { size: A4 landscape; margin: 10mm; }
        body { background: #fff; padding: 0; margin: 0; }
        .sheet-container { display: block; }
        .duplex-row { page-break-inside: avoid; margin-bottom: 4mm; display: flex; gap: 4mm; }
        .duplex-card-wrap { position: relative; }
        .side-badge { display: none !important; }
        .osis-actionbar, .osis-empty-state { display: none !important; }

        /* Kartu portrait 54mm × 85.6mm — ukuran mm mengikuti blok print
           duplex portrait kartu siswa (kartu/cetak.blade.php). */
        .card-dp {
            box-sizing: border-box !important;
            width: 54mm !important;
            height: 85.6mm !important;
            border-radius: 3.18mm !important;
            box-shadow: none !important;
            border: 0.2mm solid #cbd5e1 !important;
            page-break-inside: avoid !important;
            break-inside: avoid !important;
        }
        .dp-kop { margin: 2mm 3.2mm 0 3.2mm !important; }
        .dp-kop-logo { width: 6.8mm !important; height: 6.8mm !important; margin-bottom: 0.5mm !important; }
        .dp-kop-dinas { font-size: 5.6pt !important; }
        .dp-kop-school { font-size: 6.6pt !important; line-height: 1.15 !important; margin-top: 0.3mm !important; max-width: 47mm !important; }
        .dp-kop-address { font-size: 4.6pt !important; margin-top: 0.3mm !important; max-width: 47mm !important; white-space: normal !important; display: -webkit-box !important; -webkit-line-clamp: 2 !important; line-height: 1.25 !important; }
        .dp-kop-subtitle { font-size: 5.6pt !important; margin-top: 0.6mm !important; letter-spacing: 0.5mm !important; }
        .dp-wave-top { top: 17mm !important; height: 9.5mm !important; }
        .dp-wave-top-back { top: 9.5mm !important; height: 3.6mm !important; }
        .dp-photo-wrap { margin-top: 1.6mm !important; }
        .dp-photo-box { width: 16.8mm !important; height: 17mm !important; border-radius: 2.4mm !important; border-width: 0.8mm !important; }
        .dp-name-badge { font-size: 7.5pt !important; margin: 1.6mm 3.2mm 0 3.2mm !important; padding: 1.2mm 2.4mm !important; border-radius: 1.8mm !important; line-height: 1.2 !important; -webkit-line-clamp: 2 !important; }
        .dp-jabatan-pill { font-size: 6pt !important; margin-top: 1.2mm !important; padding: 0.8mm 3mm !important; max-width: 44mm !important; }
        .dp-meta-table { font-size: 6.6pt !important; margin: 1mm auto 0 auto !important; width: auto !important; max-width: 47mm !important; }
        .dp-meta-table .dp-meta-lbl { width: auto !important; padding-right: 1mm !important; }
        .dp-meta-table .dp-meta-sep { width: auto !important; padding-right: 1mm !important; }
        .dp-qr-section { margin: auto 3.2mm 2.6mm 3.2mm !important; gap: 2.2mm !important; }
        .dp-qr-card { padding: 1mm !important; border-radius: 2.5mm !important; border-width: 0.5mm !important; }
        .dp-qr-logo { width: 5mm !important; height: 5mm !important; padding: 0.5mm !important; border-radius: 0.8mm !important; }
        .dp-qr-box { width: 15mm !important; height: 15mm !important; }
        .dp-qr-divider { height: 12.5mm !important; width: 0.66mm !important; }
        .dp-qr-desc { font-size: 6.5pt !important; }
        .dp-wave-bottom { width: 31.7mm !important; height: 11.1mm !important; }

        .dp-back-header { height: 11.2mm !important; }
        .dp-back-title { font-size: 10pt !important; }
        .dp-back-body { padding: 1.6mm 3.2mm 0 3.2mm !important; }
        .dp-info-table { font-size: 6.6pt !important; line-height: 1.28 !important; }
        .dp-info-table td { padding: 0.4mm 0 !important; }
        .dp-info-table .dp-lbl { width: 14.5mm !important; font-size: 6.6pt !important; }
        .dp-info-table .dp-sep { width: 2.6mm !important; }
        .dp-info-divider { height: 0.55mm !important; margin-top: 1.3mm !important; }
        .dp-rules-section { margin-top: 1.4mm !important; }
        .dp-rules-pill { font-size: 6.4pt !important; padding: 0.7mm 3.4mm !important; margin-bottom: 0.9mm !important; }
        .dp-rules-list { gap: 0.4mm !important; }
        .dp-rule-item { font-size: 6pt !important; line-height: 1.25 !important; }
        .dp-rule-num { width: 3.1mm !important; font-size: 6pt !important; }
        .dp-sign { font-size: 4.8pt !important; margin: auto 0 !important; padding: 1mm 0 !important; }
        .dp-sign-role { margin-bottom: 3.7mm !important; }
        .dp-sign-name { font-size: 5.6pt !important; }
        .dp-sign-nip { font-size: 4.5pt !important; }
        .dp-sign-stamp { width: 12.7mm !important; height: 12.7mm !important; left: 50% !important; top: 40% !important; opacity: 0.48 !important; }
        .dp-barcode-wrap { margin-top: 1mm !important; padding-top: 0.5mm !important; }
        .dp-barcode-svg { width: 39.7mm !important; height: 4.5mm !important; }
        .dp-barcode-text { font-size: 4.8pt !important; }
        .dp-back-footer-wave-wrap { height: 7.4mm !important; margin-top: 1mm !important; }
        .dp-footer-motto { font-size: 6.4pt !important; padding: 0 2mm !important; bottom: 1.3mm !important; }

        /* Front OSIS gaya referensi (print) */
        .osis-front-period { font-size: 9pt !important; left: 1.8mm !important; letter-spacing: 0.5mm !important; }
        .osis-front-school { top: 2mm !important; right: 2mm !important; gap: 1mm !important; }
        .osis-front-school img { width: 5.5mm !important; height: 5.5mm !important; padding: 0 !important; }
        .osis-front-school-name { font-size: 4.5pt !important; max-width: 20mm !important; }
        .osis-front-head { top: 8mm !important; left: 6mm !important; }
        .osis-front-anggota { font-size: 12pt !important; letter-spacing: 0.8mm !important; }
        .osis-front-osis { font-size: 30pt !important; }
        .osis-front-photo { left: 15mm !important; top: 25mm !important; width: 30mm !important; height: 34.5mm !important; border-radius: 1.5mm !important; }
        .osis-front-pill { left: 30mm !important; top: 23mm !important; font-size: 6pt !important; padding: 0.8mm 3mm !important; max-width: 45mm !important; }
        .osis-ribbon-wrap { left: 7mm !important; right: 2mm !important; bottom: 14mm !important; }
        .osis-ribbon-wrap::before { transform: translate(1mm, 1mm) !important; }
        .osis-ribbon { padding: 1.8mm 4mm 2mm 3mm !important; }
        .osis-ribbon-first { font-size: 9pt !important; }



        /* Penajaman kemiripan referensi (print) */
        .osis-front-bg {
            background:
                radial-gradient(at 82% 10%, rgba(255,255,255,0.32), rgba(255,255,255,0) 40%),
                radial-gradient(at 72% 62%, rgba(56,189,248,0.4), rgba(56,189,248,0) 44%),
                radial-gradient(at 96% 38%, rgba(255,255,255,0.16), rgba(255,255,255,0) 36%),
                radial-gradient(at 60% 88%, rgba(3,32,84,0.35), rgba(3,32,84,0) 42%),
                repeating-linear-gradient(115deg, rgba(255,255,255,0.055) 0 0.5mm, rgba(255,255,255,0) 0.5mm 1.8mm),
                repeating-linear-gradient(-38deg, rgba(3,32,84,0.07) 0 0.5mm, rgba(3,32,84,0) 0.5mm 2.4mm),
                linear-gradient(150deg, #1d6fe0 0%, #0b54b8 48%, #073d8f 100%) !important;
        }
        .osis-front-school { flex-direction: row-reverse !important; }
        .osis-front-head { top: 8.5mm !important; left: 21mm !important; right: 1.5mm !important; text-align: left !important; }
        .osis-front-anggota { font-size: 13pt !important; letter-spacing: 0.7mm !important; }
        .osis-front-osis { font-size: 34pt !important; }
        .osis-front-photo {
            left: 12.5mm !important;
            top: 26.5mm !important;
            width: 40mm !important;
            height: 47mm !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            background: transparent !important;
            -webkit-mask-image: linear-gradient(to bottom, #000 78%, transparent 98%) !important;
            mask-image: linear-gradient(to bottom, #000 78%, transparent 98%) !important;
        }
        .osis-front-photo img { object-position: center 15% !important; }
        .osis-front-pill { left: 9mm !important; top: 55mm !important; transform: rotate(-5deg) !important; }
        .osis-ribbon-wrap { left: 6mm !important; right: 1.5mm !important; bottom: 8mm !important; transform: rotate(-3deg) !important; transform-origin: left center !important; }
        .osis-ribbon-wrap::before { transform: translate(1.3mm, 1.3mm) !important; clip-path: polygon(3% 0, 100% 0, 97% 100%, 0 100%) !important; }
        .osis-ribbon { display: flex !important; align-items: baseline !important; flex-wrap: wrap !important; gap: 1.8mm !important; padding: 2mm 4.5mm 2.2mm 3.5mm !important; clip-path: polygon(3% 0, 100% 0, 97% 100%, 0 100%) !important; }


        /* Back OSIS satu tema dengan front (print) */
        .osis-back { padding: 2.6mm 8.5mm 1.8mm 3mm !important; gap: 1.1mm !important; background: #eef2f7 !important; }
        .osis-back-bg {
            background:
                radial-gradient(at 18% 10%, rgba(255,255,255,0.28), rgba(255,255,255,0) 42%),
                radial-gradient(at 28% 62%, rgba(56,189,248,0.35), rgba(56,189,248,0) 46%),
                radial-gradient(at 8% 45%, rgba(255,255,255,0.14), rgba(255,255,255,0) 38%),
                radial-gradient(at 45% 92%, rgba(3,32,84,0.35), rgba(3,32,84,0) 42%),
                repeating-linear-gradient(115deg, rgba(255,255,255,0.055) 0 0.5mm, rgba(255,255,255,0) 0.5mm 1.8mm),
                repeating-linear-gradient(-38deg, rgba(3,32,84,0.07) 0 0.5mm, rgba(3,32,84,0) 0.5mm 2.4mm),
                linear-gradient(150deg, #1d6fe0 0%, #0b54b8 48%, #073d8f 100%) !important;
        }
        .osis-back-period { right: 1.8mm !important; font-size: 8pt !important; letter-spacing: 0.5mm !important; }
        .osis-back-title { font-size: 13pt !important; }
        .osis-back-title-bar { width: 9mm !important; height: 0.8mm !important; margin-top: 0.7mm !important; }
        .osis-back-panel { border-radius: 2mm !important; padding: 1.3mm 2.2mm !important; }
        .osis-back-panel-title { font-size: 5pt !important; margin-bottom: 0.8mm !important; }
        .osis-back-table { font-size: 5.2pt !important; line-height: 1.25 !important; }
        .osis-back-table td { padding: 0.2mm 0 !important; }
        .osis-back-lbl { width: 14mm !important; }
        .osis-back-sep { width: 2mm !important; }
        .osis-back-rule { font-size: 4.8pt !important; line-height: 1.2 !important; }
        .osis-back-rule-num { width: 3.2mm !important; height: 3.2mm !important; margin-right: 1.3mm !important; font-size: 4.5pt !important; }
        .osis-back-rules { gap: 0.4mm !important; }
        .osis-back-sign-meta { font-size: 4.8pt !important; }
        .osis-back-sign-role { font-size: 4.8pt !important; margin-bottom: 0.8mm !important; }
        .osis-back-sign-name { font-size: 6pt !important; }
        .osis-back-sign-nip { font-size: 4.5pt !important; }
        .osis-back-scanbar { border-radius: 1.8mm !important; padding: 1.4mm 2.2mm !important; gap: 1.8mm !important; }
        .osis-back-qr-box { width: 12.2mm !important; height: 12.2mm !important; }
        .osis-back-qr-label { font-size: 4.2pt !important; margin-top: 0.4mm !important; letter-spacing: 0.1mm !important; }
        .osis-back-qr-code { font-size: 3.8pt !important; }
        .osis-back-scan-divider { width: 0.4mm !important; }
        .osis-back-barcode-label { font-size: 3.8pt !important; margin-bottom: 0.3mm !important; letter-spacing: 0.2mm !important; }
        .osis-back-barcode-svg { width: 18mm !important; height: 2.4mm !important; }
        .osis-back-barcode-text { font-size: 4pt !important; }
    }

    /* Screen — action bar mengikuti pola bar_layar kartu presensi proyek */
    @media screen {
        body { background: #f1f5f9; font-family: system-ui, sans-serif; padding: 20px; }
        .sheet-container { max-width: 900px; margin: 0 auto; display: flex; flex-direction: column; gap: 16px; }
        .duplex-row { display: flex; gap: 12px; justify-content: center; flex-wrap: wrap; }
        .duplex-card-wrap { position: relative; padding-top: 22px; }
        .side-badge {
            position: absolute; top: -20px; left: 50%; transform: translateX(-50%);
            font-size: 10px; font-weight: 800; color: #64748b;
            background: #fff; border: 1px solid #e2e8f0;
            border-radius: 999px; padding: 2px 10px; white-space: nowrap;
        }
        .osis-actionbar {
            max-width: 900px; margin: 0 auto 20px; background: #fff;
            border: 1px solid #e2e8f0; border-radius: 14px;
            padding: 16px 20px; box-shadow: 0 4px 16px rgba(0,0,0,0.06);
        }
        .osis-actionbar-head {
            display: flex; flex-wrap: wrap; align-items: center;
            justify-content: space-between; gap: 14px;
        }
        .osis-actionbar-title {
            display: inline-flex; flex-wrap: wrap; align-items: center; gap: 9px;
            font-size: 14px; font-weight: 800; color: #0f172a;
        }
        .osis-actionbar-title > i { font-size: 16px; color: #2563eb; }
        .osis-pill {
            display: inline-flex; align-items: center; gap: 5px;
            border-radius: 999px; border: 1px solid #bfdbfe; background: #eff6ff;
            color: #1d4ed8; padding: 3px 10px; font-size: 11px; font-weight: 800;
        }
        .osis-pill-muted { border-color: #e2e8f0; background: #f1f5f9; color: #334155; }
        .osis-actionbar-btns { display: flex; align-items: center; gap: 8px; }
        .osis-btn {
            display: inline-flex; cursor: pointer; align-items: center; justify-content: center;
            gap: 6px; border-radius: 8px; padding: 7px 14px;
            font-size: 11.5px; font-weight: 700; font-family: inherit;
            text-decoration: none; border: 0; transition: background .15s;
        }
        .osis-btn-secondary { border: 1px solid #cbd5e1; background: #f8fafc; color: #334155; }
        .osis-btn-secondary:hover { background: #e2e8f0; }
        .osis-btn-primary { background: #2563eb; color: #fff; }
        .osis-btn-primary:hover { background: #1d4ed8; }
        .osis-actionbar-tip {
            display: flex; align-items: flex-start; gap: 7px;
            border-top: 1px dashed #e2e8f0; margin-top: 13px; padding-top: 11px;
            font-size: 11px; color: #64748b;
        }
        .osis-actionbar-tip > i { flex-shrink: 0; color: #f59e0b; }
        .osis-empty-state {
            max-width: 480px; margin: 24px auto; text-align: center;
            background: #f8fafc; border: 1px dashed #e2e8f0; border-radius: 16px;
            padding: 40px 24px;
        }
        .osis-empty-state > i { font-size: 40px; color: #94a3b8; display: block; margin-bottom: 10px; }
        .osis-empty-state p { margin: 0 0 16px; font-size: 13px; color: #64748b; }
    }
</style>
</head>
<body>

@php
    $labelPeriodeCetak = ($periode_aktif ?? null)
        ? (($periode_aktif->nama_periode ?? '') ?: trim(($periode_aktif->tahun_mulai ?? '') . '/' . ($periode_aktif->tahun_selesai ?? ''), '/'))
        : '';
@endphp

{{-- Action bar layar (tidak tercetak) — pola sama dengan dokumen cetak kartu proyek --}}
<div class="osis-actionbar">
    <div class="osis-actionbar-head">
        <span class="osis-actionbar-title">
            <i class="bi bi-printer-fill"></i> Siap Cetak
            <span class="osis-pill">{{ count($kartu_list ?? []) }} Kartu OSIS</span>
            @if ($labelPeriodeCetak !== '')
                <span class="osis-pill osis-pill-muted">{{ $labelPeriodeCetak }}</span>
            @endif
        </span>
        <span class="osis-actionbar-btns">
            <a href="{{ route('admin.osis.index') }}" class="osis-btn osis-btn-secondary">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
            <button type="button" onclick="window.print()" class="osis-btn osis-btn-primary">
                <i class="bi bi-printer"></i> Cetak Sekarang
            </button>
        </span>
    </div>
    <div class="osis-actionbar-tip">
        <i class="bi bi-lightbulb-fill"></i>
        <span>Aktifkan <strong>&ldquo;Background graphics&rdquo;</strong> pada dialog cetak agar warna kartu tercetak penuh, pilih kertas <strong>A4 landscape</strong> dan skala <strong>100%</strong> — kartu tercetak portrait ukuran <strong>54 &times; 85,6 mm</strong> (depan &amp; belakang berdampingan).</span>
    </div>
</div>

<div class="sheet-container">
    @if (empty($kartu_list))
        <div class="osis-empty-state">
            <i class="bi bi-inbox"></i>
            <p>Belum ada anggota OSIS untuk dicetak pada filter periode/jabatan ini.</p>
            <a href="{{ route('admin.osis.index') }}" class="osis-btn osis-btn-primary">
                <i class="bi bi-arrow-left"></i> Kembali ke Kelola Anggota
            </a>
        </div>
    @else
        @foreach ($kartu_list as $k)
        <div class="duplex-row">
            <div class="duplex-card-wrap">
                <span class="side-badge">Sisi Depan</span>
                @include('admin.presensi.osis.partials.kartu_osis_depan')
            </div>
            <div class="duplex-card-wrap">
                <span class="side-badge">Sisi Belakang</span>
                @include('admin.presensi.osis.partials.kartu_osis_belakang')
            </div>
        </div>
        @endforeach
    @endif
</div>

<!-- QR Code Script -->
@vite('resources/js/pages/qrcode.js')
<script>
document.addEventListener('DOMContentLoaded', function() {
    // QR bertahap (helper qrcode.js). Semua kartu digambar, tetapi beberapa
    // per frame supaya halaman tampil lebih dulu. Sisa QR diselesaikan saat
    // window.print() lewat event beforeprint.
    (function renderQr(percobaan) {
        if (!window.KartuQr) {
            if (percobaan < 100) {
                setTimeout(function() { renderQr(percobaan + 1); }, 50);
            }
            return;
        }
        window.KartuQr.render(document, {
            selector: '.qr-print-box',
            teksKosong: '-',
            warna: '#0b3d91'
        });
    })(0);

    // Barcode (Code 39)
    const code39Map = {
        '0':'000110100','1':'100100001','2':'001100001','3':'101100000',
        '4':'000110001','5':'100110000','6':'001110000','7':'000100101',
        '8':'100100100','9':'001100100','A':'100001001','B':'001001001',
        'C':'101001000','D':'000011001','E':'100011000','F':'001011000',
        'G':'000001101','H':'100001100','I':'001001100','J':'000011100',
        'K':'100000011','L':'001000011','M':'101000010','N':'000010011',
        'O':'100010010','P':'001010010','Q':'000000111','R':'100000110',
        'S':'001000110','T':'000010110','U':'110000001','V':'011000001',
        'W':'111000000','X':'010010001','Y':'110010000','Z':'011010000',
        '-':'010000101','.':'110000100',' ':'011000100','*':'010010100',
        '$':'010101000','/':'010100010','+':'010001010','%':'000101010'
    };
    document.querySelectorAll('.barcode-svg').forEach(function(svg) {
        const value = svg.getAttribute('data-barcode') || '';
        let encoded = '*' + value + '*';
        let paths = '';
        let x = 0;
        const barW = 1.2;
        for (let i = 0; i < encoded.length; i++) {
            const c = encoded[i].toUpperCase();
            const pattern = code39Map[c] || '';
            for (let j = 0; j < pattern.length; j++) {
                if (pattern[j] === '1') {
                    paths += '<rect x="' + x + '" y="0" width="' + barW + '" height="40" fill="#0b3d91"/>';
                }
                x += barW;
                if (j % 2 === 0) { x += barW * 0.3; } else { x += barW * 0.7; }
            }
        }
        svg.setAttribute('viewBox', '0 0 ' + x + ' 40');
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.innerHTML = paths;
    });
});
</script>

</body>
</html>
