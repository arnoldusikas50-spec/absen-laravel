@extends('layouts.mobile_tw')

@php
    // Rantai utility bersama chip status, tombol, dan label form mobile.
    // Nilainya mengikuti definisi .badge-tw/.btn-tw/.form-label-tw di
    // layouts/mobile_tw sebelum dimigrasi supaya gaya tetap sama.
    $badgeDasar = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-[0.6rem] py-[0.2rem] text-[0.68rem] font-bold tracking-[0.015em]';
    $btnSm = 'inline-flex items-center justify-center gap-1.5 rounded-full border-[1.5px] px-[0.8rem] py-[0.35rem] text-[0.72rem] font-bold tracking-[0.01em] no-underline cursor-pointer select-none transition-all duration-150 active:scale-[0.97] disabled:cursor-not-allowed disabled:pointer-events-none disabled:opacity-60';
    $btnDasar = 'inline-flex items-center justify-center gap-1.5 rounded-full border-[1.5px] px-[1.1rem] py-[0.55rem] text-[0.8125rem] font-bold tracking-[0.01em] no-underline cursor-pointer select-none transition-all duration-150 active:scale-[0.97] disabled:cursor-not-allowed disabled:pointer-events-none disabled:opacity-60';
    // Tombol "kembali" di kepala tiap tab (ukuran sentuh diatur .btn-back).
    $btnKembali = $btnSm . ' bg-slate-50 text-slate-700 border-slate-200 btn-back hover:text-slate-800';
    $labelForm = 'block mb-1.5 text-[0.78rem] font-semibold text-slate-700';
    $labelKoreksi = 'flex items-center gap-1.5 mb-[7px] text-[11px] font-extrabold uppercase tracking-[0.5px] text-slate-500';
    // Baris opsi Mode Dinas / WFH di modal FaceScan: satu rantai utility untuk
    // kedua baris supaya kelas yang sama tidak ditulis dua kali di markup.
    $modeRow = 'flex items-center gap-[11px] cursor-pointer rounded-xl border border-transparent p-[9px] transition-[background-color,border-color] duration-200 has-[input:checked]:bg-green-100 has-[input:checked]:border-green-300 has-[input:disabled]:opacity-55';
    $modeSwitch = "relative w-[42px] h-[23px] shrink-0 rounded-full border border-slate-300 bg-slate-300 transition-colors duration-200 peer-checked:bg-green-500 peer-checked:border-green-500 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-brand-500 after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:w-[17px] after:h-[17px] after:rounded-full after:bg-white after:shadow-[0_1px_3px_rgba(15,23,42,.28)] after:transition-transform after:duration-200 after:ease-[cubic-bezier(.34,1.4,.64,1)] peer-checked:after:translate-x-[19px]";
    $modeIcon = 'w-[34px] h-[34px] shrink-0 flex items-center justify-center rounded-[11px] text-[15px]';
    $modeTitle = 'block text-[13px] font-extrabold text-slate-900';
    $modeSub = 'block mt-px text-[11px] text-slate-500';
@endphp

@section('styles')
<style>
    /* SweetAlert di atas bottom-nav (z 2000) */
    .swal2-container { z-index: 4000 !important; }
    /* ── Progress bar Jam Kerja: kilau + denyut ─────────────── */
    #jk-progress { position: relative; overflow: hidden; box-shadow: 0 0 8px rgb(var(--brand-600-rgb) / .35); }
    #jk-progress::after {
        content: ''; position: absolute; inset: 0;
        background: linear-gradient(90deg, transparent, rgba(255,255,255,.55), transparent);
        transform: translateX(-100%);
        animation: jkSheen 2.4s ease-in-out infinite;
    }
    @keyframes jkSheen { 55% { transform: translateX(100%); } 100% { transform: translateX(100%); } }
    /* ── Face Scanner v2 — keyframes saja; tampilan memakai utility ── */
    @keyframes fsScan { 0% { top:-16%; opacity:0; } 18% { opacity:1; } 64% { top:100%; opacity:1; } 100% { top:100%; opacity:0; } }
    @keyframes livePulse { 0%,100% { opacity:1; } 50% { opacity:.35; } }
    @keyframes fsBlink { 0%,100% { opacity:1; } 50% { opacity:.32; } }
    @keyframes fsSpin { to { transform:rotate(360deg); } }

    /* ── Hero section ───────────────────────────────────────── */
    .hero-section {
        color: #fff; position: relative;
        overflow: hidden; border-radius: 0 0 32px 32px;
        background: radial-gradient(130% 110% at 85% 0%, var(--brand-300) 0%, var(--brand-400) 22%, var(--brand-500) 52%, var(--brand-600) 78%, var(--brand-700) 100%);
        padding: calc(22px + var(--safe-area-inset-top, 0px)) 20px 52px;
        box-shadow: 0 12px 36px rgb(var(--brand-600-rgb) / 0.25);
    }
    .hero-decorations { position: absolute; inset: 0; overflow: hidden; pointer-events: none; z-index: 1; }
    .hero-decor-svg   { position: absolute; top: 0; left: 0; width: 100%; height: 100%; pointer-events: none; }
    .hero-pattern-dots {
        position: absolute; top: 0; right: 0; pointer-events: none;
        width: 150px; height: 130px;
        background-image: radial-gradient(rgba(255,255,255,.22) 1.5px, transparent 1.5px);
        background-size: 12px 12px; opacity: .7;
        mask-image: radial-gradient(circle at 100% 0%, black, transparent 80%);
        -webkit-mask-image: radial-gradient(circle at 100% 0%, black, transparent 80%);
    }
    .hero-sparkle {
        position: absolute; color: #fff; line-height: 1; user-select: none;
        font-size: 14px;
        filter: drop-shadow(0 0 6px rgba(255,255,255,.9));
        animation: heroSparkleFloat 4s ease-in-out infinite alternate;
    }
    .hero-sparkle.spark-1 { top:16%; right:26%; font-size:14px; opacity:.9;  animation-delay:0s; }
    .hero-sparkle.spark-2 { top:60%; right:12%; font-size:11px; opacity:.65; animation-delay:1.5s; }
    .hero-sparkle.spark-3 { top:22%; left:48%; font-size:13px; opacity:.8;  animation-delay:2.3s; }
    @keyframes heroSparkleFloat {
        0%   { transform: translateY(0) scale(.9); opacity: .4; }
        100% { transform: translateY(-5px) scale(1.15); opacity: 1; }
    }
    .hero-bubble {
        position: absolute; border-radius: 9999px;
        background: rgba(255,255,255,.08);
        border: 1px solid rgba(255,255,255,.18);
        backdrop-filter: blur(4px);
    }
    .hero-bubble.bubble-1 { width:46px; height:46px; top:8%; left:50%; animation: bubbleFloat 6s ease-in-out infinite alternate; }
    .hero-bubble.bubble-2 { width:30px; height:30px; bottom:20%; right:22%; animation: bubbleFloat 5s ease-in-out infinite alternate-reverse; }
    @keyframes bubbleFloat { 0% { transform: translate(0,0); } 100% { transform: translate(4px,-6px); } }

    .user-profile { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; position: relative; z-index: 10; }
    .avatar-wrapper { position: relative; }
    .avatar-main {
        object-fit: cover;
        width: 52px; height: 52px;
        border-radius: 18px;
        border: 2.5px solid rgba(255,255,255,.9);
        box-shadow: 0 6px 16px rgba(0,0,0,.15);
        background: #fff;
    }
    .greeting-text h4  { margin: 0; font-weight: 800; font-size: 27px; letter-spacing: -.5px; text-shadow: 0 1px 3px rgba(0,0,0,.1); }
    .greeting-text p   { margin: 0; font-weight: 500; opacity: .92; font-size: 13.5px; letter-spacing: .1px; }
    .motivation-box {
        display: inline-flex; align-items: center; gap: 6px;
        font-weight: 600; color: #fff;
        border-radius: 14px; padding: 6px 14px;
        background: rgba(255,255,255,.18);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        border: 1px solid rgba(255,255,255,.28);
        font-size: 11.5px; line-height: 1.45;
        max-width: 100%; text-align: left;
        box-shadow: 0 2px 8px rgba(0,0,0,.06);
    }
    .motivation-box i { flex-shrink: 0; }

    /* ── Status card (floating over hero) ──────────────────── */
    .status-card {
        background: #ffffff; border-radius: 22px;
        position: relative; z-index: 20;
        padding: 18px 16px 16px;
        margin: -38px 16px 0;
        box-shadow: 0 14px 34px rgba(15, 23, 42, 0.10);
        border: 1px solid rgba(226, 232, 240, 0.9);
    }
    .server-label {
        display: flex; align-items: center; justify-content: center; gap: 6px;
        font-size: 10px; font-weight: 800; letter-spacing: 1.6px;
        color: #94a3b8; text-transform: uppercase; margin-bottom: 2px;
    }
    .server-label .live-dot {
        width: 7px; height: 7px; border-radius: 9999px; background: #22c55e;
        box-shadow: 0 0 0 3px rgba(34,197,94,.18);
        animation: livePulse 1.8s ease-in-out infinite;
    }
    @keyframes livePulse { 0%,100% { opacity: 1; } 50% { opacity: .45; } }
    .clock-display { text-align: center; padding-top: 2px; padding-bottom: 8px; }
    #digitalClock {
        font-weight: 900; font-variant-numeric: tabular-nums;
        line-height: 1.1; margin-bottom: 8px;
        font-size: clamp(38px, 11.5vw, 46px);
        font-family: 'Outfit', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        color: var(--brand-500);
        letter-spacing: 1px;
    }
    #digitalDate {
        display: inline-flex; align-items: center; gap: 4px;
        font-weight: 600; background: #f8fafc;
        border-radius: 9999px; padding: 3.5px 12px;
        text-transform: capitalize; font-size: 11.5px;
        color: #64748b; border: 1px solid #e2e8f0;
    }
    /* Jam di kartu ini mengikuti jam server, bukan jam perangkat — labelnya jujur. */
    .clock-tz {
        display: block; margin: -4px 0 6px;
        font-size: 10.5px; font-weight: 700; letter-spacing: 1.4px;
        color: #94a3b8;
    }
    .mini-status-grid {
        display: grid; gap: 8px; margin-top: 12px; padding-top: 12px;
        grid-template-columns: 1fr 1fr;
        border-top: 1px dashed #e2e8f0;
    }
    .mini-status-box {
        padding: 12px 10px 10px; border-radius: 18px; text-align: center;
        display: flex; flex-direction: column;
        justify-content: center; align-items: center;
        border: 1px solid;
        transition: transform .2s ease, box-shadow .2s ease;
    }
    .mini-status-box:hover {
        transform: translateY(-2px);
    }
    .mini-status-box.box-masuk {
        background: linear-gradient(180deg, #f0fdf4 0%, #ecfdf5 100%);
        border-color: #dcfce7;
        box-shadow: 0 4px 12px -2px rgba(16, 185, 129, 0.08);
    }
    .mini-status-box.box-pulang {
        background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
        border-color: #e2e8f0;
        box-shadow: 0 4px 12px -2px rgba(100, 116, 139, 0.06);
    }
    .mini-status-box .box-title {
        font-weight: 800; text-transform: uppercase; margin-bottom: 5px; font-size: 10px; letter-spacing: .6px;
        display: inline-flex; align-items: center; gap: 5px;
    }
    .mini-status-box.box-masuk  .box-title { color: #15803d; }
    .mini-status-box.box-pulang .box-title { color: #475569; }
    .mini-status-box .box-title i {
        display: inline-flex; align-items: center; justify-content: center;
        width: 18px; height: 18px; border-radius: 6px;
        font-size: 11px;
    }
    .mini-status-box.box-masuk .box-title i {
        background: rgba(22, 163, 74, 0.15); color: #16a34a;
    }
    .mini-status-box.box-pulang .box-title i {
        background: rgba(100, 116, 139, 0.15); color: #64748b;
    }
    .mini-status-box .box-value  { font-weight: 900; color: #0f172a; font-size: 21px; letter-spacing: -.3px; font-variant-numeric: tabular-nums; }
    .box-pill {
        display: inline-flex; align-items: center; gap: 4px;
        margin-top: 6px; padding: 3px 10px; border-radius: 9999px;
        font-size: 10px; font-weight: 800;
    }
    .box-pill.pill-ok   { background: #dcfce7; color: #15803d; }
    .box-pill.pill-warn { background: #fef3c7; color: #b45309; }
    .box-pill.pill-mute { background: #f1f5f9; color: #64748b; }

    /* ── Mini section titles (AKSES PINTAR dkk) ──────────── */
    .mini-section-title {
        padding: 20px 18px 0;
        font-size: 11.5px; font-weight: 800; letter-spacing: 1.4px;
        color: #64748b; text-transform: uppercase;
        display: flex; align-items: center; justify-content: space-between;
    }

    /* ── Action grid ────────────────────────────────────────── */
    .action-grid {
        display: grid; grid-template-columns: repeat(4, 1fr);
        column-gap: 12px; row-gap: 16px;
        padding: 16px 18px 10px;
    }
    .action-item {
        display: flex; flex-direction: column;
        align-items: center; text-decoration: none;
        cursor: pointer; transition: transform .15s ease;
        width: 100%; margin: 0; padding: 0;
        background: transparent; border: 0;
        font: inherit; color: inherit;
        -webkit-tap-highlight-color: transparent;
    }
    /* Angkat tile hanya untuk pointer nyata: di layar sentuh :hover tertahan
       setelah tapped sehingga tile terlihat "terangkat" permanen. */
    @media (hover: hover) { .action-item:hover { transform: translateY(-2px); } }
    .action-item:focus-visible { outline: none; }
    .action-item:focus-visible .action-icon {
        box-shadow: 0 0 0 3px rgb(var(--brand-600-rgb) / 0.35), 0 8px 18px rgba(0, 0, 0, 0.12);
    }
    .action-icon {
        position: relative;
        display: flex; align-items: center; justify-content: center;
        margin-bottom: 8px;
        width: 58px; height: 58px;
        border-radius: 20px;
        font-size: 24px;
        transition: transform .28s cubic-bezier(.34,1.56,.64,1), box-shadow .28s ease, filter .2s ease;
        overflow: hidden;
    }
    .action-icon i, .action-icon .bi {
        width: 1em; height: 1em;
        display: inline-flex; align-items: center; justify-content: center;
        transition: transform .25s cubic-bezier(.34,1.56,.64,1);
    }
    .action-item:hover .action-icon i,
    .action-item:hover .action-icon .bi {
        transform: scale(1.12);
    }
    .action-item:active .action-icon {
        transform: scale(.91);
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
    }
    .action-label {
        font-weight: 700; color: #475569;
        text-align: center; line-height: 1.25;
        font-size: 12px; letter-spacing: -.15px;
        transition: color .2s ease;
    }
    .action-item:hover .action-label { color: #0f172a; }

    /* ── Primary Action Icons (Akses Pintar) ── */
    .icon-absen {
        background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
        color: #ffffff;
        box-shadow: 0 8px 18px -4px rgba(37, 99, 235, 0.45), inset 0 1px 0 rgba(255, 255, 255, 0.35);
        animation: pulseAbsenGlow 3s ease-in-out infinite;
    }
    .icon-scan {
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        color: #ffffff;
        box-shadow: 0 8px 18px -4px rgba(5, 150, 105, 0.42), inset 0 1px 0 rgba(255, 255, 255, 0.35);
    }
    .icon-izin {
        background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
        color: #ffffff;
        box-shadow: 0 8px 18px -4px rgba(245, 158, 11, 0.42), inset 0 1px 0 rgba(255, 255, 255, 0.35);
    }
    .icon-koreksi {
        background: linear-gradient(135deg, #8b5cf6 0%, #6d28d9 100%);
        color: #ffffff;
        box-shadow: 0 8px 18px -4px rgba(139, 92, 246, 0.42), inset 0 1px 0 rgba(255, 255, 255, 0.35);
    }

    /* ── Secondary Action Icons (Menu Lainnya) ── */
    .icon-jurnal {
        background: linear-gradient(135deg, #ecfeff 0%, #cffafe 100%);
        border: 1px solid #a5f3fc;
        color: #0891b2;
        box-shadow: 0 4px 12px -2px rgba(8, 145, 178, 0.16);
    }
    .icon-stats {
        background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
        border: 1px solid #fde68a;
        color: #d97706;
        box-shadow: 0 4px 12px -2px rgba(217, 119, 6, 0.16);
    }
    .icon-piket {
        background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%);
        border: 1px solid #bbf7d0;
        color: #16a34a;
        box-shadow: 0 4px 12px -2px rgba(22, 163, 74, 0.16);
    }
    .icon-poin {
        background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 100%);
        border: 1px solid #e9d5ff;
        color: #9333ea;
        box-shadow: 0 4px 12px -2px rgba(147, 51, 234, 0.16);
    }
    .icon-lembur {
        background: linear-gradient(135deg, #fff7ed 0%, #ffedd5 100%);
        border: 1px solid #fed7aa;
        color: #ea580c;
        box-shadow: 0 4px 12px -2px rgba(234, 88, 12, 0.16);
    }
    .icon-kalender {
        background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
        border: 1px solid #bfdbfe;
        color: #2563eb;
        box-shadow: 0 4px 12px -2px rgba(37, 99, 235, 0.16);
    }
    .icon-kartu-qr {
        background: linear-gradient(135deg, #eef2ff 0%, #e0e7ff 100%);
        border: 1px solid #c7d2fe;
        color: #4f46e5;
        box-shadow: 0 4px 12px -2px rgba(79, 70, 229, 0.16);
    }
    .icon-rekap-pdf {
        background: linear-gradient(135deg, #fef2f2 0%, #fee2e2 100%);
        border: 1px solid #fecaca;
        color: #dc2626;
        box-shadow: 0 4px 12px -2px rgba(220, 38, 38, 0.16);
    }

    /* Hover elevation on pointer devices */
    @media (hover: hover) {
        .action-item:hover .action-icon {
            transform: translateY(-3px) scale(1.03);
        }
        .action-item:hover .icon-absen {
            box-shadow: 0 12px 24px -2px rgba(37, 99, 235, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.45);
        }
        .action-item:hover .icon-scan {
            box-shadow: 0 12px 24px -2px rgba(5, 150, 105, 0.52), inset 0 1px 0 rgba(255, 255, 255, 0.45);
        }
        .action-item:hover .icon-izin {
            box-shadow: 0 12px 24px -2px rgba(245, 158, 11, 0.52), inset 0 1px 0 rgba(255, 255, 255, 0.45);
        }
        .action-item:hover .icon-koreksi {
            box-shadow: 0 12px 24px -2px rgba(139, 92, 246, 0.52), inset 0 1px 0 rgba(255, 255, 255, 0.45);
        }
        .action-item:hover .icon-jurnal,
        .action-item:hover .icon-stats,
        .action-item:hover .icon-piket,
        .action-item:hover .icon-poin,
        .action-item:hover .icon-lembur,
        .action-item:hover .icon-kalender,
        .action-item:hover .icon-kartu-qr,
        .action-item:hover .icon-rekap-pdf {
            box-shadow: 0 8px 20px -2px rgba(15, 23, 42, 0.12);
        }
    }

    /* Keyframe animations */
    @keyframes pulseAbsenGlow {
        0%, 100% {
            box-shadow: 0 8px 18px -4px rgba(37, 99, 235, 0.45), inset 0 1px 0 rgba(255, 255, 255, 0.35);
        }
        50% {
            box-shadow: 0 12px 24px -2px rgba(37, 99, 235, 0.65), 0 0 0 3.5px rgba(37, 99, 235, 0.20), inset 0 1px 0 rgba(255, 255, 255, 0.55);
        }
    }

    @keyframes menuTileIn {
        0% {
            opacity: 0;
            transform: translateY(14px) scale(0.92);
        }
        100% {
            opacity: 1;
            transform: translateY(0) scale(1);
        }
    }

    #extraMenuContainer.is-open .action-item {
        animation: menuTileIn 0.34s cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    #extraMenuContainer.is-open .action-item:nth-child(1) { animation-delay: 0.02s; }
    #extraMenuContainer.is-open .action-item:nth-child(2) { animation-delay: 0.05s; }
    #extraMenuContainer.is-open .action-item:nth-child(3) { animation-delay: 0.08s; }
    #extraMenuContainer.is-open .action-item:nth-child(4) { animation-delay: 0.11s; }
    #extraMenuContainer.is-open .action-item:nth-child(5) { animation-delay: 0.14s; }
    #extraMenuContainer.is-open .action-item:nth-child(6) { animation-delay: 0.17s; }
    #extraMenuContainer.is-open .action-item:nth-child(7) { animation-delay: 0.20s; }
    #extraMenuContainer.is-open .action-item:nth-child(8) { animation-delay: 0.23s; }

    .btn-toggle-menu {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px;
        font-weight: 700; background: #ffffff; border-radius: 9999px;
        cursor: pointer; border: 1px solid #e2e8f0;
        min-height: 40px; padding: 8px 20px; font-size: 12px; color: #475569;
        box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        transition: all .25s cubic-bezier(.34,1.56,.64,1);
    }
    .btn-toggle-menu:hover {
        background: #f8fafc; color: var(--brand-600); border-color: #cbd5e1;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
    }
    .btn-toggle-menu:active {
        transform: scale(.96);
    }
    .btn-toggle-menu i {
        font-size: 12px;
        transition: transform .35s cubic-bezier(.34,1.56,.64,1);
    }
    .btn-toggle-menu.active i { transform: rotate(180deg); }

    /* ── Koreksi Absensi ────────────────────────────────────── */
    .koreksi-head { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
    .koreksi-back { width: 40px; height: 40px; border-radius: 14px; display: flex; align-items: center; justify-content: center; padding: 0; flex-shrink: 0; font-size: 17px; }
    .koreksi-head h5 { margin: 0; font-size: 16.5px; font-weight: 800; color: #0f172a; letter-spacing: -.2px; }
    .koreksi-head p { margin: 2px 0 0; font-size: 11.5px; font-weight: 500; color: #94a3b8; }
    .koreksi-note {
        display: flex; align-items: flex-start; gap: 10px;
        margin-bottom: 16px; padding: 12px 14px;
        border-radius: 18px; border: 1px solid var(--primary-100); background: var(--primary-50);
    }
    .koreksi-note-ic {
        width: 32px; height: 32px; flex-shrink: 0;
        display: flex; align-items: center; justify-content: center;
        border-radius: 11px; background: var(--primary-100); color: var(--primary-600); font-size: 16px;
    }
    .koreksi-note p { margin: 1px 0 0; font-size: 12.5px; line-height: 1.55; font-weight: 500; color: var(--primary-900); }
    .koreksi-card { padding: 18px; }
    .koreksi-submit { min-height: 50px; font-size: 14px; border-radius: 16px !important; }
    .koreksi-history-head {
        display: flex; align-items: center; gap: 7px;
        padding: 0 4px; margin: 2px 0 10px;
        font-size: 11px; font-weight: 800; letter-spacing: 1px;
        text-transform: uppercase; color: #94a3b8;
    }
    .koreksi-history-head .bi { font-size: 14px; color: #cbd5e1; }

    /* Tombol "Coba lagi" pada state gagal-muat (riwayat, ranking, koreksi). */
    [data-muat-history], [data-muat-ranking], [data-muat-koreksi] {
        display: inline-flex; align-items: center; justify-content: center;
        vertical-align: middle; margin-top: 6px; padding: 7px 16px;
        border-radius: 9999px; border: 1px solid var(--brand-200);
        background: var(--brand-50); color: var(--brand-600) !important;
        font-size: 12px !important; font-weight: 800; line-height: 1.1;
        text-decoration: none !important;
        transition: transform .15s ease, background .15s ease;
    }
    [data-muat-history]:active, [data-muat-ranking]:active, [data-muat-koreksi]:active {
        transform: scale(.96); background: var(--brand-100);
    }
    /* Di dalam pesan gagal-muat yang sebaris teks, tombol dibuat lebih ringkas. */
    #koreksiMuatPesan [data-muat-koreksi] { margin: 0 0 0 6px; padding: 3px 10px; font-size: 10.5px !important; }
    @media (hover: hover) {
        [data-muat-history]:hover, [data-muat-ranking]:hover, [data-muat-koreksi]:hover { background: var(--brand-100); }
    }

    /* ── FaceScan biometric modal ────────────────────────────── */
    @keyframes facescanLaser {
        0% { top: 8%; opacity: .15; }
        50% { top: 88%; opacity: .6; }
        100% { top: 8%; opacity: .15; }
    }
    @keyframes facescanPop {
        0% { transform: scale(.5); opacity: 0; }
        70% { transform: scale(1.1); opacity: 1; }
        100% { transform: scale(1); opacity: 1; }
    }
    #facescan-modal .facescan-mono { font-family: 'JetBrains Mono', ui-monospace, monospace; }

    /* ── Section headers ────────────────────────────────────── */
    .section-header { padding: 0; display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; }
    .section-header h5 { margin: 0; font-weight: 800; font-size: 17px; color: #0f172a; letter-spacing: -.3px; }
    .timeline-container { padding: 0; }

    /* ── Clean White Tailwind Cards ─────────────────────────── */
    .m3-card {
        background: #ffffff;
        border-radius: 20px;
        padding: 16px;
        margin-bottom: 12px;
        border: 1px solid #f1f5f9;
        box-shadow: 0 3px 14px rgba(15, 23, 42, 0.03);
    }
    .m3-card-elevated {
        background: #ffffff;
        border-radius: 20px;
        border: 1px solid #f1f5f9;
        box-shadow: 0 4px 18px rgba(15, 23, 42, 0.04);
    }

    /* ── Avatar orang ───────────────────────────────────────── */
    /* Ukuran dikunci lewat CSS, bukan atribut width/height: preflight Tailwind
       menyetel img { height: auto }, sehingga atribut height kalah dan tiap
       foto tampil dengan rasio aslinya — ada yang tampak besar, ada yang kecil. */
    .foto-orang {
        flex-shrink: 0;
        width: 44px; height: 44px;
        object-fit: cover;
        border-radius: 12px;
        border: 1.5px solid #fff;
        background: #f1f5f9;
    }
    .foto-orang-lg { width: 64px; height: 64px; border-radius: 16px; }

    /* ── Activity cards ─────────────────────────────────────── */
    .activity-card {
        border-radius: 18px; padding: 14px 16px; margin-bottom: 10px;
        display: flex; align-items: center; gap: 14px;
        transition: all .15s ease;
        background: #ffffff;
        border: 1px solid #f1f5f9;
        box-shadow: 0 2px 8px rgba(15, 23, 42, 0.02);
    }
    .activity-card:active { background: #f8fafc; }
    .activity-icon { border-radius: 14px; display: flex; align-items: center; justify-content: center; width: 42px; height: 42px; font-size: 20px; flex-shrink: 0; }
    .bg-checkin  { background: #E8F5E9; color: #2E7D32; }
    .bg-checkout { background: #FFF3E0; color: #EF6C00; }
    .bg-dinas    { background: #E3F2FD; color: #1565C0; }
    .activity-info h6 { margin: 0; font-weight: 700; font-size: 13.5px; color: #0f172a; }
    .activity-info p  { margin: 0; font-size: 11.5px; color: #64748b; }
    .activity-time    { font-weight: 800; margin-left: auto; font-size: 13.5px; color: var(--brand-600); }

    /* ── Attendance cards (detailed check-in/out) ───────────── */
    .attendance-card {
        border-radius: 20px; padding: 16px;
        overflow: hidden; position: relative;
        background: #ffffff;
        border: 1px solid #f1f5f9;
        box-shadow: 0 4px 20px rgba(15, 23, 42, 0.04);
    }
    .attendance-card-head {
        display: flex; align-items: center; gap: 12px;
        padding-bottom: 12px; margin-bottom: 12px;
        border-bottom: 1px solid #f1f5f9;
    }
    .attendance-card-icon {
        border-radius: 14px; display: flex; align-items: center; justify-content: center;
        flex-shrink: 0; width: 40px; height: 40px;
        background: #f8fafc; color: var(--accent, var(--brand-600));
        border: 1px solid #f1f5f9;
    }
    .attendance-card-title    { font-weight: 800; line-height: 1.25; margin: 0; letter-spacing: -.2px; font-size: 14.5px; color: #0f172a; }
    .attendance-card-subtitle { font-weight: 600; font-size: 11px; color: #64748b; margin: 2px 0 0; }
    .attendance-time          { margin-left: auto; text-align: right; line-height: 1.25; }
    .attendance-time-main     { font-weight: 900; font-size: 20px; letter-spacing: -.8px; color: var(--accent, var(--brand-600)); }
    .attendance-time-sub      { font-weight: 700; margin-top: 2px; font-size: 10px; color: #94a3b8; }
    .attendance-photo {
        border-radius: 16px; overflow: hidden; aspect-ratio: 1;
        border: 1px solid #f1f5f9; background: #f8fafc;
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.06);
    }
    .attendance-photo img  { width: 100%; height: 100%; object-fit: cover; display: block; }
    .attendance-label      { font-weight: 800; text-transform: uppercase; margin-bottom: 2px; font-size: 9.5px; letter-spacing: .08em; color: #94a3b8; }
    .attendance-location   { font-weight: 800; line-height: 1.35; margin-bottom: 4px; color: #0f172a; font-size: 13.5px; }
    .attendance-meta       { display: flex; align-items: center; gap: 5px; font-weight: 600; color: #64748b; font-size: 11px; }

    /* ── Chips ──────────────────────────────────────────────── */
    .chip {
        display: inline-flex; align-items: center; gap: 3px;
        font-weight: 700; border-radius: 9999px; white-space: nowrap;
        padding: 3px 8px; font-size: 10px; letter-spacing: .01em;
    }
    .chip-success { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .chip-danger  { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
    .chip-warning { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .chip-primary { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .chip-solid   { background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: #fff; box-shadow: 0 2px 8px rgba(16, 185, 129, 0.25); }

    /* ── Calendar ───────────────────────────────────────────── */
    .calendar-grid    { display: grid; grid-template-columns: repeat(7, 1fr); gap: 6px; margin-top: 10px; }
    .cal-day-header   { text-align: center; font-weight: 700; padding-bottom: 6px; font-size: 10px; color: #64748b; }
    .cal-day {
        display: flex; align-items: center; justify-content: center;
        font-weight: 700; border-radius: 12px;
        position: relative; transition: all .2s;
        aspect-ratio: 1; font-size: 12.5px;
        color: #1e293b; background: #f8fafc;
        border: 1px solid #f1f5f9;
    }
    .cal-day.today { background: var(--brand-600); color: #fff; border-color: var(--brand-600); box-shadow: 0 3px 10px rgb(var(--brand-600-rgb) / 0.35); }
    .cal-day.has-status::after {
        content: ''; position: absolute; bottom: 4px;
        width: 4px; height: 4px; border-radius: 50%; background: currentColor;
    }

    /* ── Form Inputs ────────────────────────────────────────── */
    /* 16px = ambang iOS agar fokus input tidak memicu zoom otomatis */
    .m3-input {
        width: 100%; min-width: 0; color: #0f172a; background: #f8fafc; outline: none;
        border: 1.5px solid #e2e8f0; border-radius: 14px;
        padding: 10px 14px; font-size: 16px; font-weight: 500; line-height: 1.35;
        transition: all 0.2s ease;
    }
    .m3-input::placeholder { font-size: 14px; color: #94a3b8; }
    .m3-input:focus {
        background: #ffffff; border-color: var(--brand-600);
        box-shadow: 0 0 0 3.5px rgb(var(--brand-600-rgb) / 0.12);
    }
    select.m3-input {
        appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8'%3E%3Cpath d='M1 2l5 4 5-4' stroke='%2364748b' stroke-width='1.75' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: right 14px center;
        padding-right: 36px;
    }

    /* Input terkunci ikut terlihat terkunci — dipakai antara lain oleh
       pemilih tanggal koreksi saat datanya gagal dimuat. */
    .m3-input:disabled { opacity: .6; cursor: not-allowed; }

    /* ── Tab content ──────────────────────────────────────────
       Perpindahan tab diganti sinkron (lihat showTab) lalu diberi animasi
       masuk lewat .fade-in-up, bukan fadeIn/fadeOut jQuery: animasi asinkron
       meninggalkan jendela balapan bila guru mengetuk nav cepat.
       Versi tab sengaja memulai dari opacity .35 (bukan 0): kalau animasi
       tidak sempat berjalan — webview ditahan di latar — konten tetap terbaca. */
    .main-content { margin-top: 14px; }
    .tab-content-tw.fade-in-up { animation: tabIn .28s ease-out; }
    @keyframes tabIn {
        0%   { opacity: .35; transform: translateY(10px); }
        100% { opacity: 1;   transform: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        .fade-in-up, .tab-content-tw.fade-in-up { animation: none; }
    }

    /* Tombol kembali ikon di header tab — target sentuh minimal 42px */
    .btn-back {
        display: inline-flex; align-items: center; justify-content: center;
        min-width: 42px; min-height: 42px; padding: 9px;
        border-radius: 9999px; flex-shrink: 0;
    }
    .btn-back:active { transform: scale(.94); }
    .btn-back i { pointer-events: none; }

    /* Tombol submit form — umpan balik tekan (Tailwind scale-98 tidak tersedia) */
    .btn-submit-mobile { transition: transform .15s ease, filter .15s ease; }
    .btn-submit-mobile:active { transform: scale(.98); filter: brightness(.97); }

    /* Nominal denda di kartu ranking — target sentuh lebih besar dari teksnya */
    .score-denda {
        display: inline-flex; align-items: center; gap: 2px;
        margin: 2px 0 -2px auto; padding: 3px 0; min-height: 22px;
        background: none; border: 0; cursor: pointer;
        font: inherit; font-size: 10.5px; font-weight: 800; line-height: 1;
        color: #dc2626; text-decoration: none;
        -webkit-tap-highlight-color: transparent;
    }
    .score-denda:active { opacity: .65; }

    /* ── Stats Cards & Material UI ───────────────────────────── */
    .progress-m3 {
        background: #f1f5f9;
        border-radius: 9999px;
        height: 8px;
        overflow: hidden;
        margin-top: 10px;
        width: 100%;
    }
    .progress-m3-bar {
        background: linear-gradient(90deg, #10b981 0%, #14b8a6 100%);
        height: 100%;
        border-radius: 9999px;
        transition: width 0.5s ease;
    }
    /* ── Action item active states with colors matching each icon ── */
    .action-item:has(.icon-absen),
    .action-item#btn-absen {
        --active-color: #2563eb;
        --active-glow: rgba(37, 99, 235, 0.45);
    }
    .action-item:has(.icon-scan) {
        --active-color: #059669;
        --active-glow: rgba(5, 150, 105, 0.45);
    }
    .action-item:has(.icon-izin),
    .action-item[data-tab="izin"] {
        --active-color: #d97706;
        --active-glow: rgba(217, 119, 6, 0.45);
    }
    .action-item:has(.icon-koreksi),
    .action-item[data-tab="koreksi"] {
        --active-color: #7c3aed;
        --active-glow: rgba(124, 58, 237, 0.45);
    }
    .action-item:has(.icon-stats),
    .action-item[data-tab="history"] {
        --active-color: #d97706;
        --active-glow: rgba(217, 119, 6, 0.45);
    }
    .action-item:has(.icon-jurnal) {
        --active-color: #0891b2;
        --active-glow: rgba(8, 145, 178, 0.45);
    }
    .action-item:has(.icon-piket) {
        --active-color: #16a34a;
        --active-glow: rgba(22, 163, 74, 0.45);
    }
    .action-item:has(.icon-poin) {
        --active-color: #9333ea;
        --active-glow: rgba(147, 51, 234, 0.45);
    }
    .action-item:has(.icon-lembur) {
        --active-color: #ea580c;
        --active-glow: rgba(234, 88, 12, 0.45);
    }
    .action-item:has(.icon-kalender) {
        --active-color: #2563eb;
        --active-glow: rgba(37, 99, 235, 0.45);
    }
    .action-item:has(.icon-kartu-qr) {
        --active-color: #4f46e5;
        --active-glow: rgba(79, 70, 229, 0.45);
    }
    .action-item:has(.icon-rekap-pdf) {
        --active-color: #dc2626;
        --active-glow: rgba(220, 38, 38, 0.45);
    }

    .action-item.active .action-icon {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px var(--active-color, var(--brand-600)), 0 8px 20px -4px var(--active-glow, rgb(var(--brand-600-rgb) / 0.45)) !important;
        transform: scale(1.08);
    }
    .action-item.active .action-label {
        color: var(--active-color, var(--brand-600));
        font-weight: 800;
        position: relative;
    }
    .action-item.active .action-label::after {
        content: '';
        display: block;
        width: 14px;
        height: 3px;
        border-radius: 9999px;
        background: var(--active-color, var(--brand-600));
        margin: 3px auto 0;
        animation: tabIn 0.25s ease;
    }

    /* Fallback selectors for broader browser engine compatibility */
    .action-item.active .icon-absen {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px #2563eb, 0 8px 20px -4px rgba(37, 99, 235, 0.45) !important;
    }
    .action-item.active .icon-scan {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px #059669, 0 8px 20px -4px rgba(5, 150, 105, 0.45) !important;
    }
    .action-item.active .icon-izin,
    .action-item[data-tab="izin"].active .action-icon {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px #d97706, 0 8px 20px -4px rgba(217, 119, 6, 0.45) !important;
    }
    .action-item.active .icon-koreksi,
    .action-item[data-tab="koreksi"].active .action-icon {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px #7c3aed, 0 8px 20px -4px rgba(124, 58, 237, 0.45) !important;
    }
    .action-item.active .icon-stats,
    .action-item[data-tab="history"].active .action-icon {
        box-shadow: 0 0 0 3px #ffffff, 0 0 0 5.5px #d97706, 0 8px 20px -4px rgba(217, 119, 6, 0.45) !important;
    }
    .action-item[data-tab="izin"].active .action-label {
        color: #d97706;
    }
    .action-item[data-tab="izin"].active .action-label::after {
        background: #d97706;
    }
    .action-item[data-tab="koreksi"].active .action-label {
        color: #7c3aed;
    }
    .action-item[data-tab="koreksi"].active .action-label::after {
        background: #7c3aed;
    }
    .action-item[data-tab="history"].active .action-label {
        color: #d97706;
    }
    .action-item[data-tab="history"].active .action-label::after {
        background: #d97706;
    }

    /* ── Skeleton loading ───────────────────────────────────── */
    .skeleton-text { height: 12px; border-radius: 6px; }
</style>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600;700;800&display=swap" rel="stylesheet">
@endsection

@section('content')
<!-- Dimuat di awal konten: skrip inline bagian bawah halaman sudah memanggil witaNow(). -->
<script src="{{ url('assets/js/wita-clock.js?v=' . (@filemtime(public_path() . '/' . 'assets/js/wita-clock.js') ?: time())) }}"></script>
<script>
    // Jam perangkat bisa WIB/WIT; server selalu WITA. Sekali saja: stamp
    // dibekukan saat render, jadi witaInit() ulang dengan stamp identik justru
    // membekukan jam di waktu load.
    witaInit('{{ date('Y-m-d H:i:s') }}');
</script>
<div x-data="presensiPage({
        baseUrl: '{{ url('/') }}',
        month: '{{ date('Y-m') }}',
        clock: '{{ date('H:i:s') }}'
    })" style="display: contents">
<div id="ptr-element" @touchstart.passive="ptrStart($event)" @touchend.passive="ptrEnd($event)">
    <!-- Hero Section -->
    <div class="hero-section">
        <!-- Background Graphic Decorations -->
        <div class="hero-decorations" aria-hidden="true">
            <svg class="hero-decor-svg" viewBox="0 0 500 220" preserveAspectRatio="none">
                <path d="M0,70 C160,150 340,10 500,60 L500,0 L0,0 Z" fill="rgba(255,255,255,0.08)" />
                <path d="M0,130 C190,50 310,160 500,95 L500,0 L0,0 Z" fill="rgba(255,255,255,0.05)" />
                <circle cx="440" cy="30" r="55" fill="rgba(255,255,255,0.12)" />
                <circle cx="70" cy="180" r="75" fill="rgba(251,191,36,0.18)" />
            </svg>
            <div class="hero-pattern-dots"></div>
            <div class="hero-bubble bubble-1"></div>
            <div class="hero-bubble bubble-2"></div>
            <div class="hero-sparkle spark-1">✦</div>
            <div class="hero-sparkle spark-2">✦</div>
            <div class="hero-sparkle spark-3">✨</div>
        </div>

        <div class="user-profile">
            <div class="greeting-text">
                <?php
                $hour = date('H');
                $greetTime = $hour < 12 ? 'Selamat Pagi' : ($hour < 15 ? 'Selamat Siang' : ($hour < 18 ? 'Selamat Sore' : 'Selamat Malam'));
                $fullName = !empty($user->nama_guru) ? $user->nama_guru : (!empty($user->first_name) ? trim($user->first_name . ' ' . $user->last_name) : $user->username);
                $firstName = explode(' ', trim($fullName))[0];
                ?>
                <p class="mb-1">{{ $greetTime }},</p>
                <h4>{{ $firstName }},</h4>

            </div>
            <div class="avatar-wrapper">
                <a href="{{ url('presensi/profile') }}" class="block relative">
                    <?php $avatar = \App\Services\AvatarService::tampilan($user->foto ?? '', $fullName); ?>
                    <img src="{{ $avatar }}" alt="Avatar" class="avatar-main shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                    <?php if ($attendance && $attendance->jam_masuk && !$attendance->jam_pulang): ?>
                        <span class="absolute bottom-0 end-0 rounded-full" style="width: 13px; height: 13px; background: #10b981; border: 2.5px solid #fff; margin-bottom: 2px; margin-right: 2px;"></span>
                    <?php endif; ?>
                </a>
            </div>
        </div>
        <?php
        // ── Deteksi Status Kehadiran Khusus (Izin, Sakit, Cuti, Dinas Luar) ──
        $statusMasukRaw  = strtoupper(trim((string) ($attendance->status_masuk ?? '')));
        $statusPulangRaw = strtoupper(trim((string) ($attendance->status_pulang ?? '')));
        $permitJenis     = strtolower(trim((string) ($todayPermit->jenis ?? '')));
        $permitStatus    = strtolower(trim((string) ($todayPermit->status ?? '')));

        $isIzin  = ($statusMasukRaw === 'IJIN' || $statusMasukRaw === 'IZIN' || ($todayPermit && in_array($permitJenis, ['ijin', 'izin']) && $permitStatus === 'approved'));
        $isSakit = ($statusMasukRaw === 'SAKIT' || ($todayPermit && $permitJenis === 'sakit' && $permitStatus === 'approved'));
        $isCuti  = ($statusMasukRaw === 'CUTI' || ($todayPermit && $permitJenis === 'cuti' && $permitStatus === 'approved'));
        $isDinas = (strpos($statusMasukRaw, 'DINAS') !== false || ($todayPermit && in_array($permitJenis, ['dinas', 'dinas luar', 'tugas luar']) && $permitStatus === 'approved'));
        $isSpecialLeave = ($isIzin || $isSakit || $isCuti || $isDinas);
        $isPendingPermit = (!$isSpecialLeave && $todayPermit && $permitStatus === 'pending');

        $specialType   = null;
        $specialTitle  = '';
        $specialBadge  = '';
        $specialColor  = '#64748b';
        $specialBg     = '#f8fafc';
        $specialBorder = '#e2e8f0';
        $specialIcon   = 'bi-info-circle-fill';
        $specialReason = $attendance->keterangan ?? ($todayPermit->keterangan ?? ($todayPermit->alasan ?? ''));

        if ($isIzin) {
            $specialType   = 'izin';
            $specialTitle  = 'Izin Tidak Hadir';
            $specialBadge  = 'Izin Resmi';
            $specialColor  = '#d97706';
            $specialBg     = '#fffbeb';
            $specialBorder = '#fde68a';
            $specialIcon   = 'bi-calendar2-check-fill';
        } elseif ($isSakit) {
            $specialType   = 'sakit';
            $specialTitle  = 'Keterangan Sakit';
            $specialBadge  = 'Surat Sakit';
            $specialColor  = '#e11d48';
            $specialBg     = '#fff1f2';
            $specialBorder = '#fecdd3';
            $specialIcon   = 'bi-heart-pulse-fill';
        } elseif ($isCuti) {
            $specialType   = 'cuti';
            $specialTitle  = 'Cuti Kerja';
            $specialBadge  = 'Cuti Resmi';
            $specialColor  = '#7c3aed';
            $specialBg     = '#f5f3ff';
            $specialBorder = '#ddd6fe';
            $specialIcon   = 'bi-umbrella-fill';
        } elseif ($isDinas) {
            $specialType   = 'dinas';
            $specialTitle  = 'Tugas Dinas Luar';
            $specialBadge  = ($statusMasukRaw === 'DINAS_PENDING') ? 'Dinas (Pending)' : 'Dinas Luar';
            $specialColor  = '#0284c7';
            $specialBg     = '#f0f9ff';
            $specialBorder = '#bae6fd';
            $specialIcon   = 'bi-briefcase-fill';
        }

        // Custom greeting jika ada izin/sakit/cuti/dinas
        $effectiveGreeting = $greeting;
        if ($isSakit) {
            $effectiveGreeting = "Semoga lekas sembuh dan pulih kembali!";
        } elseif ($isIzin) {
            $effectiveGreeting = "Izin Anda tercatat resmi. Selamat beraktivitas.";
        } elseif ($isCuti) {
            $effectiveGreeting = "Cuti Anda tercatat resmi. Nikmati waktu istirahat.";
        } elseif ($isDinas) {
            $effectiveGreeting = "Selamat bertugas dinas luar hari ini!";
        }
        ?>

        <?php if (!empty($effectiveGreeting)): ?>
        <div class="motivation-box" role="status">
            <i class="bi bi-stars" aria-hidden="true"></i>
            <span>{{ $effectiveGreeting }}</span>
        </div>
        <?php endif; ?>
    </div>

    <!-- Clock & Status Card -->
    <div class="status-card">
        <div class="clock-display">
            <div id="digitalClock" x-text="clock">{{ date('H:i:s') }}</div>
            <span class="clock-tz">WITA</span>
            <div id="digitalDate" x-text="dateLabel">Mendeteksi waktu...</div>
        </div>
        
        <?php
        $isHariLiburAtauMinggu = !empty($is_holiday) || ((int) date('N') === 7);
        $jamMasukTampil = ($attendance && !empty($attendance->jam_masuk) && strpos((string) $attendance->jam_masuk, '0000-00-00') !== 0)
            ? date('H:i', strtotime($attendance->jam_masuk)) : null;
        $jamPulangTampil = ($attendance && !empty($attendance->jam_pulang) && strpos((string) $attendance->jam_pulang, '0000-00-00') !== 0)
            ? date('H:i', strtotime($attendance->jam_pulang)) : null;
        ?>

        <?php if (!$isHariLiburAtauMinggu || $jamMasukTampil !== null): ?>
        <div class="mini-status-grid">
            <?php
            // Badge status masuk/pulang ala referensi
            $stMasuk = strtoupper(trim((string) ($attendance->status_masuk ?? '')));
            $telatMnt = (int) ($attendance->telat_menit ?? 0);
            if ($jamMasukTampil !== null) {
                if ($stMasuk === 'ONTIME') {
                    $masukBadge = '<span class="box-pill pill-ok"><i class="bi bi-check-circle-fill"></i>Tepat Waktu</span>';
                } elseif ($stMasuk === 'LATE') {
                    $masukBadge = '<span class="box-pill pill-warn"><i class="bi bi-exclamation-circle-fill"></i>Terlambat' . ($telatMnt > 0 ? ' ' . $telatMnt . ' mnt' : '') . '</span>';
                } else {
                    $statusLabel = ucwords(strtolower(str_replace('_', ' ', (string) $attendance->status_masuk)));
                    $masukBadge = '<span class="box-pill pill-ok"><i class="bi bi-check-circle-fill"></i>' . e($statusLabel) . '</span>';
                }
            } else {
                $masukBadge = '<span class="box-pill pill-mute">Belum Absen</span>';
            }
            if ($jamPulangTampil !== null) {
                $pulangBadge = '<span class="box-pill pill-mute"><i class="bi bi-check-circle"></i>Selesai Shift</span>';
            } elseif ($jamMasukTampil !== null) {
                $pulangBadge = '<span class="box-pill pill-mute">Belum Pulang</span>';
            } else {
                $pulangBadge = '<span class="box-pill pill-mute">--:--</span>';
            }
            ?>
            <div class="mini-status-box box-masuk">
                <span class="box-title"><i class="bi bi-box-arrow-in-right"></i>Jam Masuk</span>
                <span class="box-value">{{ $jamMasukTampil ?? '--:--' }}</span>
                {!! $masukBadge !!}
            </div>
            <div class="mini-status-box box-pulang">
                <span class="box-title"><i class="bi bi-box-arrow-right"></i>Jam Pulang</span>
                <span class="box-value">{{ $jamPulangTampil ?? '--:--' }}</span>
                {!! $pulangBadge !!}
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$face_registered): ?>
    <div class="mx-4 mt-3">
        <div class="flex items-center gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-3 py-2 text-[13px] text-amber-900 shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill text-amber-500 shrink-0"></i>
            <span class="grow">Wajah belum didaftarkan. <a href="{{ url('presensi/profile') }}" class="font-bold text-amber-800 underline ml-1 hover:text-amber-900">Daftar sekarang</a></span>
        </div>
    </div>
    <?php endif; ?>

    <!-- Action Grid: Utama -->
    <div class="mini-section-title">
        <span>Akses Pintar</span>
        <span class="text-[10.5px] font-semibold text-slate-400 lowercase tracking-normal">menu utama</span>
    </div>
    <div class="action-grid pb-1">
        <button type="button" class="action-item" id="btn-absen">
            <span class="action-icon icon-absen">
                <i class="bi bi-person-bounding-box" aria-hidden="true"></i>
            </span>
            <span class="action-label">Absen</span>
        </button>
        <a class="action-item" href="{{ url('guru/presensi-siswa' . (auth()->id() ? '?h=' . \App\Http\Controllers\Guru\PresensiSiswaQrController::generateHash((int) auth()->id()) : '')) }}">
            <span class="action-icon icon-scan">
                <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
            </span>
            <span class="action-label">Scan QR</span>
        </a>
        <button type="button" class="action-item" data-tab="izin" aria-controls="content-izin" :class="tab === 'izin' ? 'active' : ''">
            <span class="action-icon icon-izin">
                <i class="bi bi-calendar-event" aria-hidden="true"></i>
            </span>
            <span class="action-label">Izin/Sakit</span>
        </button>
        <button type="button" class="action-item" data-tab="koreksi" aria-controls="content-koreksi" :class="tab === 'koreksi' ? 'active' : ''">
            <span class="action-icon icon-koreksi">
                <i class="bi bi-pencil-square" aria-hidden="true"></i>
            </span>
            <span class="action-label">Koreksi</span>
        </button>
    </div>

    <!-- Toggle Button -->
    <div class="flex justify-center px-4 mb-1">
        <button type="button" class="btn-toggle-menu" id="btnToggleMenu" @click="toggleMenu()" :class="menuOpen ? 'active' : ''" :aria-expanded="menuOpen ? 'true' : 'false'" aria-controls="extraMenuContainer">
            <span id="toggleMenuText" x-text="menuOpen ? 'Tutup Menu' : 'Menu Lainnya'">Menu Lainnya</span>
            <i class="bi bi-chevron-down ml-1" id="toggleMenuIcon" aria-hidden="true"></i>
        </button>
    </div>

    <!-- Action Grid: Menu Tambahan (Toggleable) -->
    <div id="extraMenuContainer" x-show="menuOpen" x-cloak :class="menuOpen ? 'is-open' : ''">
        <div class="action-grid pt-2 pb-2">
            <a class="action-item" href="{{ url('guru/jurnal') }}">
                <span class="action-icon icon-jurnal">
                    <i class="bi bi-journal-text" aria-hidden="true"></i>
                </span>
                <span class="action-label">Jurnal</span>
            </a>
            <button type="button" class="action-item" data-tab="history" aria-controls="content-history" :class="tab === 'history' ? 'active' : ''">
                <span class="action-icon icon-stats">
                    <i class="bi bi-graph-up-arrow" aria-hidden="true"></i>
                </span>
                <span class="action-label">Statistik</span>
            </button>
            <a class="action-item" href="{{ url('guru/piket') }}">
                <span class="action-icon icon-piket">
                    <i class="bi bi-people-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Piket</span>
            </a>
            <a class="action-item" href="{{ url('guru/reward') }}">
                <span class="action-icon icon-poin">
                    <i class="bi bi-award-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Poin</span>
            </a>
            <a class="action-item" href="{{ url('guru/lembur') }}">
                <span class="action-icon icon-lembur">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                </span>
                <span class="action-label">Lembur</span>
            </a>
            <a class="action-item" href="{{ url('guru/kalender') }}">
                <span class="action-icon icon-kalender">
                    <i class="bi bi-calendar-check-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Kalender</span>
            </a>
            <button type="button" class="action-item" id="btn-teacher-qr">
                <span class="action-icon icon-kartu-qr">
                    <i class="bi bi-qr-code" aria-hidden="true"></i>
                </span>
                <span class="action-label">Kartu QR</span>
            </button>
            <button type="button" class="action-item" id="btn-rekap-pdf" onclick="openRekapModal()">
                <span class="action-icon icon-rekap-pdf">
                    <i class="bi bi-file-earmark-pdf-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Rekap PDF</span>
            </button>
        </div>
    </div>

    <!-- Jadwal Hari Ini -->
    <?php if (!empty($jadwal)): ?>
    <?php $belumDijurnal = count(array_filter($jadwal, static fn($x) => empty($x['sudah_dijurnal']) && empty($x['menunggu_validasi']))); ?>
    <?php $menungguValidasi = count(array_filter($jadwal, static fn($x) => !empty($x['menunggu_validasi']))); ?>
    <div class="px-4 mt-3">
        <div class="section-header px-0">
            <h5><i class="bi bi-calendar-week mr-2 text-brand-600"></i>Jadwal Hari Ini</h5>
            <div class="flex items-center gap-2">
                <?php if (!empty($is_holiday)): ?>
                <span class="{{ $badgeDasar }} bg-slate-100 text-slate-600"><i class="bi bi-calendar-x mr-1"></i>Hari libur</span>
                <?php elseif ($belumDijurnal > 0): ?>
                <span class="{{ $badgeDasar }} bg-sky-100 text-sky-700">{{ (int) $belumDijurnal }} belum dijurnal</span>
                <?php elseif ($menungguValidasi > 0): ?>
                <span class="{{ $badgeDasar }} bg-amber-100 text-amber-700"><i class="bi bi-shield-check mr-1"></i>{{ (int) $menungguValidasi }} menunggu validasi</span>
                <?php else: ?>
                <span class="{{ $badgeDasar }} bg-green-100 text-green-700"><i class="bi bi-check2-circle mr-1"></i>Semua terjurnal</span>
                <?php endif; ?>
                <a href="{{ url('guru/jadwal') }}" class="text-sm font-semibold text-brand-600 no-underline">Lihat Semua</a>
            </div>
        </div>
        <?php 
        $waktuSekarang = date('H:i');
        $kelasSekarang = null;
        foreach ($jadwal as $j):
            if ($waktuSekarang >= $j['dari'] && $waktuSekarang <= $j['sampai']) {
                $kelasSekarang = $j;
            }
        endforeach;
        ?>
        <?php if ($kelasSekarang): ?>
        <div class="mb-3 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-[13px] text-emerald-900" role="status">
            <i class="bi bi-bell-fill text-emerald-600"></i>
            <div>Sedang jam mengajar <b>{{ $kelasSekarang['nama_mapel'] }}</b> di <b>{{ $kelasSekarang['nama_kelas'] }}</b></div>
        </div>
        <?php endif; ?>
        <div class="flex gap-2 overflow-x-auto pb-2" style="-webkit-overflow-scrolling: touch;">
            <?php foreach ($jadwal as $j):
                $isSekarang = ($waktuSekarang >= $j['dari'] && $waktuSekarang <= $j['sampai']);
                $isAkanDatang = ($waktuSekarang < $j['dari']);
            ?>
            <div class="shrink-0 w-[215px] rounded-2xl bg-white border border-slate-100 p-3.5 shadow-sm transition-all duration-200 {{ $isSekarang ? 'shadow-md ring-1 ring-emerald-500/20' : '' }}">
                <div>
                    <div class="text-[13.5px] font-bold text-slate-800 line-clamp-1">{{ $j['nama_mapel'] }}</div>
                    <div class="text-xs text-slate-400 mt-0.5">{{ $j['nama_kelas'] }}</div>
                    <div class="mt-2.5 flex justify-between items-center">
                        <span class="{{ $badgeDasar }} bg-slate-100 text-slate-600">{{ $j['dari'] }} - {{ $j['sampai'] }}</span>
                        <?php if ($isSekarang): ?>
                        <span class="{{ $badgeDasar }} bg-green-100 text-green-700"><i class="bi bi-play-fill"></i> Sekarang</span>
                        <?php elseif ($isAkanDatang): ?>
                        <span class="{{ $badgeDasar }} bg-sky-100 text-sky-700">Akan Datang</span>
                        <?php else: ?>
                        <span class="{{ $badgeDasar }} bg-slate-100 text-slate-600">Selesai</span>
                        <?php endif; ?>
                    </div>
                    <div class="mt-2.5 flex items-center gap-1.5">
                        <?php if ($isSekarang): ?>
                        <a href="{{ url("guru/presensi-siswa/kelas/{$j['id_kelas']}?id_mapel=" . (int) ($j['id_mapel'] ?? 0)) }}" class="{{ $btnSm }} border-transparent bg-emerald-600 hover:bg-emerald-700 text-white flex-1 shadow-xs">
                            <i class="bi bi-people-fill mr-1"></i>Presensi
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($j['sudah_dijurnal']) && (int) ($j['id_jurnal'] ?? 0) > 0): ?>
                        <a href="{{ url('guru/jurnal/edit/' . (int) $j['id_jurnal']) }}" class="{{ $btnSm }} flex-1 shadow-xs" style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;">
                            <i class="bi bi-check2-circle mr-1"></i>Sudah Dijurnal
                        </a>
                        <?php elseif (!empty($j['menunggu_validasi']) && (int) ($j['id_jurnal'] ?? 0) > 0): ?>
                        <?php $ditolak = strtoupper((string) ($j['validasi_status'] ?? '')) === 'REJECTED'; ?>
                        <a href="{{ url(($ditolak ? 'guru/jurnal/edit/' : 'guru/jurnal/detail/') . (int) $j['id_jurnal']) }}" class="{{ $btnSm }} flex-1 shadow-xs" style="background: {{ $ditolak ? '#fff1f2' : '#fffbeb' }}; color: {{ $ditolak ? '#be123c' : '#b45309' }}; border: 1px solid {{ $ditolak ? '#fecdd3' : '#fde68a' }};">
                            <i class="bi {{ $ditolak ? 'bi-x-circle' : 'bi-shield-check' }} mr-1"></i>{{ $ditolak ? 'Perbaiki' : 'Menunggu Validasi' }}
                        </a>
                        <?php else: ?>
                        <a href="{{ url('guru/jurnal/create') . '?' . http_build_query(['id_jadwal' => (int) ($j['id_jadwal'] ?? 0), 'kelas' => (int) $j['id_kelas'], 'mapel' => (int) ($j['id_mapel'] ?? 0), 'kembali' => 'absen']) }}" class="{{ $btnSm }} flex-1 shadow-xs" style="background: var(--primary-600); color: #fff;">
                            <i class="bi bi-journal-text mr-1"></i>Isi Jurnal
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>


    <!-- Content Sections -->
    <div class="main-content">
        <!-- Home / Timeline -->
        <div id="content-timeline" class="tab-content-tw px-4 pb-5" x-show="tab === 'home'" :class="tab === 'home' ? 'fade-in-up' : ''">
            <div class="section-header px-0">
                <h5>Timeline Hari Ini</h5>
                <a href="#" class="text-sm font-semibold text-brand-600 no-underline" style="padding:6px;margin:-6px;display:inline-flex;border-radius:9999px;" onclick="location.reload();return false;" aria-label="Muat ulang halaman" title="Muat ulang"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></a>
            </div>
            
            <div class="timeline-container pb-0 px-0">
                <?php if ($attendance || $isSpecialLeave || $isPendingPermit): ?>
                    <!-- Jam Kerja (penuh satu baris; poin hari ini menempel di badge status) -->
                    <div class="mb-3 mx-0">
                          <div>
                              <?php
                              $namaHariPanjang = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'][(int)date('w')];
                              $jkMasuk = $jamKerja['masuk'] ?? substr((string)($setting->jam_masuk ?? '07:00'), 0, 5);
                              $jkPulang = $jamKerja['pulang'] ?? substr((string)($setting->jam_pulang ?? '15:00'), 0, 5);
                              // Durasi shift untuk label — sadar shift lintas tengah malam
                              $jkDurJam = 0;
                              try {
                                  $aMin = ((int)substr($jkMasuk, 0, 2)) * 60 + (int)substr($jkMasuk, 3, 2);
                                  $bMin = ((int)substr($jkPulang, 0, 2)) * 60 + (int)substr($jkPulang, 3, 2);
                                  $jkDurMenit = $bMin > $aMin ? ($bMin - $aMin) : ($bMin + 1440 - $aMin);
                                  $jkDurJam = (int) round($jkDurMenit / 60);
                              } catch (\Throwable $e) {}
                              $jkNormDt = function ($v) { $v = trim((string) $v); if ($v === '' || strpos($v, '0000-00-00') === 0) return null; return $v; };
                              $jkSudahMasuk = $attendance && $jkNormDt($attendance->jam_masuk) !== null;
                              $jkSudahPulang = $jkSudahMasuk && $jkNormDt($attendance->jam_pulang) !== null;
                              $jkLibur = !empty($is_holiday);
                              // Waktu kerja REAL user (HH:MM) — fondasi mode dinamis.
                              // Format DB: 'Y-m-d H:i:s' (atau 'H:i:s' / 'H:i').
                              $jkRealHM = function ($v) {
                                  $v = trim((string) $v);
                                  if (strlen($v) >= 16) return substr($v, 11, 5);
                                  return substr($v, 0, 5);
                              };
                              $jkMasukReal = $jkSudahMasuk ? $jkRealHM($jkNormDt($attendance->jam_masuk)) : '';
                              $jkPulangReal = $jkSudahPulang ? $jkRealHM($jkNormDt($attendance->jam_pulang)) : '';
                              $jkState = $jkLibur ? 'libur' : (!$jkSudahMasuk ? 'belum' : (!$jkSudahPulang ? 'bekerja' : 'selesai'));
                              // Poin hari ini (dahulu card tersendiri) — kini menempel di badge.
                              $jkPoinText = '';
                              $jkPoinColor = '#15803d';
                              if ($jkSudahMasuk) {
                                  if ($isDinas) {
                                      $jkPoinText = '+10.0 pts';
                                      $jkPoinColor = '#0284c7';
                                  } else {
                                      $jkPoin = 0.0;
                                      if ($attendance->status_masuk === 'ONTIME') {
                                          $jkPoin += 10.0;
                                      } elseif ($attendance->status_masuk === 'LATE') {
                                          $jkPoin -= 5.0;
                                          if (!empty($attendance->telat_menit)) {
                                              $jkPoin -= ($attendance->telat_menit * 0.1);
                                          }
                                      }
                                      if (!empty($attendance->datang_awal_menit)) {
                                          $jkPoin += ($attendance->datang_awal_menit * 0.05);
                                      }
                                      if (!empty($attendance->pulang_akhir_menit)) {
                                          $jkPoin += ($attendance->pulang_akhir_menit * 0.05);
                                      }
                                      if (!empty($attendance->pulang_cepat_menit)) {
                                          $jkPoin -= ($attendance->pulang_cepat_menit * 0.1);
                                      }
                                      $jkPoinText = ($jkPoin > 0 ? '+' : '') . number_format($jkPoin, 1) . ' pts';
                                      $jkPoinColor = $jkPoin >= 0 ? '#15803d' : '#b91c1c';
                                  }
                              }
                              $jkPoinChip = $jkPoinText !== '' ? '<span class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-[10px] font-extrabold bg-emerald-50 border border-emerald-100" style="color:' . $jkPoinColor . ';" title="Poin hari ini"><i class="bi bi-award-fill text-[10px]"></i>' . $jkPoinText . '</span>' : '';
                              if ($jkLibur) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500"><i class="bi bi-moon-stars text-[10px]"></i>Libur</span>';
                              } elseif (!$jkSudahMasuk) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-100 text-slate-500">Belum Absen</span>';
                              } elseif (!$jkSudahPulang) {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700"><span class="pulse-dot text-emerald-500" style="width:6px;height:6px;"></span>' . ($isDinas ? 'Bertugas' : 'Bekerja') . '</span>';
                              } else {
                                  $jkBadge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700"><i class="bi bi-check-circle-fill text-[10px]"></i>Selesai</span>';
                              }
                              ?>

                              <div class="p-3.5 rounded-2xl border bg-white shadow-sm" id="jk-card" style="border-color: #eef2f7 !important;"
                                  data-masuk="{{ $jkMasuk }}" data-pulang="{{ $jkPulang }}"
                                  data-real-masuk="{{ $jkMasukReal }}" data-real-pulang="{{ $jkPulangReal }}"
                                  data-state="{{ $jkState }}">
                                  <div class="flex items-center gap-2.5">
                                      <div class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0" style="background:#ffedd5;color:#f97316;">
                                          <i class="bi bi-briefcase-fill text-lg"></i>
                                      </div>
                                      <div class="min-w-0 grow">
                                          <div class="font-extrabold text-slate-800 truncate" style="font-size:13.5px;">{{ $namaHariPanjang }}</div>
                                          <div class="text-xs text-slate-400 font-semibold truncate">{{ $jkMasuk }} - {{ $jkPulang }} WITA{{ $jkDurJam > 0 ? ' (' . $jkDurJam . ' jam)' : '' }}</div>
                                      </div>
                                       <div class="shrink-0 flex flex-wrap items-center justify-end gap-1.5">{!! $jkBadge !!}{!! $jkPoinChip !!}</div>
                                  </div>
                                  <?php if (!$jkLibur): ?>
                                  <div class="mt-3 h-2 bg-slate-100 rounded-full overflow-hidden">
                                      <div id="jk-progress" class="h-full rounded-full" role="progressbar" aria-label="Progres jam kerja" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width:0%;background:linear-gradient(90deg,var(--brand-500) 0%,#f59e0b 55%,#22c55e 100%);transition:width .6s;"></div>
                                  </div>
                                  <div class="mt-1.5 flex items-center justify-between font-bold" style="font-size:10px;color:#94a3b8;">
                                      <span>{{ $jkMasuk }} WITA</span>
                                      <span id="jk-sisa" style="color:#16a34a;">…</span>
                                      <span>{{ $jkPulang }} WITA</span>
                                 </div>
                                  <script>
                                  (function () {
                                      // Progres jam kerja DINAMIS: jadwal kantor (A→B) x waktu real user.
                                      // state: belum (belum absen) · bekerja (sudah masuk) · selesai (sudah pulang)
                                      var card = document.getElementById('jk-card');
                                      var bar = document.getElementById('jk-progress');
                                      var lbl = document.getElementById('jk-sisa');
                                      if (!card || !bar || !lbl) return;
                                      function toMin(s) {
                                          if (!s) return null;
                                          var a = String(s).split(':');
                                          if (a.length < 2 || isNaN(+a[0]) || isNaN(+a[1])) return null;
                                          return (+a[0]) * 60 + (+a[1]);
                                      }
                                      function fmt(m) {
                                          m = Math.max(0, Math.round(m));
                                          var j = Math.floor(m / 60), s = m % 60;
                                          return j > 0 ? (s > 0 ? j + 'j ' + s + 'm' : j + ' jam') : m + 'm';
                                      }
                                      var A = toMin(card.dataset.masuk), B = toMin(card.dataset.pulang);
                                      var rM = toMin(card.dataset.realMasuk), rP = toMin(card.dataset.realPulang);
                                      var state = card.dataset.state || 'belum';
                                      if (A == null || B == null) { lbl.textContent = 'Jadwal belum disetting'; return; }
                                      // Normalisasi shift lintas tengah malam (mis. 22:00–06:00)
                                      var cross = B <= A;
                                      if (cross) B += 1440;
                                      if (rM != null && cross && rM < A) rM += 1440;
                                      if (rP != null && cross && rP < A) rP += 1440;
                                      var target = Math.max(1, B - A);
                                      var GRAD = 'linear-gradient(90deg,var(--brand-500) 0%,#f59e0b 55%,#22c55e 100%)';
                                      var DONE = 'linear-gradient(90deg,#34d399,#10b981)';
                                      var IDLE = 'linear-gradient(90deg,#cbd5e1,#94a3b8)';
                                      function paint(pct, bg, col, txt) {
                                          pct = Math.min(100, Math.max(0, pct));
                                          bar.style.width = pct + '%';
                                          if (bg) bar.style.background = bg;
                                          bar.setAttribute('aria-valuenow', Math.round(pct));
                                          lbl.style.color = col;
                                          lbl.textContent = txt;
                                      }
                                      function tick() {
                                          var now = witaNow();
                                          var cur = now.getHours() * 60 + now.getMinutes();
                                          if (cross && cur < A) cur += 1440; // ekor shift kemarin dini hari
                                          if (state === 'bekerja' && rM != null) {
                                              var worked = Math.max(0, cur - rM);
                                              if (cur >= B) {
                                                  paint(100, GRAD, '#16a34a', 'Sudah ' + fmt(worked) + ' • waktunya pulang');
                                              } else {
                                                  paint((cur - A) / target * 100, GRAD, '#16a34a',
                                                      'Sudah ' + fmt(worked) + ' • Sisa ' + fmt(B - cur));
                                              }
                                          } else if (state === 'bekerja') {
                                              // Fallback bila jam masuk real tak terbaca: ikut jadwal
                                              if (cur >= B) paint(100, GRAD, '#16a34a', '100% • waktunya pulang');
                                              else if (cur <= A) paint(0, GRAD, '#94a3b8', 'Shift segera mulai');
                                              else paint((cur - A) / target * 100, GRAD, '#16a34a',
                                                  Math.round((cur - A) / target * 100) + '% • Sisa ' + fmt(B - cur));
                                          } else if (state === 'selesai' && rM != null && rP != null) {
                                              // Bekukan di durasi real vs target — tidak ikut jam berjalan
                                              var tot = Math.max(0, rP - rM);
                                              paint(Math.min(100, tot / target * 100), DONE, '#059669',
                                                  'Total ' + fmt(tot) + ' dari target ' + fmt(target));
                                          } else if (state === 'selesai') {
                                              paint(100, DONE, '#059669', 'Selesai • 100% terpenuhi');
                                          } else { // belum absen
                                              if (cur <= A) {
                                                  var d = A - cur;
                                                  paint(0, GRAD, '#94a3b8', d <= 0 ? 'Mulai sekarang' : 'Mulai ' + fmt(d) + ' lagi');
                                              } else if (cur < B) {
                                                  paint((cur - A) / target * 100, GRAD, '#d97706',
                                                      Math.round((cur - A) / target * 100) + '% • shift berjalan, segera absen');
                                              } else {
                                                  paint(100, IDLE, '#94a3b8', 'Shift berakhir • belum absen');
                                              }
                                          }
                                      }
                                      tick();
                                      setInterval(tick, 30000);
                                  })();
                                  </script>
                                  <?php else: ?>
                                  <div class="mt-2 text-[11px] font-semibold text-slate-400 truncate">{{ $holiday_reason ?? 'Hari libur' }}</div>
                                  <?php endif; ?>
                              </div>
                          </div>
                    </div>

                    <!-- Hero Card Khusus jika Izin / Sakit / Cuti (Atau Dinas tanpa scan masuk) -->
                    <?php if ($isSpecialLeave && (!$attendance || !$attendance->jam_masuk)): ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $specialColor }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon" style="background: {{ $specialBg }}; color: {{ $specialColor }};">
                                <i class="bi {{ $specialIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $specialTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y')) }}</div>
                            </div>
                            <div class="text-right">
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-extrabold" style="background: {{ $specialBg }}; color: {{ $specialColor }}; border: 1px solid {{ $specialBorder }};">
                                    <i class="bi bi-check-circle-fill text-[11px]"></i>
                                    <span>{{ $specialBadge }}</span>
                                </span>
                            </div>
                        </div>

                        <div class="p-3.5 bg-slate-50/70 border border-slate-100 rounded-xl space-y-2.5 mt-2">
                            <!-- Keterangan / Alasan -->
                            <div>
                                <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                                    Keterangan / Alasan
                                </div>
                                <div class="text-xs font-semibold text-slate-700 bg-white p-2.5 rounded-lg border border-slate-200/80 leading-relaxed italic">
                                    "{{ $specialReason ?: 'Tercatat dispensasi resmi dari sistem.' }}"
                                </div>
                            </div>

                            <!-- Rentang Tanggal jika dari todayPermit -->
                            <?php if ($todayPermit && !empty($todayPermit->tgl_mulai) && !empty($todayPermit->tgl_selesai)): ?>
                            <div class="flex items-center justify-between text-xs text-slate-600 pt-0.5">
                                <span class="text-[11px] font-semibold text-slate-400 flex items-center gap-1">
                                    <i class="bi bi-calendar-range text-slate-400"></i>
                                    Periode:
                                </span>
                                <span class="font-bold text-slate-700">
                                    {{ date('d M Y', strtotime($todayPermit->tgl_mulai)) }} – {{ date('d M Y', strtotime($todayPermit->tgl_selesai)) }}
                                </span>
                            </div>
                            <?php endif; ?>

                            <!-- Status Chips -->
                            <div class="flex flex-wrap items-center gap-1.5 pt-1 border-t border-slate-200/60">
                                <span class="chip chip-success">
                                    <i class="bi bi-shield-check mr-1"></i>Bebas Denda
                                </span>
                                <span class="chip chip-solid">
                                    <i class="bi bi-check2-all mr-1"></i>Tercatat Resmi
                                </span>
                                <?php if ($isDinas): ?>
                                <span class="chip chip-primary">
                                    <i class="bi bi-award-fill mr-1"></i>Poin Hadir Penuh
                                </span>
                                <?php endif; ?>
                                <?php if ($todayPermit && !empty($todayPermit->bukti)): ?>
                                    <?php
                                    $buktiPath = $todayPermit->bukti;
                                    $buktiUrl = (strpos($buktiPath, 'uploads/') !== false) ? url($buktiPath) : url('uploads/bukti/' . $buktiPath);
                                    ?>
                                    <a href="{{ $buktiUrl }}" target="_blank" class="chip chip-warning no-underline font-bold text-amber-800 hover:bg-amber-100 transition-colors">
                                        <i class="bi bi-paperclip mr-1"></i>Lihat Dokumen
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php elseif ($isPendingPermit && (!$attendance || !$attendance->jam_masuk)): ?>
                    <div class="bg-amber-50 border border-amber-200/80 rounded-2xl p-4 text-center space-y-2 mb-3 shadow-2xs">
                        <div class="w-11 h-11 rounded-xl bg-amber-500 text-white flex items-center justify-center mx-auto text-lg shadow-xs">
                            <i class="bi bi-hourglass-split animate-spin-slow"></i>
                        </div>
                        <h6 class="text-xs font-extrabold text-amber-950 m-0">Pengajuan {{ ucfirst($permitJenis) }} Menunggu Verifikasi</h6>
                        <p class="text-[11px] text-amber-800/90 max-w-xs mx-auto m-0 leading-relaxed font-medium">
                            Pengajuan Anda untuk hari ini masih dalam proses peninjauan oleh kepala sekolah / admin.
                        </p>
                        <?php if ($todayPermit && !empty($todayPermit->keterangan)): ?>
                        <div class="text-xs italic bg-white/80 p-2 rounded-lg border border-amber-200 text-amber-900 max-w-sm mx-auto">
                            "{{ $todayPermit->keterangan }}"
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Entry Section -->
                    <!-- Entry Section -->
                    <?php if ($attendance && $attendance->jam_masuk): ?>
                    <?php
                    $devIn   = strtolower((string) ($attendance->device_info ?? ''));
                    $ketIn   = strtolower((string) ($attendance->keterangan ?? ''));
                    $fotoIn  = $attendance->foto_masuk ?? null;
                    if ($fotoIn && strpos($fotoIn, 'uploads/') === false) $fotoIn = 'uploads/absen/' . $fotoIn;
                    $hasFotoIn = !empty($fotoIn) && file_exists(public_path() . '/' . $fotoIn);

                    $isEntryDinas = ($isDinas || strpos($attendance->status_masuk ?? '', 'DINAS') !== false);
                    $isManualIn   = (strpos($devIn, 'manual') !== false || strpos($ketIn, 'manual') !== false || strpos($ketIn, 'admin') !== false || (!empty($attendance->approved_by) && !$hasFotoIn));
                    $isQrIn       = !$isManualIn && (strpos($devIn, 'kiosk') !== false || strpos($devIn, 'qr') !== false || strpos($ketIn, 'kiosk') !== false || strpos($ketIn, 'qr') !== false);
                    $isWfhIn      = !$isManualIn && !$isQrIn && (($attendance->is_wfh ?? 0) == 1 || ($attendance->status_masuk ?? '') === 'WFH');

                    $entryAccent = $isEntryDinas ? '#0284c7' : '#10b981';
                    $entryTitle  = $isEntryDinas ? 'Absen Masuk (Dinas Luar)' : 'Absen Masuk';
                    $entryIcon   = $isEntryDinas ? 'bi-briefcase-fill' : 'bi-box-arrow-in-right';
                    ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $entryAccent }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon" style="{{ $isEntryDinas ? 'background: #f0f9ff; color: #0284c7;' : '' }}">
                                <i class="bi {{ $entryIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $entryTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y', strtotime($attendance->tgl))) }}</div>
                            </div>
                            <div class="attendance-time">
                                <?php // Jam korup ('0000-00-00 ...' / epoch 1970) tidak ditampilkan sebagai jam sah. ?>
<?php $tsMasukAman = (!empty($attendance->jam_masuk) && !str_starts_with((string) $attendance->jam_masuk, '0000-00-00')) ? strtotime((string) $attendance->jam_masuk) : 0; ?>
<div class="attendance-time-main" style="{{ $isEntryDinas ? 'color: #0284c7;' : '' }}">{{ ($tsMasukAman > 0 && date('Y', $tsMasukAman) !== '1970') ? date('H:i', $tsMasukAman) : '--:--' }}</div>
                                <div class="attendance-time-sub">WITA</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-4 gap-3">
                            <div>
                                <div class="attendance-photo">
                                    <?php if ($hasFotoIn): ?>
                                        <img src="{{ url($fotoIn) }}?v={{ filemtime(public_path() . '/' . $fotoIn) }}" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <?php elseif ($isManualIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-amber-50/70 text-amber-500 rounded-2xl">
                                            <i class="bi bi-person-gear text-2xl"></i>
                                        </div>
                                    <?php elseif ($isQrIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-indigo-50/70 text-indigo-500 rounded-2xl">
                                            <i class="bi bi-qr-code-scan text-2xl"></i>
                                        </div>
                                    <?php elseif ($isWfhIn): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-house-door-fill text-2xl"></i>
                                        </div>
                                    <?php elseif ($isEntryDinas): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-briefcase-fill text-2xl"></i>
                                        </div>
                                    <?php else: ?>
                                        <div class="w-full h-full flex items-center justify-center bg-slate-50 text-slate-300 rounded-2xl">
                                            <i class="bi bi-person text-2xl"></i>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-span-3">
                                <div class="mb-2">
                                    <?php if ($isManualIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-shield-check text-amber-500 mr-1"></i>Input Manual Admin
                                        </div>
                                        <?php if (!empty($attendance->keterangan) && strtolower(trim($attendance->keterangan)) !== 'absen manual oleh admin'): ?>
                                            <div class="attendance-meta text-slate-500">
                                                <i class="bi bi-chat-left-text text-[10px]"></i>
                                                <span class="truncate italic">{{ $attendance->keterangan }}</span>
                                            </div>
                                        <?php endif; ?>
                                    <?php elseif ($isQrIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-qr-code text-indigo-500 mr-1"></i>Scan QR Kiosk
                                        </div>
                                        <div class="attendance-meta text-slate-500">
                                            <i class="bi bi-display text-[10px]"></i>
                                            <span>{{ $attendance->nama_lokasi_masuk ?? 'Kiosk Scanner' }}</span>
                                        </div>
                                    <?php elseif ($isWfhIn): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-house-door text-sky-500 mr-1"></i>Work From Home
                                        </div>
                                    <?php elseif ($isEntryDinas): ?>
                                        <div class="attendance-label">Titik Lokasi Tugas Dinas</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-sky-600 mr-1"></i>{{ $attendance->nama_lokasi_masuk ?? 'Lokasi Luar Sekolah' }}</div>
                                    <?php else: ?>
                                        <div class="attendance-label">Titik Lokasi</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-red-600 mr-1"></i>{{ $attendance->nama_lokasi_masuk ?? '-' }}</div>
                                        <div class="attendance-meta">
                                            <i class="bi bi-radar"></i>
                                            <span>Akurasi {{ isset($attendance->jarak_masuk) ? round($attendance->jarak_masuk) . 'm' : '-' }}</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    <?php if ($isEntryDinas): ?>
                                        <span class="chip chip-primary" style="background:#e0f2fe; color:#0369a1;"><i class="bi bi-briefcase-fill mr-1"></i>Tugas Luar</span>
                                        <?php if ($attendance->status_masuk === 'DINAS_PENDING'): ?>
                                            <span class="chip chip-warning"><i class="bi bi-hourglass-split mr-1"></i>Menunggu Approval</span>
                                        <?php else: ?>
                                            <span class="chip chip-success"><i class="bi bi-check-circle-fill mr-1"></i>Disetujui</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php if (($attendance->status_masuk ?? '') === 'LATE'): ?>
                                            <span class="chip chip-danger"><i class="bi bi-exclamation-triangle-fill"></i>Telat {{ $attendance->telat_menit ?? 0 }}m</span>
                                        <?php elseif (isset($attendance->datang_awal_menit) && $attendance->datang_awal_menit > 0): ?>
                                            <span class="chip chip-success"><i class="bi bi-arrow-up-right"></i>Hadir Awal {{ $attendance->datang_awal_menit }}m</span>
                                        <?php else: ?>
                                            <span class="chip chip-solid"><i class="bi bi-check-circle-fill"></i>Tepat Waktu</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Exit Section -->
                    <?php if ($attendance && $attendance->jam_pulang): ?>
                    <?php
                    // $devIn/$ketIn didefinisikan di blok Entry Section, yang
                    // hanya jalan bila jam_masuk terisi. Baris approve dinas
                    // bisa punya jam_pulang tanpa jam_masuk, jadi di sini
                    // dihitung ulang dengan default kosong agar tidak
                    // triggering "Undefined variable".
                    $devOut  = isset($devIn) ? $devIn : strtolower((string) ($attendance->device_info ?? ''));
                    $ketOut  = isset($ketIn) ? $ketIn : strtolower((string) ($attendance->keterangan ?? ''));

                    $fotoOut  = $attendance->foto_pulang ?? null;
                    if ($fotoOut && strpos($fotoOut, 'uploads/') === false) $fotoOut = 'uploads/absen/' . $fotoOut;
                    $hasFotoOut = !empty($fotoOut) && file_exists(public_path() . '/' . $fotoOut);

                    $isExitDinas = ($isDinas || strpos($attendance->status_pulang ?? '', 'DINAS') !== false);
                    $isManualOut = (strpos($devOut, 'manual') !== false || strpos($ketOut, 'manual') !== false || strpos($ketOut, 'admin') !== false || (!empty($attendance->approved_by) && !$hasFotoOut));
                    $isQrOut     = !$isManualOut && (strpos($devOut, 'kiosk') !== false || strpos($devOut, 'qr') !== false || strpos($ketOut, 'kiosk') !== false || strpos($ketOut, 'qr') !== false);

                    $exitAccent = '#ef4444';
                    $exitTitle  = $isExitDinas ? 'Absen Pulang (Dinas Luar)' : 'Absen Pulang';
                    $exitIcon   = $isExitDinas ? 'bi-briefcase-fill' : 'bi-box-arrow-right';
                    ?>
                    <div class="attendance-card mb-3" style="--accent: {{ $exitAccent }};">
                        <div class="attendance-card-head">
                            <div class="attendance-card-icon">
                                <i class="bi {{ $exitIcon }}"></i>
                            </div>
                            <div class="grow">
                                <div class="attendance-card-title">{{ $exitTitle }}</div>
                                <div class="attendance-card-subtitle">{{ \App\Support\Attendance\IndonesianDate::buatTanggal(date('l, d F Y', strtotime($attendance->tgl))) }}</div>
                            </div>
                            <div class="attendance-time">
                                <?php $tsPulangAman = (!empty($attendance->jam_pulang) && !str_starts_with((string) $attendance->jam_pulang, '0000-00-00')) ? strtotime((string) $attendance->jam_pulang) : 0; ?>
<div class="attendance-time-main">{{ ($tsPulangAman > 0 && date('Y', $tsPulangAman) !== '1970') ? date('H:i', $tsPulangAman) : '--:--' }}</div>
                                <div class="attendance-time-sub">WITA</div>
                            </div>
                        </div>

                        <div class="grid grid-cols-4 gap-3">
                            <div>
                                <div class="attendance-photo">
                                    <?php if ($hasFotoOut): ?>
                                        <img src="{{ url($fotoOut) }}?v={{ filemtime(public_path() . '/' . $fotoOut) }}" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <?php elseif ($isManualOut): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-amber-50/70 text-amber-500 rounded-2xl">
                                            <i class="bi bi-person-gear text-2xl"></i>
                                        </div>
                                    <?php elseif ($isQrOut): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-indigo-50/70 text-indigo-500 rounded-2xl">
                                            <i class="bi bi-qr-code-scan text-2xl"></i>
                                        </div>
                                    <?php elseif ($isExitDinas): ?>
                                        <div class="w-full h-full flex items-center justify-center bg-sky-50/70 text-sky-500 rounded-2xl">
                                            <i class="bi bi-briefcase-fill text-2xl"></i>
                                        </div>
                                    <?php else: ?>
                                        <div class="w-full h-full flex items-center justify-center bg-slate-50 text-slate-300 rounded-2xl">
                                            <i class="bi bi-person text-2xl"></i>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-span-3">
                                <div class="mb-2">
                                    <?php if ($isManualOut): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-shield-check text-amber-500 mr-1"></i>Input Manual Admin
                                        </div>
                                    <?php elseif ($isQrOut): ?>
                                        <div class="attendance-label">Metode Presensi</div>
                                        <div class="attendance-location text-slate-800">
                                            <i class="bi bi-qr-code text-indigo-500 mr-1"></i>Scan QR Kiosk
                                        </div>
                                        <div class="attendance-meta text-slate-500">
                                            <i class="bi bi-display text-[10px]"></i>
                                            <span>{{ $attendance->nama_lokasi_pulang ?? 'Kiosk Scanner' }}</span>
                                        </div>
                                    <?php elseif ($isExitDinas): ?>
                                        <div class="attendance-label">Lokasi Kepulangan Dinas</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-sky-600 mr-1"></i>{{ $attendance->nama_lokasi_pulang ?? 'Lokasi Luar Sekolah' }}</div>
                                    <?php else: ?>
                                        <div class="attendance-label">Lokasi Kepulangan</div>
                                        <div class="attendance-location"><i class="bi bi-geo-alt-fill text-red-600 mr-1"></i>{{ $attendance->nama_lokasi_pulang ?? '-' }}</div>
                                        <div class="attendance-meta">
                                            <i class="bi bi-radar"></i>
                                            <span>Jarak {{ isset($attendance->jarak_pulang) ? round($attendance->jarak_pulang) . 'm' : '-' }}</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    <?php if (isset($attendance->pulang_akhir_menit) && $attendance->pulang_akhir_menit > 0): ?>
                                        <?php
                                        $lMenit = (int) $attendance->pulang_akhir_menit;
                                        $lJam = floor($lMenit / 60);
                                        $lSisa = $lMenit % 60;
                                        $lText = $lJam > 0 ? ($lSisa > 0 ? "{$lJam}j {$lSisa}m" : "{$lJam} Jam") : "{$lMenit}m";
                                        ?>
                                        <span class="chip chip-primary"><i class="bi bi-clock-history"></i>Lembur {{ $lText }}</span>
                                    <?php endif; ?>
                                    <?php if (($attendance->status_pulang ?? '') === 'EARLY'): ?>
                                        <?php
                                        $jadwalPulang = $attendance->jadwal_pulang ?? ($setting->jam_pulang ?? ($setting->jadwal_pulang ?? '15:00:00'));
                                        $pulangAwalMenit = 0;
                                        $tglPulang = $attendance->tgl ?? date('Y-m-d');
                                        $tsAktual = !empty($attendance->jam_pulang) ? strtotime($tglPulang . ' ' . $attendance->jam_pulang) : false;
                                        $tsJadwal = !empty($jadwalPulang) ? strtotime($tglPulang . ' ' . $jadwalPulang) : false;
                                        if ($tsAktual !== false && $tsJadwal !== false) {
                                             $pulangAwalMenit = (int) (($tsJadwal - $tsAktual) / 60);
                                        }
                                        ?>
                                        <span class="chip chip-warning"><i class="bi bi-exclamation-circle-fill"></i>Pulang Awal {{ $pulangAwalMenit }}m</span>
                                    <?php elseif (($attendance->status_pulang ?? '') === 'ONTIME' || $isExitDinas): ?>
                                        <span class="chip chip-success"><i class="bi bi-check-circle-fill"></i>Tepat Waktu</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-calendar-x"></i>
                        <h6>Belum ada aktivitas</h6>
                        <p class="text-sm text-slate-400">Selamat berjuang untuk hari ini!</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Absen via QR Section (event QR hari ini) -->
            <div id="qr-event-card" class="m3-card m3-card-elevated mt-3 mx-0" x-show="qrEvents.length > 0" x-cloak>
                <div class="flex items-center justify-between mb-2">
                    <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                        <i class="bi bi-qr-code-scan mr-2 text-brand-600"></i>Absen via QR
                    </h6>
                    <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600" style="font-size: 10px; font-weight: 600;">Hari ini</span>
                </div>
                <p class="text-slate-400 mb-2" style="font-size: 11px;">Ketuk acara untuk absen — tercatat sebagai absen masuk harian bila dalam jam &amp; area.</p>
                <div id="qr-event-list" class="space-y-2">
                    <template x-for="(ev, idx) in qrEvents" :key="ev.current_token || idx">
                        <a :href="qrEventUrl(ev)" class="flex items-center gap-3 rounded-2xl border border-slate-100 bg-slate-50/60 px-3 py-2.5 no-underline hover:border-blue-200 hover:bg-blue-50/50 transition-colors">
                            <span class="w-10 h-10 rounded-xl bg-blue-600 text-white flex items-center justify-center text-base shrink-0"><i class="bi bi-qr-code-scan"></i></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-[13px] font-extrabold text-slate-800 truncate" x-text="ev.nama_acara || 'Acara'"></span>
                                <span class="block text-[11px] text-slate-400" x-text="qrEventMeta(ev)"></span>
                            </span>
                            <i class="bi bi-chevron-right text-slate-300"></i>
                        </a>
                    </template>
                </div>
            </div>

            <!-- Aktivitas Rekan Section -->
            <?php if (!empty($others)): ?>
                <div class="m3-card m3-card-elevated mt-3 mx-0">
                    <div class="flex items-center justify-between mb-3">
                        <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                            <i class="bi bi-people-fill mr-2 text-brand-600"></i>Aktivitas Rekan
                        </h6>
                        <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600" style="font-size: 10px; font-weight: 600;">Terbaru</span>
                    </div>
                    
                    <div>
                        <?php foreach ($others as $idx => $o): 
                             $oName = !empty($o->nama_guru) ? trim($o->nama_guru) : trim(($o->first_name ?? '') . ' ' . ($o->last_name ?? ''));
                             if ($oName === '') $oName = $o->username ?? 'Guru';
                             
                             $statusMasuk = strtoupper($o->status_masuk ?? '');
                             $statusPulang = strtoupper($o->status_pulang ?? '');
                             $keterangan  = $o->keterangan ?? '';   // alasan dinas
                             $izinAlasan  = $o->izin_alasan ?? '';  // alasan izin/sakit/cuti
                             $izinJenis   = strtoupper($o->izin_jenis ?? '');

                             // Determine effective status label & colour
                             $isDinas  = (strpos($statusMasuk, 'DINAS') !== false);
                             $isWfh    = ($statusMasuk === 'WFH' || ($o->is_wfh ?? 0) == 1);
                             $isIjin   = ($statusMasuk === 'IJIN'  || $izinJenis === 'IJIN');
                             $isSakit  = ($statusMasuk === 'SAKIT' || $izinJenis === 'SAKIT');
                             $isCuti   = ($statusMasuk === 'CUTI'  || $izinJenis === 'CUTI');
                             $isLate   = ($statusMasuk === 'LATE');
                             $isAlpha  = ($statusMasuk === 'ALPHA');
                             $isPulang = (!empty($o->jam_pulang));
                             $rawTime  = $isPulang ? $o->jam_pulang : $o->jam_masuk;
                             $isLeave  = ($isIjin || $isSakit || $isCuti);
                             // Jam korup ('0000-00-00 ...) atau epoch jam 1970
                             // tidak boleh tampil sebagai jam absen sah.
                             $tsAkt = ($rawTime && !str_starts_with((string) $rawTime, '0000-00-00'))
                                 ? strtotime((string) $rawTime) : 0;
                             if ($tsAkt > 0 && date('Y', $tsAkt) !== '1970') {
                                 $actionTime = date('H:i', $tsAkt) . ' WITA';
                             } else {
                                 $actionTime = $isLeave ? 'Disetujui' : ($isAlpha ? '—' : '--:-- WITA');
                             }

                             // Resolve reason text
                             $reasonText = '';
                             if ($isAlpha) {
                                 $reasonText = $keterangan ?: '';
                             } elseif ($isDinas) {
                                 $reasonText = $keterangan ?: '';
                             } elseif ($isLeave) {
                                 $reasonText = $o->izin_keterangan ?? $o->izin_alasan ?? $keterangan ?? '';
                             } elseif ($isWfh) {
                                 $reasonText = $keterangan ?: '';
                             }

                             // Lateness in minutes
                             $telatMnt = $o->telat_menit ?? 0;

                             // Ikon status (lebih hidup dari foto/inisial) — warna mengikuti jenis aktivitas.
                             if ($isDinas)            { $oIcon = ['bi-briefcase-fill', '#fef3c7', '#92400e']; }
                             elseif ($isWfh)          { $oIcon = ['bi-house-fill', '#ede9fe', '#5b21b6']; }
                             elseif ($isIjin)         { $oIcon = ['bi-file-earmark-text-fill', '#fce7f3', '#9d174d']; }
                             elseif ($isSakit)        { $oIcon = ['bi-thermometer-half', '#fee2e2', '#991b1b']; }
                             elseif ($isCuti)         { $oIcon = ['bi-calendar-check-fill', '#e0f2fe', '#075985']; }
                             elseif ($isAlpha)        { $oIcon = ['bi-x-circle-fill', '#fee2e2', '#991b1b']; }
                             elseif ($isLate)         { $oIcon = ['bi-alarm-fill', '#fef3c7', '#b45309']; }
                             elseif ($isPulang)       { $oIcon = ['bi-box-arrow-right', '#e0f2fe', '#0369a1']; }
                             else                     { $oIcon = ['bi-check-lg', '#dcfce7', '#15803d']; }
                        ?>
                        <div class="flex items-start py-2">
                            <div class="relative mr-3 flex-shrink-0">
                                <div class="flex items-center justify-center shadow-sm" style="width:42px;height:42px;border-radius:14px;background:{{ $oIcon[1] }};color:{{ $oIcon[2] }};font-size:19px;"><i class="bi {{ $oIcon[0] }}"></i></div>
                            </div>
                            <div class="grow min-w-0">
                                <div class="flex justify-between items-center mb-1">
                                    <div class="font-bold text-slate-800 truncate pr-2" style="font-size: 13.5px;">{{ $oName }}</div>
                                    <div class="text-slate-400 whitespace-nowrap" style="font-size: 11px; font-weight: 600;">{{ $actionTime }}</div>
                                </div>
                                <div class="flex flex-wrap items-center gap-1">
                                    <?php if ($isDinas): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fef3c7; color: #92400e;">
                                            <i class="bi bi-briefcase-fill mr-1"></i>DINAS
                                        </span>
                                        <?php if ($statusMasuk === 'DINAS_PENDING'): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 600; background: #fff3cd; color: #856404;">Menunggu Persetujuan</span>
                                        <?php elseif ($statusMasuk === 'DINAS_APPROVED'): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 600; background: #d1fae5; color: #065f46;">Disetujui</span>
                                        <?php endif; ?>
                                    <?php elseif ($isWfh): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: var(--accent-100); color: var(--accent-800);">
                                            <i class="bi bi-house-fill mr-1"></i>WFH
                                        </span>
                                        <span class="text-slate-400" style="font-size: 10px;">Dari Rumah</span>
                                    <?php elseif ($isIjin): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fce7f3; color: #9d174d;">
                                            <i class="bi bi-file-earmark-text-fill mr-1"></i>IZIN
                                        </span>
                                    <?php elseif ($isSakit): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fee2e2; color: #991b1b;">
                                            <i class="bi bi-thermometer-half mr-1"></i>SAKIT
                                        </span>
                                    <?php elseif ($isCuti): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #e0f2fe; color: #075985;">
                                            <i class="bi bi-calendar-check-fill mr-1"></i>CUTI
                                        </span>
                                    <?php elseif ($isAlpha): ?>
                                        <span class="{{ $badgeDasar }}" style="font-size: 10px; font-weight: 700; background: #fee2e2; color: #991b1b;">
                                            <i class="bi bi-x-circle-fill mr-1"></i>Alpha
                                        </span>
                                    <?php else: ?>
                                        <span class="{{ $badgeDasar }} {{ $isPulang ? 'bg-sky-50 text-sky-600' : 'bg-emerald-50 text-emerald-600' }}" style="font-size: 10px; font-weight: 600;">
                                            Absen {{ $isPulang ? 'Pulang' : 'Masuk' }}
                                        </span>
                                        <?php 
                                        $oDev = strtolower((string)($o->device_info ?? ''));
                                        $oKet = strtolower((string)($o->keterangan ?? ''));
                                        if (strpos($oDev, 'manual') !== false || strpos($oKet, 'manual') !== false || strpos($oKet, 'admin') !== false): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 700; background: #fef3c7; color: #92400e;">
                                                <i class="bi bi-person-gear mr-0.5"></i>Manual
                                            </span>
                                        <?php elseif (strpos($oDev, 'kiosk') !== false || strpos($oDev, 'qr') !== false || strpos($oKet, 'kiosk') !== false || strpos($oKet, 'qr') !== false): ?>
                                            <span class="{{ $badgeDasar }}" style="font-size: 9px; font-weight: 700; background: var(--accent-100); color: var(--accent-800);">
                                                <i class="bi bi-qr-code mr-0.5"></i>QR
                                            </span>
                                        <?php endif; ?>
                                        <span class="text-slate-400" style="font-size: 10px;">•</span>
                                        <span style="font-size: 11px;">
                                            <?php if ($isLate): ?>
                                                <span class="text-amber-500 font-semibold">Terlambat{{ $telatMnt > 0 ? " {$telatMnt}m" : '' }}</span>
                                            <?php else: ?>
                                                <span class="text-slate-400">Tepat Waktu</span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($reasonText !== ''): ?>
                                    <div class="text-slate-400 mt-1" style="font-size: 10.5px; font-style: italic; line-height: 1.3; word-break: break-word;">
                                        <i class="bi bi-chat-left-quote mr-1" style="font-size: 9px;"></i>{{ $reasonText }}
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($idx < count($others) - 1 && $idx < 4): ?>
                            <hr class="my-1" style="border-top: 1px solid #f1f5f9; opacity: 1;">
                        <?php endif; ?>
                        <?php if ($idx >= 4) break; // Limit to 5 for clean UI ?>
                        <?php endforeach; ?>

                    </div>
                </div>
            <?php endif; ?>

                <!-- Rekan & Ranking in Card style -->
                <?php if (!empty($disciplineRanking)): ?>
                    <div class="m3-card m3-card-elevated mt-4 mx-0">
                        <div class="flex items-center justify-between mb-3">
                            <h6 class="font-bold mb-0 text-slate-800" style="font-size: 14px; letter-spacing: -0.2px;">
                                <i class="bi bi-award-fill mr-2 text-brand-600"></i>Leaderboard Kedisiplinan
                            </h6>
                            <span class="{{ $badgeDasar }} bg-slate-100 text-slate-600" style="font-size: 10px; font-weight: 600;">{{ date('M Y') }}</span>
                        </div>
                        
                        <div>
                            <?php foreach ($disciplineRanking as $idx => $r):
                                 $rName = \App\Services\AvatarService::namaUtama($r);

                                 $rank = $idx + 1;
                                 
                                 // Medals and Rank styling
                                 $rankBadgeBg = '#f1f5f9';
                                 $rankBadgeColor = '#64748b';
                                 $rankBorder = 'border: 1px solid #f1f5f9;';
                                  if ($rank === 1) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fef3c7 0%, #fde68a 100%)';
                                      $rankBadgeColor = '#b45309';
                                      $rankBorder = 'border: 1px solid #fde68a; background: linear-gradient(90deg, rgba(254, 243, 199, 0.25) 0%, #ffffff 100%);';
                                  } else if ($rank === 2) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #f1f5f9 0%, #e2e8f0 100%)';
                                      $rankBadgeColor = '#475569';
                                      $rankBorder = 'border: 1px solid #e2e8f0; background: linear-gradient(90deg, rgba(241, 245, 249, 0.35) 0%, #ffffff 100%);';
                                  } else if ($rank === 3) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #ffedd5 0%, #fed7aa 100%)';
                                      $rankBadgeColor = '#c2410c';
                                      $rankBorder = 'border: 1px solid #fed7aa; background: linear-gradient(90deg, rgba(255, 237, 213, 0.35) 0%, #ffffff 100%);';
                                  }
                            ?>
                            <div class="flex items-center py-2 px-2 rounded-xl mb-2" style="{{ $rankBorder }}">
                                <div class="relative mr-3 shrink-0">
                                    <img src="{{ $r->avatar }}" alt="{{ $rName }}" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <div class="absolute bottom-0 end-0 rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -4px; margin-right: -4px; background: {{ $rankBadgeBg }}; color: {{ $rankBadgeColor }}; font-weight: 800; font-size: 10px; border: 1.5px solid #fff;">
                                        {{ $rank }}
                                    </div>
                                </div>
                                <div class="grow min-w-0">
                                    <div class="flex justify-between items-start">
                                        <div class="min-w-0 pr-2">
                                            <div class="font-bold text-slate-800 truncate" style="font-size: 13.5px;">{{ $rName }}</div>
                                            <div class="flex items-center text-slate-400 mt-1" style="font-size: 11px;">
                                                <i class="bi bi-patch-check-fill text-emerald-600 mr-1"></i>
                                                <span>{{ $r->ontime }} Hari Tepat Waktu</span>
                                            </div>
                                        </div>
                                        <div class="text-right whitespace-nowrap shrink-0 pl-1">
                                            <div class="font-bold text-brand-600" style="font-size: 15px; letter-spacing: -0.3px;">{{ number_format($r->score, 1) }}</div>
                                            <div class="text-slate-400" style="font-size: 10px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase;">Skor</div>
                                            <?php if (($r->total_denda ?? 0) > 0): ?>
                                                <button type="button" class="score-denda" onclick="window.showDendaDetail({{ (int)($r->user_id ?? 0) }}, '{{ date('Y-m') }}')">Rp{{ number_format($r->total_denda, 0, ',', '.') }}</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php if ($idx < count($disciplineRanking) - 1): ?>
                                <hr class="my-1" style="border-top: 1px dashed #e2e8f0; opacity: 1;">
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        
                        <div class="mt-3 pt-2 border-t text-center" style="border-color: #f1f5f9 !important;">
                            <button class="{{ $btnSm }} bg-slate-50 text-slate-700 border-slate-200" onclick="showTab('ranking')">
                                <span>Lihat Selengkapnya</span>
                                <i class="bi bi-chevron-right" style="font-size: 11px;"></i>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Guru Perlu Perhatian / Perlu Pendampingan -->
                <?php if (!empty($lazyRanking)): ?>
                    <div class="m3-card m3-card-elevated mt-3 mx-0" style="border-color: #fee2e2; box-shadow: 0 4px 16px rgba(239, 68, 68, 0.05);">
                        <div class="flex items-center justify-between mb-3">
                            <div>
                                <h6 class="font-bold mb-0 text-red-600" style="font-size: 14px; letter-spacing: -0.2px;">
                                    <i class="bi bi-exclamation-octagon-fill mr-2 text-red-600"></i>Perlu Perhatian!
                                </h6>
                                <div class="text-slate-400" style="font-size: 10.5px; margin-top: 2px;">Mari saling memotivasi untuk meningkatkan kedisiplinan</div>
                            </div>
                        </div>
                        
                        <div>
                            <?php foreach ($lazyRanking as $idx => $r):
                                 $rName = \App\Services\AvatarService::namaUtama($r);

                                 $rank = $idx + 1;
                                 
                                  // Rank styling with warning/danger gradients
                                  if ($rank === 1) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fee2e2 0%, #fca5a5 100%)';
                                      $rankBadgeColor = '#991b1b';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(254, 202, 202, 0.25) 0%, #ffffff 100%); border: 1px solid #fee2e2;';
                                  } else if ($rank === 2) {
                                      $rankBadgeBg = 'linear-gradient(135deg, #ffedd5 0%, #fed7aa 100%)';
                                      $rankBadgeColor = '#c2410c';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(255, 237, 213, 0.25) 0%, #ffffff 100%); border: 1px solid #ffedd5;';
                                  } else {
                                      $rankBadgeBg = 'linear-gradient(135deg, #fef3c7 0%, #fde68a 100%)';
                                      $rankBadgeColor = '#b45309';
                                      $rankBorder = 'background: linear-gradient(90deg, rgba(254, 243, 199, 0.25) 0%, #ffffff 100%); border: 1px solid #fef3c7;';
                                  }
                            ?>
                            <div class="flex items-center py-2 px-2 rounded-xl mb-2" style="{{ $rankBorder }}">
                                <div class="relative mr-3 shrink-0">
                                    <img src="{{ $r->avatar }}" alt="{{ $rName }}" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                                    <div class="absolute bottom-0 end-0 rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -4px; margin-right: -4px; background: {{ $rankBadgeBg }}; color: {{ $rankBadgeColor }}; font-weight: 800; font-size: 10px; border: 1.5px solid #fff;">
                                        {{ $rank }}
                                    </div>
                                </div>
                                <div class="grow min-w-0">
                                    <div class="flex justify-between items-start">
                                        <div class="min-w-0 pr-2">
                                            <div class="font-bold text-slate-800 truncate" style="font-size: 13.5px;">{{ $rName }}</div>
                                            <div class="flex flex-wrap items-center text-slate-400 mt-1 gap-1" style="font-size: 11px;">
                                                <?php if (($r->alpha ?? 0) > 0): ?>
                                                    <span class="text-red-600 font-semibold">
                                                        <i class="bi bi-x-circle-fill mr-1"></i>{{ $r->alpha }}x Alpha
                                                    </span>
                                                    <?php if (($r->late ?? 0) > 0): ?>
                                                        <span class="text-slate-400">•</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if (($r->late ?? 0) > 0): ?>
                                                    <span class="text-amber-600 font-semibold">
                                                        <i class="bi bi-alarm-fill mr-1"></i>{{ $r->late }}x Telat ({{ $r->total_telat_menit ?? 0 }}m)
                                                    </span>
                                                <?php endif; ?>
                                                <?php if (($r->alpha ?? 0) === 0 && ($r->late ?? 0) === 0): ?>
                                                    <span class="text-slate-400">-</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="text-right whitespace-nowrap shrink-0 pl-1">
                                            <div class="font-bold text-red-600" style="font-size: 15px; letter-spacing: -0.3px;">{{ number_format($r->score, 1) }}</div>
                                            <div class="text-slate-400" style="font-size: 10px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase;">Skor</div>
                                            <?php if (($r->total_denda ?? 0) > 0): ?>
                                                <button type="button" class="score-denda" onclick="window.showDendaDetail({{ (int)($r->user_id ?? 0) }}, '{{ date('Y-m') }}')">Rp{{ number_format($r->total_denda, 0, ',', '.') }}</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php if ($idx < count($lazyRanking) - 1): ?>
                                <hr class="my-1" style="border-top: 1px dashed #fecaca; opacity: 1;">
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tab: Izin -->
        <div id="content-izin" class="tab-content-tw px-4 pb-5" x-show="tab === 'izin'" x-cloak :class="tab === 'izin' ? 'fade-in-up' : ''">
            <?php
            // Badge status mengikuti pengajuan hari ini, bukan label statis.
            $izinBadgeText  = 'Siap Diisi';
            $izinBadgeClass = 'bg-slate-100 text-slate-600';
            if ($todayPermit && $permitStatus === 'pending') {
                $izinBadgeText  = 'Menunggu';
                $izinBadgeClass = 'bg-amber-100 text-amber-700';
            } elseif ($todayPermit && $permitStatus === 'approved') {
                $izinBadgeText  = 'Disetujui';
                $izinBadgeClass = 'bg-green-100 text-green-700';
            }
            ?>
            <div class="flex items-center justify-between mb-3 gap-2">
                <div class="flex items-center gap-2 min-w-0">
                    <button type="button" class="{{ $btnKembali }}" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <h5 class="font-bold mb-0 truncate">Pengajuan Izin</h5>
                </div>
                <span class="{{ $badgeDasar }} {{ $izinBadgeClass }} shrink-0" style="font-size: 10px;">{{ $izinBadgeText }}</span>
            </div>

            <div class="mb-4 flex gap-3 rounded-2xl border border-emerald-100 bg-emerald-50 p-3 text-emerald-900" role="note">
                <i class="bi bi-shield-fill-check text-xl opacity-50 shrink-0"></i>
                <div class="text-[13px] leading-snug">
                    Silakan unggah dokumen pendukung (Surat Dokter/Cuti) untuk mempercepat proses persetujuan oleh Kepala Sekolah.
                </div>
            </div>

            <div class="m3-card m3-card-elevated">
                 <form id="formIzin">
                    <div class="mb-3">
                        <label class="{{ $labelForm }}">Kategori Izin</label>
                        <select class="m3-input" name="jenis" id="jenisIzin" required onchange="updateLampiranLabel(); updateSisaKuota(); updateKategoriCuti(); updateBatasTanggalIzin()">
                            <option value="">Pilih Kategori...</option>
                            <option value="cuti">Cuti</option>
                            <option value="ijin">Izin Keperluan</option>
                            <option value="sakit">Sakit / Kesehatan</option>
                            <option value="dinas">Dinas Luar</option>
                        </select>
                        <div id="sisaKuota" class="mt-1.5 text-[11px] font-semibold text-slate-500">
                            Memuat sisa kuota&hellip;
                        </div>
                    </div>

                    <?php
                        // Kategori cuti mengikuti hak cuti PNS/PPPK
                        // (CutiKategoriService): opsi yang tidak berlaku untuk
                        // status kepegawaian/jenis kelamin pegawai ini tidak
                        // ditampilkan sama sekali.
                        $opsiKategoriCuti = \App\Services\CutiKategoriService::opsiUntukUser((int) (auth()->id() ?? 0));
                    ?>
                    <div class="mb-3 hidden" id="wrapKategoriCuti">
                        <label class="{{ $labelForm }}">Jenis Cuti</label>
                        <select class="m3-input" name="kategori_cuti" id="kategoriCuti" onchange="updateKetentuanCuti(); updateBatasTanggalIzin()">
                            <option value="">Pilih Jenis Cuti...</option>
                            <?php foreach ($opsiKategoriCuti as $optKat): ?>
                                <option value="{{ $optKat['kode'] }}" data-ketentuan="{{ $optKat['ketentuan'] }}">{{ $optKat['label'] }}</option>
                            <?php endforeach; ?>
                        </select>
                        <div id="ketentuanCuti" class="mt-1.5 text-[11px] text-slate-500 leading-snug hidden"></div>
                    </div>
                    <?php if (empty($opsiKategoriCuti)): ?>
                        <div class="mb-3 text-[11px] text-slate-400 leading-snug">
                            Cuti Anda mengikuti kuota cuti tahunan umum. Kategori cuti resmi (Tahunan, Besar, Melahirkan, Karena Alasan Penting) hanya tersedia bagi pegawai ASN.
                        </div>
                    <?php endif; ?>

                    <?php
                        // Batas bawah tanggal = "hari ini" versi aplikasi (appTimezone),
                        // bukan jam browser: JS membacanya dari atribut ini supaya
                        // perangkat dengan jam/tanggal berbeda tidak bisa menembus.
                        $hariMajuCuti = \App\Services\CutiKategoriService::HARI_MAJU_PENGAJUAN;
                        $minTglIzin   = date('Y-m-d');
                        $minTglCuti   = date('Y-m-d', strtotime('+' . $hariMajuCuti . ' days'));
                    ?>
                    <div class="grid grid-cols-2 gap-2 mb-1.5" id="izinTanggal"
                         data-min-dasar="{{ $minTglIzin }}" data-min-cuti="{{ $minTglCuti }}"
                         data-kategori-bebas-maju="{{ implode(' ', \App\Services\CutiKategoriService::KATEGORI_BEBAS_HARI_MAJU) }}">
                        <div>
                            <label class="{{ $labelForm }}">Mulai Tanggal</label>
                            <input type="date" class="m3-input" name="tgl_mulai" id="izinTglMulai" min="{{ $minTglIzin }}" required>
                        </div>
                        <div>
                            <label class="{{ $labelForm }}">Sampai Tanggal</label>
                            <input type="date" class="m3-input" name="tgl_selesai" id="izinTglSelesai" min="{{ $minTglIzin }}" required>
                        </div>
                    </div>
                    <div class="mb-3 text-[11px] text-slate-400 leading-snug" id="izinTanggalHint">
                        Tanggal pengajuan tidak boleh mundur: mulai {{ date('d/m/Y') }} dan seterusnya.
                    </div>

                    <div class="mb-3">
                        <label class="{{ $labelForm }}">Alasan Lengkap</label>
                        <textarea class="m3-input" name="keterangan" rows="3" placeholder="Berikan alasan yang jelas..." required></textarea>
                    </div>

                    <div class="mb-4">
                        <label class="{{ $labelForm }}" id="lampiranLabel">Dokumen Pendukung (Foto/PDF)</label>
                        <label class="block w-full cursor-pointer rounded-2xl border-2 border-dashed border-slate-200 bg-slate-50 p-3 text-center">
                            <i class="bi bi-cloud-arrow-up text-3xl text-blue-500 opacity-50"></i>
                            <div class="mt-1 text-[13px] text-slate-500">Ketuk untuk pilih file</div>
                            <input type="file" class="m3-input hidden" name="bukti" accept="image/*,application/pdf">
                        </label>
                    </div>

                    <button type="button" class="btn-submit-mobile w-full py-3.5 px-4 rounded-2xl font-bold text-white bg-gradient-to-r from-brand-600 via-brand-500 to-brand-400 hover:from-brand-700 hover:to-brand-500 shadow-md transition-all flex items-center justify-center gap-2" onclick="submitIzin()">
                        <i class="bi bi-check2-circle text-lg"></i>
                        <span>Kirim Pengajuan Izin</span>
                    </button>
                 </form>
            </div>

            <div class="mt-4">
                <h6 class="font-bold mb-2.5 text-xs uppercase tracking-wider text-slate-400 px-1">Ketentuan Umum</h6>
                <div class="p-3.5 rounded-2xl bg-white border border-slate-100 shadow-xs">
                    <div class="text-sm font-bold text-slate-800">Batas Waktu Pengajuan</div>
                    <div class="text-xs text-slate-400 mt-0.5 leading-relaxed">
                        <?php
                            // Label kategori yang dikecualikan dari aturan hari
                            // maju ikut dibaca dari CutiKategoriService, supaya
                            // teks ini tidak tertinggal saat pengecualian berubah.
                            $labelBebasMaju = array_map(
                                static fn ($k) => \App\Services\CutiKategoriService::label($k),
                                \App\Services\CutiKategoriService::KATEGORI_BEBAS_HARI_MAJU
                            );
                        ?>
                        Cuti diajukan minimal {{ $hariMajuCuti }} hari sebelum tanggal mulai (paling cepat
                        {{ date('d/m/Y', strtotime('+' . $hariMajuCuti . ' days')) }}). Dikecualikan:
                        {{ implode(' dan ', $labelBebasMaju) }} — kejadiannya memang tidak bisa direncanakan,
                        jadi boleh dimulai hari ini. Izin, sakit, dan dinas juga boleh mulai hari ini.
                        Tidak ada jenis yang boleh memakai tanggal yang sudah lewat; gunakan tab Koreksi.
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab: History -->
        <div id="content-history" class="tab-content-tw px-4 pb-5" x-show="tab === 'history'" x-cloak :class="tab === 'history' ? 'fade-in-up' : ''">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-2.5">
                    <button type="button" class="{{ $btnKembali }} shadow-2xs" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <div>
                        <h5 class="font-bold mb-0 text-slate-800">Statistik Personal</h5>
                        <p class="text-xs text-slate-400 mb-0">Performa & Kehadiran Saya</p>
                    </div>
                </div>
                <div class="bg-brand-50 text-brand-600 rounded-2xl px-3 py-1.5 text-center border border-brand-100/60 shadow-2xs">
                    <div class="font-black text-sm">{{ date('M') }}</div>
                    <div class="text-[9px] uppercase font-bold tracking-wider opacity-75">{{ date('Y') }}</div>
                </div>
            </div>
            <div id="history-loading" class="text-center py-5">
                <div class="inline-block h-8 w-8 animate-spin rounded-full border-4 border-brand-200 border-t-brand-600"></div>
            </div>
            <div id="history-data" class="hidden">
                <div id="history-stats"></div>
                <div class="bg-white rounded-2xl p-4 border border-slate-100 shadow-sm my-4">
                     <div class="flex items-center justify-between mb-3">
                         <h6 class="font-bold mb-0 text-sm text-slate-800 flex items-center gap-2">
                             <span class="w-7 h-7 rounded-lg bg-rose-50 text-rose-600 flex items-center justify-center text-xs">
                                 <i class="bi bi-calendar3"></i>
                             </span>
                             Kalender Kehadiran
                         </h6>
                         <span class="text-[11px] font-bold text-slate-500 bg-slate-50 px-2.5 py-1 rounded-full border border-slate-100">{{ date('F Y') }}</span>
                     </div>
                     <div id="history-calendar" class="calendar-grid"></div>
                     <div class="flex flex-wrap gap-3 mt-4 pt-3 border-t border-slate-100">
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#10b981" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Hadir</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#f59e0b" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Telat</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:#ef4444" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Alpa</span>
                         </div>
                         <div class="flex items-center gap-1.5">
                             <span style="width:9px; height:9px; border-radius:50%; background:var(--primary-500)" class="shadow-2xs"></span>
                             <span class="text-[11px] text-slate-500 font-semibold">Izin/Dinas</span>
                         </div>
                     </div>
                </div>
                <div id="history-list"></div>
            </div>
        </div>

        <!-- Tab: Koreksi -->
        <div id="content-koreksi" class="tab-content-tw px-4 pb-5" x-show="tab === 'koreksi'" x-cloak :class="tab === 'koreksi' ? 'fade-in-up' : ''">
             <div class="koreksi-head">
                 <button type="button" class="{{ $btnKembali }} koreksi-back" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                     <i class="bi bi-arrow-left" aria-hidden="true"></i>
                 </button>
                 <div class="min-w-0 grow">
                     <h5>Koreksi Absensi</h5>
                     <p>Perbaiki jam absensi yang keliru</p>
                 </div>
                 <span class="{{ $badgeDasar }} bg-brand-600/[0.08] text-brand-600 shrink-0" style="font-size: 10px;"><i class="bi bi-clock-history"></i>Review Admin</span>
             </div>

              <div class="koreksi-note" role="note">
                 <span class="koreksi-note-ic"><i class="bi bi-info-circle-fill" aria-hidden="true"></i></span>
                 <p>Gunakan fitur ini jika terdapat kesalahan pencatatan waktu atau sistem. Perubahan memerlukan persetujuan Admin.</p>
              </div>

             <div class="m3-card m3-card-elevated koreksi-card mb-4">
                <form id="formKoreksi">
                    <div class="mb-3">
                        <label class="{{ $labelKoreksi }}"><i class="bi bi-calendar-event text-[13px] text-slate-400" aria-hidden="true"></i> Pilih Tanggal Absensi</label>
                        <select class="m3-input" id="koreksiAttendanceId" required>
                            <option value="">Memuat data...</option>
                        </select>
                        <div id="koreksiMuatPesan" class="mt-1.5 text-[11px] text-slate-400 leading-snug hidden"></div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 mb-3">
                        <div>
                            <label class="{{ $labelKoreksi }}">Jenis Koreksi</label>
                            <select class="m3-input" name="field_name" required>
                                <option value="jam_masuk">Jam Masuk</option>
                                <option value="jam_pulang">Jam Pulang</option>
                            </select>
                        </div>
                        <div>
                            <label class="{{ $labelKoreksi }}">Jam Baru</label>
                            <input type="time" class="m3-input" name="new_value" required>
                        </div>
                    </div>

                    <div id="koreksiNilaiLama" class="hidden mb-3 rounded-xl bg-slate-100 px-3 py-2 text-[12px] font-medium text-slate-500"></div>

                    <div class="mb-4">
                        <label class="{{ $labelKoreksi }}">Alasan Perubahan</label>
                        <textarea class="m3-input" name="reason" rows="3" maxlength="1000" placeholder="Jelaskan singkat penyebab kesalahan (min. 5 karakter)..." required></textarea>
                    </div>

                    <button type="button" id="btnSubmitKoreksi" class="btn-submit-mobile koreksi-submit w-full py-3.5 px-4 rounded-2xl font-bold text-white bg-gradient-to-r from-brand-600 via-brand-500 to-brand-400 hover:from-brand-700 hover:to-brand-500 shadow-md transition-all flex items-center justify-center gap-2" onclick="submitKoreksi()">
                        <i class="bi bi-send-fill" aria-hidden="true"></i>
                        <span>Ajukan Koreksi</span>
                    </button>
                </form>
             </div>

             <div class="koreksi-history-head"><i class="bi bi-clock-history" aria-hidden="true"></i> Riwayat Pengajuan</div>
             <div id="my-corrections-list"></div>
        </div>

        <!-- Tab: Ranking -->
        <div id="content-ranking" class="tab-content-tw px-4 pb-5" x-show="tab === 'ranking'" x-cloak :class="tab === 'ranking' ? 'fade-in-up' : ''">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-2">
                    <button type="button" class="{{ $btnKembali }}" onclick="showTab('home')" title="Kembali" aria-label="Kembali">
                        <i class="bi bi-arrow-left text-lg" aria-hidden="true"></i>
                    </button>
                    <div>
                        <h5 class="font-bold mb-0">Leaderboard</h5>
                        <p class="text-sm text-slate-400 mb-0">Kedisiplinan Bulan Ini</p>
                    </div>
                </div>
                <div class="bg-brand-50 text-brand-600 rounded-2xl p-2 text-center" style="min-width: 60px;">
                    <div class="font-bold" style="font-size: 14px;">{{ date('M') }}</div>
                    <div style="font-size: 9px; text-transform: uppercase;">{{ date('Y') }}</div>
                </div>
            </div>

            <div id="ranking-list-full" class="pb-4">
                <div x-show="rankingState === 'loading'" class="text-center py-5">
                    <div class="inline-block h-8 w-8 animate-spin rounded-full border-4 border-brand-200 border-t-brand-600"></div>
                </div>
                <div x-show="rankingState === 'error'" x-cloak class="text-center py-6 text-slate-400">
                    <i class="bi bi-cloud-slash text-3xl mb-2 block"></i>
                    <div class="text-[13px]">Gagal memuat leaderboard kedisiplinan.</div>
                    <button type="button" class="mt-1.5 text-[13px] font-bold text-blue-600 underline" data-muat-ranking @click="loadRanking()">Coba lagi</button>
                </div>
                <div x-show="rankingState === 'empty'" x-cloak class="text-center py-6 text-[13px] text-slate-400">Belum ada data kedisiplinan bulan ini.</div>
                <template x-for="(r, idx) in ranking" :key="r.user_id ?? idx">
                    <div class="activity-card m3-card-elevated mb-3" :class="rankRing(idx)" style="cursor:pointer" @click="showRankingDetail(idx)">
                        <div class="relative mr-3 shrink-0">
                            <img :src="r.avatar" :alt="r.nama" class="foto-orang shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                            <div class="absolute bottom-0 end-0 bg-white rounded-full shadow-sm flex items-center justify-center" style="width: 20px; height: 20px; margin-bottom: -5px; margin-right: -5px;">
                                <span class="font-bold text-slate-800" style="font-size: 10px;" x-text="idx + 1"></span>
                            </div>
                        </div>
                        <div class="grow min-w-0">
                            <div class="flex justify-between items-center gap-2">
                                <div class="min-w-0 pr-2">
                                    <div class="font-bold text-slate-800 truncate" style="font-size: 13px;" x-text="r.nama"></div>
                                    <div class="text-slate-400 truncate" style="font-size: 10px;" x-text="'@' + r.username"></div>
                                </div>
                                <div class="text-right shrink-0">
                                    <div class="font-bold text-brand-600" style="font-size: 15px;" x-text="Number(r.score).toFixed(1)"></div>
                                    <div class="text-slate-400" style="font-size: 9.5px; letter-spacing: .3px; text-transform: uppercase;">SKOR</div>
                                    <button type="button" class="score-denda" x-show="parseFloat(r.total_denda) > 0" @click.stop="window.showDendaDetail(parseInt(r.user_id || 0), config.month)" x-text="'Rp' + formatAngka(r.total_denda)"></button>
                                </div>
                            </div>
                        </div>
                        <i class="bi bi-chevron-right ml-2 opacity-25"></i>
                    </div>
                </template>
            </div>
        </div>
    </div>

<!-- Modal Detail Ranking (Bottom Sheet Tailwind) -->
<div class="tw-modal" id="rankingDetailModal" tabindex="-1" aria-hidden="true">
    <div class="tw-modal-box">
        <div class="max-h-[92vh] overflow-y-auto no-scrollbar">
            <div class="flex justify-center pt-2">
                <div class="h-1 w-10 rounded-full bg-slate-200"></div>
            </div>
            <div class="p-4">
                <div class="flex items-center gap-3 mb-4">
                    <div id="rd-avatar-container" class="shrink-0">
                        <template x-if="detail.avatar">
                            <img :src="detail.avatar" :alt="detail.nama" class="foto-orang foto-orang-lg shadow-sm" onerror="this.onerror=null;this.src='{{ \App\Services\AvatarService::cadangan() }}'">
                        </template>
                    </div>
                    <div class="grow min-w-0">
                        <h5 class="font-bold mb-0 truncate" id="rd-name" x-text="detail.nama">---</h5>
                        <p class="text-[13px] text-slate-400 mb-0 truncate" id="rd-username" x-text="'@' + detail.username">@---</p>
                    </div>
                    <div class="text-right shrink-0">
                        <div class="font-bold text-xl text-brand-600 mb-0" id="rd-score" x-text="detail.score">0.0</div>
                        <div class="text-slate-400 uppercase" style="font-size: 9.5px; letter-spacing: .3px;">TOTAL SKOR</div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3 mb-4">
                    <div class="col-span-2 sm:col-span-1">
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">KEHADIRAN</div>
                            <div class="font-bold text-base"><span id="rd-hadir" x-text="detail.hadir">0</span> Hari</div>
                            <div class="text-[13px] text-slate-400 mt-1" style="font-size: 10px; line-height: 1.2;">
                                Hadir <span id="rd-hadir-reguler" class="font-bold text-slate-800" x-text="detail.hadirReguler">0</span> / Dinas <span id="rd-hadir-dinas" class="font-bold text-brand-600" x-text="detail.hadirDinas">0</span>
                            </div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">TEPAT WAKTU</div>
                            <div class="font-bold text-base text-emerald-600"><span id="rd-ontime" x-text="detail.ontime">0</span> Hari</div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">TERLAMBAT</div>
                            <div class="font-bold text-base text-amber-500"><span id="rd-late" x-text="detail.late">0</span> Kali</div>
                        </div>
                    </div>
                    <div>
                        <div class="p-3 rounded-2xl bg-slate-100">
                            <div class="text-slate-400 text-[13px] mb-1" style="font-size: 10px;">MENIT TELAT</div>
                            <div class="font-bold text-base text-red-600"><span id="rd-menit" x-text="detail.menit">0</span> Menit</div>
                        </div>
                    </div>
                    <div class="col-span-2">
                        <div class="p-3 rounded-2xl bg-red-50">
                            <div class="text-red-600 text-[13px] mb-2 font-bold" style="font-size: 10px;">DETAIL DENDA</div>

                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-red-600 opacity-75" style="font-size: 11px;">Denda Bulan Ini</span>
                                <span class="font-bold text-red-600">Rp <span id="rd-denda-bulan-ini" x-text="denda.bulanIni">0</span></span>
                            </div>
                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-red-600 opacity-75" style="font-size: 11px;">Total Denda</span>
                                <span class="font-bold text-red-600">Rp <span id="rd-denda-total" x-text="denda.total">0</span></span>
                            </div>
                            <div class="flex justify-between items-center mb-1">
                                <span class="text-[13px] text-emerald-600 opacity-75" style="font-size: 11px;">Total Dibayar</span>
                                <span class="font-bold text-emerald-600">Rp <span id="rd-denda-dibayar" x-text="denda.dibayar">0</span></span>
                            </div>
                            <div class="bg-white/75 rounded-xl p-2 my-1 border border-red-200" style="font-size: 10.5px;">
                                <div class="flex justify-between items-center mb-1">
                                    <span class="text-slate-400"><i class="bi bi-cash-stack mr-1 text-emerald-600"></i>Bayar Cash</span>
                                    <span class="font-bold text-slate-800">Rp <span id="rd-denda-cash" x-text="denda.cash">0</span></span>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span class="text-slate-400"><i class="bi bi-star-fill mr-1 text-amber-500"></i>Bayar dari Point</span>
                                    <span class="font-bold text-brand-600">Rp <span id="rd-denda-poin" x-text="denda.poin">0</span></span>
                                </div>
                                <div class="flex justify-between items-center mt-1" id="box-rd-denda-saldo" x-show="denda.saldoRaw > 0" x-cloak>
                                    <span class="text-slate-400"><i class="bi bi-wallet2 mr-1 text-sky-600"></i>Potong Saldo Denda</span>
                                    <span class="font-bold text-sky-600">Rp <span id="rd-denda-saldo" x-text="denda.saldo">0</span></span>
                                </div>
                            </div>
                            <hr class="border-red-200 opacity-25 my-2">
                            <div class="flex justify-between items-center">
                                <span class="text-[13px] text-red-600 font-bold" style="font-size: 12px;">Sisa Denda</span>
                                <button type="button" id="rd-denda-btn" class="font-bold text-red-600 text-xl no-underline" style="padding:8px 4px;margin:-8px -4px;" title="Lihat detail denda" @click="window.showDendaDetail(detail.user_id)">Rp <span id="rd-denda" x-text="denda.sisa">0</span></button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-4 p-3 rounded-2xl bg-blue-50">
                    <div class="flex items-center gap-2 mb-2">
                        <i class="bi bi-info-circle-fill text-blue-600"></i>
                        <h6 class="mb-0 font-bold text-[13px] text-blue-600">Informasi Tambahan</h6>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div class="text-[13px] opacity-75">Datang Awal: <span id="rd-awal" x-text="detail.awal">0</span>m</div>
                        <div class="text-[13px] opacity-75">Pulang Akhir: <span id="rd-akhir" x-text="detail.akhir">0</span>m</div>
                    </div>
                </div>

                <button type="button" class="{{ $btnDasar }} bg-slate-600 text-white border-slate-600 w-full" data-tw-dismiss="modal">Tutup Detail</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ FaceScan biometric modal ══ -->
<div id="facescan-modal" data-state="idle" class="group hidden fixed inset-0 z-[3600] w-full h-full items-center justify-center overflow-y-auto overscroll-contain bg-slate-950/[.86] backdrop-blur-[12px] p-4 pt-[calc(16px+env(safe-area-inset-top,0px))] pb-[calc(16px+env(safe-area-inset-bottom,0px))] opacity-0 transition-opacity duration-300" role="dialog" aria-modal="true" aria-labelledby="facescan-title">
    <div id="facescan-modal-card" class="relative w-full max-w-[25rem] translate-y-6 bg-white rounded-[26px] p-[18px] border border-slate-100 shadow-[0_25px_60px_rgba(2,6,23,.35)] max-h-[calc(100dvh-32px)] overflow-y-auto overscroll-contain transition-transform duration-300">
        <!-- Judul tetap ada untuk aria-labelledby, tanpa tampilan di layar. -->
        <h4 id="facescan-title" class="sr-only">Verifikasi Wajah</h4>

        <!-- Camera viewport -->
        <div id="facescan-viewport" class="relative w-full h-[clamp(236px,38vh,300px)] [@media(max-height:680px)]:h-[clamp(210px,32vh,240px)] flex items-center justify-center overflow-hidden rounded-[20px] border border-slate-900 bg-[#020617] shadow-[inset_0_0_0_1px_rgba(255,255,255,.04)]">
            <video id="facescan-video" class="w-full h-full hidden object-cover -scale-x-100" autoplay playsinline muted></video>
            <div id="facescan-fallback" class="absolute inset-0 z-[2] flex flex-col items-center justify-center gap-[7px] px-[22px] pt-[42px] pb-[54px] text-center bg-[radial-gradient(80%_65%_at_50%_42%,#1e293b_0%,#0b1220_78%)]">
                <div class="w-[54px] h-[54px] shrink-0 flex items-center justify-center rounded-[18px] border border-slate-400/[.14] bg-slate-400/[.08] text-slate-500 text-2xl transition-[color,border-color,background-color] duration-300 [@media(max-height:680px)]:w-[46px] [@media(max-height:680px)]:h-[46px] [@media(max-height:680px)]:text-[21px] group-data-[state=error]:text-red-400 group-data-[state=error]:border-red-400/30 group-data-[state=error]:bg-red-400/10 group-data-[state=warn]:text-amber-400 group-data-[state=warn]:border-amber-400/30 group-data-[state=warn]:bg-amber-400/10 group-data-[state=info]:text-blue-400 group-data-[state=info]:border-blue-400/30 group-data-[state=info]:bg-blue-400/10"><i id="facescan-fallback-icon" class="bi bi-camera-video-off"></i></div>
                <p id="facescan-fallback-title" class="m-0 text-[12.5px] font-extrabold text-slate-300 group-data-[state=warn]:text-slate-200 group-data-[state=info]:text-slate-200">Kamera belum aktif</p>
                <p id="facescan-fallback-sub" class="m-0 max-w-[15rem] text-[10.5px] leading-[1.45] text-slate-500 [@media(max-height:680px)]:hidden">Pemindaian dimulai otomatis</p>
            </div>
            <canvas id="facescan-canvas" class="hidden"></canvas>

            <!-- Target ring + laser: satu bingkai tipis, tanpa mesh/radar -->
            <div id="facescan-ring" class="pointer-events-none absolute flex aspect-square w-[min(170px,58%)] items-center justify-center rounded-full border-[1.5px] border-teal-300/55 opacity-0 transition-[opacity,border-color,box-shadow] duration-300 group-data-[state=scanning]:opacity-100 data-[state=ok]:border-teal-300/95 data-[state=ok]:shadow-[0_0_28px_rgba(45,212,191,.45)]">
                <div class="absolute w-full h-[2px] bg-[linear-gradient(90deg,transparent,rgba(45,212,191,.9),transparent)] shadow-[0_0_10px_rgba(45,212,191,.55)] animate-[facescanLaser_2.2s_cubic-bezier(.4,0,.2,1)_infinite] motion-reduce:animate-none"></div>
                <div class="absolute -top-[3px] -left-[3px] w-[18px] h-[18px] border-t-2 border-l-2 border-teal-300/75 rounded-tl-[7px]"></div>
                <div class="absolute -top-[3px] -right-[3px] w-[18px] h-[18px] border-t-2 border-r-2 border-teal-300/75 rounded-tr-[7px]"></div>
                <div class="absolute -bottom-[3px] -left-[3px] w-[18px] h-[18px] border-b-2 border-l-2 border-teal-300/75 rounded-bl-[7px]"></div>
                <div class="absolute -bottom-[3px] -right-[3px] w-[18px] h-[18px] border-b-2 border-r-2 border-teal-300/75 rounded-br-[7px]"></div>
            </div>

            <!-- Step capsule -->
            <div id="facescan-steppill" class="absolute top-2.5 left-2.5 z-[9] inline-flex items-center gap-1.5 max-w-[calc(100%-160px)] rounded-full border border-white/[.14] bg-slate-950/[.72] px-2.5 py-1.5 text-[10px] text-white backdrop-blur-[8px]">
                <span class="inline-block w-[7px] h-[7px] shrink-0 rounded-full bg-emerald-500 animate-pulse motion-reduce:animate-none"></span>
                <span id="facescan-step-text" class="min-w-0 overflow-hidden whitespace-nowrap text-ellipsis font-bold facescan-mono">Menyiapkan...</span>
            </div>

            <!-- Target chip + kontrol suara, menyatu dengan kanvas kamera -->
            <div id="facescan-vactions" class="absolute top-2.5 right-2.5 z-[9] flex items-center gap-1.5">
                <span id="facescan-target-badge" data-state="neutral" class="inline-flex items-center whitespace-nowrap rounded-full border px-2.5 py-1.5 text-[9.5px] font-extrabold uppercase tracking-[.4px] backdrop-blur-[8px] data-[state=neutral]:border-white/[.16] data-[state=neutral]:bg-slate-900/[.72] data-[state=neutral]:text-slate-300 data-[state=masuk]:border-emerald-400/45 data-[state=masuk]:bg-emerald-900/[.78] data-[state=masuk]:text-emerald-300 data-[state=pulang]:border-rose-400/45 data-[state=pulang]:bg-rose-950/[.78] data-[state=pulang]:text-rose-300">Menyiapkan</span>
                <button type="button" id="facescan-sound" class="w-[29px] h-[29px] shrink-0 inline-flex items-center justify-center rounded-full border border-white/[.16] bg-slate-900/[.72] text-[13px] text-slate-300 cursor-pointer backdrop-blur-[8px] transition-[background-color,color,border-color] duration-150 hover:bg-slate-800/[.9] hover:text-white active:scale-[.94] aria-[pressed=false]:text-rose-300 aria-[pressed=false]:border-rose-400/40 aria-[pressed=false]:bg-rose-950/[.72]" onclick="FaceScan.toggleSound()" aria-pressed="true" aria-label="Suara notifikasi aktif" title="Suara notifikasi">
                    <i class="bi bi-volume-up-fill"></i>
                </button>
            </div>

            <!-- GPS bar -->
            <div id="facescan-gpsbar" class="absolute bottom-2.5 left-2.5 right-2.5 z-[9] flex items-center justify-between gap-2 rounded-[13px] border border-white/10 bg-slate-900/[.92] px-2.5 py-[7px] text-[10.5px] text-white backdrop-blur-[8px] group-data-[state=error]:opacity-[0.45]">
                <span class="font-semibold truncate flex items-center gap-1 min-w-0">
                    <i class="bi bi-geo-alt-fill text-rose-500"></i><span id="facescan-loc-name" class="truncate">Mendeteksi GPS...</span>
                </span>
                <span id="facescan-loc-dist" data-tone="" class="font-bold facescan-mono shrink-0 whitespace-nowrap rounded-full border border-white/[.12] bg-white/[.08] px-2 py-0.5 text-[9.5px] tracking-[.2px] data-[tone=ok]:text-teal-400 data-[tone=far]:text-red-400">—</span>
            </div>

            <!-- Success overlay: struk singkat hasil absen -->
            <div id="facescan-success" class="hidden absolute top-0 left-0 w-full h-full z-30 text-white bg-[radial-gradient(120%_100%_at_50%_0%,#0b3d2e_0%,#052e22_55%,#021a13_100%)]">
                <div class="w-full h-full flex flex-col items-center justify-center gap-[7px] px-[18px]">
                    <div id="facescan-success-icon" class="rounded-full bg-emerald-500 flex items-center justify-center text-white text-[25px] w-[54px] h-[54px] shadow-[0_8px_22px_-6px_rgba(16,185,129,.55)] animate-[facescanPop_.4s_cubic-bezier(.34,1.56,.64,1)_forwards] motion-reduce:animate-none">
                        <i class="bi bi-check-lg"></i>
                    </div>
                    <h4 id="facescan-success-title" class="font-extrabold m-0 text-[16px] tracking-[-.2px]">Presensi Berhasil</h4>
                    <span id="facescan-success-pill" data-state="ok" class="inline-flex items-center gap-[5px] rounded-full border px-[11px] py-1 text-[10px] font-extrabold uppercase tracking-[.3px] data-[state=ok]:bg-emerald-500/[.18] data-[state=ok]:border-emerald-400/50 data-[state=ok]:text-emerald-300 data-[state=warn]:bg-amber-500/[.18] data-[state=warn]:border-amber-400/50 data-[state=warn]:text-amber-300 data-[state=info]:bg-blue-500/[.18] data-[state=info]:border-blue-300/50 data-[state=info]:text-blue-200"><i class="bi bi-check-circle-fill"></i><span>Tepat Waktu</span></span>
                    <p id="facescan-success-note" class="m-0 max-w-[19rem] text-[11.5px] leading-[1.45] text-slate-300 text-center"></p>
                    <div id="facescan-success-meta" class="flex flex-col gap-[3px] mt-[3px] text-[10.5px] text-slate-400 text-center [&_b]:text-slate-200 [&_b]:font-bold"></div>
                    <button type="button" id="facescan-success-close" class="mt-3 h-10 px-[22px] inline-flex items-center justify-center gap-1.5 rounded-full border border-white/25 bg-white/[.12] text-xs font-extrabold text-white cursor-pointer backdrop-blur-[8px] active:scale-[.97]" onclick="FaceScan.selesai()">
                        <i class="bi bi-check2-all"></i> Selesai
                    </button>
                </div>
            </div>
        </div>

        <!-- Progress panel -->
        <div id="facescan-panel" class="mt-3 rounded-[18px] border border-[#eef2f7] bg-slate-50 px-3.5 py-3 [@media(max-height:680px)]:px-3 [@media(max-height:680px)]:py-2.5">
            <div class="flex items-start justify-between gap-2.5" aria-live="polite" aria-atomic="true">
                <span class="flex items-start gap-[7px] min-w-0 text-xs font-extrabold leading-[1.35] text-slate-900">
                    <i id="facescan-status-icon" class="bi bi-arrow-repeat animate-spin motion-reduce:animate-none text-slate-400 shrink-0 mt-px"></i>
                    <span id="facescan-status-label">Menyiapkan pemindai...</span>
                </span>
                <span id="facescan-progress-pct" class="text-slate-400 facescan-mono shrink-0 text-[11.5px] font-bold">0%</span>
            </div>
            <div class="h-1.5 mt-2 overflow-hidden rounded-full bg-white border border-slate-200" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="facescan-progress">
                <div id="facescan-progress-bar" class="h-full w-0 rounded-full bg-[linear-gradient(90deg,var(--brand-500),#f59e0b,#22c55e)] transition-[width] duration-300"></div>
            </div>
            <div class="flex items-start gap-1.5 mt-[9px] pt-[9px] border-t border-[#e8eef6] text-[10.5px] leading-[1.45] text-slate-500">
                <i class="bi bi-info-circle shrink-0 mt-px text-slate-400"></i>
                <span><span class="shrink-0 font-bold text-slate-600">Panduan:</span> <span id="facescan-explainer" class="facescan-mono font-bold text-slate-700">Posisikan wajah &amp; tatap kamera</span></span>
            </div>
        </div>

        <!-- Error box -->
        <div id="facescan-error" data-state="error" class="hidden mt-2.5 items-start gap-[7px] rounded-2xl border px-3 py-2.5 text-[11.5px] font-semibold leading-[1.45] data-[state=error]:bg-red-50 data-[state=error]:border-red-200 data-[state=error]:text-rose-700 data-[state=warn]:bg-amber-50 data-[state=warn]:border-amber-200 data-[state=warn]:text-amber-700 data-[state=info]:bg-blue-50 data-[state=info]:border-blue-200 data-[state=info]:text-blue-700" role="alert" aria-live="assertive">
            <i class="bi bi-exclamation-triangle-fill shrink-0 mt-px"></i><span id="facescan-error-text"></span>
        </div>

        <!-- Opsi dinas / WFH — satu panel untuk absen biasa maupun dinas -->
        <details class="group/details mt-3.5 w-full overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 transition-[border-color,background-color] duration-300 has-[input:checked]:border-green-200 has-[input:checked]:bg-green-50" id="fsModePanel">
            <summary class="list-none cursor-pointer flex items-center justify-between gap-2.5 px-[13px] py-[11px] text-xs font-extrabold text-slate-700 transition-colors duration-200 active:text-slate-900 focus-visible:outline-2 focus-visible:outline-brand-500 focus-visible:-outline-offset-2 [&::-webkit-details-marker]:hidden group-open/details:text-slate-900 group-open/details:border-b group-open/details:border-slate-200">
                <span class="inline-flex items-center gap-2"><i class="bi bi-sliders2"></i> <span id="fsModePanelTitle">Opsi dinas / WFH</span></span>
                <i class="bi bi-chevron-down text-[11px] transition-transform duration-300 group-open/details:rotate-180"></i>
            </summary>
            <div class="px-2 pt-1.5 pb-2">
                <div id="dinasRow">
                    <label class="{{ $modeRow }}" for="dinasCheck">
                        <input type="checkbox" id="dinasCheck" class="peer sr-only">
                        <span class="{{ $modeSwitch }}" aria-hidden="true"></span>
                        <span class="{{ $modeIcon }} bg-amber-100 text-amber-700"><i class="bi bi-briefcase"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">Mode Dinas</span>
                            <span class="{{ $modeSub }}">Tugas luar — tanpa batas radius</span>
                        </span>
                    </label>
                </div>
                <div class="mt-1.5 pt-1.5 border-t border-slate-200" id="wfhCheckContainer">
                    <label class="{{ $modeRow }}" for="wfhCheck">
                        <input type="checkbox" id="wfhCheck" class="peer sr-only">
                        <span class="{{ $modeSwitch }}" aria-hidden="true"></span>
                        <span class="{{ $modeIcon }} bg-sky-100 text-sky-700"><i class="bi bi-house-door"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">WFH</span>
                            <span id="wfhQuotaText" class="{{ $modeSub }}">Work from home sesuai kuota</span>
                        </span>
                    </label>
                </div>
                <div class="mt-1.5 pt-1.5 border-t border-slate-200" id="izinPulangContainer">
                    <label class="{{ $modeRow }}" for="izinPulangAwalCheck">
                        <input type="checkbox" id="izinPulangAwalCheck" class="peer sr-only">
                        <span class="{{ $modeSwitch }}" aria-hidden="true"></span>
                        <span class="{{ $modeIcon }} bg-rose-100 text-rose-700"><i class="bi bi-box-arrow-right"></i></span>
                        <span class="flex-1 min-w-0 text-left">
                            <span class="{{ $modeTitle }}">Pulang Awal</span>
                            <span class="{{ $modeSub }}">Sakit / berhalangan — perlu verifikasi admin</span>
                        </span>
                    </label>
                    <div id="izinPulangKetContainer" class="hidden px-0.5 pt-2.5 pb-0.5">
                        <label for="izinPulangKeterangan" class="block mb-1.5 text-[11px] font-extrabold text-slate-700">
                            Alasan <span class="text-amber-700">(wajib)</span>
                        </label>
                        <input type="text" id="izinPulangKeterangan" maxlength="200" autocomplete="off"
                               placeholder="mis. Sakit, harus meninggalkan sekolah lebih awal"
                               class="w-full px-3 py-2.5 text-[13px] rounded-xl border border-slate-200 bg-slate-50 text-slate-900">
                    </div>
                </div>
                <div id="dinasKetContainer" class="hidden px-0.5 pt-2.5 pb-0.5">
                    <label for="dinasKeterangan" class="block mb-1.5 text-[11px] font-extrabold text-slate-700">
                        Alasan tugas luar <span class="text-amber-700">(wajib)</span>
                    </label>
                    <input type="text" id="dinasKeterangan" maxlength="200" autocomplete="off"
                           placeholder="mis. Pendampingan lomba di Dinas Pendidikan"
                           class="w-full px-3 py-2.5 text-[13px] rounded-xl border border-slate-200 bg-slate-50 text-slate-900">
                </div>
            </div>
        </details>

        <!-- Footer -->
        <div id="facescan-actions" class="flex gap-2 mt-3">
            <button type="button" id="facescan-cancel" class="flex-1 h-[46px] inline-flex items-center justify-center gap-1.5 rounded-[15px] border-0 bg-slate-100 text-slate-600 text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97]" onclick="FaceScan.close()">Batalkan</button>
            <button type="button" id="facescan-retry" class="hidden flex-1 h-[46px] items-center justify-center gap-1.5 rounded-[15px] border-0 text-white text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97] active:brightness-[.94] bg-[linear-gradient(135deg,#1e293b_0%,#0f172a_100%)] shadow-[0_10px_22px_-14px_rgba(15,23,42,.9)]" onclick="FaceScan.restart()">
                <i class="bi bi-arrow-clockwise"></i> <span id="facescan-retry-label">Pindai Ulang</span>
            </button>
        </div>
        <p id="facescan-privacy" class="flex items-center justify-center gap-[5px] mt-2.5 text-[10px] font-semibold leading-[1.4] text-slate-400 text-center [@media(max-height:680px)]:hidden"><i class="bi bi-shield-lock-fill text-emerald-500 text-[11px]"></i> Foto hanya dipakai untuk verifikasi presensi.</p>
    </div>
</div>
<!-- ══ Modal Kartu Presensi Digital Guru / GTK ══ -->
<?php $qrTeacherVal = !empty($user->nip) ? $user->nip : (!empty($user->kode_guru) ? $user->kode_guru : $user->username); ?>
<div id="teacher-qr-modal" class="fixed top-0 left-0 w-full h-full items-center justify-center" style="display:none;opacity:0;z-index:9999;background:rgba(2,6,23,.85);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);padding:16px;overflow-y:auto;overscroll-behavior:contain;">
    <div id="teacher-qr-card" class="bg-white w-full relative" style="max-width:24rem;border-radius:28px;padding:24px;transform:translateY(24px);border:1px solid #f1f5f9;box-shadow:0 25px 60px rgba(2,6,23,.35);transition:transform .3s ease;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);overflow-y:auto;overscroll-behavior:contain;">
        <button type="button" onclick="closeTeacherQrModal()" class="absolute items-center justify-center rounded-full bg-slate-100 hover:bg-slate-200 text-slate-500" style="display:flex;top:16px;right:16px;width:42px;height:42px;z-index:20;border:none;cursor:pointer;" aria-label="Tutup">
            <i class="bi bi-x-lg"></i>
        </button>

        <!-- Header Modal -->
        <div class="text-center mb-4" style="padding-right:24px;padding-left:24px;">
            <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-purple-50 text-purple-700 rounded-full text-[11px] font-bold mb-2">
                <i class="bi bi-person-badge-fill"></i> Kartu Presensi Digital GTK
            </div>
            <h3 class="text-base font-extrabold text-slate-900 m-0 line-clamp-2">{{ $fullName ?? ($user->nama_guru ?? 'Guru') }}</h3>
            <p class="text-xs text-slate-500 font-mono mt-1 mb-0">NIP: {{ $qrTeacherVal }}</p>
            <span class="inline-block mt-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 text-purple-800">
                {{ !empty($user->tgs_tambahan) ? $user->tgs_tambahan : (!empty($user->jenis_ptk) ? $user->jenis_ptk : 'Guru / GTK') }}
            </span>
        </div>

        <!-- QR Code Body -->
        <div class="p-4 bg-slate-50 rounded-2xl border border-slate-200/80 flex flex-col items-center justify-center">
            <div id="modalTeacherQr" class="p-2 bg-white rounded-xl shadow-xs border border-slate-200" style="width:196px;height:196px;display:flex;align-items:center;justify-content:center;"></div>
            <p class="text-[12px] font-extrabold text-slate-800 mt-2.5 font-mono mb-0">{{ $qrTeacherVal }}</p>
            <p class="text-[10px] text-purple-700 font-semibold mt-1 mb-0 text-center">
                <i class="bi bi-info-circle-fill mr-1"></i>Arahkan QR Code ini ke kamera Kiosk Scanner untuk absensi masuk &amp; pulang
            </p>
        </div>

        <!-- Action Buttons -->
        <div class="flex gap-2.5 mt-4">
            <button type="button" onclick="downloadTeacherCard('jpg')" class="flex-1 inline-flex items-center justify-center gap-2 py-2.5 px-4 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-xs font-bold transition-all border-0 cursor-pointer">
                <i class="bi bi-download"></i> Download Kartu
            </button>
            <button type="button" onclick="closeTeacherQrModal()" class="flex-1 py-2.5 px-4 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold transition-all border-0 cursor-pointer">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- ══ Modal Unduh Rekap Bulanan (PDF) ══ -->
<div id="rekap-modal" class="fixed top-0 left-0 w-full h-full items-center justify-center" style="display:none;opacity:0;z-index:9999;background:rgba(2,6,23,.85);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);padding:16px;overflow-y:auto;overscroll-behavior:contain;">
    <div id="rekap-modal-card" class="bg-white w-full relative" style="max-width:24rem;border-radius:28px;padding:24px;transform:translateY(24px);border:1px solid #f1f5f9;box-shadow:0 25px 60px rgba(2,6,23,.35);transition:transform .3s ease;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);overflow-y:auto;overscroll-behavior:contain;">
        <button type="button" onclick="closeRekapModal()" class="absolute items-center justify-center rounded-full bg-slate-100 hover:bg-slate-200 text-slate-500" style="display:flex;top:16px;right:16px;width:42px;height:42px;z-index:20;border:none;cursor:pointer;" aria-label="Tutup">
            <i class="bi bi-x-lg"></i>
        </button>

        <div class="mb-4" style="padding-right:36px;">
            <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-rose-50 text-rose-700 rounded-full text-[11px] font-bold mb-2">
                <i class="bi bi-file-earmark-pdf-fill"></i> Rekap Bulanan
            </div>
            <h3 class="text-base font-extrabold text-slate-900 m-0">Unduh Rekap PDF</h3>
            <p class="text-xs text-slate-500 mt-1 mb-0">Pilih bulan, lalu unduh rekap absensi siswa atau guru dalam format PDF.</p>
        </div>

        <label for="rekapMonth" class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Bulan</label>
        <input type="month" id="rekapMonth" value="{{ date('Y-m') }}" class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm font-semibold text-slate-800 outline-none focus:border-rose-400 focus:bg-white transition-all mb-3" style="appearance:none;">

        <label for="rekapKelas" class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Kelas (rekap siswa)</label>
        <select id="rekapKelas" class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm font-semibold text-slate-800 outline-none focus:border-rose-400 focus:bg-white transition-all">
            <option value="">Kelas default</option>
        </select>

        <div class="grid grid-cols-1 gap-2.5 mt-4">
            <a id="btnRekapSiswa" href="#" target="_blank" rel="noopener" class="w-full py-3 px-4 bg-emerald-600 hover:bg-emerald-700 active:scale-[0.98] text-white rounded-xl text-xs font-extrabold shadow-md flex items-center justify-center gap-2 transition-all no-underline">
                <i class="bi bi-people-fill text-sm"></i>
                <span>Rekap Siswa (PDF)</span>
            </a>
            <a id="btnRekapGuru" href="#" target="_blank" rel="noopener" class="w-full py-3 px-4 bg-indigo-600 hover:bg-indigo-700 active:scale-[0.98] text-white rounded-xl text-xs font-extrabold shadow-md flex items-center justify-center gap-2 transition-all no-underline">
                <i class="bi bi-person-badge-fill text-sm"></i>
                <span>Rekap Guru (PDF)</span>
            </a>
        </div>
    </div>
</div>

</div>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/face-api.min.js') }}"></script>
@vite('resources/js/pages/absen-mobile.js')
<script>
    // Digital Teacher QR Modal handlers
    let teacherQrGenerated = false;
    window.openTeacherQrModal = function() {
        const modal = document.getElementById('teacher-qr-modal');
        const card  = document.getElementById('teacher-qr-card');
        if (!modal) {
            console.error('Modal teacher-qr-modal not found');
            return;
        }
        modal.style.display = 'flex';
        requestAnimationFrame(() => {
            modal.style.opacity = '1';
            if (card) card.style.transform = 'translateY(0)';
        });

        if (!teacherQrGenerated) {
            const qrEl = document.getElementById('modalTeacherQr');
            const qrText = {!! \Illuminate\Support\Js::from((string) ($qrTeacherVal ?? '')) !!};
            if (qrEl) {
                if (window.QRCode) {
                    try {
                        qrEl.innerHTML = '';
                        new QRCode(qrEl, {
                            text: qrText,
                            width: 180,
                            height: 180,
                            colorDark: "#1e1b4b",
                            colorLight: "#ffffff",
                            correctLevel: QRCode.CorrectLevel.M
                        });
                        teacherQrGenerated = true;
                    } catch (e) {
                        console.error('Error generating teacher QR with QRCode.js:', e);
                        renderQrFallback(qrEl, qrText);
                    }
                } else {
                    renderQrFallback(qrEl, qrText);
                }
            }
        }
    };

    function renderQrFallback(el, text) {
        if (!el) return;
        el.innerHTML = '';
        const fallback = document.createElement('div');
        fallback.className = 'flex h-[180px] w-[180px] items-center justify-center rounded-lg bg-slate-50 p-3 text-center font-mono text-[11px] break-all text-slate-600';
        fallback.textContent = text;
        el.appendChild(fallback);
        teacherQrGenerated = true;
    }

    window.closeTeacherQrModal = function() {
        const modal = document.getElementById('teacher-qr-modal');
        const card  = document.getElementById('teacher-qr-card');
        if (!modal) return;
        modal.style.opacity = '0';
        if (card) card.style.transform = 'translateY(24px)';
        setTimeout(() => { modal.style.display = 'none'; }, 300);
    };

    // ── Modal Unduh Rekap Bulanan (PDF) ─────────────────────────
    (function () {
        const URL_SISWA = {!! \Illuminate\Support\Js::from(url('guru/presensi-siswa/rekap/pdf')) !!};
        const URL_GURU  = {!! \Illuminate\Support\Js::from(url('presensi/rekap-guru/pdf')) !!};
        const URL_KELAS = {!! \Illuminate\Support\Js::from(url('guru/presensi-siswa/rekap/kelas')) !!};
        let kelasLoaded = false;

        function parseMonth() {
            const v = document.getElementById('rekapMonth')?.value || '';
            const m = v.match(/^(\d{4})-(\d{2})$/);
            return m ? { bulan: m[2], tahun: m[1] } : { bulan: '{{ date('m') }}', tahun: '{{ date('Y') }}' };
        }

        function refreshRekapLinks() {
            const { bulan, tahun } = parseMonth();
            const kelas = document.getElementById('rekapKelas')?.value || '';
            const q = `?bulan=${encodeURIComponent(bulan)}&tahun=${encodeURIComponent(tahun)}`;
            const siswa = document.getElementById('btnRekapSiswa');
            const guru  = document.getElementById('btnRekapGuru');
            if (siswa) siswa.href = URL_SISWA + q + (kelas ? '&id_kelas=' + encodeURIComponent(kelas) : '') + '&download=1';
            if (guru)  guru.href  = URL_GURU + q + '&download=1';
        }

        function loadKelas() {
            if (kelasLoaded) return;
            kelasLoaded = true;
            fetch(URL_KELAS, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then((r) => r.json())
                .then((d) => {
                    const sel = document.getElementById('rekapKelas');
                    if (!sel || !d || !d.status || !Array.isArray(d.kelas)) return;
                    d.kelas.forEach((k) => {
                        const opt = document.createElement('option');
                        opt.value = k.id;
                        opt.textContent = k.nama + (k.jumlah ? ' (' + k.jumlah + ' siswa)' : '');
                        sel.appendChild(opt);
                    });
                    if (d.kelas.length === 1) sel.value = String(d.kelas[0].id);
                    refreshRekapLinks();
                })
                .catch(() => { kelasLoaded = false; });
        }

        window.openRekapModal = function () {
            const modal = document.getElementById('rekap-modal');
            const card  = document.getElementById('rekap-modal-card');
            if (!modal) return;
            modal.style.display = 'flex';
            requestAnimationFrame(() => {
                modal.style.opacity = '1';
                if (card) card.style.transform = 'translateY(0)';
            });
            loadKelas();
            refreshRekapLinks();
        };

        window.closeRekapModal = function () {
            const modal = document.getElementById('rekap-modal');
            const card  = document.getElementById('rekap-modal-card');
            if (!modal) return;
            modal.style.opacity = '0';
            if (card) card.style.transform = 'translateY(24px)';
            setTimeout(() => { modal.style.display = 'none'; }, 300);
        };

        document.getElementById('rekapMonth')?.addEventListener('change', refreshRekapLinks);
        document.getElementById('rekapKelas')?.addEventListener('change', refreshRekapLinks);
    })();

    // ── Unduh kartu presensi sebagai gambar (PNG/JPG) ───────────
    // Kartu digambar ulang di <canvas> (bukan screenshot DOM) supaya hasil
    //Always tajam di layar retina dan tidak bergantung html2canvas/CDN.
    window.TEACHER_CARD = {!! \Illuminate\Support\Js::from([
        'nama'  => trim((string) ($fullName ?? ($user->nama_guru ?? 'Guru'))),
        'nip'   => (string) $qrTeacherVal,
        'jabatan' => (string) (!empty($user->tgs_tambahan) ? $user->tgs_tambahan : (!empty($user->jenis_ptk) ? $user->jenis_ptk : 'Guru / GTK')),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};

    function tcRoundRect(ctx, x, y, w, h, r) {
        if (typeof ctx.roundRect === 'function') { ctx.beginPath(); ctx.roundRect(x, y, w, h, r); return; }
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }

    // Pecah teks jadi baris-baris yang muat dalam maxWidth.
    function tcWrap(ctx, text, maxWidth) {
        const words = String(text).split(/\s+/);
        const lines = [];
        let line = '';
        words.forEach(function (w) {
            const test = line ? line + ' ' + w : w;
            if (ctx.measureText(test).width > maxWidth && line) { lines.push(line); line = w; }
            else { line = test; }
        });
        if (line) lines.push(line);
        return lines;
    }

    function tcFail(msg) {
        if (window.Swal) { Swal.fire({ icon: 'error', title: 'Gagal mengunduh', text: msg, confirmButtonColor: '#e11d48' }); }
        else { alert(msg); }
    }

    // Ambil QR yang sudah dirender menjadi data-URL (canvas / img / svg).
    function tcQrDataUrl() {
        const host = document.getElementById('modalTeacherQr');
        if (!host) return '';
        const cv = host.querySelector('canvas');
        if (cv) { try { return cv.toDataURL('image/png'); } catch (e) { /* tainted canvas */ } }
        const img = host.querySelector('img');
        if (img && img.src) return img.src;
        const svg = host.querySelector('svg');
        if (svg) {
            try {
                const xml = new XMLSerializer().serializeToString(svg);
                return 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(xml)));
            } catch (e) { /* abaikan */ }
        }
        return '';
    }

    window.downloadTeacherCard = function (format) {
        // Default JPG: format yang dipakai tombol "Download Kartu".
        const isJpg = (format === undefined || format === null || format === '' || format === 'jpg' || format === 'jpeg');
        const meta = window.TEACHER_CARD || {};
        const qrSrc = tcQrDataUrl();

        if (!qrSrc) {
            tcFail('QR Code belum siap. Tutup kartu ini, lalu buka kembali.');
            return;
        }

        const W = 400, H = 566, S = 2;              // S = skala untuk layar retina
        const canvas = document.createElement('canvas');
        canvas.width = W * S; canvas.height = H * S;
        const ctx = canvas.getContext('2d');
        ctx.scale(S, S);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';

        const qrImg = new Image();
        qrImg.onload = function () { tcPaint(qrImg, isJpg); };
        qrImg.onerror = function () { tcFail('Gagal memuat gambar QR Code.'); };
        qrImg.crossOrigin = 'anonymous';
        if (qrSrc.indexOf('data:') === 0) { qrImg.src = qrSrc; }
        else { tcFail('QR Code belum siap. Tutup kartu ini, lalu buka kembali.'); }

        function tcPaint(qrImg, isJpg) {
            // Latar kartu
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, W, H);
            ctx.strokeStyle = '#f1f5f9'; ctx.lineWidth = 1;
            tcRoundRect(ctx, 0.5, 0.5, W - 1, H - 1, 28); ctx.stroke();

            // Badge
            ctx.font = '700 11px system-ui, -apple-system, "Segoe UI", sans-serif';
            const badgeTxt = 'Kartu Presensi Digital GTK';
            const badgeW = ctx.measureText(badgeTxt).width + 26;
            ctx.fillStyle = '#f5f3ff';
            tcRoundRect(ctx, (W - badgeW) / 2, 26, badgeW, 24, 12); ctx.fill();
            ctx.fillStyle = '#6d28d9';
            ctx.fillText(badgeTxt, W / 2, 38.5);

            // Nama (boleh dua baris)
            ctx.fillStyle = '#0f172a';
            ctx.font = '800 17px system-ui, -apple-system, "Segoe UI", sans-serif';
            const nameLines = tcWrap(ctx, meta.nama || 'Guru', W - 48).slice(0, 2);
            nameLines.forEach(function (l, i) { ctx.fillText(l, W / 2, 82 + i * 22); });
            const afterName = 82 + nameLines.length * 22;

            // NIP
            ctx.fillStyle = '#64748b';
            ctx.font = '12px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
            ctx.fillText('NIP: ' + (meta.nip || '-'), W / 2, afterName + 6);

            // Chip jabatan
            const job = meta.jabatan || 'Guru / GTK';
            ctx.font = '700 10px system-ui, -apple-system, "Segoe UI", sans-serif';
            const jobW = ctx.measureText(job).width + 20;
            ctx.fillStyle = '#ede9fe';
            tcRoundRect(ctx, (W - jobW) / 2, afterName + 20, jobW, 20, 10); ctx.fill();
            ctx.fillStyle = '#5b21b6';
            ctx.fillText(job, W / 2, afterName + 30.5);

            // Panel QR
            const panelY = afterName + 52, panelH = H - panelY - 20;
            ctx.fillStyle = '#f8fafc'; ctx.strokeStyle = '#e2e8f0'; ctx.lineWidth = 1;
            tcRoundRect(ctx, 24, panelY, W - 48, panelH, 20); ctx.fill(); ctx.stroke();

            // Kotak putih QR
            const qrSize = 200, qrX = (W - qrSize) / 2, qrY = panelY + 14;
            ctx.fillStyle = '#ffffff'; ctx.strokeStyle = '#e2e8f0';
            tcRoundRect(ctx, qrX, qrY, qrSize, qrSize, 12); ctx.fill(); ctx.stroke();
            ctx.drawImage(qrImg, qrX + 10, qrY + 10, qrSize - 20, qrSize - 20);

            // Kode & petunjuk
            ctx.fillStyle = '#1e293b';
            ctx.font = '800 12px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
            ctx.fillText(meta.nip || '-', W / 2, qrY + qrSize + 20);

            ctx.fillStyle = '#7c3aed';
            ctx.font = '600 10px system-ui, -apple-system, "Segoe UI", sans-serif';
            const hint = 'Arahkan QR Code ini ke kamera Kiosk Scanner untuk absensi masuk & pulang';
            tcWrap(ctx, hint, W - 76).slice(0, 3).forEach(function (l, i) {
                ctx.fillText(l, W / 2, qrY + qrSize + 40 + i * 13);
            });

            // Unduh
            const slug = String(meta.nip || 'guru').replace(/[^0-9A-Za-z_-]/g, '');
            const filename = 'Kartu-Presensi-' + (slug || 'GTK') + (isJpg ? '.jpg' : '.png');
            const mime = isJpg ? 'image/jpeg' : 'image/png';

            canvas.toBlob(function (blob) {
                if (!blob) { tcFail('Browser tidak dapat membuat file gambar.'); return; }
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url; a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
            }, mime, isJpg ? 0.92 : undefined);
        }
    };

    document.addEventListener('click', function(e) {
        const trigger = e.target.closest('#btn-teacher-qr');
        if (trigger) {
            e.preventDefault();
            window.openTeacherQrModal();
        }
    });

    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('teacher-qr-modal');
        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target === modal) window.closeTeacherQrModal();
            });
        }
    });
</script>
<script>
    // Integration logic — modul absensi dimuat sebagai ES module (defer), jadi
    // init ditunda sampai event 'absensi:ready' bila modul belum jalan.
    (function () {
        const opsi = {
            baseUrl: '{{ url('/') . '/' }}',
            assetsUrl: '{{ url('assets') }}',
            csrfToken: '{{ csrf_token() }}',
            csrfName: '_token',
            // "Hari ini" versi aplikasi (appTimezone), dipakai penanda
            // "Hari Ini" pada daftar koreksi agar tidak bergantung jam perangkat.
            hariIni: '{{ date('Y-m-d') }}',
            endpoints: {
                myAttendance: '/presensi/my-attendance',
                koreksi: '/presensi/koreksi',
                myCorrections: '/presensi/my-corrections',
                history: '/presensi/history'
            }
        };
        const mulai = function () {
            if (!window.AbsensiApp) return;
            window.AbsensiApp.init(opsi);
        };
        if (window.AbsensiApp) {
            mulai();
        } else {
            document.addEventListener('absensi:ready', mulai, { once: true });
        }
    })();

    // Cek denda yang belum dibayar saat dashboard absen mobile dimuat
    (function () {
        const baseUrl = '{{ rtrim(url('/'), '/') }}';
        fetch(baseUrl + '/presensi/denda-ytd', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((res) => {
            if (res && res.status && res.data && res.data.sisa_denda > 0) {
                // Prevent alert fatigue if dismissed within the same browsing session
                if (sessionStorage.getItem('denda_alert_dismissed_' + res.data.sisa_denda)) {
                    return;
                }

                let sisaDenda = parseInt(res.data.sisa_denda).toLocaleString('id-ID');
                let totalDenda = parseInt(res.data.total_denda || res.data.sisa_denda).toLocaleString('id-ID');
                let terbayar = parseInt(res.data.terbayar || 0).toLocaleString('id-ID');

                Swal.fire({
                    html: `
                        <div class="px-1 py-2 text-center">
                            <!-- Glowing Icon Header -->
                            <div class="mb-3 inline-flex items-center justify-center" 
                                 style="width: 64px; height: 64px; background: #fee2e2; color: #dc2626; border-radius: 22px; box-shadow: 0 8px 24px rgba(220, 38, 38, 0.15);">
                                <i class="bi bi-receipt-cutoff" style="font-size: 30px;"></i>
                            </div>

                            <h5 class="font-bold text-slate-800 mb-1" style="font-size: 18px; letter-spacing: -0.3px;">Pemberitahuan Denda</h5>
                            <p class="text-slate-400 text-sm mb-3">Terdapat akumulasi denda absensi yang perlu diselesaikan.</p>

                            <!-- Fine Card Box -->
                            <div class="p-3 mb-3 text-left"
                                 style="background: #fff5f5; border: 1.5px dashed #fca5a5; border-radius: 18px;">
                                <div class="flex justify-between items-center mb-1">
                                    <span class="text-slate-400" style="font-size: 10.5px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px;">Sisa Denda Belum Lunas</span>
                                    <span class="{{ $badgeDasar }} bg-red-100 text-red-700" style="font-size: 9.5px;">Belum Lunas</span>
                                </div>
                                <div class="font-bold text-red-600 my-1" style="font-size: 24px; letter-spacing: -0.5px;">Rp ${sisaDenda}</div>
                                <div class="flex justify-between text-slate-400 pt-2 border-t" style="border-color: #fee2e2 !important; font-size: 11px;">
                                    <span>Total: <strong>Rp ${totalDenda}</strong></span>
                                    <span>Terbayar/Voucher: <strong class="text-emerald-600">Rp ${terbayar}</strong></span>
                                </div>
                            </div>

                            <div class="border-0 py-2 px-3 mb-1 text-left flex items-center gap-2 rounded-xl bg-slate-50" style="background: #f8fafc;">
                                <i class="bi bi-info-circle-fill text-brand-600 flex-shrink-0" style="font-size: 14px;"></i>
                                <span class="text-slate-400" style="font-size: 11px; line-height: 1.35;">
                                    Gunakan poin reward untuk memotong denda atau selesaikan via administrasi sekolah.
                                </span>
                            </div>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: '<i class="bi bi-wallet2 mr-1.5"></i> Lihat Rincian & Bayar',
                    cancelButtonText: 'Nanti Saja',
                    buttonsStyling: false,
                    customClass: {
                        popup: 'rounded-3xl border-0 shadow-lg px-2 py-3',
                        confirmButton: '{{ $btnDasar }} bg-red-600 text-white border-red-600 w-full shadow-[0_4px_6px_-1px_rgba(220,38,38,0.3)] mb-2 order-1',
                        cancelButton: '{{ $btnDasar }} bg-slate-50 text-slate-700 border-slate-200 w-full order-2',
                        actions: 'flex flex-col w-full px-3 mt-1 gap-1'
                    },
                    focusConfirm: false,
                    backdrop: 'rgba(15, 23, 42, 0.65)'
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.location.href = baseUrl + '/presensi/rekap-denda';
                    } else {
                        sessionStorage.setItem('denda_alert_dismissed_' + res.data.sisa_denda, '1');
                    }
                });
            }
            })
            .catch(function() {
                console.error('Gagal memuat status denda YTD untuk notifikasi');
            });
    })();

    // ── Jembatan ke komponen Alpine halaman ini (presensiPage) ──
    // Inline onclick lama (showTab/showRankingDetail) dan AbsensiApp tetap
    // memanggil nama global ini; semuanya diteruskan ke state Alpine.
    function presensiPageComponent() {
        const root = document.querySelector('[x-data^="presensiPage"]');
        return root && window.Alpine ? window.Alpine.$data(root) : null;
    }

    window.showTab = function (tab) {
        const page = presensiPageComponent();
        if (page) page.openTab(tab);
    };

    window.showRankingDetail = function (idx) {
        const page = presensiPageComponent();
        if (page) page.showRankingDetail(idx);
    };

    // Tombol grid ber-data-tab (Izin/Sakit, Koreksi, Statistik) membuka tab terkait.
    document.addEventListener('click', function (e) {
        const item = e.target.closest('.action-item[data-tab]');
        if (!item) return;
        e.preventDefault();
        window.showTab(item.getAttribute('data-tab'));
    });

    // Detail Denda Modal via SweetAlert2
    window.showDendaDetail = function(userId, month) {
        month = month || '{{ date('Y-m') }}';
        if (!userId) {
            Swal.fire({
                icon: 'warning',
                title: 'Perhatian',
                text: 'ID pengguna tidak valid.',
                confirmButtonColor: '#e11d48'
            });
            return;
        }

        Swal.fire({
            title: 'Memuat data...',
            allowOutsideClick: false,
            didOpen: () => { Swal.showLoading(); }
        });

        const detailParams = new URLSearchParams({ user_id: userId, month: month });
        fetch('{{ url('presensi/denda-detail') }}?' + detailParams.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(r)))
            .then((res) => {
                if (!res || !res.status || !res.data) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Detail Denda',
                        text: (res && res.message) ? res.message : 'Tidak ada data denda ditemukan.',
                        confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}'
                    });
                    return;
                }

                const data = res.data;
                const items = data.items || [];
                let itemsHtml = '';

                if (items.length === 0) {
                    itemsHtml = '<div class="text-center py-4 text-slate-400 text-sm">Tidak ada rincian denda pada bulan ini.</div>';
                } else {
                    itemsHtml = '<div class="space-y-2 text-left" style="max-height: 240px; overflow-y: auto;">';
                    items.forEach(function(item) {
                        const tglFmt = item.tgl ? new Date(item.tgl).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' }) : '-';
                        const dendaFmt = 'Rp' + parseInt(item.denda || 0).toLocaleString('id-ID');
                        let desc = item.keterangan_denda || '';
                        if (!desc && item.telat_menit > 0) desc = 'Terlambat ' + item.telat_menit + ' menit';
                        if (!desc && item.pulang_cepat_menit > 0) desc = 'Pulang cepat ' + item.pulang_cepat_menit + ' menit';
                        if (!desc) desc = 'Denda kehadiran';

                        itemsHtml += `
                            <div class="flex items-center justify-between p-2.5 rounded-xl bg-slate-50 border border-slate-100 text-xs">
                                <div>
                                    <div class="font-bold text-slate-700">${tglFmt}</div>
                                    <div class="text-[11px] text-slate-500">${desc}</div>
                                </div>
                                <div class="font-bold text-rose-600">${dendaFmt}</div>
                            </div>`;
                    });
                    itemsHtml += '</div>';
                }

                const totalFmt = 'Rp' + parseInt(data.total_denda || 0).toLocaleString('id-ID');
                const contentHtml = `
                    <div class="text-left mb-3">
                        <div class="text-xs text-slate-500">Guru: <span class="font-semibold text-slate-700">${data.display_name || 'Guru'}</span></div>
                        <div class="text-xs text-slate-500">Periode: <span class="font-semibold text-slate-700">${data.month}</span></div>
                        <div class="mt-2 p-2.5 rounded-xl bg-rose-50 border border-rose-100 flex justify-between items-center">
                            <span class="text-xs font-semibold text-rose-800">Total Denda:</span>
                            <span class="text-sm font-bold text-rose-600">${totalFmt}</span>
                        </div>
                    </div>
                    ${itemsHtml}
                `;

                Swal.fire({
                    title: 'Rincian Denda',
                    html: contentHtml,
                    confirmButtonText: 'Tutup',
                    confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-5 py-2 font-medium text-sm'
                    }
                });
            })
            .catch(function() {
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal',
                    text: 'Gagal memuat detail denda.',
                    confirmButtonColor: '#e11d48'
                });
            });
    };

    /* ═══════════════════════════════════════════════════════════
       FaceScan — modal biometrik,
       disambungkan ke endpoint asli /presensi/check-in & /check-out.
       Alur: GPS+geofence → liveness/face → submit + face_descriptor.
       ═══════════════════════════════════════════════════════════ */
    window.FaceScan = (function () {
        const BASE = '{{ rtrim(url('/') . '/', '/') }}';
        const CSRF_NAME = '_token';
        let CSRF_HASH = '{{ csrf_token() }}';

        // Token CSRF menempel di HTML; halaman PWA yang lama terbuka atau
        // disajikan service worker bisa membawa token kedaluwarsa. Segarkan
        // saat aplikasi kembali aktif dan sebelum submit (maks. tiap 15 menit)
        // agar sesi ikut diperpanjang dan submit tidak berakhir 403.
        let LAST_CSRF_REFRESH = 0;
        let CSRF_REFRESHING = null;
        async function refreshCsrf(force) {
            // Offline: jangan tunda submit, antrean offline yang menangani.
            if (typeof navigator !== 'undefined' && navigator.onLine === false) return false;
            if (!force && Date.now() - LAST_CSRF_REFRESH < 15 * 60 * 1000) return true;
            // Satu permintaan saja: dua refresh paralel bisa menghasilkan
            // hash berbeda (cookie baru) dan membuat submit berikutnya 403.
            if (CSRF_REFRESHING) return CSRF_REFRESHING;
            const task = (async () => {
                try {
                    const ctrl = new AbortController();
                    const timer = setTimeout(() => ctrl.abort(), 6000);
                    const res = await fetch(BASE + '/presensi/csrf-refresh?_=' + Date.now(), {
                        credentials: 'same-origin', cache: 'no-store', signal: ctrl.signal
                    });
                    clearTimeout(timer);
                    // Redirect = sesi habis dan diarahkan ke login; jangan
                    // anggap token baru valid.
                    if (!res.ok || res.redirected) return false;
                    const segar = await res.json();
                    if (!segar || !segar.status || !segar.csrfHash) return false;
                    CSRF_HASH = segar.csrfHash;
                    LAST_CSRF_REFRESH = Date.now();
                    if (window.AbsensiApp && AbsensiApp.config) {
                        AbsensiApp.config.csrfToken = segar.csrfHash;
                        if (segar.csrfName) AbsensiApp.config.csrfName = segar.csrfName;
                    }
                    return true;
                } catch (e) {
                    return false;
                }
            })();
            CSRF_REFRESHING = task;
            try {
                return await task;
            } finally {
                if (CSRF_REFRESHING === task) CSRF_REFRESHING = null;
            }
        }
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshCsrf(false);
        });
        window.addEventListener('pageshow', function (e) { if (e.persisted) refreshCsrf(false); });
        window.addEventListener('online', function () { refreshCsrf(true); });

        const TARGET0 = '{{ (!$attendance ? 'MASUK' : ((!empty($attendance->jam_pulang) && $attendance->jam_pulang !== '0000-00-00 00:00:00') ? 'DONE' : 'PULANG')) }}';
        const FOTO_WAJIB = {{ isset($setting->foto_wajib) ? (int) $setting->foto_wajib : 0 }};
        const IS_HOLIDAY = {{ ($is_holiday) ? 'true' : 'false' }};
        const HOLIDAY_REASON = @js((string) ($holiday_reason ?? ''));
        const LOCATIONS = {!! \Illuminate\Support\Js::from($locations ?? []) !!};
        const MODEL_LOCAL = '{{ asset('assets/models') }}';
        const TEGURAN_FRASA = 'ya, saya akan meningkatkan disiplin';

        const S = {
            stream: null, detectTimer: null, target: 'MASUK',
            lat: null, lng: null, acc: 0, inRange: false,
            locName: '', locDist: 0, foto: null, descriptor: null,
            busy: false, modelsLoaded: false, stable: 0,
            dwellTimer: null, sudahMuatUlang: false
        };

        const $ = (id) => document.getElementById(id);

        // ── HTTP helpers (fetch, menggantikan jQuery.get/post) ──
        // getJson: resolve JSON pada 2xx, reject {status,responseJSON} selainnya.
        function getJson(url) {
            return fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then((response) => response.text().then((text) => {
                    let json = null;
                    try { json = JSON.parse(text); } catch (e) {}
                    if (response.ok && json !== null) return json;
                    const err = new Error('HTTP ' + response.status);
                    err.status = response.status;
                    err.responseJSON = json;
                    err.responseText = text;
                    throw err;
                }));
        }
        // postForm: POST urlencoded → JSON. Promise punya .done/.fail/.always
        // (gaya jQuery) dan juga bisa di-await; error membawa status/responseJSON.
        function postForm(url, data) {
            const body = new URLSearchParams();
            Object.entries(data || {}).forEach(([k, v]) => { if (v !== undefined && v !== null) body.append(k, v); });
            const real = fetch(url, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: body,
            }).then((response) => response.text().then((text) => {
                let json = null;
                try { json = JSON.parse(text); } catch (e) {}
                if (response.ok && json !== null) return json;
                const err = new Error('HTTP ' + response.status);
                err.status = response.status;
                err.responseJSON = json;
                err.responseText = text;
                throw err;
            })).catch((err) => {
                if (err && err.status !== undefined) throw err;
                const net = new Error('Network Error');
                net.status = 0;
                throw net;
            });
            real.done = (fn) => { real.then((v) => fn(v), () => {}); return real; };
            real.fail = (fn) => { real.then(() => {}, (e) => fn(e)); return real; };
            real.always = (fn) => { real.then(() => fn(), () => fn()); return real; };
            return real;
        }

        // ── Suara notifikasi ─────────────────────────────────────────────
        // beep() lama membuat AudioContext BARU tiap panggilan dan memainkan
        // satu nada 880 Hz — sama untuk "tahap dimulai" dan untuk "berhasil",
        // jadi absen masuk, absen pulang, dan keberhasilan terdengar identik,
        // dan browser (Safari/iOS) sering memblokir context yang dibuat di
        // luar gesture pengguna. Sekarang: satu context dipakai bersama, dibuka
        // pada sentuhan pertama, dan tiap hasil punya nadanya sendiri.
        const SND_KEY = 'presensi_guru_sound';
        let sndOn = true;
        try { sndOn = localStorage.getItem(SND_KEY) !== '0'; } catch (e) { sndOn = true; }
        let actx = null;

        function getActx() {
            try {
                const C = window.AudioContext || window.webkitAudioContext;
                if (!C) return null;
                if (!actx) actx = new C();
                if (actx.state === 'suspended') actx.resume().catch(() => {});
                return actx;
            } catch (e) { return null; }
        }
        // Safari tidak mengizinkan audio mulai tanpa gesture; buka di tap pertama.
        // Mesin TTS punya aturan sendiri: di iOS Safari, speak() yang dipanggil
        // dari setTimeout (hasil presensi datang dari POST async, bukan dari
        // sentuhan) dibisukan SELAMANYA kecuali engine pernah dipakai di dalam
        // gesture. Maka satu sentuhan pertama dipakai untuk membuka keduanya.
        let ttsTerbuka = false;
        function siapTts() {
            if (ttsTerbuka || !('speechSynthesis' in window)
                || typeof window.SpeechSynthesisUtterance !== 'function') return;
            try {
                window.speechSynthesis.getVoices();
                const u = new SpeechSynthesisUtterance(' ');
                u.volume = 0;
                window.speechSynthesis.speak(u);
                ttsTerbuka = true;
            } catch (e) {}
        }
        function bukaAudio() {
            getActx();
            siapTts();
        }
        document.addEventListener('touchstart', bukaAudio, { once: true, passive: true });
        document.addEventListener('click', bukaAudio, { once: true, passive: true });

        function nada(ctx, freq, mulai, durus, tipe, volume, frekuensiAkhir) {
            const o = ctx.createOscillator(), g = ctx.createGain();
            o.type = tipe || 'sine';
            o.frequency.setValueAtTime(freq, mulai);
            if (frekuensiAkhir) o.frequency.exponentialRampToValueAtTime(frekuensiAkhir, mulai + durus);
            g.gain.setValueAtTime(volume, mulai);
            g.gain.exponentialRampToValueAtTime(0.001, mulai + durus);
            o.connect(g); g.connect(ctx.destination);
            o.start(mulai); o.stop(mulai + durus);
            return o;
        }

        // tipe: 'masuk' | 'pulang' | 'catatan' | 'gagal' | 'peringatan' | 'tik'
        function bunyi(tipe) {
            if (!sndOn) return;
            const ctx = getActx();
            if (!ctx) return;
            try {
                const t = ctx.currentTime;
                if (tipe === 'masuk') {
                    // Menaik: presensi masuk tercatat
                    [659.25, 830.61, 987.77].forEach((f, i) => {
                        const m = t + i * 0.08;
                        nada(ctx, f, m, i === 2 ? 0.55 : 0.22, 'sine', 0.2);
                        nada(ctx, f * 2, m, 0.3, 'triangle', 0.06);
                    });
                } else if (tipe === 'pulang') {
                    // Menurun: hari selesai
                    [987.77, 830.61, 659.25].forEach((f, i) => {
                        nada(ctx, f, t + i * 0.09, i === 2 ? 0.5 : 0.2, 'sine', 0.18);
                    });
                } else if (tipe === 'catatan') {
                    // Nada pelan sesudah 'masuk' bila terlambat/pulang cepat.
                    nada(ctx, 523.25, t, 0.16, 'triangle', 0.12);
                    nada(ctx, 440, t + 0.18, 0.22, 'triangle', 0.12);
                } else if (tipe === 'gagal') {
                    nada(ctx, 220, t, 0.28, 'sawtooth', 0.2, 130);
                } else if (tipe === 'peringatan') {
                    nada(ctx, 440, t, 0.16, 'triangle', 0.16);
                    nada(ctx, 349.23, t + 0.14, 0.2, 'triangle', 0.16);
                } else {
                    // 'tik' — penanda pergantian tahap, sengaja sangat pelan agar
                    // tidak lagi menyaingi nada keberhasilan.
                    nada(ctx, 660, t, 0.05, 'sine', 0.045);
                }
            } catch (e) {}
        }

        // ── Ucapan hasil presensi ────────────────────────────────────────
        // Nada bel saja masih ambigu (masuk dan pulang hanya beda arah nada),
        // jadi hasilnya dibacakan: "Absen Masuk Berhasil" / "Absen Pulang
        // Berhasil". Pembacaan mengikuti tombol suara — bila dibisukan, tidak
        // ada ucapan sama sekali.
        let suaraId = null;
        function pilihSuaraId() {
            try {
                const daftar = window.speechSynthesis.getVoices() || [];
                if (!daftar.length) return null;
                return daftar.find(v => /^id([-_]|$)/i.test(v.lang || ''))
                    || daftar.find(v => /indonesia|bahasa/i.test(v.name || ''))
                    || null;
            } catch (e) { return null; }
        }
        if ('speechSynthesis' in window) {
            try {
                window.speechSynthesis.onvoiceschanged = function () { suaraId = pilihSuaraId(); };
                suaraId = pilihSuaraId();
            } catch (e) {}
        }
        function ucapHasil(teks, tunda) {
            if (!sndOn || !('speechSynthesis' in window) || typeof window.SpeechSynthesisUtterance !== 'function') return;
            teks = String(teks || '').trim();
            if (!teks) return;
            const mainkan = function () {
                if (!sndOn) return;
                try {
                    siapTts();
                    window.speechSynthesis.cancel();
                    const u = new SpeechSynthesisUtterance(teks);
                    u.lang = 'id-ID';
                    u.rate = 0.95;
                    u.pitch = 1;
                    u.volume = 1;
                    if (!suaraId) suaraId = pilihSuaraId();
                    if (suaraId) u.voice = suaraId;
                    let sudahMulai = false;
                    try { u.onstart = function () { sudahMulai = true; }; } catch (e) {}
                    // Simpan referensi: Chrome Android kadang menghentikan
                    // utterance yang tidak lagi dipegang variabel mana pun.
                    window._facescanUtterance = u;
                    window.speechSynthesis.speak(u);
                    // Di beberapa Chrome Android, speak() yang mengikuti
                    // cancel() hilang tanpa error. Bila 400 ms kemudian
                    // ucapan belum pernah mulai, ucapkan sekali lagi.
                    // Penanda di event onstart (bukan flag speaking) dipilih
                    // karena flag itu bisa tetap false walau ucapan berjalan,
                    // dan bisa pula sudah false lagi walau ucapannya normal.
                    let sudahUlang = false;
                    setTimeout(function () {
                        try {
                            if (sudahUlang || sudahMulai || !sndOn) return;
                            sudahUlang = true;
                            window.speechSynthesis.speak(u);
                        } catch (e) {}
                    }, 400);
                } catch (e) {}
            };
            if (tunda) setTimeout(mainkan, tunda); else mainkan();
        }

        function sinkronTombolSuara() {
            const b = $('facescan-sound');
            if (!b) return;
            b.setAttribute('aria-pressed', sndOn ? 'true' : 'false');
            b.setAttribute('aria-label', sndOn ? 'Suara notifikasi aktif' : 'Suara notifikasi dimatikan');
            b.title = sndOn ? 'Suara notifikasi aktif — ketuk untuk membisukan' : 'Suara dibisukan — ketuk untuk mengaktifkan';
            const i = b.querySelector('i');
            if (i) i.className = 'bi ' + (sndOn ? 'bi-volume-up-fill' : 'bi-volume-mute-fill');
        }
        function toggleSuara() {
            sndOn = !sndOn;
            try { localStorage.setItem(SND_KEY, sndOn ? '1' : '0'); } catch (e) {}
            sinkronTombolSuara();
            if (sndOn) bunyi('tik');
            else { try { window.speechSynthesis.cancel(); } catch (e) {} }
        }
        function setProgress(p) {
            p = Math.max(0, Math.min(100, Math.round(p)));
            $('facescan-progress-bar').style.width = p + '%';
            $('facescan-progress-pct').textContent = p + '%';
            const bar = $('facescan-progress');
            if (bar) bar.setAttribute('aria-valuenow', String(p));
        }
        function setStep(t) { $('facescan-step-text').textContent = t; }
        function setHint(t) { $('facescan-explainer').textContent = t; }
        function setStatus(t, ok) {
            $('facescan-status-label').textContent = t;
            $('facescan-status-icon').className = ok === true
                ? 'bi bi-check-circle-fill text-emerald-500'
                : (ok === false
                    ? 'bi bi-exclamation-circle-fill text-rose-500'
                    : 'bi bi-arrow-repeat animate-spin text-slate-400');
        }
        // Kelas tombol "Pindai Ulang" dipakai ulang saat status berubah.
        const RETRY_DASAR = 'flex-1 h-[46px] items-center justify-center gap-1.5 rounded-[15px] border-0 text-white text-[12.5px] font-extrabold tracking-[.1px] cursor-pointer transition-[transform,filter] duration-150 active:scale-[.97] active:brightness-[.94]';
        const RETRY_PRIMARY = RETRY_DASAR + ' inline-flex bg-[linear-gradient(135deg,#1e293b_0%,#0f172a_100%)] shadow-[0_10px_22px_-14px_rgba(15,23,42,.9)]';
        const RETRY_BRAND = RETRY_DASAR + ' inline-flex bg-[linear-gradient(135deg,var(--brand-500)_0%,var(--brand-600)_100%)] shadow-[0_10px_22px_-14px_rgb(var(--brand-600-rgb)/.9)]';

        // Tampil/sembunyi tiap bagian mengikuti keadaan modal. Satu tempat saja
        // supaya setViewportState() dan tampilSukses() tidak saling bertentangan.
        function aturVisibilitas(state) {
            const rapat = state === 'error' || state === 'warn' || state === 'info';
            const sukses = state === 'success';
            const vp = $('facescan-viewport');
            if (vp) {
                vp.classList.toggle('h-[clamp(196px,28vh,238px)]', rapat);
                vp.classList.toggle('h-[clamp(236px,38vh,300px)]', !rapat);
                vp.classList.toggle('border-transparent', sukses);
            }
            [[$('facescan-panel'), rapat || sukses],
             [$('facescan-steppill'), rapat || sukses],
             [$('facescan-vactions'), sukses],
             [$('facescan-gpsbar'), sukses],
             [$('facescan-actions'), sukses],
             [$('facescan-privacy'), sukses],
             [$('fsModePanel'), sukses]].forEach(function (pasangan) {
                if (pasangan[0]) pasangan[0].classList.toggle('hidden', pasangan[1]);
            });
            const retry = $('facescan-retry');
            if (retry) {
                const tampil = state === 'error' || state === 'warn';
                retry.classList.toggle('hidden', !tampil);
                retry.classList.toggle('inline-flex', tampil);
            }
        }
        function setViewportState(state, title, sub) {
            const m = $('facescan-modal');
            if (!m) return;
            m.dataset.state = state;
            aturVisibilitas(state);
            if (title !== undefined) $('facescan-fallback-title').textContent = title;
            if (sub !== undefined) $('facescan-fallback-sub').textContent = sub;
        }
        const ERROR_TITLES = {
            CAMERA_DENIED: 'Kamera tidak bisa diakses',
            NO_FACE: 'Wajah belum terdeteksi',
            NO_GPS: 'GPS belum aktif',
            NO_LOC: 'Lokasi belum diatur',
            OUT_OF_RANGE: 'Di luar area sekolah',
            NO_MODEL: 'AI wajah gagal dimuat',
            SESI: 'Sesi berakhir',
            SERVER: 'Presensi belum tersimpan',
            INPUT: 'Data absen belum lengkap',
            FACE_MISMATCH: 'Wajah tidak cocok',
            FACE_PROFILE: 'Data wajah belum ada',
            GPS_MOCK: 'Lokasi dicurigai palsu',
            SUDAH_MASUK: 'Sudah absen masuk',
            SUDAH_PULANG: 'Sudah absen pulang',
            BELUM_MASUK: 'Belum absen masuk',
            BELUM_WAKTU: 'Belum waktunya absen',
            LEWAT_WAKTU: 'Batas waktu absen lewat',
            LIBUR: 'Hari libur',
            THROTTLE: 'Terlalu sering mencoba',
            MODE_DITOLAK: 'Mode Dinas/WFH ditolak',
            JURNAL: 'Jurnal belum lengkap',
            QUEUED: 'Tersimpan di perangkat',
            BATAL: 'Absen dibatalkan',
            TEGURAN: 'Belum dikonfirmasi',
            ABORTED: 'Pemindaian dihentikan'
        };
        const ERROR_HINTS = {
            CAMERA_DENIED: 'Izinkan kamera lewat ikon gembok di address bar, lalu tekan Pindai Ulang.',
            NO_FACE: 'Cari tempat lebih terang dan hadapkan wajah ke kamera.',
            NO_GPS: 'Aktifkan GPS dan izin lokasi, lalu coba lagi.',
            NO_LOC: 'Minta admin mengatur titik lokasi sekolah.',
            OUT_OF_RANGE: 'Bila bertugas di luar, buka "Opsi dinas / WFH" di bawah, pilih Mode Dinas, isi alasannya, lalu Pindai Ulang.',
            NO_MODEL: 'Periksa koneksi internet lalu tekan Pindai Ulang.',
            SESI: 'Muat ulang halaman lalu login kembali.',
            SERVER: 'Pemindaian wajah Anda berhasil — server yang menolak. Baca alasannya di atas.',
            INPUT: 'Buka "Opsi dinas / WFH" di modal ini, lengkapi isian, lalu ulangi.',
            FACE_MISMATCH: 'Coba lagi di tempat terang, menghadap kamera, tanpa masker/kacamata hitam.',
            FACE_PROFILE: 'Buka menu Profil, daftarkan foto wajah Anda, lalu absen lagi.',
            GPS_MOCK: 'Matikan aplikasi lokasi palsu, gunakan GPS asli, lalu ulangi.',
            SUDAH_MASUK: 'Tidak perlu absen dua kali. Tekan Selesai untuk melihat status hari ini.',
            SUDAH_PULANG: 'Absen pulang hari ini sudah tercatat. Tidak perlu diulang.',
            BELUM_MASUK: 'Lakukan absen masuk terlebih dahulu, baru absen pulang.',
            BELUM_WAKTU: 'Tunggu sampai jendela absen dibuka, lalu pindai lagi.',
            LEWAT_WAKTU: 'Lewat batas waktu — absen perlu dibantu admin. Hubungi operator.',
            LIBUR: 'Hari ini libur. Absen hanya bila Anda memang bertugas.',
            THROTTLE: 'Tunggu sekitar satu menit, lalu tekan Pindai Ulang.',
            MODE_DITOLAK: 'Ubah pilihan Mode Dinas / WFH, atau hubungi admin.',
            JURNAL: 'Isi jurnal sesi yang sudah dimulai, lalu ulangi absen pulang.',
            QUEUED: 'Presensi akan terkirim otomatis saat online.',
            BATAL: 'Tekan tombol Absen lagi bila ingin melanjutkan.',
            TEGURAN: 'Konfirmasi surat teguran untuk melanjutkan absen.',
            ABORTED: 'Tekan Pindai Ulang untuk memulai lagi.'
        };
        // Sub-teks viewport per kode. Default "Silakan coba lagi." menyesatkan
        // untuk penolakan server (jam absen belum masuk, dsb.) — mencoba ulang
        // tidak menyelesaikannya, dan pemindaian wajahnya justru sukses.
        const ERROR_SUBS = {
            CAMERA_DENIED: 'Izinkan kamera lewat pengaturan browser, lalu coba lagi.',
            NO_FACE: 'Cari tempat lebih terang, lalu pindai ulang.',
            NO_GPS: 'Aktifkan GPS dan izin lokasi, lalu coba lagi.',
            NO_LOC: 'Minta admin mengatur titik lokasi sekolah.',
            OUT_OF_RANGE: 'Gunakan Mode Dinas / WFH bila bertugas di luar.',
            NO_MODEL: 'Periksa koneksi, lalu pindai ulang.',
            SERVER: 'Pemindaian berhasil — lihat alasannya di bawah.',
            SESI: 'Anda perlu login ulang untuk melanjutkan.',
            INPUT: 'Lengkapi data yang diminta, lalu ulangi absen.',
            FACE_MISMATCH: 'Pemindaian selesai, tapi hasilnya tidak cocok.',
            FACE_PROFILE: 'Belum ada wajah yang bisa dibandingkan.',
            GPS_MOCK: 'Sistem menolak koordinat dari lokasi palsu.',
            SUDAH_MASUK: 'Catatan Anda sudah ada, jadi tidak ditimpa.',
            SUDAH_PULANG: 'Catatan Anda sudah lengkap hari ini.',
            BELUM_MASUK: 'Urutannya belum pas, bukan wajahnya yang gagal.',
            BELUM_WAKTU: 'Wajahnya berhasil — waktunya yang belum pas.',
            LEWAT_WAKTU: 'Wajahnya berhasil — waktunya sudah lewat.',
            LIBUR: 'Silakan lanjut bila Anda memang bertugas.',
            THROTTLE: 'Tunggu sebentar, lalu coba lagi.',
            MODE_DITOLAK: 'Pilih mode yang diizinkan sekolah.',
            JURNAL: 'Daftar sesi ada di dialog berikutnya.',
            QUEUED: 'Jangan tutup aplikasi sebelum terkirim.',
            BATAL: 'Tidak ada yang tersimpan.',
            TEGURAN: 'Tidak ada yang tersimpan.',
            ABORTED: 'Tidak ada yang tersimpan.'
        };
        // Label status bar per kode. Default "Gagal memindai" salah untuk kasus
        // non-pemindaian (server menolak / sesi habis / data kurang).
        const ERROR_STATUS = {
            CAMERA_DENIED: 'Kamera tidak aktif',
            NO_FACE: 'Wajah tidak terdeteksi',
            NO_GPS: 'GPS belum terbaca',
            NO_LOC: 'Lokasi sekolah belum ada',
            NO_MODEL: 'Model AI belum termuat',
            SERVER: 'Presensi ditolak server',
            SESI: 'Sesi berakhir',
            INPUT: 'Data belum lengkap',
            OUT_OF_RANGE: 'Tidak dalam radius sekolah',
            FACE_MISMATCH: 'Wajah tidak dikenali',
            FACE_PROFILE: 'Data wajah belum terdaftar',
            GPS_MOCK: 'Lokasi ditolak sistem',
            SUDAH_MASUK: 'Sudah tercatat hari ini',
            SUDAH_PULANG: 'Sudah tercatat hari ini',
            BELUM_MASUK: 'Belum ada absen masuk',
            BELUM_WAKTU: 'Belum masuk jadwal',
            LEWAT_WAKTU: 'Melewati jadwal',
            LIBUR: 'Hari libur',
            THROTTLE: 'Tunggu sebentar',
            MODE_DITOLAK: 'Mode ditolak',
            JURNAL: 'Jurnal mengajar belum lengkap',
            QUEUED: 'Menunggu koneksi',
            BATAL: 'Absen dibatalkan',
            TEGURAN: 'Menunggu konfirmasi surat',
            ABORTED: 'Pemindaian dihentikan'
        };
        // Nada presentasi per kode. Penolakan kebijakan (sudah absen, belum
        // waktunya, hari libur) TIDAK sama dengan kegagalan perangkat: membingungkan
        // guru bila keduanya merah dan berbunyi "gagal".
        const ERROR_TONES = {
            SUDAH_MASUK: 'info', SUDAH_PULANG: 'info', LIBUR: 'info', QUEUED: 'info',
            BATAL: 'info', ABORTED: 'info', BELUM_MASUK: 'info',
            BELUM_WAKTU: 'warn', LEWAT_WAKTU: 'warn', OUT_OF_RANGE: 'warn',
            FACE_MISMATCH: 'warn', THROTTLE: 'warn', MODE_DITOLAK: 'warn',
            JURNAL: 'warn', TEGURAN: 'warn', INPUT: 'warn',
            CAMERA_DENIED: 'error', NO_FACE: 'error', NO_GPS: 'error', NO_LOC: 'error',
            NO_MODEL: 'error', SESI: 'error', SERVER: 'error',
            FACE_PROFILE: 'error', GPS_MOCK: 'error'
        };
        // Ikon viewport per kode agar kategori masalah langsung terbaca
        // sebelum guru membaca teks (kamera, GPS, jaringan, sesi).
        const ERROR_ICONS = {
            CAMERA_DENIED: 'bi-camera-video-off',
            NO_FACE: 'bi-person-bounding-box',
            NO_GPS: 'bi-geo-alt',
            NO_LOC: 'bi-geo-alt',
            OUT_OF_RANGE: 'bi-geo-alt',
            GPS_MOCK: 'bi-geo-alt',
            NO_MODEL: 'bi-cpu',
            SESI: 'bi-person-x',
            SERVER: 'bi-wifi',
            INPUT: 'bi-clipboard-x',
            FACE_MISMATCH: 'bi-person-dash',
            FACE_PROFILE: 'bi-person-video3',
            SUDAH_MASUK: 'bi-check2-circle',
            SUDAH_PULANG: 'bi-check2-circle',
            BELUM_MASUK: 'bi-box-arrow-in-right',
            BELUM_WAKTU: 'bi-clock-history',
            LEWAT_WAKTU: 'bi-alarm',
            LIBUR: 'bi-calendar-x',
            THROTTLE: 'bi-hourglass-split',
            MODE_DITOLAK: 'bi-slash-circle',
            JURNAL: 'bi-journal-text',
            QUEUED: 'bi-cloud-arrow-up',
            BATAL: 'bi-x-circle',
            TEGURAN: 'bi-envelope-exclamation',
            ABORTED: 'bi-stop-circle'
        };
        // Peta kosakata penolakan server (Attendance::checkIn/checkOut) ke kode +
        // kalimat yang bisa dipahami guru. Tanpa ini, teks teknis seperti
        // "Anda sudah absen masuk hari ini (Tgl: 2026-11-02)" atau
        // "Terjadi kesalahan sistem: Deadlock found..." masuk apa adanya ke
        // bingkai merah "Gagal memindai", dan guru memindai ulang berulang kali
        // padahal wajahnya sudah lolos.
        function tebakPesanServer(m) {
            const s = String(m || '');
            const l = s.toLowerCase();
            if (/terlalu banyak permintaan/.test(l)) return { code: 'THROTTLE', msg: 'Terlalu sering mencoba. Tunggu sekitar satu menit, lalu pindai lagi.' };
            if (/sudah absen pulang/.test(l)) return { code: 'SUDAH_PULANG', msg: 'Absen pulang hari ini sudah tercatat, jadi tidak perlu diulang.' };
            if (/sudah absen masuk/.test(l)) return { code: 'SUDAH_MASUK', msg: 'Absen masuk hari ini sudah tercatat, jadi tidak ditimpa lagi.' };
            if (/belum absen masuk/.test(l)) return { code: 'BELUM_MASUK', msg: 'Absen pulang baru bisa dilakukan setelah absen masuk tercatat.' };
            if (/waktu absen masuk habis/.test(l)) return { code: 'LEWAT_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/belum dibuka/.test(l)) return { code: 'BELUM_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/belum waktunya pulang/.test(l)) return { code: 'BELUM_WAKTU', msg: s.replace(/\s+/g, ' ').trim() };
            if (/hari libur|hari ini libur/.test(l)) return { code: 'LIBUR', msg: s.replace(/\s+/g, ' ').trim() };
            if (/di luar area lokasi/.test(l)) return { code: 'OUT_OF_RANGE', msg: 'Anda berada di luar area sekolah. Gunakan Mode Dinas / WFH bila sedang bertugas di luar.' };
            if (/titik lokasi .*(belum dikonfigurasi|belum disetting)/.test(l)) return { code: 'NO_LOC', msg: 'Titik lokasi sekolah belum diatur admin. Hubungi operator.' };
            if (/wajah tidak cocok/.test(l)) {
                const skor = (s.match(/\(([^)]*)\)/) || [])[1] || '';
                return { code: 'FACE_MISMATCH', msg: 'Wajah Anda tidak cukup mirip dengan foto di profil' + (skor ? ' (' + skor + ')' : '') + '. Coba lagi di tempat terang dan menghadap kamera.' };
            }
            if (/daftarkan wajah/.test(l)) return { code: 'FACE_PROFILE', msg: 'Foto wajah Anda belum terdaftar. Buka menu Profil, daftarkan wajah, lalu absen lagi.' };
            if (/data wajah profil rusak/.test(l)) return { code: 'FACE_PROFILE', msg: 'Data wajah di profil Anda rusak. Daftarkan ulang foto wajah di menu Profil.' };
            if (/verifikasi wajah gagal/.test(l)) return { code: 'FACE_PROFILE', msg: 'Verifikasi wajah gagal karena data wajah tidak tersedia. Daftarkan ulang foto wajah di menu Profil.' };
            if (/palsu|mock location/.test(l)) return { code: 'GPS_MOCK', msg: 'Lokasi terdeteksi berasal dari aplikasi lokasi palsu. Matikan, gunakan GPS asli, lalu ulangi.' };
            if (/akurasi gps/i.test(l)) return { code: 'NO_GPS', msg: 'Sinyal GPS kurang akurat. Buka jendela atau keluar ruangan, lalu ulangi.' };
            if (/fitur wfh tidak aktif/.test(l)) return { code: 'MODE_DITOLAK', msg: 'Mode WFH sedang tidak diaktifkan oleh sekolah.' };
            if (/kuota wfh/.test(l)) return { code: 'MODE_DITOLAK', msg: s.replace(/\s+/g, ' ').trim() };
            if (/pilih salah satu antara mode dinas/.test(l)) return { code: 'INPUT', msg: 'Pilih salah satu saja: Mode Dinas atau WFH, bukan keduanya.' };
            if (/(wajib mengisi keterangan|wajib mengisi alasan)/.test(l)) return { code: 'INPUT', msg: s.replace(/\s+/g, ' ').trim() };
            if (/foto wajib/.test(l)) return { code: 'INPUT', msg: 'Presensi ini mewajibkan foto. Biarkan kamera aktif, lalu ulangi.' };
            if (/waktu perangkat tidak valid/.test(l)) return { code: 'SERVER', msg: 'Jam perangkat Anda berbeda lebih dari 5 menit dari jam server. Aktifkan pengaturan waktu otomatis, lalu ulangi.' };
            if (/sync offline hanya bisa untuk hari ini/.test(l)) return { code: 'SERVER', msg: 'Antrean offline hanya berlaku untuk hari yang sama. Connect internet lalu kirim ulang, atau absen lewat admin.' };
            if (/terlalu banyak|gagal menyimpan absensi/.test(l)) return { code: 'SERVER', msg: 'Belum bisa disimpan sekarang. Tunggu sebentar lalu tekan Pindai Ulang.' };
            if (/terjadi kesalahan sistem/.test(l)) return { code: 'SERVER', msg: 'Sistem bermasalah saat menyimpan presensi Anda. Coba lagi sebentar; bila terus gagal, hubungi admin.' };
            if (/jurnal/i.test(l)) return { code: 'JURNAL', msg: s.replace(/\s+/g, ' ').trim() };
            if (/jaringan|tidak merespons/.test(l)) return { code: 'SERVER', msg: 'Koneksi terputus. Periksa internet Anda, lalu ulangi.' };
            return null;
        }

        // Bersihkan teks yang tidak pantas muncul di layar guru.
        function rapikanPesan(m) {
            return String(m || '')
                // tanggal mentah "(Tgl: 2026-11-02)" / "(2026-11-02)"
                .replace(/\(\s*Tgl:?\s*\d{4}-\d{2}-\d{2}\s*\)/gi, '')
                .replace(/\(\s*\d{4}-\d{2}-\d{2}\s*\)/g, '')
                // kutipan motivasi multi-baris yang ditempel server di akhir pesan
                .replace(/\n{2,}[\s\S]*$/, '')
                // sisa detail exception server
                .replace(/:(.*)\b(?:SQL|SQLSTATE|stack trace|on line \d+).*$/i, ':')
                .replace(/\s{2,}/g, ' ')
                .trim();
        }

        // Buka panel Mode Dinas / WFH di dalam modal FaceScan dan sorot isiannya.
        function bukaModePanel() {
            const panel = $('fsModePanel');
            if (panel) {
                panel.open = true;
                try { panel.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e) {}
            }
            const dinas = $('dinasCheck');
            const ket = $('dinasKeterangan');
            if (ket && dinas && dinas.checked) {
                try { ket.focus({ preventScroll: true }); } catch (e) {}
            }
        }

        function showError(msg, showLegacy, code) {
            const box = $('facescan-error');
            const teks = rapikanPesan(msg);
            box.classList.remove('hidden');
            box.classList.add('flex');
            const ton = ERROR_TONES[code] || 'error';
            box.dataset.state = ton;
            const isRange = code === 'OUT_OF_RANGE';
            // Server menolak pulang karena jam belum tiba. Wajah sudah lolos,
            // jadi memindai ulang tidak mengubah apa pun. Tawarkan jalur pulang
            // awal: isi alasan sekali, presensi langsung dikirim ulang.
            const bolehPulangAwal = code === 'BELUM_WAKTU' && S.target === 'PULANG' && /belum waktunya pulang/i.test(String(msg || ''));
            // Mode Dinas yang dicentang tanpa alasan juga diberi pintu yang sama:
            // "Pindai Ulang" akan gagal berulang sampai alasannya diisi.
            const modeSekarang = (code === 'INPUT') ? modeAbsenDipilih() : null;
            const isDinasKurang = !!(modeSekarang && modeSekarang.is_dinas && !modeSekarang.keterangan);
            const kePanelMode = isRange || isDinasKurang;
            const cancel = $('facescan-cancel');
            if (cancel) cancel.textContent = ton === 'info' ? 'Mengerti' : (kePanelMode ? 'Tutup' : 'Batalkan');
            const retry = $('facescan-retry');
            if (retry) {
                if (bolehPulangAwal) {
                    retry.className = RETRY_BRAND;
                    retry.innerHTML = '<i class="bi bi-box-arrow-right"></i> Pulang Awal';
                    retry.onclick = function () { ajukanPulangAwal(); };
                } else if (kePanelMode) {
                    // Memindai ulang tidak akan mengubah hasil sebelum mode/alasan
                    // diisi, jadi aksi utama diarahkan ke panel opsi di modal ini.
                    retry.className = RETRY_BRAND;
                    retry.innerHTML = '<i class="bi bi-shield-check"></i> ' + (isRange ? 'Buka Mode Dinas / WFH' : 'Lengkapi Alasan Dinas');
                    retry.onclick = function () { bukaModePanel(); };
                } else {
                    retry.className = RETRY_PRIMARY;
                    retry.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Pindai Ulang';
                    retry.onclick = function () { if (!S.busy) start(); };
                }
            }
            $('facescan-error-text').textContent = teks;
            setStatus(ERROR_STATUS[code] || 'Gagal memindai', ton === 'error' ? false : null);
            setHint(bolehPulangAwal
                ? 'Bila harus pulang lebih awal (sakit / berhalangan), tekan Pulang Awal lalu isi alasannya.'
                : (ERROR_HINTS[code] || 'Periksa izin perangkat dan koneksi, lalu coba lagi.'));
            setViewportState(ton, bolehPulangAwal ? 'Belum waktunya pulang' : (ERROR_TITLES[code] || 'Pemindaian terhenti'), bolehPulangAwal ? 'Wajahnya sudah sesuai — tinggal waktunya.' : (ERROR_SUBS[code] || 'Silakan coba lagi.'));
            const v = $('facescan-video');
            v.classList.add('hidden'); v.srcObject = null;
            $('facescan-fallback').classList.remove('hidden');
            $('facescan-fallback').classList.add('flex');
            const ic = $('facescan-fallback-icon');
            if (ic) {
                ic.className = 'bi ' + (ERROR_ICONS[code] || 'bi-exclamation-triangle');
            }
            return ton;
        }
        // Titik masuk seragam untuk semua penolakan: tebak kode dari pesan server
        // bila pemanggil belum menyertakannya, lalu tampilkan dengan nada yang pas.
        function tampilkanPenolakan(err) {
            let code = err.code || 'UNKNOWN';
            let msg = err.msg || 'Presensi belum tersimpan.';
            if (code === 'SERVER') {
                const t = tebakPesanServer(err.msg);
                if (t) { code = t.code; msg = t.msg; }
            }
            if (code === 'UNKNOWN' || !ERROR_TITLES[code]) {
                const t = tebakPesanServer(err.msg);
                if (t) { code = t.code; msg = t.msg; }
            }
            const ton = showError(msg, !!err.legacy, code);
            bunyi(ton === 'error' ? 'gagal' : 'peringatan');
            setProgress(0);
            return ton;
        }
        function hideError() {
            const box = $('facescan-error');
            box.classList.add('hidden');
            box.classList.remove('flex');
        }

        // Pulang sebelum jamnya: wajah sudah lolos, jadi guru tidak perlu
        // memindai ulang. Alasan diisi sekali di sini, lalu presensi dikirim
        // ulang memakai hasil pindai yang masih tersimpan di memori.
        async function ajukanPulangAwal() {
            if (S.busy || typeof Swal === 'undefined') return;
            const jam = (String(($('facescan-error-text') || {}).textContent || '').match(/\b(\d{1,2}[:.]\d{2})/) || [])[1] || '';
            const r = await Swal.fire({
                html: '<div style="text-align:left;font-size:12.5px;color:#475569;line-height:1.5;">'
                    + '<p style="margin:0 0 10px;">' + (jam ? 'Jam pulang Anda <b>' + jam + '</b>. ' : '')
                    + 'Anda akan pulang lebih awal dari jadwal.</p>'
                    + '<p style="margin:0;font-size:11.5px;color:#64748b;">Izin pulang awal tercatat dan menunggu verifikasi admin. Denda pulang awal ditahan sampai admin memutuskan.</p>'
                    + '</div>',
                title: 'Pulang Awal',
                input: 'text',
                inputLabel: 'Alasan pulang awal (wajib)',
                inputPlaceholder: 'mis. Sakit — harus berobat ke puskesmas',
                inputAttributes: { maxlength: 200, autocomplete: 'off' },
                inputValidator: (v) => (String(v || '').trim().length < 3 ? 'Tulis alasan pulang awal dulu.' : undefined),
                showCancelButton: true,
                confirmButtonText: 'Kirim & Pulang Awal',
                cancelButtonText: 'Batal',
                reverseButtons: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b'
            });
            if (!r || !r.isConfirmed) return;
            const alasan = String(r.value || '').trim().slice(0, 200);

            // Samakan dengan panel opsi: centang Pulang Awal dan isi alasannya,
            // sehingga bila guru menekan Pindai Ulang, kiriman berikutnya tetap
            // membawa alasan yang sama.
            const cb = $('izinPulangAwalCheck'), ket = $('izinPulangKeterangan'), wrap = $('izinPulangKetContainer');
            if (cb) cb.checked = true;
            if (ket) ket.value = alasan;
            if (wrap) wrap.classList.remove('hidden');

            hideError();
            await kirimUlangCheckout();
        }

        // Kirim ulang check-out tanpa memindai ulang wajah.
        async function kirimUlangCheckout() {
            if (S.busy) return;
            S.busy = true;
            setStatus('Mengirim izin pulang awal...');
            setHint('Presensi pulang dikirim dengan alasan yang Anda isi.');
            setProgress(88);
            try {
                await submitStage();
            } catch (e) {
                tanganiGagal(e);
            } finally {
                S.busy = false;
            }
        }
        // Absen pulang ditolak karena sesi terjadwal belum selesai jurnalnya.
        // Dua kelompok dibedakan: "belum diisi" (tautan Isi) dan "menunggu
        // validasi" (jurnalnya sudah ada — tautan Lihat, bukan Isi).
        function showJurnalGate(payload) {
            const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const data = Array.isArray(payload) ? { sesi_belum_dijurnal: payload } : (payload || {});
            const belum = Array.isArray(data.sesi_belum_dijurnal) ? data.sesi_belum_dijurnal : [];
            const menunggu = Array.isArray(data.sesi_menunggu_validasi) ? data.sesi_menunggu_validasi : [];
            const petugas = Array.isArray(data.petugas_validasi) ? data.petugas_validasi : [];

            const metaSesi = function (s) {
                const jamKe = esc(String(s.jam_ke || '').trim());
                const dari = String(s.dari || '').trim();
                const sampai = String(s.sampai || '').trim();
                const rentang = esc(sampai ? (dari + '–' + sampai) : dari);
                return [jamKe ? 'Jam ' + jamKe : '', rentang].filter(Boolean).join(' · ');
            };
            const judul = function (s) {
                return esc((s.nama_kelas || 'Kelas') + ' · ' + (s.nama_mapel || 'Mapel'));
            };
            const rowIsi = function (s) {
                const idJadwal = parseInt(s.id_jadwal, 10) || 0;
                const href = BASE + '/guru/jurnal/create' + (idJadwal > 0 ? '?id_jadwal=' + idJadwal + '&kembali=absen' : '?kembali=absen');

                return `
                    <a href="${href}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;margin-bottom:8px;text-decoration:none;">
                        <span style="min-width:0;">
                            <span style="display:block;font-size:13px;font-weight:800;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${judul(s)}</span>
                            ${metaSesi(s) ? `<span style="display:block;font-size:11px;color:#64748b;">${metaSesi(s)}</span>` : ''}
                        </span>
                        <span style="flex-shrink:0;font-size:11px;font-weight:800;color:#4f46e5;"><i class="bi bi-pencil-square mr-1"></i> Isi</span>
                    </a>`;
            };
            const rowValidasi = function (s) {
                const idJurnal = parseInt(s.id_jurnal, 10) || 0;
                const href = idJurnal > 0 ? BASE + '/guru/jurnal/detail/' + idJurnal : BASE + '/guru/jurnal';
                const ditolak = String(s.validasi_status || '').toUpperCase() === 'REJECTED';
                const warna = ditolak ? '#e11d48' : '#d97706';
                const label = ditolak ? 'Perbaiki' : 'Lihat';

                return `
                    <a href="${href}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;margin-bottom:8px;text-decoration:none;">
                        <span style="min-width:0;">
                            <span style="display:block;font-size:13px;font-weight:800;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${judul(s)}</span>
                            <span style="display:block;font-size:11px;color:${warna};font-weight:700;">${ditolak ? 'Jurnal ditolak — perlu diperbaiki' : 'Menunggu validasi piket'}${metaSesi(s) ? ' · ' + metaSesi(s) : ''}</span>
                        </span>
                        <span style="flex-shrink:0;font-size:11px;font-weight:800;color:${warna};"><i class="bi bi-eye mr-1"></i> ${label}</span>
                    </a>`;
            };

            const judulMain = menunggu.length
                ? (belum.length ? 'Jurnal Mengajar Belum Lengkap' : 'Jurnal Menunggu Validasi')
                : 'Jurnal Mengajar Belum Lengkap';
            const subjudul = menunggu.length && !belum.length
                ? 'Jurnal sudah diisi; absen pulang terbuka setelah piket menyetujui.'
                : (menunggu.length ? 'Isi yang belum terisi, lalu minta validasi untuk yang sudah diisi.' : 'Isi jurnal sesi berikut, lalu ulangi absen pulang.');

            const namaPetugas = petugas.map((p) => String(p && p.nama ? p.nama : '').trim()).filter(Boolean);
            const catatan = menunggu.length
                ? (namaPetugas.length
                    ? `<i class="bi bi-person-check"></i> Validasi oleh guru piket hari ini: ${esc(namaPetugas.slice(0, 3).join(' / '))}${namaPetugas.length > 3 ? ' dan ' + (namaPetugas.length - 3) + ' guru piket lainnya' : ''}.`
                    : '<i class="bi bi-exclamation-triangle"></i> Belum ada guru piket terjadwal hari ini sebagai penanggung jawab validasi — hubungi admin presensi.')
                : '<i class="bi bi-info-circle"></i> Setelah jurnal tersimpan, ulangi absen pulang.';

            const bagian = [];
            if (belum.length) {
                bagian.push(`<div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.03em;margin:2px 0 6px;">Belum diisi (${belum.length})</div>${belum.map(rowIsi).join('')}`);
            }
            if (menunggu.length) {
                bagian.push(`<div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.03em;margin:10px 0 6px;">Menunggu validasi (${menunggu.length})</div>${menunggu.map(rowValidasi).join('')}`);
            }

            Swal.fire({
                html: `
                    <div style="text-align:left;padding:0 2px;">
                        <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px;">
                            <div style="flex-shrink:0;width:44px;height:44px;background:#eef2ff;color:#4f46e5;border-radius:14px;display:flex;align-items:center;justify-content:center;">
                                <i class="bi bi-journal-text" style="font-size:22px;"></i>
                            </div>
                            <div>
                                <h5 style="font-size:16px;font-weight:800;color:#1e293b;margin:0;">${judulMain}</h5>
                                <p style="font-size:11px;color:#64748b;margin:0;">${subjudul}</p>
                            </div>
                        </div>
                        <div style="margin-top:12px;">${bagian.join('')}</div>
                        <p style="font-size:11px;color:#94a3b8;margin:0;">${catatan}</p>
                    </div>`,
                showConfirmButton: true,
                confirmButtonText: 'Tutup',
                buttonsStyling: false,
                customClass: {
                    popup: 'rounded-3xl border-0 shadow-lg px-2 py-3',
                    confirmButton: '{{ $btnDasar }} bg-slate-50 text-slate-700 border-slate-200 w-full mt-2',
                    actions: 'flex flex-column w-100 px-3 mt-2'
                }
            });
        }
        function distM(a, b, c, d) {
            const R = 6371000, t = Math.PI / 180;
            const h = Math.sin((c - a) * t / 2) ** 2 + Math.cos(a * t) * Math.cos(c * t) * Math.sin((d - b) * t / 2) ** 2;
            return 2 * R * Math.asin(Math.sqrt(h));
        }
        // Jarak ramah dibaca: 850 m, 1,2 km, 5,5 km.
        function formatJarak(m) {
            m = Math.max(0, Number(m) || 0);
            if (m < 1000) return Math.round(m) + ' m';
            return (m / 1000).toFixed(1).replace('.', ',') + ' km';
        }
        function stopStream() {
            if (S.detectTimer) { clearInterval(S.detectTimer); S.detectTimer = null; }
            if (S.stream) { S.stream.getTracks().forEach((t) => t.stop()); S.stream = null; }
        }
        function resetUI() {
            hideError();
            setProgress(0);
            const m = $('facescan-modal');
            if (m) m.dataset.state = 'idle';
            const cancel = $('facescan-cancel');
            if (cancel) cancel.textContent = 'Batalkan';
            const retry = $('facescan-retry');
            if (retry) {
                retry.className = RETRY_PRIMARY;
                retry.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Pindai Ulang';
                retry.onclick = function () { if (!S.busy) start(); };
            }
            $('facescan-success').classList.add('hidden');
            $('facescan-ring').dataset.state = '';
            const v = $('facescan-video');
            v.classList.add('hidden'); v.srcObject = null;
            $('facescan-fallback').classList.remove('hidden');
            $('facescan-fallback').classList.add('flex');
            applyTargetBadge();
            setStep('Menyiapkan...');
            setStatus('Menyiapkan pemindai...');
            setHint('Posisikan wajah & tatap kamera.');
            setViewportState('idle', 'Kamera belum aktif', 'Pemindaian dimulai otomatis');
            $('facescan-loc-name').textContent = 'Mendeteksi GPS...';
            $('facescan-loc-dist').textContent = '—';
            $('facescan-loc-dist').dataset.tone = '';
        }
        function applyTargetBadge() {
            const b = $('facescan-target-badge');
            const masuk = S.target === 'MASUK';
            b.textContent = masuk ? 'Absen Masuk' : 'Absen Pulang';
            b.dataset.state = masuk ? 'masuk' : 'pulang';
            $('facescan-explainer').textContent = masuk
                ? 'Terdeteksi: Anda belum melakukan Absen Masuk'
                : 'Terdeteksi: Anda siap melakukan Absen Pulang';
            aturPanelMode();
        }

        // Isi panel opsi mengikuti target absen. Saat MASUK hanya Mode Dinas /
        // WFH yang berguna; saat PULANG hanya Pulang Awal, karena status
        // dinas/WFH pulang dibaca server dari catatan absen masuk — dua sakelar
        // itu tidak berpengaruh apa pun dan hanya membuat guru ragu.
        function aturPanelMode() {
            const pulang = S.target === 'PULANG';
            const pasang = function (id, tampil) {
                const el = $(id);
                if (el) el.classList.toggle('hidden', !tampil);
            };
            pasang('dinasRow', !pulang);
            pasang('wfhCheckContainer', !pulang);
            pasang('izinPulangContainer', pulang);
            const judul = $('fsModePanelTitle');
            if (judul) judul.textContent = pulang ? 'Izin pulang awal' : 'Opsi dinas / WFH';

            // Pilihan pulang awal yang tertinggal dari sesi lain tidak boleh
            // ikut terkirim saat absen masuk.
            if (!pulang) {
                const cb = $('izinPulangAwalCheck');
                if (cb && cb.checked) {
                    cb.checked = false;
                    const ket = $('izinPulangKeterangan');
                    if (ket) ket.value = '';
                    const wrap = $('izinPulangKetContainer');
                    if (wrap) wrap.classList.add('hidden');
                }
            }
        }

        async function teguranGate() {
            let list = [];
            try {
                const res = await getJson(BASE + '/presensi/surat-saya');
                list = (res && res.status && Array.isArray(res.data)) ? res.data : [];
            } catch (e) { list = []; }
            if (!list.length) return true;
            return await showTeguranModal(list);
        }

        /**
         * Modal komitmen surat teguran. Non-dismissable: hanya tertutup setelah
         * frasa persis diketik dan /presensi/surat-ack berhasil menyimpan.
         * Setelah konfirmasi, pemanggil boleh melanjutkan absen seperti biasa.
         */
        async function showTeguranModal(list) {
            if (!list || !list.length) return true;
            const ids = list.map((L) => L.id);
            const items = list.map((L) => (
                '<div style="display:flex;align-items:center;gap:10px;text-align:left;background:#fff;border:1px solid #fecdd3;border-left:4px solid var(--brand-600);border-radius:12px;padding:8px 10px;margin-bottom:8px;">' +
                '<div style="flex:1;min-width:0;"><div style="font-size:12px;font-weight:800;color:#1e293b;">' + String(L.level_text || '').replace(/[<>&"']/g, '') + '</div>' +
                '<div style="font-size:10.5px;color:#64748b;">' + String(L.bulan_text || '') + ' ' + String(L.tahun || '') + '</div></div>' +
                '<a href="' + String(L.download_url || '#') + '" target="_blank" style="flex-shrink:0;width:38px;height:38px;border-radius:12px;background:var(--primary-50);color:var(--primary-600);display:flex;align-items:center;justify-content:center;font-size:17px;text-decoration:none;"><i class="bi bi-file-earmark-pdf"></i></a></div>'
            )).join('');
            const r = await Swal.fire({
                html: '<div style="text-align:center;margin-bottom:10px;"><div style="display:inline-flex;width:52px;height:52px;border-radius:18px;background:#fee2e2;color:#dc2626;align-items:center;justify-content:center;font-size:24px;"><i class="bi bi-envelope-exclamation-fill"></i></div>' +
                    '<div style="font-size:16px;font-weight:800;color:#1e293b;margin-top:8px;">Surat Teguran</div>' +
                    '<p style="font-size:12px;color:#64748b;margin:4px 0 0;">Anda memiliki <b style="color:#b91c1c;">' + list.length + ' surat</b> yang wajib dibaca sebelum absen.</p></div>' +
                    '<div style="max-height:26vh;overflow-y:auto;">' + items + '</div>' +
                    '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:12px;margin-top:6px;">' +
                    '<div style="font-size:11.5px;font-weight:700;color:#334155;">Ketik persis kalimat berikut:</div>' +
                    '<div style="background:#fff;border:1px dashed var(--brand-300);border-radius:10px;padding:8px 10px;margin:8px 0 10px;font-size:13px;font-weight:800;color:var(--brand-600);">ya, saya akan meningkatkan disiplin</div>' +
                    '<input id="facescan-teguran-frasa" class="swal2-input" style="margin:0;width:100%;text-align:center;" placeholder="ketik di sini..." autocomplete="off"></div>',
                width: '26rem', allowOutsideClick: false, allowEscapeKey: false,
                showCancelButton: false, confirmButtonText: 'Konfirmasi & Lanjutkan Absen', confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                didOpen: () => {
                    const btn = Swal.getConfirmButton(), input = document.getElementById('facescan-teguran-frasa');
                    btn.disabled = true; btn.style.opacity = 0.5;
                    input.addEventListener('input', () => {
                        const ok = input.value.trim().toLowerCase() === TEGURAN_FRASA;
                        btn.disabled = !ok; btn.style.opacity = ok ? 1 : 0.5;
                    });
                    setTimeout(() => input.focus(), 300);
                },
                preConfirm: () => {
                    const val = (document.getElementById('facescan-teguran-frasa').value || '');
                    if (val.trim().toLowerCase() !== TEGURAN_FRASA) {
                        Swal.showValidationMessage('Teks belum tepat.');
                        return false;
                    }
                    const data = { ids: ids, konfirmasi: val };
                    data[CSRF_NAME] = CSRF_HASH;
                    return postForm(BASE + '/presensi/surat-ack', data).then((res) => {
                        if (res && res.status) return true;
                        Swal.showValidationMessage((res && res.message) || 'Gagal menyimpan konfirmasi.');
                        return false;
                    }).catch(() => { Swal.showValidationMessage('Gagal terhubung ke server.'); return false; });
                }
            });
            return !!(r && r.isConfirmed && r.value);
        }

        function gpsStage() {
            setStep('Cek Lokasi');
            setStatus('Memeriksa koordinat GPS...'); setProgress(8);
            setHint('Pastikan GPS aktif dan Anda berada di area sekolah.');
            bunyi('tik');
            return new Promise((resolve, reject) => {
                if (!navigator.geolocation) return reject({ code: 'NO_GPS', msg: 'Perangkat tidak mendukung GPS', legacy: true });
                navigator.geolocation.getCurrentPosition((pos) => {
                    S.lat = pos.coords.latitude; S.lng = pos.coords.longitude; S.acc = pos.coords.accuracy || 0;
                    let best = null, bd = Infinity;
                    (LOCATIONS || []).forEach((l) => {
                        const d = distM(S.lat, S.lng, parseFloat(l.lat), parseFloat(l.lng));
                        if (d < bd) { bd = d; best = l; }
                    });
                    if (!best) {
                        $('facescan-loc-name').textContent = 'Lokasi belum disetting';
                        $('facescan-loc-dist').textContent = '—';
                        $('facescan-loc-dist').dataset.tone = '';
                        return reject({ code: 'NO_LOC', msg: 'Titik lokasi belum disetting admin. Hubungi admin sekolah.' });
                    }
                    const r = parseFloat(best.radius_meter) || 0;
                    S.locName = best.nama_lokasi || 'Lokasi Kantor';
                    S.locDist = Math.round(bd);
                    S.inRange = r > 0 ? bd <= r : true;
                    $('facescan-loc-name').textContent = S.locName;
                    const dd = $('facescan-loc-dist');
                    dd.textContent = formatJarak(S.locDist) + ' · ' + (S.inRange ? 'Dalam radius' : 'Di luar radius');
                    dd.dataset.tone = S.inRange ? 'ok' : 'far';
                    setProgress(30);
                    if (!S.inRange) {
                        // Mode Dinas / WFH membuat radius tidak lagi menjadi penghalang,
                        // jadi mode dibaca di sini — bukan dengan melempar guru ke
                        // pemindai lama seperti sebelumnya.
                        const mode = modeAbsenDipilih();
                        if (mode.is_dinas || mode.is_wfh) {
                            if (mode.is_dinas && !mode.keterangan) {
                                bukaModePanel();
                                return reject({
                                    code: 'INPUT',
                                    msg: 'Mode Dinas wajib diisi alasannya. Isi kolom "Alasan tugas luar", lalu tekan Pindai Ulang.'
                                });
                            }
                            setHint('Mode ' + (mode.is_dinas ? 'Dinas' : 'WFH') + ' aktif. Menyiapkan kamera...');
                            return resolve();
                        }
                        bukaModePanel();
                        return reject({
                            code: 'OUT_OF_RANGE',
                            msg: 'Jarak ' + formatJarak(S.locDist) + ' — melebihi batas ' + formatJarak(r) + '. Bila Anda bertugas di luar, pilih Mode Dinas di bawah, isi alasannya, lalu tekan Pindai Ulang.'
                        });
                    }
                    setHint('Lokasi sesuai. Menyiapkan kamera...');
                    resolve();
                }, (err) => {
                    // err.message dari browser berbahasa Inggris ("User denied
                    // Geolocation") dan tidak dipahami guru — terjemahkan
                    // berdasarkan kode agar langsung tahu yang harus dilakukan.
                    const gpsMsg = {
                        1: 'Izin lokasi ditolak. Ketuk ikon gembok di address bar browser, izinkan akses lokasi, lalu ulangi.',
                        2: 'Sinyal GPS tidak terdeteksi. Coba bergerak ke tempat terbuka, atau matikan-nyalakan GPS.',
                        3: 'GPS terlalu lama merespons. Pastikan GPS aktif, lalu ulangi.'
                    }[err && err.code] || 'GPS gagal dideteksi. Pastikan GPS aktif dan izin lokasi diberikan, lalu ulangi.';
                    reject({ code: 'NO_GPS', msg: gpsMsg, legacy: true });
                },
                { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
            });
        }

        async function ensureModels() {
            if (S.modelsLoaded || (window.faceapi && window.faceapi.nets && window.faceapi.nets.tinyFaceDetector.isLoaded)) {
                S.modelsLoaded = true; return;
            }
            if (!window.faceapi) throw { code: 'NO_MODEL', msg: 'Library AI wajah belum termuat. Muat ulang halaman.' };
            const loads = (u) => Promise.all([
                faceapi.nets.tinyFaceDetector.loadFromUri(u),
                faceapi.nets.faceLandmark68Net.loadFromUri(u),
                faceapi.nets.faceRecognitionNet.loadFromUri(u)
            ]);
            await loads(MODEL_LOCAL);
            S.modelsLoaded = true;
        }

        function faceStage() {
            setStep('Pindai Wajah');
            setStatus('Menyiapkan kamera...'); setProgress(36);
            setHint('Menyiapkan kamera dan AI wajah...');
            bunyi('tik');
            return (async () => {
                const video = $('facescan-video');
                try {
                    S.stream = await navigator.mediaDevices.getUserMedia({
                        video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false
                    });
                    video.srcObject = S.stream;
                    video.classList.remove('hidden');
                    $('facescan-fallback').classList.add('hidden');
                    $('facescan-fallback').classList.remove('flex');
                    setViewportState('scanning');
                    await video.play().catch(() => {});
                } catch (e) {
                    if (FOTO_WAJIB !== 1) {
                        S.foto = null;
                        setStatus('Kamera dilewati (foto tidak wajib)', true);
                        setHint('Foto tidak wajib. Melanjutkan verifikasi presensi.');
                        setViewportState('idle', 'Kamera dilewati', 'Foto tidak wajib untuk absensi ini');
                        setProgress(70);
                        return;
                    }
                    // Nama error browser (NotAllowedError, dst.) tidak dipahami
                    // guru — terjemahkan ke penyebab yang bisa ditindaklanjuti.
                    const namaErr = String((e && e.name) || '');
                    const kameraMsg =
                        (namaErr === 'NotAllowedError' || namaErr === 'PermissionDeniedError')
                            ? 'Izin kamera ditolak. Ketuk ikon gembok di address bar browser, izinkan kamera, lalu tekan Pindai Ulang.'
                        : (namaErr === 'NotFoundError' || namaErr === 'DevicesNotFoundError')
                            ? 'Kamera tidak ditemukan di perangkat ini. Gunakan perangkat yang memiliki kamera, atau absen melalui admin.'
                        : (namaErr === 'NotReadableError' || namaErr === 'TrackStartError')
                            ? 'Kamera sedang dipakai aplikasi lain (mis. Zoom / Google Meet). Tutup aplikasi tersebut, lalu tekan Pindai Ulang.'
                            : 'Kamera tidak bisa diakses. Pastikan kamera tidak diblokir browser, lalu tekan Pindai Ulang.';
                    throw { code: 'CAMERA_DENIED', msg: kameraMsg, legacy: true };
                }
                setStatus('Memuat AI wajah...');
                setHint('Memuat model verifikasi wajah...');
                await ensureModels().catch(() => {
                    throw { code: 'NO_MODEL', msg: 'Gagal memuat AI wajah. Periksa koneksi.', legacy: FOTO_WAJIB !== 1 };
                });
                setStatus('Posisikan wajah di dalam lingkaran...'); setProgress(44);
                setHint('Tatap kamera dan tahan posisi hingga verifikasi selesai.');
                const opts = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.25 });
                S.stable = 0; S.descriptor = null;
                const t0 = Date.now();
                await new Promise((resolve, reject) => {
                    S.detectTimer = setInterval(async () => {
                        if (!S.stream) { clearInterval(S.detectTimer); S.detectTimer = null; return reject({ code: 'ABORTED', msg: 'Dibatalkan' }); }
                        if (Date.now() - t0 > 25000) {
                            clearInterval(S.detectTimer); S.detectTimer = null;
                            return reject({ code: 'NO_FACE', msg: 'Wajah tidak terdeteksi. Coba lagi di tempat terang.', legacy: FOTO_WAJIB !== 1 });
                        }
                        try {
                            const det = await faceapi.detectSingleFace(video, opts).withFaceLandmarks().withFaceDescriptor();
                            if (det && det.descriptor) {
                                S.stable++;
                                S.descriptor = Array.from(det.descriptor);
                                const pct = 44 + Math.min(24, Math.round((S.stable / 6) * 24));
                                setProgress(pct);
                                setStatus('Wajah terdeteksi (' + Math.min(S.stable, 6) + '/6)');
                                if (S.stable >= 6) {
                                    clearInterval(S.detectTimer); S.detectTimer = null;
                                    // Capture frame
                                    const cv = $('facescan-canvas');
                                    cv.width = video.videoWidth || 640; cv.height = video.videoHeight || 480;
                                    cv.getContext('2d').drawImage(video, 0, 0, cv.width, cv.height);
                                    S.foto = cv.toDataURL('image/jpeg', 0.8);
                                    $('facescan-ring').dataset.state = 'ok';
                                    bunyi('tik');
                                    setProgress(70);
                                    setHint('Wajah terverifikasi. Mengirim presensi...');
                                    return resolve();
                                }
                            } else {
                                S.stable = 0;
                                setStatus('Posisikan wajah di dalam lingkaran...');
                            }
                        } catch (e) { /* abaikan frame gagal */ }
                    }, 300);
                });
            })();
        }

        // ── Outbox offline: antrean presensi saat koneksi putus ──
        // Server hanya menerima timestamp ±5 menit, jadi item kedaluwarsa
        // setelah 4 menit dan wajib dikirim ulang manual bila terlewat.
        const Outbox = (function () {
            const KEY = 'presensi_outbox_v1';
            const MAX_ITEMS = 3;
            const MAX_AGE_MS = 4 * 60 * 1000;
            // Server membandingkan timestamp dengan jam server (WITA), jadi
            // kirim jam WITA — bukan waktu lokal perangkat (selisih 1-2 jam di
            // WIB/WIT pasti ditolak) dan bukan UTC (toISOString, selisih ±8 jam).
            function localStamp(d) {
                const p = (n) => String(n).padStart(2, '0');
                return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
                    + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
            }
            function load() {
                try {
                    const arr = JSON.parse(localStorage.getItem(KEY) || '[]');
                    return Array.isArray(arr) ? arr : [];
                } catch (e) { return []; }
            }
            function save(arr) {
                try { localStorage.setItem(KEY, JSON.stringify(arr)); } catch (e) {}
            }
            function prune(arr) {
                const now = Date.now();
                return arr.filter(it => it && (now - (it.ts || 0)) < MAX_AGE_MS);
            }
            return {
                enqueue: function (url, data) {
                    let arr = prune(load());
                    if (arr.length >= MAX_ITEMS) arr.shift();
                    const payload = Object.assign({}, data, {
                        timestamp: localStamp(witaNow())
                    });
                    payload[CSRF_NAME] = CSRF_HASH;
                    arr.push({ url: url, data: payload, ts: Date.now() });
                    save(arr);
                    return true;
                },
                flush: async function () {
                    let arr = prune(load());
                    if (!arr.length) { save(arr); return; }
                    if (typeof navigator !== 'undefined' && navigator.onLine === false) return;
                    // Token item antrean bisa basi (disimpan sebelum refresh):
                    // segarkan sekali lalu tulis ulang token semua item. Tanpa
                    // ini tiap replay menjawab 403 dan mengotori log server.
                    if (!(await refreshCsrf(true))) { save(arr); return; } // sesi habis — jangan kirim token basi
                    arr.forEach(function (it) {
                        if (it && it.data) {
                            it.data[CSRF_NAME] = CSRF_HASH;
                            delete it.data._csrfRetried;
                        }
                    });
                    const gagalKirim = [];
                    const ditolakServer = [];
                    let settled = 0;
                    const total = arr.length;
                    function settle() {
                        settled++;
                        if (settled < total) return;
                        // Item yang ditolak server tidak ada gunanya dikirim ulang
                        // (alasannya tidak berubah dalam hitungan detik), jadi hanya
                        // item dengan kegagalan transport yang dipertahankan.
                        save(prune(gagalKirim));
                        if (typeof Swal === 'undefined') return;
                        if (!gagalKirim.length && !ditolakServer.length) {
                            Swal.fire({ icon: 'success', title: 'Presensi Terkirim', text: total + ' presensi offline berhasil dikirim.', timer: 2500, showConfirmButton: false });
                            bunyi('masuk');
                            try { location.reload(); } catch (e) {}
                            return;
                        }
                        // HTTP 200 belum berarti presensi tersimpan: server bisa
                        // membalas status:false (belum waktunya pulang, jurnal
                        // belum lengkap, radius, dsb). Mengaku "berhasil" di sini
                        // membuat guru tidak pernah tahu absennya ditolak.
                        const alasan = ditolakServer.concat(gagalKirim.map(() => 'Presensi tidak terkirim karena gangguan jaringan.'))
                            .map(d => rapikanPesan((tebakPesanServer(d.msg) || { msg: d.msg }).msg))
                            .filter(Boolean);
                        const unik = Array.from(new Set(alasan));
                        const teks = unik.length
                            ? (total > 1 ? unik.map((a, i) => (i + 1) + '. ' + a).join('\n') : unik[0])
                            : 'Presensi belum berhasil dikirim. Coba absen manual.';
                        bunyi(ditolakServer.length ? 'gagal' : 'peringatan');
                        Swal.fire({
                            icon: 'warning',
                            title: ditolakServer.length ? 'Presensi Ditolak Server' : 'Presensi Belum Terkirim',
                            text: teks + (ditolakServer.length ? '\n\nPresensi yang ditolak tidak dikirim ulang. Absen manual lewat admin bila masih perlu.' : ''),
                            confirmButtonText: 'Mengerti'
                        }).then(function () {
                            try { location.reload(); } catch (e) {}
                        });
                    }
                    arr.forEach(function (it) {
                        postForm(it.url, it.data)
                            .done(function (res) {
                                if (res && res.status) return settle();
                                ditolakServer.push({ msg: (res && res.message) || 'Presensi ditolak server.' });
                                settle();
                            })
                            .fail(function (xhr) {
                                // Jangan buang item saat 403: antrean kedaluwarsa
                                // otomatis (4 menit) dan dibuang hanya setelah
                                // gagal. Menghapus di sini bisa menghilangkan
                                // presensi tanpa jejak.
                                gagalKirim.push(it);
                                settle();
                            });
                    });
                }
            };
        })();
        if (typeof window !== 'undefined') {
            window.addEventListener('online', function () { try { Outbox.flush(); } catch (e) {} });
        }

        // ── Opsi dinas / WFH ─────────────────────────────────────────────
        // Dulu kedua sakelar ini hanya hiasan: submitStage selalu mengirim
        // is_dinas:0, is_wfh:0, keterangan:'' sehingga guru yang benar-benar
        // tugas luar tercatat telat/di luar radius, dan WFH tidak pernah
        // mengikuti jadwal serta kuota WFH di server.
        function modeAbsenDipilih() {
            const dinasEl = $('dinasCheck'), wfhEl = $('wfhCheck'), ketEl = $('dinasKeterangan');
            const isDinas = !!(dinasEl && dinasEl.checked);
            const isWfh = !!(wfhEl && wfhEl.checked);
            const ket = isDinas ? String((ketEl && ketEl.value) || '').trim().slice(0, 200) : '';

            return { is_dinas: isDinas ? 1 : 0, is_wfh: isWfh ? 1 : 0, keterangan: ket };
        }

        // Mode pulang: hanya opsi izin pulang awal (sakit/berhalangan).
        // Server menahan denda sampai admin memutuskan — bukan pembebasan
        // langsung, karena alasan masih self-declared.
        function modePulangDipilih() {
            const el = $('izinPulangAwalCheck'), ketEl = $('izinPulangKeterangan');
            const aktif = !!(el && el.checked);
            const ket = aktif ? String((ketEl && ketEl.value) || '').trim().slice(0, 200) : '';

            return { is_dinas: 0, is_wfh: 0, keterangan: ket, izin_pulang_awal: aktif ? 1 : 0 };
        }

        (function bindModeAbsen() {
            const dinasEl = $('dinasCheck'), wfhEl = $('wfhCheck'), ketWrap = $('dinasKetContainer'), ketEl = $('dinasKeterangan');
            if (!dinasEl || !wfhEl) return;
            const sync = function () {
                // Server menolak dinas + WFH sekaligus; lebih baik dibersihkan
                // di tempat daripada guru menerima error setelah memindai wajah.
                if (wfhEl.checked && dinasEl.checked) {
                    dinasEl.checked = false;
                    if (ketEl) ketEl.value = '';
                }
                if (ketWrap) ketWrap.classList.toggle('hidden', !dinasEl.checked);
            };
            dinasEl.addEventListener('change', sync);
            wfhEl.addEventListener('change', sync);
            sync();
        })();

        (function bindIzinPulang() {
            const cb = $('izinPulangAwalCheck'), wrap = $('izinPulangKetContainer');
            if (!cb) return;
            const sync = function () {
                if (wrap) wrap.classList.toggle('hidden', !cb.checked);
            };
            cb.addEventListener('change', sync);
            sync();
        })();

        async function confirmPeringatanAbsen(message) {
            const r = await Swal.fire({
                title: 'Peringatan Kehadiran',
                text: rapikanPesan(message) || 'Absensi Anda perlu konfirmasi.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, lanjutkan absen',
                cancelButtonText: 'Batal',
                confirmButtonColor: '{{ \App\Libraries\Theme::metaColor('primary') }}',
                cancelButtonColor: '#64748b',
            });

            return !!(r && r.isConfirmed);
        }

        async function submitStage() {
            setStep('Verifikasi');
            setStatus('Mengirim presensi...'); setProgress(85);
            setHint('Mengirim data presensi ke server...');
            bunyi('tik');
            await refreshCsrf(false);
            const url = BASE + (S.target === 'MASUK' ? '/presensi/check-in' : '/presensi/check-out');
            // Pulang TIDAK mengambil mode dari client: server membaca status
            // dinas/WFH dari record check-in (Attendance::checkOut), jadi flag
            // di sini hanya akan menimpa keterangan pulang dengan alasan dinas.
            const mode = (S.target === 'MASUK') ? modeAbsenDipilih() : modePulangDipilih();
            if (mode.is_dinas && mode.keterangan === '') {
                throw { code: 'INPUT', msg: 'Mode dinas wajib diisi alasannya. Buka "Opsi dinas / WFH" lalu isi Keterangan.' };
            }
            if (mode.izin_pulang_awal && mode.keterangan === '') {
                throw { code: 'INPUT', msg: 'Izin pulang awal wajib diisi alasannya (sakit / berhalangan). Buka "Opsi dinas / WFH" lalu isi Alasan.' };
            }

            const data = {
                lat: S.lat, lng: S.lng, foto: S.foto,
                is_dinas: mode.is_dinas, is_wfh: mode.is_wfh,
                accuracy: S.acc, confirm: 0, keterangan: mode.keterangan
            };
            if (mode.izin_pulang_awal) {
                data.izin_pulang_awal = 1;
            }
            if (S.descriptor) data.face_descriptor = JSON.stringify(S.descriptor);
            data[CSRF_NAME] = CSRF_HASH;

            // Payload peringatan dari server selalu membawa token CSRF baru;
            // dipakai ulang supaya kiriman konfirmasi tidak kena 403.
            const serapCsrf = function (r) {
                if (!r) return;
                const sumber = (r.data && r.data[CSRF_NAME]) ? r.data : r;
                if (sumber && sumber[CSRF_NAME]) CSRF_HASH = String(sumber[CSRF_NAME]);
            };
            const kirim = async function () {
                data[CSRF_NAME] = CSRF_HASH;
                const r = await postForm(url, data);
                serapCsrf(r);
                return r;
            };
            const perluAck = function (r) {
                return !!(r && !r.status && ((r.data && r.data.require_confirm) || r.require_confirm));
            };

            let res = null;
            try { res = await kirim(); }
            catch (xhr) {
                // Gate surat teguran dikembalikan sebagai HTTP 403, jadi branching
                // ini juga harus membaca responseJSON dari error jQuery.
                const body = (xhr && xhr.responseJSON) || null;
                if (body && body.data && body.data.require_teguran_ack) {
                    const okAck = await showTeguranModal(body.data.letters || []);
                    if (!okAck) throw { code: 'TEGURAN', msg: 'Konfirmasi surat teguran dibatalkan.' };
                    res = await kirim();
                } else if (xhr && xhr.status === 403 && !data._csrfRetried) {
                    // Token CSRF basi: ambil token segar sekali lalu ulangi
                    // submit. Bila refresh gagal, berarti sesi habis — minta
                    // login ulang, bukan error misterius.
                    if (await refreshCsrf(true)) {
                        data._csrfRetried = 1;
                        setStatus('Memperbarui sesi, mengirim ulang...');
                        res = await kirim();
                    } else {
                        throw { code: 'SESI', msg: 'Sesi kedaluwarsa. Muat ulang halaman lalu login kembali.' };
                    }
                } else {
                    // Koneksi putus (status 0 / offline): simpan ke outbox, kirim otomatis
                    // saat online kembali. Server hanya menerima timestamp ±5 menit,
                    // jadi antrean kedaluwarsa otomatis setelah ~4 menit.
                    const offline = (typeof navigator !== 'undefined' && navigator.onLine === false) || (xhr && xhr.status === 0);
                    if (offline) {
                        // Antrean offline tidak bisa menampilkan dialog, jadi
                        // peringatan kehadiran tidak dapat diakui di sini.
                        // Presensi tetap disimpan (catatannya yang penting —
                        // status & verifikasinya masih diputuskan server),
                        // dan Outbox.flush() di bawah tidak lagi mengaku
                        // "sukses" bila server menolak.
                        data.confirm = 1;
                        if (Outbox.enqueue(url, data)) {
                            throw { code: 'QUEUED', msg: 'Koneksi terputus. Presensi tersimpan di HP dan akan dikirim otomatis saat online.' };
                        }
                    }
                    const m = (body && body.message) || 'Server tidak merespons. Periksa koneksi internet Anda, lalu ulangi.';
                    throw { code: 'SERVER', msg: m };
                }
            }

            // Acknowledgement: server menahan absen guru dengan alpha >= 3 hari
            // berturut-turut / 3 / 7 / 10 hari dan membalas HTTP 200 dengan
            // status false + require_confirm. Selama submitStage selalu
            // mengirim confirm:1, peringatan itu tidak pernah dilihat guru —
            // dan absen >= 10 hari berubah jadi PENDING_VERIFICATION diam-diam.
            for (let ulangi = 0; ulangi < 3; ulangi++) {
                if (res && !res.status && res.data && res.data.require_teguran_ack) {
                    const okAck = await showTeguranModal(res.data.letters || []);
                    if (!okAck) throw { code: 'TEGURAN', msg: 'Konfirmasi surat teguran dibatalkan.' };
                    res = await kirim();
                    continue;
                }
                if (perluAck(res)) {
                    const lanjut = await confirmPeringatanAbsen(res.message);
                    if (!lanjut) throw { code: 'BATAL', msg: 'Absen dibatalkan — peringatan belum Anda akui.' };
                    data.confirm = 1;
                    res = await kirim();
                    continue;
                }
                break;
            }

            if (res && !res.status && res.data && ((Array.isArray(res.data.sesi_belum_dijurnal) && res.data.sesi_belum_dijurnal.length > 0)
                    || (Array.isArray(res.data.sesi_menunggu_validasi) && res.data.sesi_menunggu_validasi.length > 0))) {
                throw { code: 'JURNAL', msg: (res.message || 'Jurnal mengajar belum lengkap.'), data: res.data };
            }
            if (!(res && res.status)) throw { code: 'SERVER', msg: (res && res.message) || 'Presensi belum tersimpan. Silakan ulangi beberapa saat lagi.' };
            if ($('facescan-modal').classList.contains('hidden')) return;
            tampilSukses(res, {
                masuk: S.target === 'MASUK',
                dinas: mode.is_dinas === 1,
                wfh: mode.is_wfh === 1,
                offline: /offline/i.test(String(res.message || '')),
                lokasi: S.locName
            });
        }

        // Struk keberhasilan. Server sudah mengirim is_late / telat_menit /
        // status_pulang / pulang_cepat_menit / sapaan / nama_depan, tapi modal
        // FaceScan dulu membuang semuanya dan hanya menulis "Absen Masuk
        // Berhasil!" — guru tidak tahu ia tercatat telat sampai membuka rekap.
        function tampilSukses(res, ctx) {
            setProgress(100);
            $('facescan-modal').dataset.state = 'success';
            aturVisibilitas('success');
            const d = (res && res.data) || {};
            const menit = Math.max(0, parseInt(ctx.masuk ? d.telat_menit : d.pulang_cepat_menit, 10) || 0);
            const perluVerif = String(d.status_masuk || '').toUpperCase() === 'PENDING_VERIFICATION';
            const bukanMode = !ctx.dinas && !ctx.wfh;
            const telat = ctx.masuk && bukanMode && (d.is_late === true || menit > 0);
            const cepat = !ctx.masuk && bukanMode && (String(d.status_pulang || '').toUpperCase() === 'EARLY' || menit > 0);
            // Izin pulang awal belum final: denda ditahan sampai admin memutuskan.
            const izinPending = !ctx.masuk && d.izin_pulang_pending === true;
            // Status dinas / WFH pulang dibaca server dari catatan absen masuk,
            // jadi ctx.wfh selalu 0 di sini — pakai status_pulang dari server.
            const wfhPulang = !ctx.masuk && String(d.status_pulang || '').toUpperCase() === 'WFH';

            let ton = 'ok', teks = ctx.masuk ? 'Tepat Waktu' : 'Pulang Tepat Waktu';
            // Kalimat yang dibacakan. Default = judul struk, tapi untuk hasil
            // 'info' membacakan "berhasil" saat layarnya bilang "menunggu
            // verifikasi" justru membingungkan, jadi ucapannya ikut menyesuaikan.
            let ucapan = ctx.masuk ? 'Absen Masuk Berhasil' : 'Absen Pulang Berhasil';
            if (ctx.dinas) { ton = 'info'; teks = 'Tugas Luar · Menunggu Verifikasi'; ucapan = 'Pengajuan tugas luar terkirim, menunggu verifikasi admin'; }
            else if (ctx.wfh) { ton = 'info'; teks = 'WFH Tercatat'; ucapan = 'Absen WFH tercatat'; }
            else if (wfhPulang) { ton = 'info'; teks = 'Pulang WFH'; ucapan = 'Absen pulang WFH tercatat'; }
            else if (izinPending) { ton = 'info'; teks = 'Pulang Awal · Menunggu Verifikasi'; ucapan = 'Izin pulang awal terkirim, menunggu verifikasi admin'; }
            else if (perluVerif) { ton = 'info'; teks = 'Menunggu Verifikasi Admin'; ucapan = 'Presensi tercatat, menunggu verifikasi admin'; }
            else if (telat) { ton = 'warn'; teks = 'Terlambat ' + menit + ' Menit'; }
            else if (cepat) { ton = 'warn'; teks = 'Pulang ' + menit + ' Menit Lebih Awal'; }
            else if (ctx.offline) { ton = 'info'; teks = 'Tersimpan Offline'; ucapan = 'Presensi tersimpan, akan terkirim saat jaringan pulih'; }

            $('facescan-success-title').textContent = ctx.masuk ? 'Absen Masuk Berhasil' : 'Absen Pulang Berhasil';

            const pill = $('facescan-success-pill');
            pill.dataset.state = ton;
            pill.textContent = '';
            const ikonPill = document.createElement('i');
            ikonPill.className = 'bi ' + (ton === 'warn' ? 'bi-exclamation-circle-fill'
                : (ton === 'info' ? 'bi-info-circle-fill' : 'bi-check-circle-fill'));
            const teksPill = document.createElement('span');
            teksPill.textContent = teks;
            pill.appendChild(ikonPill);
            pill.appendChild(teksPill);

            const ic = $('facescan-success-icon');
            ic.className = 'rounded-full flex items-center justify-center text-white animate-[facescanPop_.4s_cubic-bezier(.34,1.56,.64,1)_forwards] motion-reduce:animate-none '
                + (ton === 'warn' ? 'bg-amber-500' : (ton === 'info' ? 'bg-sky-500' : 'bg-emerald-500'));

            const nama = [d.sapaan, d.nama_depan].filter(Boolean).join(' ').trim();
            let catatan = '';
            if (nama) {
                if (telat) catatan = 'Catat, ' + nama + ' — terlambat ' + menit + ' menit. Besok lebih awal, ya.';
                else if (cepat) catatan = 'Catat, ' + nama + ' — pulang ' + menit + ' menit lebih awal.';
                else catatan = 'Terima kasih, ' + nama + '. ' + (ctx.masuk ? 'Selamat bertugas.' : 'Hati-hati di jalan.');
            } else if (ctx.dinas) {
                catatan = 'Pengajuan tugas luar Anda dikirim ke admin untuk diverifikasi.';
            } else if (izinPending) {
                catatan = 'Izin pulang awal Anda tercatat dan menunggu verifikasi admin.';
            } else if (perluVerif) {
                catatan = 'Presensi Anda tercatat dan menunggu verifikasi admin.';
            }
            $('facescan-success-note').textContent = catatan;

            const baris = [['Pukul', witaHM() + ' WITA']];
            if (ctx.lokasi) baris.push(['Lokasi', ctx.lokasi]);
            const kotak = $('facescan-success-meta');
            kotak.textContent = '';
            baris.forEach(function (b) {
                const p = document.createElement('div');
                const ikon = document.createElement('i');
                ikon.className = 'bi ' + (b[0] === 'Pukul' ? 'bi-clock' : 'bi-geo-alt');
                const label = document.createElement('span');
                label.textContent = b[0] + ' ';
                const nilai = document.createElement('b');
                nilai.textContent = b[1];
                p.appendChild(ikon); p.appendChild(label); p.appendChild(nilai);
                kotak.appendChild(p);
            });

            $('facescan-success').classList.remove('hidden');
            setStatus('Berhasil', true);
            setHint(ton === 'warn' ? 'Presensi tersimpan — lihat statusnya di atas.' : 'Presensi tersimpan.');

            bunyi(ctx.masuk ? 'masuk' : 'pulang');
            if (ton === 'warn') setTimeout(() => bunyi('catatan'), 540);
            // Bacakan hasil setelah nada bel selesai agar tidak bertumpuk.
            ucapHasil(ucapan, ton === 'warn' ? 900 : 720);
            if (ton === 'ok' && typeof confetti === 'function') {
                try { confetti({ particleCount: 80, spread: 70, origin: { y: 0.6 } }); } catch (e) {}
            }
            if (S.dwellTimer) clearTimeout(S.dwellTimer);
            S.dwellTimer = setTimeout(() => { selesai(); }, 6000);
        }

        // Tutup struk lalu muat ulang agar kartu hari ini ikut diperbarui.
        function selesai() {
            if (S.sudahMuatUlang) return;
            S.sudahMuatUlang = true;
            if (S.dwellTimer) { clearTimeout(S.dwellTimer); S.dwellTimer = null; }
            closeModal();
            location.reload();
        }

        async function start() {
            if (S.busy) return;
            S.busy = true;
            resetUI();
            setStatus('Memulai pemindaian...'); setProgress(4);
            try {
                await gpsStage();
                await faceStage();
                await submitStage();
            } catch (e) {
                tanganiGagal(e);
            } finally {
                S.busy = false;
            }
        }

        // Satu tempat untuk semua kegagalan alur absen, dipakai jalur pindai
        // biasa maupun kirim ulang pulang awal.
        function tanganiGagal(e) {
            stopStream();
            const err = (e && e.msg) ? e : { code: 'UNKNOWN', msg: String((e && e.message) || e) };
            if (err.code === 'QUEUED') {
                showError(rapikanPesan(err.msg), false, 'QUEUED');
                setProgress(0);
                bunyi('catatan');
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Tersimpan di Perangkat',
                        text: 'Belum terkirim karena tidak ada koneksi. Jangan tutup aplikasi ini — presensi akan terkirim otomatis begitu online kembali.',
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#2563eb'
                    });
                }
            } else if (err.code === 'JURNAL') {
                bunyi('peringatan');
                closeModal();
                showJurnalGate(err.data || err.sessions || []);
                setProgress(0);
            } else if (err.code === 'BATAL' || err.code === 'TEGURAN') {
                // Guru membatalkan sendiri (tidak mengakui peringatan /
                // menutup modal teguran): ini bukan kegagalan sistem —
                // jangan tampilkan bingkai merah "Gagal memindai" yang
                // membuatnya mengira absensi error.
                closeModal();
                bunyi('tik');
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Absen Belum Dikirim',
                        text: err.msg + ' Ketuk tombol Absen lagi bila ingin melanjutkan.',
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#2563eb'
                    });
                }
            } else {
                tampilkanPenolakan(err);
            }
        }

        let scrollLocked = false;
        let hideTimer = null;
        function lockBody() {
            if (scrollLocked) return;
            scrollLocked = true;
            document.documentElement.style.overflow = 'hidden';
            document.body.style.overflow = 'hidden';
        }
        function unlockBody() {
            if (!scrollLocked) return;
            scrollLocked = false;
            document.documentElement.style.overflow = '';
            document.body.style.overflow = '';
        }
        function openModal() {
            const m = $('facescan-modal');
            if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
            lockBody();
            m.classList.remove('hidden');
            m.classList.add('flex');
            requestAnimationFrame(() => requestAnimationFrame(() => {
                m.classList.remove('opacity-0');
                m.classList.add('opacity-100');
                const c = $('facescan-cancel');
                if (c) c.focus({ preventScroll: true });
            }));
            requestAnimationFrame(() => {
                const card = $('facescan-modal-card');
                card.classList.remove('translate-y-6');
                card.classList.add('translate-y-0');
            });
        }
        function closeModal() {
            const m = $('facescan-modal');
            stopStream();
            unlockBody();
            m.classList.remove('opacity-100');
            m.classList.add('opacity-0');
            const card = $('facescan-modal-card');
            card.classList.add('translate-y-6');
            card.classList.remove('translate-y-0');
            if (hideTimer) clearTimeout(hideTimer);
            hideTimer = setTimeout(() => {
                hideTimer = null;
                m.classList.add('hidden');
                m.classList.remove('flex');
            }, 300);
        }
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (window.Swal && Swal.isVisible && Swal.isVisible()) return;
            if (!$('facescan-modal').classList.contains('hidden')) {
                e.preventDefault();
                if ($('facescan-modal').dataset.state === 'success') selesai();
                else closeModal();
            }
        });

        async function open() {
            if (TARGET0 === 'DONE') {
                Swal.fire({ icon: 'info', title: 'Selesai', text: 'Anda sudah menyelesaikan absensi hari ini.' });
                return;
            }
            S.target = TARGET0;
            resetUI();
            openModal();
            setStatus('Menyiapkan...');
            const okT = await teguranGate();
            if (!okT) { closeModal(); return; }
            if (IS_HOLIDAY && S.target === 'MASUK') {
                const c = await Swal.fire({
                    title: 'Konfirmasi Hari Libur',
                    html: '<p>' + HOLIDAY_REASON + '</p><small style="color:#64748b;">Yakin tetap absen?</small>',
                    icon: 'question', showCancelButton: true,
                    confirmButtonColor: '#f59e0b', confirmButtonText: 'Ya, Lanjutkan', cancelButtonText: 'Batal'
                });
                if (!c.isConfirmed) { closeModal(); return; }
            }
            applyTargetBadge();
            start();
        }

        // Alihkan tombol Absen (aplikasi & navbar) ke modal FaceScan
        document.addEventListener('click', function (e) {
            const trigger = e.target.closest('#btn-absen, #nav-btn-absen');
            if (!trigger) return;
            e.preventDefault();
            open();
        });

        // Coba kirim antrean offline saat halaman dibuka
        try { Outbox.flush(); } catch (e) {}
        sinkronTombolSuara();

        return {
            open: open,
            close: closeModal,
            selesai: selesai,
            restart: () => { if (!S.busy) start(); },
            toggleSound: toggleSuara,
            legacy: () => { bukaModePanel(); }
        };
    })();
</script>

<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('presensiPage', (config) => ({
        tab: 'home',
        menuOpen: false,
        clock: config.clock,
        dateLabel: '',
        qrEvents: [],
        ranking: [],
        rankingState: 'loading',
        detail: {
            user_id: 0,
            nama: '---',
            username: '',
            avatar: '',
            score: '0.0',
            hadir: 0,
            hadirReguler: 0,
            hadirDinas: 0,
            ontime: 0,
            late: 0,
            menit: 0,
            awal: 0,
            akhir: 0
        },
        denda: {
            bulanIni: '0',
            total: '0',
            dibayar: '0',
            cash: '0',
            poin: '0',
            saldo: '0',
            saldoRaw: 0,
            sisa: '0'
        },
        ptrStartY: null,
        clockTimer: null,

        init() {
            this.tickClock();
            this.clockTimer = setInterval(() => this.tickClock(), 1000);
            this.loadQrEvents();
        },

        destroy() {
            if (this.clockTimer) clearInterval(this.clockTimer);
        },

        get baseUrl() {
            return (config.baseUrl || '').replace(/\/+$/, '');
        },

        get jsonHeaders() {
            return { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        },

        formatAngka(value) {
            return parseInt(value || 0, 10).toLocaleString('id-ID');
        },

        tickClock() {
            if (typeof witaNow !== 'function') {
                return;
            }

            const now = witaNow();

            this.clock = now.toLocaleTimeString('id-ID', { hour12: false });
            this.dateLabel = now.toLocaleDateString('id-ID', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric'
            });
        },

        toggleMenu() {
            this.menuOpen = !this.menuOpen;
        },

        openTab(tab) {
            const target = (tab === 'home' || tab === 'timeline') ? 'home' : tab;
            const baruDibuka = this.tab !== target;

            this.menuOpen = false;
            this.tab = target;

            if (baruDibuka) {
                if (typeof AbsensiApp !== 'undefined') {
                    if (target === 'history') AbsensiApp.loadHistory();
                    if (target === 'koreksi') AbsensiApp.loadKoreksiData();
                }

                if (target === 'ranking') {
                    this.loadRanking();
                }
            }

            this.syncNav(target);

            if (baruDibuka && target !== 'home') {
                this.$nextTick(() => {
                    const pane = document.getElementById('content-' + target);
                    if (pane) pane.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            } else if (baruDibuka || target === 'home') {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        },

        syncNav(tab) {
            document.querySelectorAll('.nav-item').forEach((el) => el.classList.remove('active'));

            if (tab === 'home' || tab === 'timeline') {
                const firstNav = document.querySelector('.bottom-nav .nav-item');
                if (firstNav) firstNav.classList.add('active');
            } else {
                const navMatch = document.querySelector(`.bottom-nav .nav-item[data-tab="${tab}"]`);
                const navAbsen = document.getElementById('nav-btn-absen');

                if (navMatch) {
                    navMatch.classList.add('active');
                } else if (navAbsen) {
                    navAbsen.classList.add('active');
                }
            }
        },

        ptrStart(event) {
            this.ptrStartY = window.scrollY === 0 ? event.touches[0].pageY : null;
        },

        ptrEnd(event) {
            const startY = this.ptrStartY;
            this.ptrStartY = null;

            if (startY === null || window.scrollY !== 0) {
                return;
            }

            const faceModal = document.getElementById('facescan-modal');
            const modalOpen = faceModal ? !faceModal.classList.contains('hidden') : false;

            if (event.changedTouches[0].pageY > startY + 100 && !modalOpen) {
                if (typeof haptic === 'function') haptic();
                location.reload();
            }
        },

        qrEventUrl(ev) {
            return this.baseUrl + '/qr/' + encodeURIComponent(ev.current_token || '');
        },

        qrEventMeta(ev) {
            const jam = (ev.jam_mulai || '').slice(0, 5) + '–' + (ev.jam_selesai || '').slice(0, 5);
            const lok = ev.lokasi ? ' · ' + ev.lokasi : '';

            return jam + lok + ' · Masuk / Pulang';
        },

        async loadQrEvents() {
            try {
                const response = await fetch(this.baseUrl + '/presensi/qr-events', { headers: this.jsonHeaders });

                if (!response.ok) {
                    return;
                }

                const res = await response.json();

                if (res && res.status && Array.isArray(res.data)) {
                    this.qrEvents = res.data;
                }
            } catch (e) {}
        },

        rankRing(idx) {
            if (idx === 0) return 'ring-2 ring-amber-400';
            if (idx === 1) return 'ring-2 ring-slate-300';
            if (idx === 2) return 'ring-2 ring-orange-400';

            return '';
        },

        async loadRanking() {
            this.rankingState = 'loading';

            try {
                const response = await fetch(this.baseUrl + '/presensi/ranking', { headers: this.jsonHeaders });

                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }

                const res = await response.json();

                if (!res || !res.status || !Array.isArray(res.data)) {
                    throw new Error('Respons tidak valid');
                }

                this.ranking = res.data;
                this.rankingState = res.data.length ? 'ready' : 'empty';
            } catch (e) {
                this.rankingState = 'error';
            }
        },

        showRankingDetail(idx) {
            const r = this.ranking[idx];
            if (!r) return;

            const totalHadir = parseInt(r.total_hadir || 0, 10);
            const hadirDinas = parseInt(r.hadir_dinas || 0, 10);
            const hadirReguler = (r.hadir_reguler !== undefined)
                ? parseInt(r.hadir_reguler || 0, 10)
                : Math.max(0, totalHadir - hadirDinas);

            const totalYtd = parseInt(r.total_denda_ytd !== undefined ? r.total_denda_ytd : 0, 10);
            const dibayar = parseInt(r.total_dibayar_ytd !== undefined ? r.total_dibayar_ytd : 0, 10);
            const cash = parseInt(r.dibayar_cash_ytd !== undefined ? r.dibayar_cash_ytd : 0, 10);
            const poin = parseInt(r.dibayar_poin_ytd !== undefined ? r.dibayar_poin_ytd : 0, 10);
            const saldo = parseInt(r.dibayar_saldo_ytd !== undefined ? r.dibayar_saldo_ytd : 0, 10);
            const sisa = parseInt(r.sisa_denda_ytd !== undefined ? r.sisa_denda_ytd : Math.max(0, totalYtd - dibayar), 10);

            this.detail = {
                user_id: parseInt(r.user_id || 0, 10),
                nama: r.nama,
                username: r.username,
                avatar: r.avatar,
                score: Number(r.score).toFixed(1),
                hadir: totalHadir,
                hadirReguler: hadirReguler,
                hadirDinas: hadirDinas,
                ontime: r.ontime || 0,
                late: r.late || 0,
                menit: r.total_telat_menit || 0,
                awal: r.total_datang_awal || 0,
                akhir: r.total_pulang_akhir || 0
            };

            this.denda = {
                bulanIni: this.formatAngka(r.total_denda),
                total: this.formatAngka(totalYtd),
                dibayar: this.formatAngka(dibayar),
                cash: this.formatAngka(cash),
                poin: this.formatAngka(poin),
                saldo: this.formatAngka(saldo),
                saldoRaw: saldo,
                sisa: this.formatAngka(sisa)
            };

            twModalShow('#rankingDetailModal');

            fetch(this.baseUrl + '/presensi/denda-ytd?user_id=' + encodeURIComponent(r.user_id), { headers: this.jsonHeaders })
                .then((response) => (response.ok ? response.json() : null))
                .then((res) => {
                    if (!res || !res.status || !res.data) {
                        return;
                    }

                    const data = res.data;
                    const saldoBaru = parseInt(data.dibayar_saldo || 0, 10);

                    if (data.denda_bulan_ini !== undefined) {
                        this.denda.bulanIni = this.formatAngka(data.denda_bulan_ini);
                    }

                    this.denda.total = this.formatAngka(data.total_denda_ytd);
                    this.denda.dibayar = this.formatAngka(data.total_dibayar);
                    this.denda.cash = this.formatAngka(data.dibayar_cash);
                    this.denda.poin = this.formatAngka(data.dibayar_poin);
                    this.denda.saldo = this.formatAngka(saldoBaru);
                    this.denda.saldoRaw = saldoBaru;
                    this.denda.sisa = this.formatAngka(data.sisa_denda);
                })
                .catch(() => {});
        }
    }));
});
</script>
@endsection
