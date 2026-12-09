<?php
// CSS kartu OSIS portrait untuk layar (pratinjau) — 54 mm × 85.6 mm.
// Diadaptasi dari CSS duplex portrait kartu siswa (kartu/index.blade.php)
// agar pratinjau dan cetak kartu OSIS konsisten dengan kartu siswa.
// Aturan template latar PNG dibuang: kartu OSIS selalu memakai vektor.
?>
    /* ═══════════════════════════════════════════════════════════════════
       2. DUPLEX PORTRAIT CARD (54 mm × 85.6 mm)
       Screen: 204px × 324px (96 DPI)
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
        text-align: left;
    }
    .card-dp-front {
        background: linear-gradient(170deg, #eaf3fc 0%, #dbeafb 45%, #cfe4f9 100%);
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
    /* Sisi belakang: ombak pendek menempel di bawah header (42px),
       menjorok di belakang header agar tidak menabrak tabel data */
    .dp-wave-top-back {
        top: 36px;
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
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        letter-spacing: -0.1px;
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
        height: 84px;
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
    .card-dp-back {
        background: linear-gradient(170deg, #eaf3fc 0%, #dbeafb 45%, #cfe4f9 100%);
        display: flex;
        flex-direction: column;
    }
    .dp-back-header {
        height: 42px;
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
        padding: 6px 12px 0 12px;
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
        line-height: 1.25;
    }
    .dp-info-table td {
        padding: 1.5px 0;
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
        margin-top: 4px;
    }
    .dp-rules-section {
        position: relative;
        z-index: 2;
        margin-top: 5px;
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
        margin-bottom: 3px;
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
        margin-top: 4px;
        padding-top: 2px;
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
    .dp-sign {
        position: relative;
        z-index: 2;
        text-align: center;
        font-size: 6.5px;
        color: #334155;
        line-height: 1.3;
        margin: auto 0;
        padding: 4px 0;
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
        width: 48px;
        height: 48px;
        object-fit: contain;
        opacity: 0.48;
        pointer-events: none;
        transform: translate(-50%, -50%);
        z-index: 1;
    }
    .dp-sign-role {
        font-weight: 700;
        color: #334155;
        margin-bottom: 14px;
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
