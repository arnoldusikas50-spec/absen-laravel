@php
    // Variabel tata letak cetak (dipakai di seluruh halaman ini).
    $desainAktif = $desain ?? 'duplex';
    $isPortrait = $desainAktif === 'duplex_portrait';
    $modeAktif = in_array(($mode ?? 'lembar'), ['lembar', 'bolakbalik', 'ktp'], true) ? ($mode ?? 'lembar') : 'lembar';
    $flipAktif = ($flip ?? 'long') === 'short' ? 'short' : 'long';
    $gridAktif = $grid ?? ['cols' => 2, 'rows' => 4, 'per_sheet' => 8, 'portrait' => false];
    $lembarList = is_array($lembar ?? null) ? $lembar : [];
    $partialDepan = $isPortrait ? 'admin.presensi.kartu.partials.kartu_dp_depan' : 'admin.presensi.kartu.partials.kartu_dl_depan';
    $partialBelakang = $isPortrait ? 'admin.presensi.kartu.partials.kartu_dp_belakang' : 'admin.presensi.kartu.partials.kartu_dl_belakang';
    // Template latar kartu duplex portrait: 'vektor' atau 'png' (unggahan /settings).
    $templateAktif = ($template ?? 'vektor') === 'png' ? 'png' : 'vektor';
    $templatePngSiap = $isPortrait && ! empty($kartu_bg_depan) && ! empty($kartu_bg_belakang);
    // Prefix role-aware: admin dan guru memakai halaman preview yang berbeda.
    $basePath = $base_path ?? (str_starts_with(request()->path(), 'guru/') ? 'guru/presensi-siswa/kartu' : 'admin/presensi/siswa/kartu');
    // Admin bisa mengelola unggahan latar di menu Pengaturan; guru tidak punya akses.
    $bisaSetelan = ! str_starts_with($basePath, 'guru/');
    $qKelas = (int) request()->query('id_kelas', 0);
    $qSiswa = (int) request()->query('id_siswa', 0);
    // URL kembali yang deterministik (tidak bergantung riwayat browser).
    $previewQuery = array_filter([
        'id_kelas' => $qKelas > 0 ? $qKelas : null,
        'id_siswa' => $qSiswa > 0 ? $qSiswa : null,
        'desain' => $desainAktif,
        'mode' => $modeAktif,
        'flip' => $modeAktif === 'bolakbalik' ? $flipAktif : null,
        'template' => $isPortrait ? $templateAktif : null,
    ], static fn ($nilai): bool => $nilai !== null);
    $previewUrl = url($basePath).'?'.http_build_query($previewQuery);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak Kartu Siswa & Presensi QR - {{ $nama_kelas }} - {{ $setting->sekolah ?? 'Sekolah' }}</title>
    <link rel="stylesheet" href="{{ asset('assets/app/css/lucide-icons.css') }}?v={{ @filemtime(public_path() . '/' . 'assets/app/css/lucide-icons.css') }}">
    {!! \App\Libraries\Theme::styleTag() !!}
    <style>
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: #f1f5f9;
            color: #0f172a;
            margin: 0;
            padding: 20px;
        }

        /* Sheet Container */
        .sheet-container {
            max-width: 900px;
            margin: 0 auto;
            background: #ffffff;
            padding: 24px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.04);
        }

        /* Duplex Row */
        .duplex-row {
            display: flex;
            gap: 24px;
            margin-bottom: 24px;
            justify-content: center;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .duplex-card-wrap {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
        }
        .side-badge {
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .08em;
            color: #64748b;
        }

        /* ═══════════════════════════════════════════════════════════════════
           1. DUPLEX LANDSCAPE CARD (85.6 mm × 54 mm ISO ID-1 CR80)
           Screen: 324px × 204px (96 DPI) | Print: 85.6mm × 54mm
        ═══════════════════════════════════════════════════════════════════ */
        .card-dl {
            width: 324px;
            height: 204px;
            border-radius: 12px;
            overflow: hidden;
            position: relative;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            box-shadow: 0 4px 16px rgba(15,23,42,0.08);
            display: flex;
            flex-direction: column;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .card-dl-front {
            background: #ffffff;
        }

        /* Header */
        .dl-header {
            height: 44px;
            background: linear-gradient(90deg, #0b3d91 0%, #1257c4 45%, #1e7ae0 100%);
            padding: 0 10px;
            display: flex;
            align-items: center;
            gap: 8px;
            position: relative;
            z-index: 2;
            overflow: hidden;
        }
        .dl-header-logo {
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            position: relative;
            z-index: 2;
        }
        .dl-header-logo img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .dl-header-divider {
            width: 2px;
            height: 24px;
            flex-shrink: 0;
            border-radius: 1px;
            background: linear-gradient(180deg, #fde68a 0%, #fbbf24 100%);
            box-shadow: 0 1px 3px rgba(0,0,0,0.25);
            position: relative;
            z-index: 2;
        }
        .dl-header-titles {
            flex: 1;
            min-width: 0;
            position: relative;
            z-index: 2;
            transform: translateY(-3px);
        }
        .dl-header-title {
            font-size: 8.4pt;
            font-weight: 900;
            color: #ffffff;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            line-height: 1.15;
            margin: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            text-shadow: 0 1px 3px rgba(0,0,0,0.45);
        }
        .dl-header-subtitle {
            font-size: 6pt;
            font-weight: 800;
            color: #fbbf24;
            text-transform: uppercase;
            letter-spacing: 2.4px;
            line-height: 1.2;
            margin-top: 2px;
            text-shadow: 0 1px 2px rgba(0,0,0,0.4);
            white-space: nowrap;
        }
        .dl-header-wave {
            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 34%;
            pointer-events: none;
            z-index: 1;
        }

        /* Front Body */
        .dl-body {
            position: relative;
            z-index: 2;
            flex: 1;
            display: flex;
            padding: 8px 10px 6px 10px;
            gap: 7px;
            align-items: flex-start;
            background: #ffffff;
        }
        .dl-body-wave-top {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 18px;
            pointer-events: none;
            z-index: 0;
            opacity: 0.55;
        }
        .dl-body-wave-bottom {
            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 20px;
            pointer-events: none;
            z-index: 0;
        }

        /* Photo Column */
        .dl-photo-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 68px;
            flex-shrink: 0;
            position: relative;
            z-index: 2;
            margin-top: 10px;
        }
        .dl-photo-frame {
            width: 60px;
            height: 80px;
            background: linear-gradient(160deg, #38bdf8 0%, #0284c7 55%, #0369a1 100%);
            border-radius: 9px;
            overflow: hidden;
            border: 2px solid #ffffff;
            box-shadow: 0 3px 10px rgba(2,132,199,0.32);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dl-photo-frame img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .dl-photo-placeholder {
            font-size: 34px;
            color: rgba(255,255,255,0.9);
        }

        /* Info Column */
        .dl-info-col {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            padding: 0;
            position: relative;
            z-index: 2;
            margin-top: 10px;
        }
        .dl-name {
            font-size: 9pt;
            font-weight: 900;
            color: #0b3d91;
            text-transform: uppercase;
            line-height: 1.08;
            margin: 0 0 3px 0;
            letter-spacing: 0.2px;
            /* Satu baris; lebarnya menembus area kolom QR (80px + gap 7px)
               ke area kosong di atas QR yang sudah diturunkan. */
            width: calc(100% + 87px);
            display: -webkit-box;
            -webkit-line-clamp: 1;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
            text-shadow: 0 1px 0 rgba(255,255,255,0.8);
        }
        /* Aksen dua warna di bawah nama (kuning → biru) seperti kartu contoh. */
        .dl-divider {
            display: flex;
            align-items: center;
            gap: 0;
            height: 3px;
            width: 46px;
            margin-bottom: 5px;
            border-radius: 2px;
            overflow: hidden;
        }
        .dl-divider span:first-child {
            flex: 0 0 42%;
            height: 100%;
            background: #fbbf24;
        }
        .dl-divider span:last-child {
            flex: 1;
            height: 100%;
            background: #1e7ae0;
        }
        .dl-info-list {
            display: flex;
            flex-direction: column;
            gap: 1px;
        }
        .dl-info-row {
            display: flex;
            align-items: flex-start;
            font-size: 6.5pt;
            line-height: 1.3;
        }
        .dl-info-label {
            width: 44px;
            flex-shrink: 0;
            font-weight: 900;
            color: #0b3d91;
            text-transform: uppercase;
            font-size: 5.8pt;
            letter-spacing: 0.2px;
        }
        .dl-info-sep {
            width: 8px;
            flex-shrink: 0;
            font-weight: 900;
            color: #0b3d91;
        }
        .dl-info-value {
            flex: 1;
            min-width: 0;
            font-weight: 800;
            color: #0f172a;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* QR Column — menempel ke bawah body (margin-top:auto) agar nama 1
           baris yang memanjang tetap muat di area kosong di atasnya. */
        .dl-qr-col {
            width: 80px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 4px;
            position: relative;
            z-index: 2;
            margin-top: auto;
            margin-bottom: 14px;
        }
        .dl-qr-card {
            background: #ffffff;
            border: 1.5px solid #bfdbfe;
            border-radius: 10px;
            padding: 3px;
            box-shadow: 0 3px 10px rgba(37,99,235,0.14);
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
        }
        .dl-qr-box {
            width: 60px;
            height: 60px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dl-qr-box canvas, .dl-qr-box img {
            width: 100% !important;
            height: 100% !important;
            max-width: 100% !important;
            max-height: 100% !important;
            display: block;
        }
        .dl-scan-btn {
            background: linear-gradient(90deg, #0b3d91 0%, #1257c4 100%);
            color: #ffffff;
            font-size: 4.6pt;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            padding: 3px 6px;
            border-radius: 999px;
            text-align: center;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            box-shadow: 0 2px 6px rgba(11,61,145,0.32);
        }

        /* Back */
        .card-dl-back {
            background: #ffffff;
        }
        .dl-back-header {
            height: 28px;
            background: linear-gradient(90deg, #0b3d91 0%, #1257c4 45%, #1e7ae0 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            z-index: 2;
            border-bottom: 2px solid #fbbf24;
        }
        .dl-back-title {
            font-size: 8.4pt;
            font-weight: 900;
            color: #ffffff;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0;
            text-shadow: 0 1px 3px rgba(0,0,0,0.4);
        }
        .dl-back-body {
            position: relative;
            z-index: 2;
            flex: 1;
            display: flex;
            padding: 6px 10px 4px 10px;
            gap: 8px;
            background: #ffffff;
        }
        .dl-back-col-left {
            width: 148px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            position: relative;
            z-index: 2;
        }
        .dl-back-col-right {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 3px;
            position: relative;
            z-index: 2;
        }
        .dl-back-section-title {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: 5.6pt;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            padding: 2px 7px;
            border-radius: 999px;
            width: max-content;
            margin-bottom: 4px;
        }
        .dl-back-section-title.light {
            background: #dbeafe;
            color: #0b3d91;
            border: 1px solid #bfdbfe;
        }
        .dl-back-section-title.dark {
            background: #0b3d91;
            color: #ffffff;
            border: 1px solid #0b3d91;
            border-radius: 4px;
            margin-bottom: 4px;
            width: 100%;
            justify-content: center;
        }
        /* Panel berbingkai untuk daftar tata tertib, seperti kartu contoh. */
        .dl-back-rules-box {
            border: 1px solid #dbe3f0;
            border-radius: 6px;
            padding: 3px 6px 4px 6px;
            background: #f8fbff;
        }
        .dl-back-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 6.2pt;
            line-height: 1.28;
        }
        .dl-back-table td {
            padding: 0.6px 0;
            vertical-align: top;
        }
        .dl-back-table .b-lbl {
            width: 40px;
            font-weight: 900;
            color: #0b3d91;
            font-size: 5.6pt;
            text-transform: uppercase;
        }
        .dl-back-table .b-sep {
            width: 6px;
            color: #0b3d91;
            font-weight: 900;
        }
        .dl-back-table .b-val {
            font-weight: 800;
            color: #0f172a;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 85px;
        }
        .ttl-wrap {
            white-space: normal !important;
            overflow: visible !important;
            overflow-wrap: anywhere;
            text-overflow: clip !important;
            max-width: none !important;
            min-width: 0 !important;
        }
        .dl-back-rules {
            display: flex;
            flex-direction: column;
            gap: 1px;
        }
        .dl-rule-item {
            display: flex;
            align-items: flex-start;
            font-size: 5pt;
            color: #334155;
            line-height: 1.28;
            font-weight: 700;
        }
        .dl-rule-num {
            width: 13px;
            height: 13px;
            flex-shrink: 0;
            font-weight: 900;
            color: #ffffff;
            background: #1257c4;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 5pt;
            margin-right: 4px;
        }
        .dl-rule-text {
            flex: 1;
        }
        .dl-back-sign {
            text-align: right;
            font-size: 5pt;
            color: #334155;
            line-height: 1.25;
            margin-top: 3px;
            position: relative;
            z-index: 2;
        }
        .dl-sign-meta {
            margin-bottom: 1px;
        }
        .dl-sign-role {
            font-weight: 700;
            margin-bottom: 7px;
        }
        .dl-sign-name {
            font-weight: 900;
            color: #0f172a;
            text-decoration: underline;
            text-decoration-thickness: 0.5px;
            text-underline-offset: 1.5px;
        }
        .dl-sign-nip {
            font-size: 4.5pt;
            color: #475569;
            margin-top: 1px;
        }
        .dl-back-stamp {
            position: absolute;
            right: 1.5mm;
            top: -2mm;
            width: 18mm;
            height: 18mm;
            object-fit: contain;
            opacity: 0.85;
            pointer-events: none;
            z-index: 1;
        }
        .dl-back-stamp-fallback {
            position: absolute;
            right: 2.5mm;
            top: -1.5mm;
            width: 17mm;
            height: 17mm;
            opacity: 0.12;
            pointer-events: none;
            z-index: 1;
        }
        .dl-back-stamp-fallback img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        .dl-barcode-box {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            margin-top: auto;
            margin-bottom: 2px;
        }
        .dl-barcode-box svg, .barcode-svg {
            width: 95px;
            height: 14px;
        }
        .dl-barcode-text {
            font-size: 5pt;
            font-weight: 800;
            font-family: monospace;
            color: #0f172a;
            margin-top: 1px;
            letter-spacing: 0.5px;
        }
        .dl-back-footer {
            position: relative;
            height: 19px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            background: linear-gradient(90deg, #0b3d91 0%, #1257c4 45%, #1e7ae0 100%);
        }
        .dl-footer-wave {
            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            z-index: 1;
        }
        .dl-footer-motto {
            position: relative;
            z-index: 2;
            font-family: Georgia, "Times New Roman", serif;
            font-style: italic;
            font-weight: 800;
            color: #ffffff;
            font-size: 5.6pt;
            text-align: center;
            letter-spacing: 0.3px;
            text-shadow: 0 1px 2px rgba(0,0,0,0.35);
            padding: 0 10px;
        }

        /* ═══════════════════════════════════════════════════════════════════
           2. DUPLEX PORTRAIT CARD (54 mm × 85.6 mm - Kalung / ID Card)
        ═══════════════════════════════════════════════════════════════════ */
        .card-dp {
            width: 204px;
            height: 324px;
            border-radius: 12px;
            overflow: hidden;
            position: relative;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            box-shadow: 0 4px 16px rgba(15,23,42,0.08);
            display: flex;
            flex-direction: column;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .card-dp-front {
            background: linear-gradient(170deg, #eaf3fc 0%, #dbeafb 45%, #cfe4f9 100%);
        }
        /* ═══ Template Latar PNG (kartu duplex portrait) ═══
           Latar unggahan /settings menempel penuh di belakang konten;
           hiasan vektor, kop, watermark, garis & ombak bawah disembunyikan. */
        .dp-bg-img {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
            z-index: 0;
            pointer-events: none;
        }
        .card-dp-tpl-png .dp-kop,
        .card-dp-tpl-png .dp-streaks,
        .card-dp-tpl-png .dp-wave-top,
        .card-dp-tpl-png .dp-wave-bottom,
        .card-dp-tpl-png .dp-back-header,
        .card-dp-tpl-png .dp-back-watermark,
        .card-dp-tpl-png .dp-info-divider,
        .card-dp-tpl-png .dp-back-footer-wave-wrap {
            display: none !important;
        }
        /* Latar: garis lengkung halus */
        .dp-streaks {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            z-index: 0;
            pointer-events: none;
        }
        /* Dekorasi: ombak biru muda + garis emas di bawah header */
        .dp-wave-top {
            position: absolute;
            top: 64px;
            left: 0;
            width: 100%;
            height: 36px;
            z-index: 1;
            pointer-events: none;
        }
        /* Sisi belakang: ombak pendek menempel di bawah header (38px),
           menjorok di belakang header agar tidak menabrak tabel data */
        .dp-wave-top-back {
            top: 32px;
            height: 13px;
        }
        /* Kop rata tengah: logo, dinas, nama sekolah, alamat */
        .dp-kop {
            position: relative;
            z-index: 2;
            margin: 8px 12px 0 12px;
            text-align: center;
            flex-shrink: 0;
        }
        .dp-kop-logo {
            width: 30px;
            height: 30px;
            margin: 0 auto 2px auto;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dp-kop-logo img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .dp-kop-dinas {
            font-size: 8.5px;
            font-weight: 800;
            letter-spacing: 0.3px;
            color: #16325c;
            margin: 0;
            line-height: 1.1;
        }
        .dp-kop-school {
            font-size: 10.5px;
            font-weight: 900;
            color: #16325c;
            text-transform: uppercase;
            margin: 2px auto 0 auto;
            line-height: 1.15;
            max-width: 184px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            word-break: break-word;
        }
        .dp-kop-address {
            font-size: 7.5px;
            font-weight: 700;
            color: #1f3c66;
            margin: 2px auto 0 auto;
            line-height: 1.25;
            max-width: 184px;
            overflow: hidden;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            letter-spacing: -0.1px;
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

        .dp-photo-wrap {
            position: relative;
            z-index: 2;
            display: flex;
            justify-content: center;
            margin-top: 6px;
        }
        .dp-photo-box {
            width: 63px;
            height: 72px;
            background: #e23434;
            border-radius: 9px;
            overflow: hidden;
            border: 3px solid #ffffff;
            box-shadow: 0 3px 10px rgba(9,38,94,0.28);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dp-photo-box img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .dp-name-badge {
            position: relative;
            z-index: 2;
            margin: 6px 12px 0 12px;
            background: linear-gradient(135deg, #0f3593 0%, #1e56c8 100%);
            color: #ffffff;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            padding: 4.5px 8px;
            border-radius: 7px;
            text-align: center;
            word-break: break-word;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            box-shadow: 0 2px 7px rgba(15,53,147,0.35);
            letter-spacing: 0.1px;
            line-height: 1.2;
        }

        .dp-meta-table {
            position: relative;
            z-index: 2;
            margin: 4px auto 0 auto;
            width: auto;
            max-width: 180px;
            border-collapse: collapse;
            font-size: 9.5px;
            line-height: 1.25;
        }
        .dp-meta-table td {
            padding: 1px 0;
            vertical-align: middle;
        }
        .dp-meta-table .dp-meta-lbl {
            width: auto;
            padding-right: 4px;
            font-weight: 800;
            color: #123a75;
            white-space: nowrap;
        }
        .dp-meta-table .dp-meta-sep {
            width: auto;
            padding-right: 4px;
            font-weight: 800;
            color: #123a75;
            text-align: center;
        }
        .dp-meta-table .dp-meta-val {
            font-weight: 800;
            color: #123a75;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .dp-qr-section {
            position: relative;
            z-index: 2;
            margin: auto 12px 10px 12px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .dp-qr-card {
            background: #ffffff;
            border: 2px solid #2f80ed;
            border-radius: 9px;
            padding: 4px;
            box-shadow: 0 2px 8px rgba(37,99,235,0.16);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .dp-qr-wrap {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dp-qr-logo {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            width: 24px;
            height: 24px;
            padding: 2px;
            background: #ffffff;
            border-radius: 4px;
            object-fit: contain;
        }
        .dp-qr-box {
            width: 74px;
            height: 74px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dp-qr-box canvas, .dp-qr-box img {
            width: 100% !important;
            height: 100% !important;
            display: block;
        }
        .dp-qr-divider {
            width: 2.5px;
            height: 64px;
            background: #1e56c8;
            border-radius: 2px;
            flex-shrink: 0;
        }
        .dp-qr-desc {
            font-size: 8.5px;
            font-weight: 900;
            color: #1e56c8;
            text-transform: uppercase;
            line-height: 1.3;
            letter-spacing: 0.2px;
        }
        .dp-wave-bottom {
            position: absolute;
            bottom: 0;
            right: 0;
            width: 120px;
            height: 42px;
            pointer-events: none;
            z-index: 1;
        }

        /* BACK: Portrait */
        .card-dp-back {
            background: linear-gradient(170deg, #eaf3fc 0%, #dbeafb 45%, #cfe4f9 100%);
            display: flex;
            flex-direction: column;
        }
        .dp-back-header {
            height: 38px;
            background: linear-gradient(135deg, #0b3d91 0%, #1450b4 55%, #1e56c8 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            z-index: 2;
        }
        .dp-back-title {
            font-size: 13.5px;
            font-weight: 900;
            color: #ffffff;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin: 0;
            text-shadow: 0 1px 3px rgba(4, 24, 62, 0.45);
        }
        .dp-back-body {
            position: relative;
            z-index: 2;
            flex: 1;
            min-height: 0;
            padding: 5px 12px 0 12px;
            display: flex;
            flex-direction: column;
        }
        .dp-back-watermark {
            position: absolute;
            top: 52%;
            left: 50%;
            transform: translate(-50%, -50%);
            width: 130px;
            height: 130px;
            opacity: 0.07;
            pointer-events: none;
            z-index: 1;
        }
        .dp-back-watermark img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .dp-info-table {
            position: relative;
            z-index: 2;
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 8.5px;
            line-height: 1.2;
        }
        .dp-info-table td {
            padding: 1px 0;
            vertical-align: top;
        }
        .dp-info-table .dp-lbl {
            width: 50px;
            font-size: 8.5px;
            font-weight: 800;
            color: #123a75;
            white-space: nowrap;
        }
        .dp-info-table .dp-sep {
            width: 9px;
            font-weight: 800;
            color: #123a75;
            text-align: center;
        }
        .dp-info-table .dp-val {
            padding-left: 2px;
            font-weight: 800;
            color: #123a75;
            line-height: 1.25;
            word-break: break-word;
        }

        /* Garis biru di bawah tabel data */
        .dp-info-divider {
            position: relative;
            z-index: 2;
            height: 2px;
            background: #1e56c8;
            border-radius: 1px;
            margin: 3px 0 0 0;
        }

        .dp-rules-section {
            position: relative;
            z-index: 2;
            margin-top: 4px;
            text-align: center;
        }
        .dp-rules-pill {
            background: linear-gradient(135deg, #0f3593 0%, #1e56c8 100%);
            color: #ffffff;
            font-size: 8px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            padding: 2px 12px;
            border-radius: 9999px;
            display: inline-block;
            margin-bottom: 2px;
            box-shadow: 0 2px 6px rgba(15,53,147,0.3);
        }
        .dp-rules-list {
            margin: 0;
            padding: 0;
            display: flex;
            flex-direction: column;
            gap: 1px;
            text-align: left;
        }
        .dp-rule-item {
            display: flex;
            align-items: flex-start;
            font-size: 8px;
            color: #16325c;
            line-height: 1.25;
            font-weight: 600;
        }
        .dp-rule-num {
            width: 11px;
            flex-shrink: 0;
            font-weight: 800;
            color: #123a75;
        }
        .dp-rule-text {
            flex: 1;
        }

        .dp-barcode-wrap {
            position: relative;
            z-index: 2;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1px;
            margin-top: 3px;
            padding-top: 1px;
        }
        .dp-barcode-svg {
            width: 150px;
            height: 16px;
        }
        .dp-barcode-svg rect {
            fill: #123a75;
        }
        .dp-barcode-text {
            font-family: monospace;
            font-size: 6.5px;
            font-weight: 800;
            color: #123a75;
            margin-top: -1px;
        }

        /* Pengesahan Kepala Sekolah — tata tengah khas kartu portrait */
        .dp-sign {
            position: relative;
            z-index: 2;
            text-align: center;
            font-size: 6.5px;
            color: #334155;
            line-height: 1.3;
            margin: auto 0;
            padding: 1px 0;
        }
        .dp-sign-date {
            position: relative;
            z-index: 2;
        }
        .dp-sign-area {
            position: relative;
            z-index: 2;
            display: inline-block;
            margin-top: 1px;
            padding: 0 8px;
        }
        .dp-sign-area > div {
            position: relative;
            z-index: 2;
        }
        .dp-sign-stamp {
            position: absolute;
            left: 50%;
            top: 40%;
            width: 76px;
            height: 76px;
            object-fit: contain;
            opacity: 0.48;
            pointer-events: none;
            transform: translate(-50%, -50%);
            z-index: 1;
        }
        .dp-sign-role {
            font-weight: 700;
            color: #334155;
            margin-bottom: 12px;
        }
        .dp-sign-name {
            font-size: 7.5px;
            font-weight: 800;
            color: #0f172a;
            text-decoration: underline;
            text-decoration-thickness: 0.4px;
            text-underline-offset: 1.5px;
        }
        .dp-sign-nip {
            font-size: 6px;
            color: #475569;
            margin-top: 1px;
        }

        .dp-back-footer-wave-wrap {
            position: relative;
            z-index: 2;
            width: 100%;
            height: 28px;
            margin-top: 4px;
            flex-shrink: 0;
        }
        .dp-back-footer-wave {
            width: 100%;
            height: 100%;
            display: block;
        }
        .dp-footer-motto {
            position: absolute;
            bottom: 5px;
            left: 0;
            width: 100%;
            padding: 0 8px;
            font-family: Georgia, "Times New Roman", serif;
            font-size: 8.5px;
            font-style: italic;
            font-weight: 700;
            color: #ffffff;
            text-align: center;
            letter-spacing: 0.2px;
        }

        /* ═══════════════════════════════════════════════════════════════════
           PRINT MEDIA QUERIES (300 DPI Presisi Fisik Milimeter)
        ═══════════════════════════════════════════════════════════════════ */
        @media print {
            body {
                background: #ffffff !important;
                padding: 0 !important;
                margin: 0 !important;
            }
            .no-print {
                display: none !important;
            }
            .sheet-container {
                padding: 0 !important;
                margin: 0 !important;
                max-width: none !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }

            /* Duplex Landscape Printing (85.6mm × 54mm) */
            .card-dl {
                width: 85.6mm !important;
                height: 54mm !important;
                border-radius: 3.18mm !important;
                box-shadow: none !important;
                border: 0.2mm solid #cbd5e1 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }
            .dl-header { height: 11.5mm !important; padding: 0 2.5mm !important; }
            .dl-header-logo { width: 8mm !important; height: 8mm !important; }
            .dl-header-divider { width: 0.5mm !important; height: 6mm !important; }
            .dl-header-title { font-size: 7.4pt !important; }
            .dl-header-subtitle { font-size: 5pt !important; margin-top: 0.4mm !important; letter-spacing: 0.7mm !important; }
            .dl-body { padding: 1.8mm 2.5mm 1.2mm 2.5mm !important; gap: 2mm !important; }
            .dl-body-wave-top { height: 4.5mm !important; }
            .dl-body-wave-bottom { height: 5mm !important; }
            .dl-photo-col { width: 18mm !important; }
            .dl-photo-frame { width: 16mm !important; height: 19.5mm !important; }
            .dl-name { font-size: 7.4pt !important; }
            .dl-divider { height: 0.7mm !important; width: 11mm !important; margin-bottom: 1.3mm !important; }
            .dl-info-row { font-size: 5.5pt !important; line-height: 1.28 !important; }
            .dl-info-label { width: 11mm !important; font-size: 5pt !important; }
            .dl-qr-col { width: 21mm !important; gap: 0.8mm !important; }
            .dl-qr-card { padding: 0.7mm !important; }
            .dl-qr-box { width: 16mm !important; height: 16mm !important; }
            .dl-scan-btn { font-size: 4.2pt !important; padding: 0.7mm 1.6mm !important; }

            .dl-back-header { height: 7.5mm !important; }
            .dl-back-title { font-size: 7.4pt !important; }
            .dl-back-body { padding: 1.6mm 2.5mm 1.2mm 2.5mm !important; gap: 2.2mm !important; }
            .dl-back-col-left { width: 38mm !important; }
            .dl-back-section-title { font-size: 5pt !important; padding: 0.5mm 1.8mm !important; margin-bottom: 0.8mm !important; }
            .dl-back-section-title.dark { padding: 0.7mm 1.8mm !important; margin-bottom: 1mm !important; }
            .dl-back-rules-box { border-radius: 1.5mm !important; padding: 0.8mm 1.5mm 1mm 1.5mm !important; }
            .dl-back-table { font-size: 5pt !important; line-height: 1.24 !important; }
            .dl-back-table .b-lbl { width: 10mm !important; font-size: 4.6pt !important; }
            .dl-back-table .b-val { max-width: 22mm !important; }
            .dl-rule-item { font-size: 4.3pt !important; line-height: 1.24 !important; }
            .dl-rule-num { width: 3.5mm !important; height: 3.5mm !important; font-size: 4.3pt !important; margin-right: 1mm !important; }
            .dl-back-sign { font-size: 4.2pt !important; margin-top: 0.8mm !important; }
            .dl-sign-role { margin-bottom: 2.4mm !important; }
            .dl-sign-name { font-size: 4.6pt !important; }
            .dl-sign-nip { font-size: 3.8pt !important; }
            .dl-back-stamp { width: 16mm !important; height: 16mm !important; right: 1mm !important; top: -1mm !important; opacity: 0.85 !important; }
            .dl-back-stamp-fallback { width: 15mm !important; height: 15mm !important; right: 1.5mm !important; top: -0.5mm !important; }
            .dl-barcode-box { margin-top: auto !important; margin-bottom: 0.8mm !important; }
            .dl-barcode-box svg { width: 25mm !important; height: 4mm !important; }
            .dl-barcode-text { font-size: 4.2pt !important; }
            .dl-back-footer { height: 5mm !important; }
            .dl-footer-motto { font-size: 5pt !important; }

            .duplex-row {
                gap: 4mm !important;
                margin-bottom: 4mm !important;
            }
            .side-badge {
                display: none !important;
            }


            /* Duplex Portrait Printing (54mm × 85.6mm) */
            .card-dp {
                width: 54mm !important;
                height: 85.6mm !important;
                border-radius: 3.18mm !important;
                box-shadow: none !important;
                border: 0.2mm solid #cbd5e1 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }
            .dp-kop { margin: 2mm 3.2mm 0 3.2mm !important; }
            .dp-kop-logo { width: 7.5mm !important; height: 7.5mm !important; margin-bottom: 0.5mm !important; }
            .dp-kop-dinas { font-size: 5.6pt !important; }
            .dp-kop-school { font-size: 6.6pt !important; line-height: 1.15 !important; margin-top: 0.3mm !important; max-width: 47mm !important; }
            .dp-kop-address { font-size: 4.6pt !important; margin-top: 0.3mm !important; max-width: 47mm !important; white-space: normal !important; display: -webkit-box !important; -webkit-line-clamp: 2 !important; line-height: 1.25 !important; }
            .dp-wave-top { top: 17mm !important; height: 9.5mm !important; }
            .dp-wave-top-back { top: 8.7mm !important; height: 3.2mm !important; }
            .dp-photo-wrap { margin-top: 1.6mm !important; }
            .dp-photo-box { width: 16.8mm !important; height: 20mm !important; border-radius: 2.4mm !important; border-width: 0.8mm !important; }
            .dp-kop-subtitle { font-size: 5.6pt !important; margin-top: 0.6mm !important; letter-spacing: 0.5mm !important; }
            .dp-name-badge { font-size: 7.5pt !important; margin: 1.6mm 3.2mm 0 3.2mm !important; padding: 1.2mm 2.4mm !important; border-radius: 1.8mm !important; line-height: 1.2 !important; -webkit-line-clamp: 2 !important; }
            .dp-meta-table { font-size: 7.2pt !important; margin: 1mm auto 0 auto !important; width: auto !important; max-width: 47mm !important; }
            .dp-meta-table .dp-meta-lbl { width: auto !important; padding-right: 1mm !important; }
            .dp-meta-table .dp-meta-sep { width: auto !important; padding-right: 1mm !important; }
            .dp-qr-section { margin: auto 3.2mm 2.6mm 3.2mm !important; gap: 2.2mm !important; }
            .dp-qr-card { padding: 1mm !important; border-radius: 2.5mm !important; border-width: 0.5mm !important; }
            .dp-qr-logo { width: 6.5mm !important; height: 6.5mm !important; padding: 0.5mm !important; border-radius: 0.8mm !important; }
            .dp-qr-box { width: 19.5mm !important; height: 19.5mm !important; }
            .dp-qr-divider { height: 16.5mm !important; width: 0.66mm !important; }
            .dp-qr-desc { font-size: 6.5pt !important; }
            .dp-wave-bottom { width: 31.7mm !important; height: 11.1mm !important; }

            .dp-back-header { height: 10.2mm !important; }
            .dp-back-title { font-size: 10pt !important; }
            .dp-back-body { padding: 1.4mm 3.2mm 0 3.2mm !important; }
            .dp-info-table { font-size: 6.6pt !important; line-height: 1.22 !important; }
            .dp-info-table td { padding: 0.3mm 0 !important; }
            .dp-info-table .dp-lbl { width: 14.5mm !important; font-size: 6.6pt !important; }
            .dp-info-table .dp-sep { width: 2.6mm !important; }
            .dp-info-divider { height: 0.55mm !important; margin-top: 1mm !important; }
            .dp-rules-section { margin-top: 1.1mm !important; }
            .dp-rules-pill { font-size: 6.4pt !important; padding: 0.7mm 3.4mm !important; margin-bottom: 0.7mm !important; }
            .dp-rules-list { gap: 0.4mm !important; }
            .dp-rule-item { font-size: 6pt !important; line-height: 1.25 !important; }
            .dp-rule-num { width: 3.1mm !important; font-size: 6pt !important; }
            .dp-sign { font-size: 4.8pt !important; margin: auto 0 !important; padding: 0.5mm 0 !important; }
            .dp-sign-role { margin-bottom: 3.3mm !important; }
            .dp-sign-name { font-size: 5.6pt !important; }
            .dp-sign-nip { font-size: 4.5pt !important; }
            .dp-sign-stamp { width: 17.5mm !important; height: 17.5mm !important; left: 50% !important; top: 40% !important; opacity: 0.48 !important; }
            .dp-barcode-wrap { margin-top: 0.6mm !important; padding-top: 0.3mm !important; }
            .dp-barcode-svg { width: 39.7mm !important; height: 4.5mm !important; }
            .dp-barcode-text { font-size: 4.8pt !important; }
            .dp-back-footer-wave-wrap { height: 7.4mm !important; margin-top: 1mm !important; }
            .dp-footer-motto { font-size: 6.4pt !important; padding: 0 2mm !important; bottom: 1.3mm !important; }

            /* Bolak-balik grid: satu lembar A4 per sisi, dipisah page break */
            .bolakbalik-stack {
                display: block !important;
                gap: 0 !important;
            }
            .bolakbalik-group {
                display: block !important;
                background: transparent !important;
                border: none !important;
                border-radius: 0 !important;
                padding: 0 !important;
                margin: 0 !important;
                box-shadow: none !important;
            }
            .bolakbalik-sheet {
                gap: 4mm 4mm !important;
                padding: 0 !important;
                border: none !important;
                border-radius: 0 !important;
                margin: 0 !important;
                background: transparent !important;
                break-after: page !important;
                page-break-after: always !important;
            }
            .bolakbalik-stack > .bolakbalik-group:last-child .bolakbalik-sheet:last-child {
                break-after: auto !important;
                page-break-after: auto !important;
            }

            /* Mode KTP: satu kartu penuh per halaman */
            .ktp-stack {
                display: block !important;
            }
            .ktp-page {
                display: block !important;
                padding: 0 !important;
                margin: 0 !important;
                border: none !important;
                box-shadow: none !important;
                border-radius: 0 !important;
                overflow: hidden !important;
                break-after: page !important;
                page-break-after: always !important;
            }
            .ktp-page .card-dl {
                border: none !important;
                border-radius: 0 !important;
                box-shadow: none !important;
            }
            .ktp-stack > .ktp-page:last-child {
                break-after: auto !important;
                page-break-after: auto !important;
            }

            @page {
                size: A4 portrait;
                margin: 8mm 10mm;
            }
        }

        /* ═══════════════════════════════════════════════════════════════════
           PRATINJAU BOLAK-BALIK GRID (Layar) & MODE KTP
        ═══════════════════════════════════════════════════════════════════ */
        .bolakbalik-hint,
        .ktp-hint {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            max-width: 820px;
            margin: 0 auto 18px auto;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-left: 4px solid #2563eb;
            border-radius: 10px;
            padding: 13px 16px;
            font-size: 12px;
            line-height: 1.65;
            color: #1e40af;
        }
        .bolakbalik-hint > i,
        .ktp-hint > i {
            font-size: 16px;
            line-height: 1.35;
            flex: 0 0 auto;
        }
        .bolakbalik-hint strong,
        .ktp-hint strong {
            color: #1d4ed8;
        }
        .bolakbalik-stack {
            display: flex;
            flex-direction: column;
            gap: 24px;
        }
        .bolakbalik-group {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 16px;
            box-shadow: 0 2px 12px rgba(15,23,42,.05);
        }
        .sheet-label {
            display: flex;
            align-items: center;
            gap: 9px;
            flex-wrap: wrap;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .06em;
            color: #475569;
            margin: 0 0 10px 0;
        }
        .sheet-label:not(:first-child) {
            margin-top: 18px;
        }
        .sheet-page-no {
            color: #94a3b8;
            font-weight: 700;
        }
        .side-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .02em;
        }
        .side-chip.front {
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
        }
        .side-chip.back {
            background: #fff7ed;
            color: #c2410c;
            border: 1px solid #fed7aa;
        }
        .bolakbalik-sheet {
            display: grid;
            gap: 5mm 5mm;
            justify-content: center;
            align-content: start;
            background: transparent;
            border: 1px dashed #cbd5e1;
            border-radius: 10px;
            padding: 7mm;
            margin: 0 auto;
        }
        .bolakbalik-group > .bolakbalik-sheet:last-child {
            margin-bottom: 0;
        }
        /* Mode KTP (layar): tumpukan halaman satu kartu per halaman */
        .ktp-stack {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
        }
        .ktp-cap {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 12px;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: .05em;
            text-transform: uppercase;
            color: #64748b;
        }
        .ktp-cap i {
            color: #2563eb;
        }
        .ktp-page {
            display: flex;
            align-items: center;
            justify-content: center;
            background: #ffffff;
            border: 1px dashed #cbd5e1;
            border-radius: 10px;
            padding: 6px;
            box-shadow: 0 2px 12px rgba(15,23,42,.05);
        }
    </style>
    @if ($modeAktif === 'ktp')
    <style>
        /* Mode KTP: kertas disetel persis seukuran kartu ID-1 CR80 (85.6 × 54 mm). */
        @media print {
            @page {
                size: {{ $ktp_lebar_mm ?? 85.6 }}mm {{ $ktp_tinggi_mm ?? 54 }}mm;
                margin: 0;
            }
        }
    </style>
    @endif
    {{-- Utilitas layar untuk action bar. Isi file ini seluruhnya berada di dalam
         `@media screen` (varian `layar:`) dan tanpa preflight, jadi tidak bisa
         memengaruhi aturan maupun hasil cetak. --}}
    @vite('resources/css/cetak-aksi.css')
</head>
<body>

    @php
        // Query string action bar (dipakai partial action bar layar).
        $baseQs = 'id_kelas=' . $qKelas . ($qSiswa ? '&id_siswa=' . $qSiswa : '');
        // Label tata letak A4 dikirim ke partial: folder partial tidak boleh memuat
        // kata itu karena pemindai Tailwind menjadikannya utility tanpa prefiks.
        $labelGrid = 'Grid A4';
        $qsDesain = static fn (string $d): string => '?' . $baseQs . '&desain=' . $d . '&mode=' . $modeAktif . ($modeAktif === 'bolakbalik' ? '&flip=' . $flipAktif : '') . ($d === 'duplex_portrait' ? '&template=' . $templateAktif : '');
        $qsMode = static fn (string $m): string => '?' . $baseQs . '&desain=' . $desainAktif . '&mode=' . $m . ($m === 'bolakbalik' ? '&flip=' . $flipAktif : '') . ($isPortrait ? '&template=' . $templateAktif : '');
        $qsFlip = static fn (string $f): string => '?' . $baseQs . '&desain=' . $desainAktif . '&mode=bolakbalik&flip=' . $f . ($isPortrait ? '&template=' . $templateAktif : '');
        $qsTemplate = static fn (string $t): string => '?' . $baseQs . '&desain=duplex_portrait&mode=' . $modeAktif . ($modeAktif === 'bolakbalik' ? '&flip=' . $flipAktif : '') . '&template=' . $t;
    @endphp
    @include('admin.presensi.kartu.aksi.bar_layar', ['varian' => 'siswa'])

    <!-- Sheet Container -->
    <div class="sheet-container">
        <?php if (! empty($catatan)): ?>
            <div class="no-print" style="max-width:640px;margin:0 auto 16px;background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:12px 16px;font-size:12px;color:#92400e;">
                <strong>Perhatian:</strong> {{ $catatan }}
            </div>
        <?php endif; ?>

        <?php if (! empty($terpotong)): ?>
            <div class="no-print" style="max-width:640px;margin:0 auto 16px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:12px 16px;font-size:12px;color:#1e40af;">
                Daftar dipotong pada {{ (int) ($batas_cetak ?? 500) }} kartu pertama supaya halaman tidak macet.
                Pilih satu kelas atau satu siswa untuk mencetak sisanya.
            </div>
        <?php endif; ?>

        @include('admin.presensi.kartu.aksi.pemberitahuan_kosong', ['varian' => 'siswa'])

        {{-- ══════════════════════════════════════════════════════════════════
             MODE KTP: cetak langsung ukuran kartu KTP (CR80 85.6 × 54 mm)
             Satu kartu per halaman — semua sisi depan, lalu semua sisi belakang.
        ══════════════════════════════════════════════════════════════════ --}}
        @if (! empty($siswa_list) && $modeAktif === 'ktp')
            @php
                // Mode KTP selalu memakai kartu landscape CR80 agar ukurannya sama dengan KTP.
                $ktpDepan = 'admin.presensi.kartu.partials.kartu_dl_depan';
                $ktpBelakang = 'admin.presensi.kartu.partials.kartu_dl_belakang';
            @endphp
            <div class="ktp-hint no-print">
                <i class="bi bi-info-circle-fill"></i>
                <span>
                    Cetak langsung ukuran kartu KTP ({{ $ktp_lebar_mm ?? 85.6 }} × {{ $ktp_tinggi_mm ?? 54 }} mm) — satu kartu per halaman.
                    Cetak semua <strong>sisi depan</strong> dulu, lalu masukkan kembali kartu dan cetak semua <strong>sisi belakang</strong>.
                </span>
            </div>
            <div class="ktp-stack">
                @foreach ($siswa_list as $index => $s)
                    <div class="ktp-cap no-print"><i class="bi bi-front"></i> Sisi Depan • Kartu {{ $index + 1 }}</div>
                    <div class="ktp-page">
                        @include($ktpDepan)
                    </div>
                @endforeach
                @foreach ($siswa_list as $index => $s)
                    <div class="ktp-cap no-print"><i class="bi bi-back"></i> Sisi Belakang • Kartu {{ $index + 1 }}</div>
                    <div class="ktp-page">
                        @include($ktpBelakang)
                    </div>
                @endforeach
            </div>
        @endif

        {{-- ══════════════════════════════════════════════════════════════════
             MODE BOLAK-BALIK: grid A4 dua tahap (semua depan, lalu semua belakang)
        ══════════════════════════════════════════════════════════════════ --}}
        @if (! empty($siswa_list) && $modeAktif === 'bolakbalik')
            @php
                $gridCols = max(1, (int) ($gridAktif['cols'] ?? 2));
                $gridRows = max(1, (int) ($gridAktif['rows'] ?? 4));
            @endphp
            <div class="bolakbalik-hint no-print">
                <i class="bi bi-info-circle-fill"></i>
                <span>
                    Cetak bolak-balik {{ $isPortrait ? 'portrait (5.4 × 8.56 cm)' : 'landscape (8.56 × 5.4 cm)' }} —
                    {{ $gridCols }} × {{ $gridRows }} kartu per lembar A4 ({{ (int) ($gridAktif['per_sheet'] ?? 8) }} kartu/lembar).
                    Arah balik kertas: <strong>{{ $flipAktif === 'short' ? 'Sisi pendek (short edge)' : 'Sisi panjang (long edge)' }}</strong>.
                    Cetak halaman <strong>sisi depan</strong> semua dulu, balik tumpukan kertas, lalu cetak halaman <strong>sisi belakang</strong>.
                </span>
            </div>
            <div class="bolakbalik-stack">
                @foreach ($lembarList as $i => $lembarCetak)
                    <div class="bolakbalik-group">
                        <div class="sheet-label no-print">
                            <span>Lembar {{ $i + 1 }}</span>
                            <span class="side-chip front"><i class="bi bi-front"></i> Sisi Depan</span>
                            <span class="sheet-page-no">Halaman {{ $i * 2 + 1 }}</span>
                        </div>
                        <div class="bolakbalik-sheet" style="grid-template-columns: repeat({{ $gridCols }}, max-content);">
                            @foreach ($lembarCetak['depan'] as $s)
                                @include($partialDepan)
                            @endforeach
                        </div>
                        <div class="sheet-label no-print">
                            <span>Lembar {{ $i + 1 }}</span>
                            <span class="side-chip back"><i class="bi bi-back"></i> Sisi Belakang</span>
                            <span class="sheet-page-no">Halaman {{ $i * 2 + 2 }}</span>
                        </div>
                        <div class="bolakbalik-sheet" style="grid-template-columns: repeat({{ $gridCols }}, max-content);">
                            @foreach ($lembarCetak['belakang'] as $s)
                                @include($partialBelakang)
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($modeAktif === 'lembar')
        {{-- ══════════════════════════════════════════════════════════════════
             MODE 1: DUPLEX LANDSCAPE (8.56 × 5.4 cm) — Dua Sisi Depan Belakang
        ══════════════════════════════════════════════════════════════════ --}}
        <?php if ($desainAktif === 'duplex'): ?>
            <?php foreach ($siswa_list as $s): ?>
                <?php
                $isLaki = ($s->jenis_kelamin ?? 'L') === 'L';
                $ttlClean = \App\Services\KartuSiswaFormatter::ttl($s);
                $nisnClean = \App\Services\KartuSiswaFormatter::nomorSiswa($s);
                $barcodeVal = $s->qr_value;
                ?>
                <div class="duplex-row">
                    <!-- SISI DEPAN (FRONT) LANDSCAPE -->
                    <div class="duplex-card-wrap">
                        <span class="side-badge no-print">Sisi Depan</span>
                        @include('admin.presensi.kartu.partials.kartu_dl_depan')
                    </div>

                    <!-- SISI BELAKANG (BACK) LANDSCAPE -->
                    <div class="duplex-card-wrap">
                        <span class="side-badge no-print">Sisi Belakang</span>
                        @include('admin.presensi.kartu.partials.kartu_dl_belakang')
                    </div>
                </div>
            <?php endforeach; ?>

        {{-- ══════════════════════════════════════════════════════════════════
             MODE 2: DUPLEX PORTRAIT (5.4 × 8.56 cm) — tata letak lembar
        ══════════════════════════════════════════════════════════════════ --}}
        <?php else: ?>
            <?php foreach ($siswa_list as $s): ?>
                <?php
                $isLaki = ($s->jenis_kelamin ?? 'L') === 'L';
                $ttlClean = \App\Services\KartuSiswaFormatter::ttl($s);
                $nisnClean = \App\Services\KartuSiswaFormatter::nomorSiswa($s);
                $barcodeVal = $s->qr_value;
                ?>
                <div class="duplex-row">
                    <!-- SISI DEPAN (FRONT) PORTRAIT -->
                    <div class="duplex-card-wrap">
                        <span class="side-badge no-print">Sisi Depan</span>
                        @include('admin.presensi.kartu.partials.kartu_dp_depan')
                    </div>

                    <!-- SISI BELAKANG (BACK) PORTRAIT -->
                    <div class="duplex-card-wrap">
                        <span class="side-badge no-print">Sisi Belakang</span>
                        @include('admin.presensi.kartu.partials.kartu_dp_belakang')
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        @endif
    </div>

    <!-- QR Code Script -->
    <script src="{{ asset('assets/app/js/qrcode.min.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Render QR Codes
            const qrBoxes = document.querySelectorAll('.qr-print-box');
            qrBoxes.forEach(function(box) {
                const code = box.getAttribute('data-code');
                const size = parseInt(box.getAttribute('data-size') || '64', 10) || 64;
                if (code) {
                    try {
                        new QRCode(box, {
                            text: String(code),
                            width: size * 2,
                            height: size * 2,
                            colorDark: "#09265e",
                            colorLight: "#ffffff",
                            correctLevel: QRCode.CorrectLevel.H
                        });
                    } catch (e) {
                        box.textContent = code;
                        box.style.fontSize = '7pt';
                        box.style.fontWeight = '700';
                    }
                } else {
                    box.textContent = '-';
                    box.style.fontSize = '7pt';
                    box.style.color = '#94a3b8';
                }
            });

            // Render Vector Barcodes (Code 39 standard - high sharp resolution for print)
            const barcodeSvgs = document.querySelectorAll('.barcode-svg');
            const code39Map = {
                '0': '000110100', '1': '100100001', '2': '001100001', '3': '101100000',
                '4': '000110001', '5': '100110000', '6': '001110000', '7': '000100101',
                '8': '100100100', '9': '001100100', 'A': '100001001', 'B': '001001001',
                'C': '101001000', 'D': '000011001', 'E': '100011000', 'F': '001011000',
                'G': '000001101', 'H': '100001100', 'I': '001001100', 'J': '000011100',
                'K': '100000011', 'L': '001000011', 'M': '101000010', 'N': '000010011',
                'O': '100010010', 'P': '001010010', 'Q': '000000111', 'R': '100000110',
                'S': '001000110', 'T': '000010110', 'U': '110000001', 'V': '011000001',
                'W': '111000000', 'X': '010010001', 'Y': '110010000', 'Z': '011010000',
                '-': '010000101', '.': '110000100', ' ': '011000100', '*': '010010100'
            };

            barcodeSvgs.forEach(function(svg) {
                let rawText = (svg.getAttribute('data-barcode') || '12345678').toString().toUpperCase().replace(/[^0-9A-Z\-]/g, '');
                if (!rawText) rawText = '000000';
                const fullText = '*' + rawText + '*';
                let x = 0;
                const narrow = 1.0;
                const wide = 2.4;
                const height = 24;
                let rects = '';
                for (let i = 0; i < fullText.length; i++) {
                    const c = code39Map[fullText[i]] || code39Map['0'];
                    for (let j = 0; j < 9; j++) {
                        const isBar = (j % 2 === 0);
                        const w = (c[j] === '1') ? wide : narrow;
                        if (isBar) {
                            rects += '<rect x="' + x.toFixed(1) + '" y="0" width="' + w.toFixed(1) + '" height="' + height + '" fill="#09265e" />';
                        }
                        x += w;
                    }
                    x += narrow; // space between chars
                }
                svg.setAttribute('viewBox', '0 0 ' + x.toFixed(1) + ' ' + height);
                svg.innerHTML = rects;
            });
        });
    </script>
</body>
</html>
