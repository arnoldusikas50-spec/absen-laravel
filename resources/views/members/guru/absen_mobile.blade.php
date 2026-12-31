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

@vite('resources/css/pages/absen-mobile.css')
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
        <a class="action-item" href="{{ url('presensi/scan' . (auth()->id() ? '?h=' . \App\Http\Controllers\Guru\PresensiSiswaQrController::generateHash((int) auth()->id()) : '')) }}">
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
            <a class="action-item" href="{{ url('presensi/jurnal') }}">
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
            <a class="action-item" href="{{ url('presensi/piket') }}">
                <span class="action-icon icon-piket">
                    <i class="bi bi-people-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Piket</span>
            </a>
            <a class="action-item" href="{{ url('presensi/reward') }}">
                <span class="action-icon icon-poin">
                    <i class="bi bi-award-fill" aria-hidden="true"></i>
                </span>
                <span class="action-label">Poin</span>
            </a>
            <a class="action-item" href="{{ url('presensi/lembur') }}">
                <span class="action-icon icon-lembur">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                </span>
                <span class="action-label">Lembur</span>
            </a>
            <a class="action-item" href="{{ url('presensi/kalender') }}">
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
        @include('members.guru.partials.absen-mobile.content-timeline')

        @include('members.guru.partials.absen-mobile.content-izin')

        @include('members.guru.partials.absen-mobile.content-history')

        @include('members.guru.partials.absen-mobile.content-koreksi')

        @include('members.guru.partials.absen-mobile.content-ranking')

        @include('members.guru.partials.absen-mobile.ranking-detail-modal')
        @include('members.guru.partials.absen-mobile.facescan-modal')
        @include('members.guru.partials.absen-mobile.teacher-qr-modal')
        @include('members.guru.partials.absen-mobile.rekap-modal')
    </div>
@endsection

@section('scripts')
{{-- face-api.min.js (648 KB) dimuat malas oleh ensureModels() hanya saat Absen diklik,
     agar halaman utama ringan dan tidak membebani RAM HP low-end. --}}
@vite('resources/js/pages/absen-mobile.js')
@include('members.guru.partials.absen-mobile.script-qr-rekap')
@include('members.guru.partials.absen-mobile.script-main')
@include('members.guru.partials.absen-mobile.script-tabs')
@endsection
