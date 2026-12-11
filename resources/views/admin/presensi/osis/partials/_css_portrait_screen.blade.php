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

    /* ═══ Front OSIS gaya referensi: tepi sobek + judul besar + pita nama miring ═══ */
    .osis-front {
        background: #eef2f7;
        box-sizing: border-box;
    }
    .osis-front-bg {
        position: absolute;
        inset: 0;
        z-index: 0;
        background:
            radial-gradient(at 82% 10%, rgba(255,255,255,0.32), rgba(255,255,255,0) 40%),
            radial-gradient(at 72% 62%, rgba(56,189,248,0.4), rgba(56,189,248,0) 44%),
            radial-gradient(at 96% 38%, rgba(255,255,255,0.16), rgba(255,255,255,0) 36%),
            radial-gradient(at 60% 88%, rgba(3,32,84,0.35), rgba(3,32,84,0) 42%),
            repeating-linear-gradient(115deg, rgba(255,255,255,0.055) 0 2px, rgba(255,255,255,0) 2px 7px),
            repeating-linear-gradient(-38deg, rgba(3,32,84,0.07) 0 2px, rgba(3,32,84,0) 2px 9px),
            linear-gradient(150deg, #1d6fe0 0%, #0b54b8 48%, #073d8f 100%);
        clip-path: polygon(16% 0, 100% 0, 100% 100%, 12% 100%, 18% 94%, 13% 88%, 19% 81%, 14% 74%, 20% 67%, 15% 60%, 19% 53%, 14% 46%, 18% 39%, 13% 32%, 17% 25%, 12.5% 18%, 16.5% 11%, 13% 5%, 15% 0);
    }
    .osis-front-period {
        position: absolute;
        left: 7px;
        top: 50%;
        transform: translateY(-50%) rotate(180deg);
        writing-mode: vertical-rl;
        z-index: 3;
        font-size: 12.5px;
        font-weight: 900;
        letter-spacing: 2px;
        color: #0b3d91;
        white-space: nowrap;
    }
    .osis-front-school {
        position: absolute;
        top: 8px;
        right: 8px;
        z-index: 3;
        display: flex;
        align-items: center;
        gap: 4px;
        flex-direction: row-reverse;
    }
    .osis-front-school img {
        width: 20px;
        height: 20px;
        object-fit: contain;
        flex-shrink: 0;
    }
    .osis-front-school-name {
        font-size: 6px;
        font-weight: 800;
        color: #ffffff;
        text-transform: uppercase;
        line-height: 1.25;
        text-align: right;
        max-width: 76px;
        text-shadow: 0 1px 2px rgba(0,0,0,0.35);
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .osis-front-school-line {
        display: block;
        white-space: nowrap;
    }
    .osis-front-head {
        position: absolute;
        top: 32px;
        left: 80px;
        right: 6px;
        z-index: 2;
        text-align: left;
    }
    .osis-front-anggota {
        font-size: 16px;
        font-weight: 900;
        color: #fb923c;
        letter-spacing: 2.5px;
        line-height: 1;
        text-shadow: 0 2px 6px rgba(0,0,0,0.25);
    }
    .osis-front-osis {
        font-size: 50px;
        font-weight: 900;
        color: #ffffff;
        line-height: 0.9;
        letter-spacing: 1px;
        text-shadow: 0 3px 10px rgba(4,32,84,0.45);
    }
    .osis-front-photo {
        position: absolute;
        left: 48px;
        top: 100px;
        width: 150px;
        height: 178px;
        z-index: 3;
        border-radius: 0;
        overflow: hidden;
        box-shadow: none;
        background: transparent;
        -webkit-mask-image: linear-gradient(to bottom, #000 78%, transparent 98%);
        mask-image: linear-gradient(to bottom, #000 78%, transparent 98%);
    }
    .osis-front-photo img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        object-position: center 15%;
        display: block;
    }
    .osis-front-photo-placeholder {
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
        font-size: 44px;
        color: #64748b;
        background: #e2e8f0;
    }
    .osis-front-pill {
        position: absolute;
        left: 36px;
        top: 208px;
        transform: rotate(-5deg);
        z-index: 4;
        max-width: 170px;
        background: linear-gradient(90deg, #fbbf24 0%, #f59e0b 100%);
        color: #78350f;
        font-size: 8.5px;
        font-weight: 900;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        padding: 3px 12px;
        border-radius: 999px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        box-shadow: 0 2px 6px rgba(245,158,11,0.35);
    }
    .osis-ribbon-wrap {
        position: absolute;
        left: 22px;
        right: 6px;
        bottom: 30px;
        z-index: 4;
        transform: rotate(-3deg);
        transform-origin: left center;
    }
    .osis-ribbon-wrap::before {
        content: "";
        position: absolute;
        inset: 0;
        transform: translate(5px, 5px);
        background: #fbbf24;
        clip-path: polygon(3% 0, 100% 0, 97% 100%, 0 100%);
    }
    .osis-ribbon {
        position: relative;
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 7px;
        background: linear-gradient(90deg, #0b54b8 0%, #1257c4 100%);
        clip-path: polygon(3% 0, 100% 0, 97% 100%, 0 100%);
        padding: 8px 18px 9px 14px;
    }
    .osis-ribbon-first {
        font-family: Georgia, "Times New Roman", serif;
        font-style: italic;
        font-size: 13px;
        color: #ffffff;
        line-height: 1.1;
    }
    .osis-ribbon-surname {
        font-size: var(--surname-size, 16px);
        font-weight: 900;
        color: #ffffff;
        text-transform: uppercase;
        line-height: 1.05;
        letter-spacing: 0.3px;
        min-width: 0;
    }

    /* ═══ Back OSIS satu tema dengan front: biru kusut + strip sobek kanan ═══ */
    .osis-back {
        background: #eef2f7;
        box-sizing: border-box;
        padding: 8px 32px 6px 10px;
        gap: 3px;
    }
    .osis-back-bg {
        position: absolute;
        inset: 0;
        z-index: 0;
        background:
            radial-gradient(at 18% 10%, rgba(255,255,255,0.28), rgba(255,255,255,0) 42%),
            radial-gradient(at 28% 62%, rgba(56,189,248,0.35), rgba(56,189,248,0) 46%),
            radial-gradient(at 8% 45%, rgba(255,255,255,0.14), rgba(255,255,255,0) 38%),
            radial-gradient(at 45% 92%, rgba(3,32,84,0.35), rgba(3,32,84,0) 42%),
            repeating-linear-gradient(115deg, rgba(255,255,255,0.055) 0 2px, rgba(255,255,255,0) 2px 7px),
            repeating-linear-gradient(-38deg, rgba(3,32,84,0.07) 0 2px, rgba(3,32,84,0) 2px 9px),
            linear-gradient(150deg, #1d6fe0 0%, #0b54b8 48%, #073d8f 100%);
        clip-path: polygon(0 0, 88% 0, 88.5% 6%, 86.5% 12%, 88.5% 20%, 86.5% 28%, 88.5% 36%, 86.5% 44%, 88.5% 52%, 86.5% 60%, 88.5% 68%, 86.5% 76%, 88.5% 84%, 86.5% 92%, 88% 100%, 0 100%);
    }
    .osis-back-period {
        position: absolute;
        right: 7px;
        top: 50%;
        transform: translateY(-50%);
        writing-mode: vertical-rl;
        z-index: 3;
        font-size: 11px;
        font-weight: 900;
        letter-spacing: 2px;
        color: #0b3d91;
        white-space: nowrap;
    }
    .osis-back-head {
        position: relative;
        z-index: 2;
        flex-shrink: 0;
    }
    .osis-back-title {
        font-size: 16px;
        font-weight: 900;
        color: #ffffff;
        letter-spacing: 1px;
        line-height: 1.1;
        text-shadow: 0 2px 6px rgba(4,32,84,0.4);
    }
    .osis-back-title-bar {
        width: 34px;
        height: 3px;
        margin-top: 2px;
        border-radius: 2px;
        background: #fbbf24;
    }
    .osis-back-panel {
        position: relative;
        z-index: 2;
        flex-shrink: 0;
        background: rgba(255,255,255,0.96);
        border-radius: 8px;
        padding: 5px 8px;
        box-shadow: 0 3px 10px rgba(4,32,84,0.22);
    }
    .osis-back-panel-title {
        font-size: 7px;
        font-weight: 900;
        color: #b45309;
        letter-spacing: 1px;
        margin-bottom: 3px;
    }
    .osis-back-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 7px;
        line-height: 1.25;
    }
    .osis-back-table td {
        padding: 0.6px 0;
        vertical-align: top;
    }
    .osis-back-lbl {
        width: 52px;
        font-weight: 900;
        color: #0b3d91;
        white-space: nowrap;
    }
    .osis-back-sep {
        width: 8px;
        font-weight: 900;
        color: #0b3d91;
    }
    .osis-back-val {
        font-weight: 800;
        color: #0f172a;
        overflow-wrap: anywhere;
        /* Batasi 2 baris: nama panjang tidak boleh mendorong QR keluar kartu */
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .osis-back-rules {
        display: flex;
        flex-direction: column;
        gap: 1px;
    }
    .osis-back-rule {
        display: flex;
        align-items: flex-start;
        font-size: 6.5px;
        line-height: 1.2;
        font-weight: 600;
        color: #334155;
    }
    .osis-back-rule-num {
        width: 12px;
        height: 12px;
        flex-shrink: 0;
        margin-right: 5px;
        border-radius: 50%;
        background: linear-gradient(135deg, #f59e0b, #d97706);
        color: #ffffff;
        font-size: 6.5px;
        font-weight: 900;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .osis-back-sign {
        position: relative;
        z-index: 2;
        flex-shrink: 0;
        text-align: right;
        color: #ffffff;
        padding-right: 2px;
    }
    .osis-back-sign-meta {
        font-size: 6.5px;
        color: #dbeafe;
        line-height: 1.3;
    }
    .osis-back-sign-role {
        font-size: 6.5px;
        font-weight: 700;
        color: #ffffff;
        line-height: 1.3;
        margin-bottom: 2px;
    }
    .osis-back-sign-name {
        font-size: 8px;
        font-weight: 900;
        color: #ffffff;
        text-decoration: underline;
        text-decoration-color: #fbbf24;
        text-decoration-thickness: 1px;
        text-underline-offset: 2px;
        line-height: 1.3;
    }
    .osis-back-sign-nip {
        font-size: 6.5px;
        color: #dbeafe;
        margin-top: 1px;
    }
    /* Kartu putih dasar: QR absen di kiri, barcode No. Anggota di kanan.
       Label di bawah/di atas tiap kode mencegah tertukarnya fungsi scan. */
    .osis-back-scanbar {
        position: relative;
        z-index: 2;
        flex-shrink: 0;
        margin-top: auto;
        background: #ffffff;
        border-radius: 7px;
        padding: 6px 8px;
        display: flex;
        align-items: center;
        gap: 7px;
        box-shadow: 0 3px 8px rgba(4,32,84,0.2);
    }
    .osis-back-qr {
        display: flex;
        flex-direction: column;
        align-items: center;
        flex-shrink: 0;
    }
    .osis-back-qr-box {
        width: 46px;
        height: 46px;
        background: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .osis-back-qr-box canvas, .osis-back-qr-box img {
        width: 100% !important;
        height: 100% !important;
        display: block;
    }
    .osis-back-qr-label {
        margin-top: 1px;
        font-size: 5.5px;
        font-weight: 900;
        color: #0b3d91;
        letter-spacing: 0.3px;
        line-height: 1.2;
        white-space: nowrap;
        text-align: center;
    }
    /* Nomor di dalam QR, untuk pencocokan manual bila QR gagal dipindai */
    .osis-back-qr-code {
        font-family: monospace;
        font-size: 5px;
        font-weight: 700;
        color: #475569;
        letter-spacing: 0.4px;
        line-height: 1.2;
        white-space: nowrap;
        text-align: center;
    }
    .osis-back-scan-divider {
        width: 1.5px;
        align-self: stretch;
        background: #dbeafe;
        border-radius: 1px;
        flex-shrink: 0;
    }
    .osis-back-barcode {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
    }
    .osis-back-barcode-label {
        font-size: 5px;
        font-weight: 900;
        color: #b45309;
        letter-spacing: 0.8px;
        line-height: 1.2;
        margin-bottom: 1px;
    }
    .osis-back-barcode-svg {
        width: 68px;
        height: 9px;
    }
    .osis-back-barcode-text {
        font-family: monospace;
        font-size: 6px;
        font-weight: 800;
        color: #0f172a;
        margin-top: 1px;
        letter-spacing: 0.5px;
        white-space: nowrap;
    }

