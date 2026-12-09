<?php
// CSS kartu landscape untuk layar (pratinjau).
// Diekstrak dari index.blade.php agar tampilan pratinjau dan cetak konsisten.
?>
    /* ═══════════════════════════════════════════════════════════════════
       1. DUPLEX LANDSCAPE CARD (85.6 mm × 54 mm ISO ID-1 CR80)
       Screen: 324px × 204px (96 DPI)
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
        text-align: left;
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
        text-shadow: 0 1px 2px rgba(0,0,0,0.4);
        padding: 0 10px;
    }
