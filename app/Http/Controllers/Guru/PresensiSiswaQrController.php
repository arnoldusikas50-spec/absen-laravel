<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\HandlesKioskSession;
use App\Http\Controllers\Guru\Concerns\PresensiSiswaQrAuthorizationHelpers;
use App\Http\Controllers\Guru\Concerns\PresensiSiswaQrScanHelpers;
use App\Http\Controllers\Guru\Concerns\ProcessesAttendanceScan;
use App\Models\DashboardModel;
use App\Models\SiswaPresensiModel;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PresensiSiswaQr
 * ─────────────────────────────────────────────────────────────────────────────
 * Mengelola absensi masuk/keluar siswa menggunakan QR Code Scanner (kamera).
 *
 * QR Card siswa dikodekan sebagai NIS atau NISN siswa.
 * Alur scan:
 *   1. Guru membuka /guru/presensi-siswa
 *   2. Kamera scan QR Code → nilai QR dikirim ke POST /guru/presensi-siswa/scan
 *   3. Controller cari siswa berdasarkan NIS/NISN, simpan check-in/check-out
 *   4. Response JSON dikembalikan untuk ditampilkan di UI
 */
class PresensiSiswaQrController extends BaseController
{
    use HandlesKioskSession;
    use PresensiSiswaQrAuthorizationHelpers;
    use PresensiSiswaQrScanHelpers;
    use ProcessesAttendanceScan;

    protected DashboardModel $dashModel;

    protected SiswaPresensiModel $presensiModel;

    /** Cookie penanda perangkat kiosk yang sudah mendaftar dengan token. */
    private const KIOSK_GATE_COOKIE = 'qr_kiosk_gate';

    /**
     * Cache daftar perangkat kiosk per INSTANCE controller (per request).
     * Sengaja bukan static variable: static bertahan lintas-request dalam
     * satu proses PHP dan terbukti mencemari hasil antar-request di test
     * runner (dan berbahaya di Octane/RoadRunner kelak).
     *
     * @var array<int, \stdClass>|null
     */
    private ?array $perangkatCache = null;

    /**
     * Waktu scan dari antrean offline klien (unix timestamp) yang lolos
     * validasi ±10 menit saat scanQr dipanggil; null berarti pakai waktu
     * server. Di-set hanya di scanQr dan dibaca jalur pemrosesannya.
     */
    private ?int $waktuScanKlien = null;

    public function __construct()
    {
        parent::__construct();
        $this->dashModel = new DashboardModel;
        $this->presensiModel = new SiswaPresensiModel;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // OTORISASI & KEAMANAN HASH URL
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Helper pemetaan nama hari Indonesia
     */
    public static function getHariIndo(string $day): string
    {
        $map = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ];

        return $map[$day] ?? $day;
    }

    /**
     * Generate security hash untuk URL presensi siswa (valid per user per hari).
     * 32 hex chars (128-bit). Link lama 16-char tetap diterima saat validasi.
     */
    public static function generateHash(int $userId, ?string $date = null): string
    {
        $date = $date ?: date('Y-m-d');
        $key = static::strVal(config('app.key'));
        if ($key === '') {
            // Fail-closed: tanpa APP_KEY hash hanya bergantung pada userId
            // yang sekuensial sehingga bisa diforgi siapa pun. Jangan
            // pernah fallback ke salt konstanta yang tertulis di repo.
            Log::critical('[PresensiSiswaQr] APP_KEY kosong — hash presensi siswa tidak dapat dibuat.');

            return '';
        }
        $salt = 'Asia/Makassar'.$key;

        return substr(hash_hmac('sha256', "presensi-siswa:{$userId}:{$date}", $salt), 0, 32);
    }

    /**
     * Validasi security hash — hanya untuk hari ini.
     * Toleransi hari kemarin (jendela replay 24+ jam) dihapus: halaman yang
     * dibuka melewati tengah malam akan di-redirect dan menerima hash baru.
     * Terima format baru 32-char dan legacy 16-char (prefix) selama transisi.
     */
    public static function isValidHash(?string $hash, int $userId): bool
    {
        $hash = trim(static::strVal($hash ?? ''));
        if ($hash === '' || strlen(static::strVal($hash)) < 8 || strlen(static::strVal($hash)) > 64) {
            return false;
        }
        $expected = self::generateHash($userId);
        if (hash_equals($expected, $hash)) {
            return true;
        }
        // Legacy 16-char: prefix dari hash baru, hanya bila panjangnya tepat 16.
        if (strlen(static::strVal($hash)) === 16 && hash_equals(substr(static::strVal($expected), 0, 16), $hash)) {
            return true;
        }

        return false;
    }

    /**
     * Periksa apakah pengguna yang login adalah Admin, Kepala Sekolah, Guru Piket, atau Wali Kelas
     * Mengembalikan array dengan info otorisasi.
     * Wali kelas hanya diberi akses terbatas pada kelas perwaliannya (wali_kelas = [id_kelas...]).
     *
     * @return array{authorized: bool, is_admin: bool, is_kepsek: bool, is_piket: bool, is_wali: bool, wali_kelas: array<int, int>, user: ?User, guru: ?\stdClass, reason: string, message: string}
     */
    public function index(?int $idKelas = null): mixed
    {
        // 1. Otorisasi: HANYA Admin, Kepala Sekolah, Guru Piket, dan Wali Kelas
        $auth = $this->checkAuthorization();
        if (! $auth['authorized']) {
            if ($auth['reason'] === 'unauthenticated') {
                return redirect()->to('auth')->with('error', $auth['message']);
            }
            $roleRaw = $this->authUserModel()?->role;
            $roleName = strtolower(trim((string) ($this->authUserModel()?->role_name ?? '')));
            $isGuruRole = $roleName !== '' ? $roleName === 'guru' : (int) ($roleRaw ?? 0) === 2;
            $target = $isGuruRole ? 'presensi' : 'dashboard';
            session()->flash('error', $auth['message']);

            return redirect()->to($target)->with('error', $auth['message']);
        }

        $user = $auth['user'];
        $isAdmin = $auth['is_admin'];
        $isKepsek = $auth['is_kepsek'];
        $isPiket = $auth['is_piket'];
        $isWali = $auth['is_wali'];
        $waliKelas = array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas']))));
        $guru = $auth['guru'];
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;

        // 1b. Wali kelas dikunci pada kelas perwaliannya — tolak / paksa scope sejak URL
        if ($isWali && ! empty($waliKelas)) {
            if ($selectedKelasId > 0 && ! in_array($selectedKelasId, $waliKelas, true)) {
                $selectedKelasId = $waliKelas[0];
                $params = $this->request->query();
                unset($params['h'], $params['token']);
                $params['h'] = self::generateHash(static::intVal($user?->id));

                return redirect()->to(url('guru/presensi-siswa/kelas/'.$selectedKelasId.'?'.http_build_query($params)));
            }
            if ($selectedKelasId <= 0) {
                $selectedKelasId = $waliKelas[0];
            }
        }

        // 2. Hash Pengaman pada URL
        $validHash = self::generateHash(static::intVal($user?->id));
        $urlHash = trim((string) ($this->request->query('h') ?? $this->request->query('token') ?? ''));

        // Jika hash belum ada di URL atau tidak cocok, redirect ke URL dengan hash resmi
        if (! self::isValidHash($urlHash, static::intVal($user?->id))) {
            $path = 'guru/presensi-siswa'.($selectedKelasId ? '/kelas/'.$selectedKelasId : '');
            $params = $this->request->query();
            unset($params['h'], $params['token']);
            $params['h'] = $validHash;

            return redirect()->to(url($path.'?'.http_build_query($params)));
        }

        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        // Nama guru pencatat / petugas
        $namaGuruRaw = $guru?->nama_guru;
        $firstNameRaw = $user?->first_name;
        $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? ($isAdmin ? 'Administrator' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'))));

        // Tanggal & kelas terpilih
        $tanggal = date('Y-m-d');
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        // Daftar kelas aktif untuk dropdown
        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        // Wali kelas hanya melihat kelas perwaliannya di dropdown
        if ($isWali && ! empty($waliKelas)) {
            $kelasList = collect($kelasList)->filter(static function ($k) use ($waliKelas) {
                return in_array(static::intVal($k->id_kelas ?? 0), $waliKelas, true);
            })->values();
        }

        $petugasLabel = $isAdmin ? 'Administrator' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'));
        $titleRole = $isAdmin ? 'Admin' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'));

        $data = [
            'user' => $user,
            'isLoggedIn' => true,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'judul' => 'Presensi Siswa QR Code',
            'subjudul' => 'Khusus Petugas Piket, Wali Kelas, Kepala Sekolah & Administrator',
            'title' => 'Presensi Siswa QR | '.$titleRole,
            'hash' => $validHash,
            'token' => $validHash,
            'scan_url' => url('guru/presensi-siswa/scan'),
            'history_url' => url('guru/presensi-siswa/history'),
            'is_admin' => $isAdmin,
            'is_kepsek' => $isKepsek,
            'is_piket' => $isPiket,
            'is_wali' => $isWali,
            'wali_kelas' => $waliKelas,
            'petugas_label' => $petugasLabel,
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        // Satu URL dua tampilan: desktop → versi kiosk, HP → versi mobile
        if (! $this->wantMobileView()) {
            $data['title'] = 'Scanner QR Siswa Desktop | '.($setting->nama_sekolah ?? 'Presensi & KBM');

            return view('admin.presensi.scanner_siswa_desktop', $data);
        }

        return view('members.guru.presensi_siswa_qr', $data);
    }

    /**
     * Deteksi perangkat mobile via User-Agent dan Client Hints.
     * Bisa dioverride paksa via ?view=desktop|mobile (misal untuk uji coba).
     */
    public function desktop(?int $idKelas = null): mixed
    {
        $isLoggedIn = $this->isLoggedIn();

        // ── Gerbang kiosk publik ─────────────────────────────────────────
        // Halaman ini dulu satu-satunya jalur publik yang TIDAK memeriksa
        // token: siapa pun bisa memuatnya dan melihat daftar kelas, statistik
        // kehadiran, dan identitas sekolah, walau scan & history sudah terkunci.
        // Perangkat yang sudah mendaftar terbawa cookie gerbang, jadi kiosk
        // tidak perlu mengetik token ulang tiap reload.
        $tokenKiosk = ($isLoggedIn && ! $this->inGroup('siswa')) ? '' : $this->tokenKioskDiset();
        $gateBaru = false;
        $isStaf = $isLoggedIn && ! $this->inGroup('siswa');
        $adaKredensial = ($tokenKiosk !== null && $tokenKiosk !== '') || (! $isStaf && $this->adaPerangkatKioskAktif());
        if (! $isStaf && ! $adaKredensial) {
            return $this->response->statusCode($tokenKiosk === null ? 503 : 403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                'judul' => 'Scanner Publik Belum Diaktifkan',
                'action' => $this->urlKiosk($idKelas),
                'pesan' => $tokenKiosk === null
                    ? 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.'
                    : 'Admin belum mengisi Token Kiosk QR (Pengaturan → Presensi) maupun token perangkat kiosk. Scanner publik sengaja dikunci sampai kredensial diisi.',
            ]));
        }
        if ($adaKredensial) {
            $tokenUrl = trim((string) ($this->request->query('k') ?? ''));
            if ($tokenUrl !== '' && (($tokenKiosk !== null && $tokenKiosk !== '' && hash_equals($tokenKiosk, $tokenUrl)) || $this->perangkatDariToken($tokenUrl) !== null)) {
                $gateBaru = true;
            } elseif (! $this->kioskGateLolos($tokenKiosk ?? '')) {
                return $this->response->statusCode(403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                    'judul' => 'Scanner QR Terkunci',
                    'action' => $this->urlKiosk($idKelas),
                    'pesan' => static::strVal(session()->get('kiosk_kunci_gagal')),
                ]));
            }
        }

        $user = $isLoggedIn ? $this->getUser() : null;
        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        // Nama petugas pencatat / admin
        $namaGuru = '';
        if ($user) {
            try {
                $db = DB::connection();
                $guruRow = $db->table('master_guru')
                    ->select('nama_guru')
                    ->where('id_user', $user->id)
                    ->first();
                $namaGuruRaw = $guruRow?->nama_guru;
                $firstNameRaw = $user->first_name;
                $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? 'Administrator');
            } catch (\Throwable $e) {
                $namaGuru = $user->first_name ?? 'Administrator';
            }
        } else {
            $namaGuru = 'Petugas Scanner (Kiosk)';
        }

        $tanggal = date('Y-m-d');
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;
        if ($selectedKelasId > 0) {
            try {
                $exists = DB::connection()->table('master_kelas')
                    ->where('id_kelas', $selectedKelasId)->count() > 0;
                if (! $exists) {
                    $selectedKelasId = 0;
                }
            } catch (\Throwable $e) {
                $selectedKelasId = 0;
            }
        }
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        // Daftar kelas aktif untuk filter dropdown
        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        // Jendela operasional scan untuk badge kiosk (ringan, best-effort)
        $qrWindow = null;
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $ar = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($ar && static::intVal($ar->qr_scan_aktif ?? 0) === 1) {
                    $qrWindow = substr(static::strVal($ar->qr_scan_mulai ?? '05:30:00'), 0, 5)
                        .'–'.substr(static::strVal($ar->qr_scan_selesai ?? '18:00:00'), 0, 5);
                }
            }
        } catch (\Throwable $e) {
        }

        $data = [
            'user' => $user,
            'isLoggedIn' => $isLoggedIn,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'qr_window' => $qrWindow,
            'judul' => 'Scanner QR Siswa (Desktop)',
            'subjudul' => 'Presensi Siswa QR Code & Barcode Scanner Desktop',
            'title' => 'Scanner QR Siswa Desktop | '.($setting->nama_sekolah ?? 'Presensi & KBM'),
            // Kiosk publik (/scanner): tanpa login & tanpa hash — samakan dengan
            // view desktop yang memakai endpoint scanner/* (tanpa otorisasi).
            'hash' => '',
            'token' => '',
            'scan_url' => url('scanner/scan'),
            'history_url' => url('scanner/history'),
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        // Satu URL dua tampilan: HP → versi mobile, desktop → versi kiosk
        if ($this->wantMobileView()) {
            $data['title'] = 'Scan QR Presensi Siswa | '.($setting->nama_sekolah ?? 'Presensi & KBM');
            // lewat helper lalu tempelkan sebagai body response.
            $response = $this->response->body(view('members.guru.presensi_siswa_qr', $data));
        } else {
            $response = $this->response->body(view('admin.presensi.scanner_siswa_desktop', $data));
        }

        if ($gateBaru) {
            // Token datang lewat URL sekali untuk mendaftarkan perangkat.
            // Halaman view membuang ?k= dari address bar (lihat skripnya),
            // jadi token tidak tertinggal di riwayat browser kiosk.
            $this->pasangKioskGate($response, is_scalar($this->request->query('k')) ? trim((string) $this->request->query('k')) : '');
        }

        return $response;
    }

    /**
     * HALAMAN KIOSK KHUSUS RFID / NFC (SISWA & GURU)
     * Didesain khusus untuk terminal / tablet kiosk RFID & USB reader tanpa kamera.
     */
    public function kioskRfid(?int $idKelas = null): mixed
    {
        $isLoggedIn = $this->isLoggedIn();

        $tokenKiosk = ($isLoggedIn && ! $this->inGroup('siswa')) ? '' : $this->tokenKioskDiset();
        $gateBaru = false;
        $isStaf = $isLoggedIn && ! $this->inGroup('siswa');
        $adaKredensial = ($tokenKiosk !== null && $tokenKiosk !== '') || (! $isStaf && $this->adaPerangkatKioskAktif());
        if (! $isStaf && ! $adaKredensial) {
            return $this->response->statusCode($tokenKiosk === null ? 503 : 403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                'judul' => 'Kiosk RFID / NFC Belum Diaktifkan',
                'action' => $this->urlKiosk($idKelas),
                'pesan' => $tokenKiosk === null
                    ? 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.'
                    : 'Admin belum mengisi Token Kiosk QR (Pengaturan → Presensi) maupun token perangkat kiosk. Kiosk publik sengaja dikunci sampai kredensial diisi.',
            ]));
        }
        if ($adaKredensial) {
            $tokenUrl = trim((string) ($this->request->query('k') ?? ''));
            if ($tokenUrl !== '' && (($tokenKiosk !== null && $tokenKiosk !== '' && hash_equals($tokenKiosk, $tokenUrl)) || $this->perangkatDariToken($tokenUrl) !== null)) {
                $gateBaru = true;
            } elseif (! $this->kioskGateLolos($tokenKiosk ?? '')) {
                return $this->response->statusCode(403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                    'judul' => 'Kiosk RFID / NFC Terkunci',
                    'action' => $this->urlKiosk($idKelas),
                    'pesan' => static::strVal(session()->get('kiosk_kunci_gagal')),
                ]));
            }
        }

        $user = $isLoggedIn ? $this->getUser() : null;
        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $namaGuru = '';
        if ($user) {
            try {
                $db = DB::connection();
                $guruRow = $db->table('master_guru')
                    ->select('nama_guru')
                    ->where('id_user', $user->id)
                    ->first();
                $namaGuruRaw = $guruRow?->nama_guru;
                $firstNameRaw = $user->first_name;
                $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? 'Administrator');
            } catch (\Throwable $e) {
                $namaGuru = $user->first_name ?? 'Administrator';
            }
        } else {
            $namaGuru = 'Terminal Kiosk RFID';
        }

        $tanggal = date('Y-m-d');
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;
        if ($selectedKelasId > 0) {
            try {
                $exists = DB::connection()->table('master_kelas')
                    ->where('id_kelas', $selectedKelasId)->count() > 0;
                if (! $exists) {
                    $selectedKelasId = 0;
                }
            } catch (\Throwable $e) {
                $selectedKelasId = 0;
            }
        }
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        $qrWindow = null;
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $ar = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($ar && static::intVal($ar->qr_scan_aktif ?? 0) === 1) {
                    $qrWindow = substr(static::strVal($ar->qr_scan_mulai ?? '05:30:00'), 0, 5)
                        .'–'.substr(static::strVal($ar->qr_scan_selesai ?? '18:00:00'), 0, 5);
                }
            }
        } catch (\Throwable $e) {
        }

        $data = [
            'user' => $user,
            'isLoggedIn' => $isLoggedIn,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'qr_window' => $qrWindow,
            'judul' => 'Kiosk Presensi RFID & NFC',
            'subjudul' => 'Terminal Presensi Mandiri Kartu RFID & NFC Siswa & Guru',
            'title' => 'Kiosk RFID & NFC | '.($setting->nama_sekolah ?? 'Presensi'),
            'hash' => '',
            'token' => '',
            'scan_url' => url('scanner/scan'),
            'history_url' => url('scanner/history'),
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        $response = $this->response->body(view('admin.presensi.kiosk_rfid', $data));

        if ($gateBaru) {
            $this->pasangKioskGate($response, is_scalar($this->request->query('k')) ? trim((string) $this->request->query('k')) : '');
        }

        return $response;
    }

    /**
     * Pendaftaran perangkat kiosk lewat form di halaman terkunci.
     * Token dikirim sebagai POST supaya tidak tertinggal di riwayat URL.
     */
    public function unlockKiosk(?int $idKelas = null): mixed
    {
        $target = $this->urlKiosk($idKelas);
        $tokenKiosk = $this->tokenKioskDiset();

        if ($tokenKiosk === null) {
            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.');
        }
        if ($tokenKiosk === '' && ! $this->adaPerangkatKioskAktif()) {
            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Token kiosk belum diatur admin. Scanner publik belum dapat diaktifkan.');
        }

        $token = trim(static::strVal($this->request->input('k') ?? ''));
        $lolosShared = $tokenKiosk !== '' && hash_equals($tokenKiosk, $token);
        if ($token === '' || (! $lolosShared && $this->perangkatDariToken($token) === null)) {
            try {
                Log::warning('[PresensiSiswaQr] percobaan buka kunci kiosk gagal ip={ip}', [
                    'ip' => $this->request->ip(),
                ]);
            } catch (\Throwable $e) {
            }

            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Token tidak cocok. Periksa kembali dengan admin.');
        }

        $response = redirect()->to($target);
        $this->pasangKioskGate($response, $token);

        return $response;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Proses hasil scan QR
    // POST: qr_value, mode (masuk|keluar), id_kelas (opsional)
    // ─────────────────────────────────────────────────────────────────────────

    public function scanQr(): mixed
    {
        // Rate limit: kiosk bersama 1 IP — 240/menit (~4 scan/detik) agar antrean padat tak terblokir
        try {

            if ($this->throttleCheck('qrscan_'.md5((string) $this->request->ip()), 240, 60) === false) {
                return $this->response->statusCode(429)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Terlalu banyak scan. Tunggu sebentar lalu coba lagi.',
                ]);
            }
        } catch (\Throwable $e) {
            // Throttler tak tersedia (mis. kurang ekstensi) → lanjut tanpa batas
        }

        // Otorisasi & validasi hash jika dipanggil dari /guru/presensi-siswa atau /presensi-siswa
        $uriStr = request()->path();
        $auth = null;
        if (strpos($uriStr, 'presensi-siswa') !== false) {
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => $auth['message'],
                ]);
            }
            $hash = $this->requestHash();
            if (! self::isValidHash($hash, static::intVal($auth['user']?->id))) {
                try {
                    Log::warning('[PresensiSiswaQr::scanQr] hash invalid ip={ip} user={u}', ['ip' => $this->request->ip(), 'u' => static::intVal($auth['user']?->id)]);
                } catch (\Throwable $e) {
                }

                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => 'Token keamanan (hash) tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.',
                ]);
            }
        } elseif ($this->isLoggedIn()) {
            // User yang sudah login TIDAK boleh melewati gerbang hanya
            // karena punya sesi. Siswa ditolak eksplisit; staf wajib lolos
            // checkAuthorization() (admin/kepsek/piket/wali) — atau membawa
            // token kiosk perangkat yang sah (kiosk yang dioperasikan akun
            // staf). $auth terisi agar pembatasan wali kelas di bawah aktif
            // juga pada jalur publik.
            if ($this->inGroup('siswa')) {
                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Akun siswa tidak dapat mencatat presensi melalui scanner.',
                ]);
            }
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                $kioskMsg = $this->checkKioskToken();
                if ($kioskMsg !== null) {
                    return $this->response->statusCode(403)->json([
                        'status' => false, 'type' => 'error',
                        'message' => $auth['message'] !== '' ? $auth['message'] : $kioskMsg,
                    ]);
                }
                $auth = null; // lolos sebagai perangkat kiosk, bukan staf
            }
        } else {
            // Tamu (/scanner publik): wajib membawa token yang diatur admin.
            $kioskMsg = $this->checkKioskToken();
            if ($kioskMsg !== null) {
                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error', 'message' => $kioskMsg,
                ]);
            }
        }

        $rawQr = trim(static::strVal($this->request->input('qr_value') ?? ''));
        // Scanner kadang menambahkan newline/spasi — ambil token pertama saja.
        $rawQr = preg_split('/\s+/', $rawQr, 2)[0] ?? '';
        $qrValue = mb_substr(trim(static::strVal($rawQr)), 0, 50);
        $mode = strtolower(trim(static::strVal($this->request->input('mode') ?? 'masuk')));
        $idKelas = static::intVal($this->request->input('id_kelas') ?? 0);
        $this->waktuScanKlien = $this->validatedClientTimestamp();
        $tanggal = $this->waktuScanKlien !== null ? date('Y-m-d', $this->waktuScanKlien) : date('Y-m-d');

        // ── RFID ────────────────────────────────────────────────────────
        // RFID reader (USB keyboard wedge / Wiegand via ponte) mengirim
        // UID kartu sebagai rfid_value. Jika dikirim, gunakan sebagai
        // identifier utama dan abaikan qr_value.
        $rfidValue = trim(static::strVal($this->request->input('rfid_value') ?? ''));
        $rfidValue = preg_split('/\s+/', $rfidValue, 2)[0] ?? '';
        $useRfid = $rfidValue !== '';

        if ($useRfid) {
            // Nomor yang sama berlaku untuk semua perangkat: kartu RFID
            // (nomor_rfid), QR cetak, dan tembakan USB scanner diresolusi
            // dengan urutan lookup yang identik — nomor_rfid → NIS → NISN → id.
            $siswa = $this->findSiswaByRfid($rfidValue) ?? $this->findSiswaByQr($rfidValue);
            if ($siswa) {
                $metode = (! empty($siswa->nomor_rfid) && strcasecmp(trim(static::strVal($siswa->nomor_rfid)), $rfidValue) === 0)
                    ? 'rfid' : 'qr';
                // Validasi geofence & jam operasional sebelum proses siswa.
                $lat = static::floatVal($this->request->input('lat'));
                $lng = static::floatVal($this->request->input('lng'));
                $accuracy = static::floatVal($this->request->input('accuracy'));
                $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
                if (! $geoCheck['ok']) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
                }
                $scanLoc = ['lat' => $geoCheck['lat'], 'lng' => $geoCheck['lng'], 'akurasi' => $geoCheck['accuracy'], 'lokasi_id' => $geoCheck['lokasi_id']];

                if ($liburMsg = $this->isHariLibur($tanggal)) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
                }
                if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
                }

                $idGuru = $this->resolveGuruId();
                $db = DB::connection();
                $jam = $this->jamScan();

                // Lookup satu baris per siswa per hari.
                $existing = $db->table('presensi_siswa')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', $tanggal)
                    ->first();
                if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                    $idKelas = static::intVal($existing->id_kelas);
                }
                if ($idKelas <= 0) {
                    $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
                }
                if ($idKelas <= 0) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, 0),
                    ]);
                }

                if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                    ]);
                }

                if ($mode === 'masuk') {
                    if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                        return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                    }

                    return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $metode);
                }
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $metode);
            }

            // Fallback: cek guru/GTK dengan nomor yang sama (nomor_rfid → NIP → kode_guru → username).
            $guru = $this->findGuruByRfid($rfidValue) ?? $this->findGuruByQr($rfidValue);
            if ($guru) {
                $guruMetode = (! empty($guru->nomor_rfid) && strcasecmp(trim(static::strVal($guru->nomor_rfid)), $rfidValue) === 0)
                    ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, [
                    'lat' => static::floatVal($this->request->input('lat')),
                    'lng' => static::floatVal($this->request->input('lng')),
                    'akurasi' => static::floatVal($this->request->input('accuracy')),
                    'lokasi_id' => null,
                ], $guruMetode);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Nomor kartu tidak terdaftar. Tempel kartu RFID, tembak QR, atau ketik NIS yang sudah didaftarkan admin.',
            ]);
        }

        // ── Fingerprint (GEISA GX330 via HTTP Push) ───────────────────────
        // Mesin sidik jari mengirim UID/UserID sebagai fingerprint_uid
        // (atau user_id). Jika dikirim, gunakan sebagai identifier utama.
        $fpUid = trim(static::strVal($this->request->input('fingerprint_uid') ?? $this->request->input('user_id')));
        $fpUid = preg_split('/\s+/', $fpUid, 2)[0] ?? '';
        $useFp = $fpUid !== '';

        if ($useFp) {
            // Cari siswa berdasarkan fingerprint_uid terlebih dahulu.
            $siswa = $this->findSiswaByFingerprint($fpUid);
            if ($siswa) {
                // Validasi geofence & jam operasional sebelum proses siswa.
                $lat = static::floatVal($this->request->input('lat'));
                $lng = static::floatVal($this->request->input('lng'));
                $accuracy = static::floatVal($this->request->input('accuracy'));
                $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
                if (! $geoCheck['ok']) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
                }
                $scanLoc = ['lat' => $geoCheck['lat'], 'lng' => $geoCheck['lng'], 'akurasi' => $geoCheck['accuracy'], 'lokasi_id' => $geoCheck['lokasi_id']];

                if ($liburMsg = $this->isHariLibur($tanggal)) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
                }
                if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
                }

                $idGuru = $this->resolveGuruId();
                $db = DB::connection();
                $jam = $this->jamScan();

                // Lookup satu baris per siswa per hari.
                $existing = $db->table('presensi_siswa')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', $tanggal)
                    ->first();
                if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                    $idKelas = static::intVal($existing->id_kelas);
                }
                if ($idKelas <= 0) {
                    $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
                }
                if ($idKelas <= 0) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, 0),
                    ]);
                }

                if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                    ]);
                }

                if ($mode === 'masuk') {
                    if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                        return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                    }

                    return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc);
                }
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc);
            }

            // Fallback: cek guru/GTK berdasarkan fingerprint_uid.
            $guru = $this->findGuruByFingerprint($fpUid);
            if ($guru) {
                return $this->processGuruScan($guru, $mode, $tanggal, [
                    'lat' => static::floatVal($this->request->input('lat')),
                    'lng' => static::floatVal($this->request->input('lng')),
                    'akurasi' => static::floatVal($this->request->input('accuracy')),
                    'lokasi_id' => null,
                ]);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Sidik jari tidak terdaftar. Hubungi admin untuk pendaftaran UserID mesin.',
            ]);
        }

        if ($qrValue === '') {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => 'QR Code, NIS, atau kartu RFID kosong.']);
        }
        if (! in_array($mode, ['masuk', 'keluar'], true)) {
            return $this->response->statusCode(400)->json([
                'status' => false, 'type' => 'error',
                'message' => 'Mode tidak valid. Gunakan mode masuk atau keluar.',
            ]);
        }

        // ── GEOFENCE: koordinat perangkat pemindai (kiosk) wajib di area sekolah ──
        $lat = static::floatVal($this->request->input('lat'));
        $lng = static::floatVal($this->request->input('lng'));
        $accuracy = static::floatVal($this->request->input('accuracy'));
        $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
        if (! $geoCheck['ok']) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
        }
        $scanLat = $geoCheck['lat'];
        $scanLng = $geoCheck['lng'];
        $scanAcc = $geoCheck['accuracy'];
        $lokasiId = $geoCheck['lokasi_id'];

        // Tolak scan pada hari libur (konsisten dengan check-in manual)
        if ($liburMsg = $this->isHariLibur($tanggal)) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
        }

        // ── JAM OPERASIONAL: scan di luar jendela operasional qr_scan_* ditolak,
        // untuk kedua arah (masuk maupun pulang). Batasan jadwal (masuk & pulang)
        // mengikuti absen wajah dan dicek setelah siswa teridentifikasi (lihat
        // sebelum processCheckIn/CheckOut).
        if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
        }

        $scanLoc = ['lat' => $scanLat, 'lng' => $scanLng, 'akurasi' => $scanAcc, 'lokasi_id' => $lokasiId];

        // Wali kelas tidak boleh mencatat presensi guru/GTK via endpoint siswa.
        $isWaliScanner = ($auth && $auth['reason'] === 'wali_kelas');

        // 1. Cek prefix eksplisit guru (misal GURU:xxx atau GTK:xxx)
        $isExplicitGuru = (stripos($qrValue, 'GURU:') === 0 || stripos($qrValue, 'GTK:') === 0);
        if ($isExplicitGuru) {
            if ($isWaliScanner) {
                try {
                    Log::warning('[PresensiSiswaQr] wali scan guru ditolak ip={ip} qr={qr}', ['ip' => $this->request->ip(), 'qr' => self::maskQrForLog($qrValue)]);
                } catch (\Throwable $e) {
                }

                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Wali kelas hanya dapat mencatat siswa kelas perwaliannya.',
                ]);
            }
            $guru = $this->findGuruByQr($qrValue);
            if ($guru) {
                $guruSource = (! empty($guru->nomor_rfid) && $guru->nomor_rfid === $qrValue) ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, $scanLoc, $guruSource);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Guru tidak ditemukan. Pastikan QR Card Guru valid.',
            ]);
        }

        // 2. Cek siswa terlebih dahulu
        $siswa = $this->findSiswaByQr($qrValue);
        if (! $siswa) {
            // 3. Fallback: Cek apakah QR ini milik Guru/GTK (NIP, kode_guru, username)
            $guru = $this->findGuruByQr($qrValue);
            if ($guru) {
                if ($isWaliScanner) {
                    try {
                        Log::warning('[PresensiSiswaQr] wali scan guru ditolak ip={ip} qr={qr}', ['ip' => $this->request->ip(), 'qr' => self::maskQrForLog($qrValue)]);
                    } catch (\Throwable $e) {
                    }

                    return $this->response->statusCode(403)->json([
                        'status' => false, 'type' => 'error',
                        'message' => 'Wali kelas hanya dapat mencatat siswa kelas perwaliannya.',
                    ]);
                }
                $guruSource = (! empty($guru->nomor_rfid) && $guru->nomor_rfid === $qrValue) ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, $scanLoc, $guruSource);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Data tidak ditemukan. Pastikan QR Card Siswa atau Guru valid.',
            ]);
        }

        // Hanya siswa AKTIF (buku_induk.status = '1') boleh diabsen.
        // LULUS (2) / PINDAH (3) / KELUAR (4) ditolak di semua jalur scan.
        if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
            ]);
        }

        // Jika id_kelas tidak dikirim, coba ambil dari data kelas siswa
        if ($idKelas <= 0) {
            $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
        }
        if ($idKelas <= 0) {
            return $this->response->json([
                'status' => false,
                'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                'siswa' => $this->formatSiswaInfo($siswa, null, 0),
            ]);
        }

        // Wali kelas hanya boleh scan siswa dari kelas perwaliannya
        if ($auth && $auth['reason'] === 'wali_kelas') {
            $allowedKelas = array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas']))));
            if (! in_array($idKelas, $allowedKelas, true)) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => "Siswa {$siswa->nama} bukan siswa kelas perwalian Anda. Anda hanya dapat mencatat kelas perwalian.",
                    'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                ]);
            }
        }

        // Resolve id_guru dari sesi (bisa NULL jika diakses publik)
        $idGuru = $this->resolveGuruId();

        $db = DB::connection();
        $jam = $this->jamScan();

        try {
            // Lookup satu baris per siswa per hari (abaikan id_kelas dari client
            // agar manipulasi id_kelas / pindah kelas tidak menciptakan duplikat).
            $existing = $db->table('presensi_siswa')
                ->where('id_siswa', $siswa->id_siswa)
                ->where('tgl', $tanggal)
                ->first();
            if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                // Kunci ke kelas yang sudah tercatat; jangan percaya id_kelas POST.
                $idKelas = static::intVal($existing->id_kelas);
            }

            // Deteksi sumber pemindaian (apakah cocok nomor_rfid atau QR biasa)
            $source = (! empty($siswa->nomor_rfid) && strcasecmp(trim(static::strVal($siswa->nomor_rfid)), $qrValue) === 0) ? 'rfid' : 'qr';

            if ($mode === 'masuk') {
                // Batasan jadwal masuk ala absen wajah (buka 1 jam sebelum
                // jam_masuk, tutup 3 jam setelah jam_masuk hari ini).
                if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                }

                return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $source);
            } else {
                // Batasan jadwal pulang: tolak scan keluar sebelum pulang
                // dibuka (jendela masuk ditutup atau jam_pulang tercapai).
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $source);
            }

        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::scanQr] '.$e->getMessage());

            return $this->response->json(['status' => false, 'type' => 'error', 'message' => 'Terjadi kesalahan sistem. Coba scan ulang.']);
        }
    }

    /**
     * Validasi lokasi perangkat pemindai (kiosk) terhadap titik absensi sekolah.
     * Fail-closed: tanpa koordinat valid di dalam radius → scan ditolak.
     *
     * @return array{ok:bool, message:string, lat:float, lng:float, accuracy:int, lokasi_id:int}
     */
    public function getHistory(): mixed
    {
        // Otorisasi & validasi hash jika dipanggil dari /guru/presensi-siswa atau /presensi-siswa
        $uriStr = request()->path();
        $auth = null;
        if (strpos($uriStr, 'presensi-siswa') !== false) {
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => $auth['message'],
                ]);
            }
            $hash = $this->requestHash();
            if (! self::isValidHash($hash, static::intVal($auth['user']?->id))) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => 'Token keamanan (hash) tidak valid atau telah kedaluwarsa.',
                ]);
            }
        } else {
            // Jalur publik: throttle ringan + token kiosk bila diaktifkan.
            try {
                if ($this->throttleCheck('qrhist_'.md5((string) $this->request->ip()), 120, 60) === false) {
                    return $this->response->statusCode(429)->json(['status' => false, 'data' => [], 'message' => 'Terlalu banyak permintaan. Coba lagi.']);
                }
            } catch (\Throwable $e) {
            }
            // Halaman scanner milik staf yang sedang login memakai endpoint ini
            // untuk feed 25 detik; mereka bebas token kiosk hanya bila lolos
            // checkAuthorization() (admin/kepsek/piket/wali), sama seperti
            // scanQr. $auth terisi agar pembatasan wali kelas di bawah aktif.
            // Guru lain, siswa, dan tamu wajib membawa token kiosk perangkat.
            $stafLogin = false;
            if ($this->isLoggedIn() && ($this->isAdmin() || $this->isGuru())) {
                $auth = $this->checkAuthorization();
                $stafLogin = ! empty($auth['authorized']);
                if (! $stafLogin) {
                    $auth = null;
                }
            }
            if (! $stafLogin) {
                $kioskMsg = $this->checkKioskToken();
                if ($kioskMsg !== null) {
                    return $this->response->statusCode(403)->json(['status' => false, 'data' => [], 'message' => $kioskMsg]);
                }
            }
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?: date('Y-m-d')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal > date('Y-m-d')) {
            $tanggal = date('Y-m-d');
        }
        // Riwayat selain hari ini memuat data pribadi siswa — hanya staf
        // yang lolos checkAuthorization() (bukan sekadar sesi login, bukan
        // perangkat kiosk bertoken).
        if ($tanggal !== date('Y-m-d') && empty($auth['authorized'])) {
            return $this->response->statusCode(403)->json(['status' => false, 'data' => [], 'message' => 'Akses ditolak']);
        }
        $idKelas = (int) ($this->request->query('id_kelas') ?? 0);
        $filterRole = trim((string) ($this->request->query('filter_role') ?? ''));
        $limit = (int) ($this->request->query('limit') ?? 50);
        $limit = max(1, min($limit, 200));
        $offset = max(0, (int) ($this->request->query('offset') ?? 0));
        // Ambil satu baris ekstra untuk penanda has_more (pagination "muat lebih banyak")
        $fetch = $offset + $limit + 1;

        // Wali kelas hanya boleh melihat riwayat kelas perwaliannya
        $isWali = $auth && $auth['reason'] === 'wali_kelas';
        $allowedKelas = $isWali ? array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas'])))) : [];
        if ($isWali) {
            if ($idKelas > 0 && ! in_array($idKelas, $allowedKelas, true)) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => 'Anda hanya dapat melihat riwayat kelas perwalian Anda.',
                ]);
            }
            if ($idKelas <= 0 && count($allowedKelas) === 1) {
                $idKelas = $allowedKelas[0];
            }
        }

        try {
            $db = DB::connection();
            $rows = [];

            // 1. Ambil data Siswa (kecuali difilter khusus guru)
            if ($filterRole !== 'guru') {
                $builder = $db->table('presensi_siswa as ps')
                    ->select('ps.id', 'ps.id_siswa', 'ps.id_kelas', 'ps.tgl', 'ps.jam_masuk', 'ps.jam_keluar',
                        'ps.status', 'ps.keterangan', 'ps.updated_at',
                        'ms.nama', 'ms.nis', 'ms.nisn', 'ms.foto',
                        'mk.nama_kelas')
                    ->selectRaw("'siswa' as role")
                    ->join('master_siswa as ms', 'ms.id_siswa', '=', 'ps.id_siswa')
                    ->leftJoin('master_kelas as mk', 'mk.id_kelas', '=', 'ps.id_kelas')
                    ->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ps.id_siswa')
                    ->where(function ($q) {
                        $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                    })
                    ->where('ps.tgl', $tanggal);

                if ($idKelas > 0) {
                    $builder->where('ps.id_kelas', $idKelas);
                } elseif ($isWali && ! empty($allowedKelas)) {
                    // Wali kelas multi-perwalian tanpa filter: batasi ke kelas perwaliannya
                    $builder->whereIn('ps.id_kelas', $allowedKelas);
                }

                $siswaRows = $builder->orderBy('ps.updated_at', 'desc')->limit($fetch)->get();

                foreach ($siswaRows as $r) {
                    $r->foto = $this->resolveAvatar((object) ['foto' => $r->foto, 'nama' => $r->nama]);
                    $r->role = 'siswa';
                    if (! empty($r->jam_masuk)) {
                        $r->jam_masuk = substr(static::strVal($r->jam_masuk), 0, 5);
                    }
                    if (! empty($r->jam_keluar)) {
                        $r->jam_keluar = substr(static::strVal($r->jam_keluar), 0, 5);
                    }
                    $rows[] = $r;
                }
            }

            // 2. Ambil data Guru dari absensi_harian (bila tidak filter kelas spesifik dan tidak filter siswa saja)
            // Wali kelas tidak melihat data guru — hanya siswa kelas perwaliannya
            if (! $isWali && $idKelas <= 0 && $filterRole !== 'siswa' && Schema::hasTable('absensi_harian') && Schema::hasTable('master_guru')) {
                $gBuilder = $db->table('absensi_harian as ah')
                    ->select('ah.id', 'ah.id_guru', 'ah.user_id', 'ah.tgl', 'ah.jam_masuk', 'ah.jam_pulang as jam_keluar',
                        'ah.status_masuk as status', 'ah.keterangan', 'ah.updated_at',
                        'mg.nama_guru as nama', 'mg.nip as nis', 'mg.kode_guru as nisn', 'mg.foto')
                    ->selectRaw("'GURU / GTK' as nama_kelas, 'guru' as role")
                    ->leftJoin('master_guru as mg', function ($join) {
                        $join->on('mg.id_user', '=', 'ah.user_id')->orOn('mg.id_guru', '=', 'ah.id_guru');
                    })
                    ->where('ah.tgl', $tanggal);

                $guruRows = $gBuilder->orderBy('ah.updated_at', 'desc')->limit($fetch)->get();

                foreach ($guruRows as $gr) {
                    $gr->foto = $this->resolveGuruAvatar((object) ['foto' => $gr->foto, 'nama_guru' => $gr->nama]);
                    $gr->role = 'guru';
                    if (! empty($gr->jam_masuk)) {
                        $gr->jam_masuk = strlen(static::strVal($gr->jam_masuk)) >= 16
                            ? substr(static::strVal($gr->jam_masuk), 11, 5)
                            : substr(static::strVal($gr->jam_masuk), 0, 5);
                    }
                    if (! empty($gr->jam_keluar)) {
                        $gr->jam_keluar = strlen(static::strVal($gr->jam_keluar)) >= 16
                            ? substr(static::strVal($gr->jam_keluar), 11, 5)
                            : substr(static::strVal($gr->jam_keluar), 0, 5);
                    }
                    $rows[] = $gr;
                }
            }

            // Urutkan gabungan dari yang paling baru
            usort($rows, function ($a, $b) {
                return strcmp(static::strVal($b->updated_at ?? ''), static::strVal($a->updated_at ?? ''));
            });
            $hasMore = count($rows) > ($offset + $limit);
            $rows = array_slice($rows, $offset, $limit);

            // Kiosk publik (/scanner tanpa login): samarkan NIS/NISN/NIP agar
            // endpoint hari-ini tak jadi oracle enumerasi identitas.
            if (! $this->isLoggedIn()) {
                foreach ($rows as $r) {
                    if (isset($r->nis)) {
                        $r->nis = '***';
                    }
                    if (isset($r->nisn)) {
                        $r->nisn = '***';
                    }
                }
            }

            // Summary stats (wali kelas multi-perwalian: agregasi per kelas perwalian)
            if ($isWali && $idKelas <= 0 && count($allowedKelas) > 1) {
                $stats = ['total' => 0, 'hadir' => 0, 'masuk' => 0, 'keluar' => 0, 'siswa_hadir' => 0, 'guru_hadir' => 0];
                foreach ($allowedKelas as $kId) {
                    $s = $this->getStatsHariIni($tanggal, $kId);
                    foreach ($stats as $key => $val) {
                        $stats[$key] = $val + static::intVal($s[$key] ?? 0);
                    }
                }
            } else {
                $stats = $this->getStatsHariIni($tanggal, $idKelas ?: null);
            }

            return $this->response->json([
                'status' => true,
                'data' => $rows,
                'stats' => $stats,
                'total' => count($rows),
                'offset' => $offset,
                'has_more' => $hasMore,
            ]);

        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::getHistory] '.$e->getMessage());

            return $this->response->json(['status' => false, 'data' => [], 'message' => 'Gagal mengambil riwayat.']);
        }
    }
}
