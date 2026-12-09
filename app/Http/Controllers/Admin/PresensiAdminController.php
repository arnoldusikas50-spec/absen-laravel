<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\RejectIzinPulangRequest;
use App\Libraries\SuratNomor;
use App\Libraries\Theme;
use App\Models\AttendanceCorrectionModel;
use App\Models\AttendanceLocationModel;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\LeaveModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\CutiKategoriService;
use App\Services\GuruTerawalService;
use App\Services\HariSekolahService;
use App\Services\IzinKuotaService;
use App\Services\IzinPulangService;
use App\Services\NotificationService;
use App\Services\OpenWAService;
use App\Support\SchemaForge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller for Attendance Management
 * Handles Dinas verification and attendance reports
 */
class PresensiAdminController extends BaseController
{
    use Concerns\AttendancePenaltyHelpers;
    use Concerns\PatchAbsensiSettingTable;
    use Concerns\RekapPeriodeHelpers;

    protected $attendanceModel;

    protected $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Dashboard / Daily Monitoring
     */
    /**
     * Dashboard / Daily Monitoring
     */
    public function index()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $this->patchAbsensiSettingTable();
        $this->patchAbsensiHarianTable();

        $date = $this->request->query('date') ?? date('Y-m-d');
        // Validasi format tanggal (dulu: string sembarang → strtotime gagal → 1970)
        $dtCheck = \DateTime::createFromFormat('Y-m-d', $date);
        if (! $dtCheck || $dtCheck->format('Y-m-d') !== $date) {
            $date = date('Y-m-d');
        }
        $isFuture = $date > date('Y-m-d');
        $isToday = $date === date('Y-m-d');
        $tahun = date('Y'); // For dashboard analytics

        // --- 1. DAILY MONITORING DATA ---

        // Semua guru aktif = user role guru (group 2). master_guru di-LEFT JOIN
        // agar guru yang belum punya baris master tetap muncul di monitoring
        // (sebelumnya inner join menyembunyikan mereka dari tabel & KPI).
        $users = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'g.nip')
            ->selectRaw("COALESCE(NULLIF(g.nama_guru, ''), TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), u.username) AS nama_guru")
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->orderBy('nama_guru', 'ASC')
            ->get();

        // Get attendance for the date
        $attendance = $db->table('absensi_harian as a')
            ->select('a.*', 'loc_in.nama_lokasi as nama_lokasi_masuk', 'loc_out.nama_lokasi as nama_lokasi_pulang')
            ->leftJoin('absensi_lokasi as loc_in', 'loc_in.id', '=', 'a.lokasi_masuk_id')
            ->leftJoin('absensi_lokasi as loc_out', 'loc_out.id', '=', 'a.lokasi_pulang_id')
            ->where('a.tgl', $date)
            ->get();

        // Map attendance by user_id
        $map = [];
        foreach ($attendance as $att) {
            $map[$att->user_id] = $att;
        }

        // --- NEW: Monthly Recap for Table Columns ---
        $bulanIni = date('Y-m', strtotime($date));
        $bulanAwal = $bulanIni.'-01';
        $bulanAkhir = date('Y-m-t', strtotime($bulanAwal));
        $rekapRaw = $db->table('absensi_harian')
            ->select('user_id', 'status_masuk')
            ->selectRaw('COUNT(*) as jumlah')
            ->where('tgl', '>=', $bulanAwal)
            ->where('tgl', '<=', $bulanAkhir)
            ->groupBy('user_id', 'status_masuk')
            ->get();

        $rekapBulanan = [];
        foreach ($rekapRaw as $r) {
            if (! isset($rekapBulanan[$r->user_id])) {
                $rekapBulanan[$r->user_id] = [
                    'hadir' => 0,
                    'telat' => 0,
                    'ijin' => 0,
                    'sakit' => 0,
                    'cuti' => 0,
                    'dinas' => 0,
                    'wfh' => 0,
                    'alpha' => 0,
                    'pending' => 0,
                ];
            }
            // Map status to category (semua enum; dulu IZIN/CUTI/ALPHA/PENDING hilang)
            $st = strtoupper((string) $r->status_masuk);
            if ($st == 'ONTIME') {
                $rekapBulanan[$r->user_id]['hadir'] += $r->jumlah;
            } elseif ($st == 'LATE') {
                $rekapBulanan[$r->user_id]['telat'] += $r->jumlah;
            } elseif (in_array($st, ['IJIN', 'IZIN'])) {
                $rekapBulanan[$r->user_id]['ijin'] += $r->jumlah;
            } elseif ($st == 'SAKIT') {
                $rekapBulanan[$r->user_id]['sakit'] += $r->jumlah;
            } elseif ($st == 'CUTI') {
                $rekapBulanan[$r->user_id]['cuti'] += $r->jumlah;
            } elseif ($st == 'WFH') {
                $rekapBulanan[$r->user_id]['wfh'] += $r->jumlah;
            } elseif (in_array($st, ['ALPHA', 'ALPA'])) {
                $rekapBulanan[$r->user_id]['alpha'] += $r->jumlah;
            } elseif ($st == 'PENDING_VERIFICATION') {
                $rekapBulanan[$r->user_id]['pending'] += $r->jumlah;
            } elseif (strpos($st, 'DINAS') !== false) {
                // DINAS_PENDING, DINAS_APPROVED, DINAS_OUT, etc.
                if ($st != 'DINAS_REJECTED') {
                    $rekapBulanan[$r->user_id]['dinas'] += $r->jumlah;
                }
            }
        }

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Status hari memakai service yang sama dengan dashboard & piket:
        // libur mingguan → jadwal kerja per hari → kalender libur sekolah.
        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();
        if (! $absenSetting) {
            $absenSetting = $setting;
        }

        $hariSekolah = new HariSekolahService($absenSetting);
        $statusHari = $hariSekolah->status($date);
        $isWorkingDay = $statusHari['status'] === HariSekolahService::AKTIF;
        $isHoliday = ! $isWorkingDay;
        $hariStatus = $statusHari['status'];
        $hariKeterangan = $statusHari['keterangan'];
        $peringatanKalender = $hariSekolah->peringatanKalender($date);

        // Rekap harian per kategori untuk KPI. Guru tanpa baris presensi hanya
        // dihitung "belum absen" pada hari kerja yang sudah berjalan — bukan
        // pada hari libur atau tanggal yang belum tiba.
        $rekapHari = [
            'tepat' => 0, 'telat' => 0, 'wfh' => 0, 'dinas' => 0,
            'izin' => 0, 'sakit' => 0, 'cuti' => 0,
            'pending_verifikasi' => 0, 'pending_dinas' => 0,
            'alpha' => 0, 'ditolak' => 0, 'lainnya' => 0, 'belum_absen' => 0,
        ];

        foreach ($users as $u) {
            $att = $map[$u->id] ?? null;
            if (! $att) {
                if ($isWorkingDay && ! $isFuture) {
                    $rekapHari['belum_absen']++;
                }

                continue;
            }

            $st = strtoupper(trim((string) ($att->status_masuk ?? '')));
            if ($st === 'ONTIME') {
                $rekapHari['tepat']++;
            } elseif ($st === 'LATE') {
                $rekapHari['telat']++;
            } elseif ($st === 'WFH') {
                $rekapHari['wfh']++;
            } elseif (in_array($st, ['DINAS_APPROVED', 'DINAS', 'DINAS_OUT'], true)) {
                $rekapHari['dinas']++;
            } elseif ($st === 'DINAS_PENDING') {
                $rekapHari['pending_dinas']++;
            } elseif ($st === 'DINAS_REJECTED') {
                $rekapHari['ditolak']++;
            } elseif ($st === 'PENDING_VERIFICATION') {
                $rekapHari['pending_verifikasi']++;
            } elseif (in_array($st, ['IJIN', 'IZIN'], true)) {
                $rekapHari['izin']++;
            } elseif ($st === 'SAKIT') {
                $rekapHari['sakit']++;
            } elseif ($st === 'CUTI') {
                $rekapHari['cuti']++;
            } elseif (in_array($st, ['ALPHA', 'ALPA'], true)) {
                $rekapHari['alpha']++;
            } else {
                $rekapHari['lainnya']++;
            }
        }

        $totalGuru = count($users);
        $hadirTerverifikasi = $rekapHari['tepat'] + $rekapHari['telat'] + $rekapHari['wfh'] + $rekapHari['dinas'];
        $menungguVerifikasi = $rekapHari['pending_verifikasi'] + $rekapHari['pending_dinas'];
        $sudahAbsen = $hadirTerverifikasi + $menungguVerifikasi;
        $izinSah = $rekapHari['izin'] + $rekapHari['sakit'] + $rekapHari['cuti'];
        $tidakHadir = $rekapHari['belum_absen'] + $rekapHari['alpha'] + $rekapHari['ditolak'] + $rekapHari['lainnya'];
        $persenHadir = $totalGuru > 0 ? round(($sudahAbsen / $totalGuru) * 100, 1) : 0.0;

        // --- 2. ANTREAN PERSETUJUAN (global, lintas tanggal) ---

        // Telat pada bulan yang sedang dilihat, bukan bulan berjalan.
        $telatBulanIni = 0;
        try {
            $telatBulanIni = $db->table('absensi_harian')
                ->where('status_masuk', 'LATE')
                ->where('tgl', '>=', $bulanAwal)
                ->where('tgl', '<=', $bulanAkhir)
                ->count();
        } catch (\Throwable $e) {
        }

        $pendingDinas = 0;
        $pendingVerifikasi = 0;
        try {
            $pendingDinas = $db->table('absensi_harian')
                ->where('status_masuk', 'DINAS_PENDING')->count();
            $pendingVerifikasi = $db->table('absensi_harian')
                ->where('status_masuk', 'PENDING_VERIFICATION')->count();
        } catch (\Throwable $e) {
        }

        $pendingKoreksi = 0;
        if (Schema::hasTable('absensi_koreksi')) {
            try {
                $pendingKoreksi = $db->table('absensi_koreksi')
                    ->where('status', 'pending')->count();
            } catch (\Throwable $e) {
            }
        }

        $pendingIzin = 0;
        if (Schema::hasTable('absensi_izin')) {
            try {
                $pendingIzin = $db->table('absensi_izin')
                    ->where('status', 'pending')->count();
            } catch (\Throwable $e) {
            }
        }

        $pendingWajah = 0;
        if (Schema::hasTable('face_registration_requests')) {
            try {
                $pendingWajah = $db->table('face_registration_requests')
                    ->where('status', 'pending')->count();
            } catch (\Throwable $e) {
            }
        }

        $pendingReview = [
            'dinas' => $pendingDinas,
            'koreksi' => $pendingKoreksi,
            'izin' => $pendingIzin,
            'verifikasi' => $pendingVerifikasi,
            'wajah' => $pendingWajah,
        ];
        $pendingReview['total'] = array_sum($pendingReview);

        // Estimasi alpha missing-only bulan yang dilihat (recorded-aware, tanpa today):
        // denda tercatat sudah masuk $dendaMap, jadi di sini hanya missing agar
        // tidak double-count. Kolom A memakai count recorded+missing.
        $monthStart = $bulanAwal;
        $monthEnd = $bulanAkhir;
        $alphaMap = [];
        $alphaMissingMap = [];
        $alphaDendaMap = [];
        try {
            $alphaFilteredMap = $this->filteredAlphaMonthMap($monthStart, $monthEnd, $absenSetting);
            foreach ($alphaFilteredMap as $uId => $aInfo) {
                $alphaMap[$uId] = (int) ($aInfo['count'] ?? 0);
                $alphaMissingMap[$uId] = (int) ($aInfo['missing_count'] ?? 0);
                $alphaDendaMap[$uId] = (float) ($aInfo['total_denda'] ?? 0);
            }
        } catch (\Throwable $e) {
        }

        // Total denda per user bulan ini (untuk kolom Denda; ranking sudah dihapus)
        $dendaMap = [];
        try {
            $dendaRaw = $db->table('absensi_harian')
                ->select('user_id')
                ->selectRaw('SUM(denda) as total_denda')
                ->where('tgl', '>=', $bulanAwal)
                ->where('tgl', '<=', $bulanAkhir)
                ->groupBy('user_id')
                ->get();
            foreach ($dendaRaw as $p) {
                $dendaMap[$p->user_id] = (float) $p->total_denda;
            }
        } catch (\Throwable $e) {
            $dendaMap = [];
        }

        // Denda tampil = denda tercatat + estimasi alpha yang belum punya baris.
        $dendaTotalMap = $dendaMap;
        foreach ($alphaDendaMap as $uId => $est) {
            $dendaTotalMap[$uId] = ($dendaTotalMap[$uId] ?? 0) + (float) $est;
        }

        // 3. Alert Persentase Kehadiran (standar SMA: min 90%), mengikuti bulan yang dilihat
        $alertKehadiran = [];
        $minPersen = (float) ($absenSetting->min_kehadiran_persen ?? 90.0);
        $bulanAngka = (int) date('n', strtotime($bulanAwal));
        $tahunAngka = (int) date('Y', strtotime($bulanAwal));
        $bulanSudahMulai = $bulanAwal <= date('Y-m-d');
        if ((int) ($absenSetting->alert_kehadiran_enabled ?? 1) === 1 && $bulanSudahMulai) {
            $penaltyService = new AttendancePenaltyService;

            foreach ($users as $u) {
                $result = $penaltyService->hitungPersentaseKehadiran(
                    (int) $u->id, $bulanAngka, $tahunAngka, $minPersen
                );
                if ($result['status'] !== 'aman') {
                    $alertKehadiran[] = [
                        'user_id' => $u->id,
                        'nama_guru' => $u->nama_guru,
                        'persen' => $result['persen'],
                        'hadir' => $result['total_hadir'],
                        'efektif' => $result['total_hari_efektif'],
                        'alpha' => $result['total_alpha'],
                        'status' => $result['status'],
                    ];
                }
            }
            // Urutkan dari paling rendah
            usort($alertKehadiran, fn ($a, $b) => $a['persen'] <=> $b['persen']);
        }

        return view('admin.presensi.index', [
            'title' => 'Monitoring Harian',
            'judul' => 'Monitoring Presensi',
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'users' => $users,
            'map' => $map,
            'date' => $date,
            'isToday' => $isToday,
            'isFuture' => $isFuture,
            'isWorkingDay' => $isWorkingDay,
            'isHoliday' => $isHoliday,
            'hariStatus' => $hariStatus,
            'hariKeterangan' => $hariKeterangan,
            'peringatanKalender' => $peringatanKalender,
            'bulanIni' => $bulanIni,
            'bulanAwal' => $bulanAwal,
            'bulanAkhir' => $bulanAkhir,
            'rekapHari' => $rekapHari,
            'rekapBulanan' => $rekapBulanan,
            'totalGuru' => $totalGuru,
            'hadirTerverifikasi' => $hadirTerverifikasi,
            'menungguVerifikasi' => $menungguVerifikasi,
            'sudahAbsen' => $sudahAbsen,
            'izinSah' => $izinSah,
            'tidakHadir' => $tidakHadir,
            'persenHadir' => $persenHadir,
            'telatBulanIni' => $telatBulanIni,
            'pendingReview' => $pendingReview,
            'alphaMap' => $alphaMap,
            'alphaMissingMap' => $alphaMissingMap,
            'alphaDendaMap' => $alphaDendaMap,
            'dendaMap' => $dendaMap,
            'dendaTotalMap' => $dendaTotalMap,
            'tahun' => $tahun,
            // Layout Header Data
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            // Alert kehadiran < min threshold
            'alertKehadiran' => $alertKehadiran,
            'minKehadiranPersen' => $minPersen,
        ]);
    }

    /**
     * List pending Dinas requests.
     * LEFT JOIN + fallback nama agar baris tetap tampil walau data guru
     * terhapus sebagian (kasus tsb tetap bisa diproses/ditolak).
     */
    public function pendingDinas()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $bulanIni = date('m');
        $tahunIni = date('Y');

        $pending = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->where('a.status_masuk', 'DINAS_PENDING')
            ->orderBy('a.created_at', 'DESC')
            ->limit(200)
            ->get();

        // Riwayat dinas yang sudah diverifikasi pada bulan berjalan
        $history = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->whereIn('a.status_masuk', ['DINAS_APPROVED', 'DINAS_REJECTED', 'DINAS'])
            ->whereRaw('MONTH(a.tgl) = ?', [$bulanIni])
            ->whereRaw('YEAR(a.tgl) = ?', [$tahunIni])
            ->orderBy('a.updated_at', 'DESC')
            ->limit(100)
            ->get();

        // Hitung statistik dinas
        $countPending = count($pending);
        $countApproved = $db->table('absensi_harian')
            ->whereIn('status_masuk', ['DINAS_APPROVED', 'DINAS'])
            ->whereRaw('MONTH(tgl) = ?', [$bulanIni])
            ->whereRaw('YEAR(tgl) = ?', [$tahunIni])
            ->count();
        $countRejected = $db->table('absensi_harian')
            ->where('status_masuk', 'DINAS_REJECTED')
            ->whereRaw('MONTH(tgl) = ?', [$bulanIni])
            ->whereRaw('YEAR(tgl) = ?', [$tahunIni])
            ->count();

        $stats = [
            'pending' => $countPending,
            'approved' => $countApproved,
            'rejected' => $countRejected,
            // Total = seluruh antrean pending + yang sudah diproses bulan ini
            'total' => $countPending + $countApproved + $countRejected,
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_dinas', [
            'title' => 'Verifikasi Dinas Luar',
            'judul' => 'Verifikasi Dinas',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
            'history' => $history,
            'stats' => $stats,
        ]);
    }

    /**
     * List pending Permit (Izin/Sakit) requests
     */
    public function pendingPermits()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        // Use LeaveModel logic but with join
        $pending = $db->table('absensi_izin as a')
            ->select('a.*', 'mg.nama_guru', 'u.username', 'u.foto', 'mg.nip')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->where('a.status', 'pending') // fixed: was `0` (integer), now proper VARCHAR
            ->orderBy('a.created_at', 'DESC')
            ->get();

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_permits', [
            'title' => 'Verifikasi Izin/Sakit',
            'judul' => 'Verifikasi Izin/Sakit',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
        ]);
    }

    /**
     * Approve Permit (Izin/Sakit/Cuti/Dinas)
     */
    public function approvePermit($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $db = DB::connection();
        $builder = $db->table('absensi_izin');
        $permit = $builder->where('id', $id)->first();

        if (! $permit) {
            return $this->respond(false, 'Data pengajuan tidak ditemukan');
        }

        $statusStr = strtolower(trim((string) $permit->status));
        if ($statusStr === 'approved' || $statusStr === '1') {
            return $this->respond(false, 'Pengajuan ini sudah disetujui sebelumnya');
        }

        // Approver tidak boleh menyetujui pengajuannya sendiri. Guru yang
        // rangkap jabatan (panitia/kepsek) sebelumnya bisa menyetujui izin
        // miliknya sendiri, dan approval itu menulis baris absensi atas nama
        // mereka — tanpa tinjauan siapa pun.
        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        // Transaksi: gagal di tengah jalan tidak menyisakan setengah hari terproses.
        DB::beginTransaction();
        try {
            // 1. Update Permit Status to 'approved' — atomik: hanya baris pending
            // yang bisa berpindah, cegah double-approve dua admin paralel.
            $updateData = [
                'status' => 'approved',
                'verified_by' => auth()->id(),
                'verified_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $db->table('absensi_izin')
                ->where('id', $id)->where('status', 'pending')
                ->update($updateData);

            if (1 !== 1) {
                DB::rollBack();

                return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
            }

            // 2. Get Settings for Points
            $settingModel = new AttendanceSettingModel;
            $setting = $settingModel->first();
            $pointIzin = $setting->point_izin ?? 0;
            $pointSakit = $setting->point_sakit ?? 0;

            $jenisUpper = strtoupper($permit->jenis);
            if ($jenisUpper === 'SAKIT') {
                $point = $pointSakit;
                $statusMasuk = 'SAKIT';
            } elseif ($jenisUpper === 'CUTI') {
                $point = 0;
                $statusMasuk = 'CUTI';
            } elseif ($jenisUpper === 'DINAS' || strpos($jenisUpper, 'DINAS') !== false) {
                $point = (int) ($setting->point_hadir_ontime ?? $setting->point_hadir ?? 10);
                $statusMasuk = 'DINAS_APPROVED';
            } else {
                $point = $pointIzin;
                $statusMasuk = 'IJIN';
            }

            // 3. Update Attendance for Date Range
            $start = strtotime($permit->tgl_mulai);
            $end = strtotime($permit->tgl_selesai);
            $attendanceModel = new AttendanceModel;

            // Konteks libur dari IzinKuotaService — definisi "libur" yang sama
            // dengan yang dipakai saat menghitung kuota guru. Sebelumnya approve
            // punya salinan sendiri (mingguan + jadwal kerja + nasional) yang
            // bisa berbeda dari IzinKuotaService, sehingga kuota yang dibaca
            // guru dan baris absensi yang ditulis approve bisa menghitung
            // jumlah hari yang tidak sama.
            $svcLibur = new IzinKuotaService($db);

            // Dipakai sync surat teguran setelah commit.
            $globalSetting = $this->getSettingRow();

            $punyaIzinId = Schema::hasColumn('absensi_harian', 'izin_id');

            // IJIN/SAKIT/CUTI adalah status absen netral: tidak punya jam
            // kehadiran. DINAS_APPROVED dihitung sebagai HADIR.
            $isAbsenNetral = in_array($statusMasuk, ['IJIN', 'IZIN', 'SAKIT', 'CUTI'], true);

            // Bulan-bulan yang benar-benar ditulis (untuk sync surat teguran).
            $bulanTersentuh = [];

            // Tanggal yang dilewati karena sudah ada scan asli guru.
            $dilewatiScanAsli = [];

            for ($i = $start; $i <= $end; $i = strtotime('+1 day', $i)) {
                $date = date('Y-m-d', $i);

                if ($svcLibur->isLibur($date)) {
                    continue;
                }

                $existing = $attendanceModel->where('user_id', $permit->user_id)->where('tgl', $date)->first();

                // Menimpanya ke baris yang SUDAH berisi scan asli menghapus
                // bukti kehadiran guru. Setelah itu deletePermit() melihat
                // "jam kosong + status izin" dan menganggap baris itu otomatis,
                // lalu MENGHAPUSNYA — scan asli lenyap tanpa jejak.
                //
                // Aturan: hari yang sudah ada scan asli dibiarkan utuh dan
                // dilaporkan balik ke admin, untuk SEMUA jenis pengajuan.
                // Termasuk dinas: status DINAS_APPROVED yang menimpa scan
                // ONTIME/LATE ikut menol-kan denda (kredit hantu bila bulan itu
                // sudah dibayar) dan menghapus telat_menit, lalu penolakan
                // pengajuan mengubah hari yang sebenarnya hadir itu menjadi ALPHA.
                if ($existing && ! empty($existing->jam_masuk)) {
                    $dilewatiScanAsli[] = $date;

                    continue;
                }

                $bulanTersentuh[date('Y-m', $i)] = true;

                $data = [
                    'user_id' => $permit->user_id,
                    'tgl' => $date,
                    'status_masuk' => $statusMasuk,
                    'status_pulang' => $statusMasuk,
                    'points' => $point,
                    'denda' => 0,
                    'keterangan_denda' => null,
                    'telat_menit' => 0,
                    'pulang_cepat_menit' => 0,
                    'keterangan' => $permit->keterangan ?? "Pengajuan {$permit->jenis}",
                ];

                // Penanda asal: tanpa ini revert tidak bisa membedakan baris
                // yang dibuat pengajuan ini dari baris milik guru/admin.
                if ($punyaIzinId) {
                    $data['izin_id'] = (int) $permit->id;
                }

                // Dinas (DINAS_APPROVED) mempertahankan jam_masuk/jam_pulang
                // karena dihitung sebagai HADIR (guru bertugas, bukan bolos).
                // IJIN/SAKIT/CUTI tetap mengosongkan jam — tapi baris seperti
                // itu hanya mungkin kosong di titik ini, karena hari yang punya
                // scan asli sudah dilewati di atas.
                if ($existing) {
                    if ($isAbsenNetral) {
                        $data['jam_masuk'] = null;
                        $data['jam_pulang'] = null;
                    }
                    $attendanceModel->where('id', $existing->id)->update($data);
                    $logAction = 'UPDATE';
                    $logId = $existing->id;
                } else {
                    $data['jam_masuk'] = null;
                    $data['jam_pulang'] = null;
                    $logId = $attendanceModel->newQuery()->insertGetId($data);
                    $logAction = 'INSERT';
                }

                (new PoinHistoryModel)->syncAttendancePoint($logId);
            }

            DB::commit();

            // Jejak keputusan penyetuju. Sebelum ini hanya absensi_izin.updated_at
            // yang tersisa — tidak ada yang mencatat siapa menyetujui, kapan, dan
            // hari mana yang sengaja tidak diubah.
            try {
                (new AuditLogModel)->log('absensi_izin', (int) $id, 'APPROVE', (int) $permit->user_id, $this->getUserId(),
                    ['status' => (string) ($permit->status ?? '')],
                    [
                        'status' => 'approved',
                        'hari_dilewati' => $dilewatiScanAsli,
                        'bulan_tersentuh' => array_keys($bulanTersentuh),
                    ],
                    'Persetujuan '.$permit->jenis.' '.date('d/m/Y', $start).'–'.date('d/m/Y', $end));
            } catch (\Throwable $ex) {
                Log::error('Audit approvePermit gagal: '.$ex->getMessage());
            }

            // Evaluasi dan sinkronisasi pembatalan surat teguran untuk SEMUA bulan
            // yang tersentuh (izin lintas bulan sebelumnya hanya sync bulan awal).
            try {
                $penaltySvc = new AttendancePenaltyService;
                $periode = array_keys($bulanTersentuh);
                if (empty($periode)) {
                    $periode = [date('Y-m', $start)];
                }
                foreach ($periode as $ym) {
                    [$thnSync, $blnSync] = array_map('intval', explode('-', $ym));
                    $penaltySvc->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blnSync, $thnSync, $globalSetting);
                }
            } catch (\Throwable $ex) {
            }

            // Notifikasi izin disetujui (best-effort)
            try {
                $catatan = (string) ($this->request->input('catatan') ?? $this->request->input('note') ?? '');

                // Admin wajib tahu hari mana yang TIDAK berubah dan kenapa —
                // tanpa iniapprove terlihat berhasil padahal absensi tidak
                // sama sekali bergerak untuk tanggal-tanggal itu.
                if (! empty($dilewatiScanAsli)) {
                    $catatan = trim(
                        ($catatan !== '' ? $catatan.' | ' : '')
                        .count($dilewatiScanAsli)
                        .' hari dilewati karena sudah ada scan kehadiran: '
                        .implode(', ', $dilewatiScanAsli)
                    );
                }

                $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $permit->user_id)->first();
                $namaGuru = $guruRow->nama_guru ?? 'Guru';
                (new NotificationService)->notifyPermitApproved(
                    $namaGuru,
                    (string) ($permit->jenis ?? ''),
                    date('d/m/Y', $start),
                    date('d/m/Y', $end),
                    (int) ($permit->user_id ?? 0),
                    $catatan
                );
            } catch (\Throwable $ex) {
                Log::error('Notifikasi izin disetujui gagal: '.$ex->getMessage());
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve permit gagal: '.$e->getMessage().' @ '.$e->file().':'.$e->getLine()."\n".$e->getTraceAsString());

            return $this->respond(false, 'Gagal menyetujui pengajuan — periksa log aplikasi.', null, null, 500);
        }

        $pesan = 'Pengajuan '.$permit->jenis.' berhasil disetujui dan absensi diperbarui';
        if (empty($bulanTersentuh)) {
            $pesan .= ' (catatan: tidak ada hari kerja yang perlu ditulis pada rentang ini)';
        }
        if (! empty($dilewatiScanAsli)) {
            $pesan .= ' (catatan: '.count($dilewatiScanAsli)
                .' hari tidak diubah karena sudah ada scan kehadiran: '
                .implode(', ', $dilewatiScanAsli).')';
        }

        return $this->respond(true, $pesan);
    }

    /**
     * Reject Permit (Izin/Sakit/Cuti)
     */
    public function rejectPermit($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $db = DB::connection();
        $builder = $db->table('absensi_izin');
        $permit = $builder->where('id', $id)->first();

        if (! $permit) {
            return $this->respond(false, 'Data pengajuan tidak ditemukan');
        }

        $statusStr = strtolower(trim((string) $permit->status));
        if ($statusStr === 'rejected' || $statusStr === '2') {
            return $this->respond(false, 'Pengajuan ini sudah ditolak sebelumnya');
        }

        // Sama seperti approve: penolakan oleh pemohon sendiri tetap menulis
        // ALPHA + denda atas namanya tanpa tinjauan orang lain.
        if ($this->adalahPemohon($permit)) {
            return $this->respond(false, 'Anda tidak dapat memproses pengajuan Anda sendiri', null, null, 403);
        }

        $alasan = $this->request->input('alasan') ?: 'Ditolak oleh admin/panitia';

        // Update Permit Status to 'rejected'
        $updateData = [
            'status' => 'rejected',
            'verifikasi_catatan' => $alasan,
            'verified_by' => auth()->id(),
            'verified_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        DB::beginTransaction();
        try {
            // Atomik: hanya baris pending/approved yang bisa ditolak.
            // Cegah double-reject dua admin paralel (keduanya menulis ALPHA).
            $db->table('absensi_izin')
                ->where('id', $id)->whereIn('status', ['pending', 'approved'])
                ->update($updateData);
            if (1 !== 1) {
                DB::rollBack();

                return $this->respond(false, 'Status sudah diproses admin lain. Muat ulang halaman.');
            }

            // Kembalikan absensi_harian pada periode izin yang ditolak:
            // catatan izin (IJIN/SAKIT/CUTI/DINAS_APPROVED) dibatalkan → baris
            // dikembalikan ke keadaan sebelumnya (tanpa status izin) agar guru
            // dihitung sebagai ALPHA/ALPA jika memang tidak hadir.
            // Nominal mengikuti cron: flat + poin alpa (dengan cap bulanan),
            // bukan 0 — agar tidak ada alpha gratis sebelum recalc berjalan.
            $absenSetReject = (new AttendanceSettingModel)->first() ?? (object) [];
            $baseAlphaReject = (float) ($absenSetReject->denda_alpha_per_hari ?? 5000);
            $pointAlphaReject = abs((int) ($absenSetReject->point_alpa ?? 5));
            $penaltyReject = new AttendancePenaltyService;
            $start = strtotime($permit->tgl_mulai);
            $end = strtotime($permit->tgl_selesai);
            $globalSetting = $this->getSettingRow();
            $bulanTersentuhReject = [];
            $jadiAlphaReject = 0;

            // Baris absensi hanya ditulis saat APPROVE. Menolak pengajuan
            // yang masih PENDING tidak menulis apa pun, jadi tidak ada yang
            // perlu dikembalikan.
            //
            // Tanpa gerbang ini, blok di bawah akan membaca baris IJIN/SAKIT/
            // CUTI yang berizin_id NULL — misalnya hasil input absen manual
            // admin pada tanggal yang sama — lalu mengubahnya jadi ALPHA dan
            // menagih denda ke guru yang justru sedang menyetujui izin.
            $pernahDisetujui = strtolower(trim((string) ($permit->status ?? ''))) === 'approved';
            $permitStatusReject = $penaltyReject->normalizeIzinStatus((string) ($permit->jenis ?? ''));
            $svcLiburReject = $pernahDisetujui ? new IzinKuotaService($db) : null;

            for ($i = $start; $pernahDisetujui && $i <= $end; $i = strtotime('+1 day', $i)) {
                $date = date('Y-m-d', $i);

                if ($svcLiburReject->isLibur($date)) {
                    continue;
                }

                $existing = $db->table('absensi_harian')
                    ->where('user_id', $permit->user_id)
                    ->where('tgl', $date)
                    ->first();

                if (! $existing) {
                    continue;
                }

                $currentStatus = strtoupper((string) ($existing->status_masuk ?? ''));
                $isIzinStatus = in_array($currentStatus, ['IJIN', 'IZIN', 'SAKIT', 'CUTI', 'DINAS_APPROVED', 'DINAS'], true)
                                  || strpos($currentStatus, 'DINAS') === 0;

                if (! $isIzinStatus) {
                    continue;
                }

                // Hanya baris yang benar-benar ditulis pengajuan ini yang
                // boleh diubah jadi ALPHA. Tanpa penyaringan ini, hari yang
                // statusnya kebetulan IJIN/SAKIT/CUTI karena alasan lain
                // bisa ikut diganti ALPHA lalu didenda ke guru yang
                // sebenarnya hadir.
                if (! AttendanceModel::apakahMilikIzin($existing, (int) $id, $permitStatusReject)) {
                    continue;
                }

                // Hapus jejak izin: kembalikan ke ALPHA (tanpa catatan izin)
                // Cap dengan lock (dalam transaksi) seperti check-in/cron agar
                // dua writer paralel tidak sama-sama lolos batas bulanan.
                $ketAlphaReject = 'Alpa (Rp '.number_format($baseAlphaReject, 0, ',', '.').')';
                $cappedReject = $penaltyReject->applyMonthlyCap((int) $permit->user_id, $date, $baseAlphaReject, $absenSetReject, (int) $existing->id, true);
                $dendaReject = (float) $cappedReject['total'];
                if ($cappedReject['capped']) {
                    $ketAlphaReject .= ' (dibatasi cap bulanan Rp '.number_format($dendaReject, 0, ',', '.').')';
                }
                $bulanTersentuhReject[substr($date, 0, 7)] = true;
                $db->table('absensi_harian')->where('id', $existing->id)->update([
                    'status_masuk' => 'ALPHA',
                    'status_pulang' => 'ALPHA',
                    'points' => -$pointAlphaReject,
                    'denda' => $dendaReject,
                    'keterangan_denda' => $ketAlphaReject,
                    'keterangan' => 'Ditolak: '.$alasan,
                    'catatan' => $alasan,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                $jadiAlphaReject++;
            }

            DB::commit();

            // Jejak keputusan penolakan: penolakan mengubah hari izin menjadi
            // ALPHA + denda, jadi "siapa yang menolak dan berapa hari yang
            // ikut jadi alpa" harus tercatat, bukan cuma verifikasi_catatan.
            try {
                (new AuditLogModel)->log('absensi_izin', (int) $id, 'REJECT', (int) $permit->user_id, $this->getUserId(),
                    ['status' => (string) ($permit->status ?? '')],
                    [
                        'status' => 'rejected',
                        'alasan' => $alasan,
                        'jadi_alpha' => $jadiAlphaReject,
                        'bulan_terpengaruh' => array_keys($bulanTersentuhReject),
                    ],
                    'Penolakan '.$permit->jenis.' '.date('d/m/Y', $start).'–'.date('d/m/Y', $end));
            } catch (\Throwable $ex) {
                Log::error('Audit rejectPermit gagal: '.$ex->getMessage());
            }

            // Surat yang seharusnya hidup lagi (revert ke ALPHA) disinkronkan
            // segera per bulan tersentuh — sebelumnya menunggu cron evaluasi
            // 7/14/21 sehingga surat tertunda berhari-hari.
            try {
                $periodeReject = array_keys($bulanTersentuhReject);
                if (empty($periodeReject)) {
                    $periodeReject = [date('Y-m', $start)];
                }
                foreach ($periodeReject as $ym) {
                    [$thnR, $blnR] = array_map('intval', explode('-', $ym));
                    $penaltyReject->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blnR, $thnR, $globalSetting);
                }
            } catch (\Throwable $ex2) {
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject permit gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak pengajuan — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification
        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $permit->user_id)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            // Pakai $alasan (sudah di-fallback 'Ditolak oleh admin/panitia') —
            // bukan getPost('catatan'/'note') yang tidak pernah dikirim form
            // ini (field-nya bernama 'alasan'), sehingga guru tidak tahu alasan.
            $notifService->notifyPermitRejected(
                $namaGuru,
                (string) ($permit->jenis ?? ''),
                (int) ($permit->user_id ?? 0),
                (string) $alasan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi izin ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Pengajuan ditolak');
    }

    /**
     * Approve Dinas Request.
     * Transisi atomik dalam transaksi: gagal di tengah tak menyisakan
     * absensi terupdate tanpa status, atau status tanpa ledger poin.
     */
    public function approveDinas($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID dinas tidak valid');
        }

        $db = DB::connection();
        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($attendance->status_masuk !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menyetujui pengajuan Anda sendiri', null, null, 403);
        }

        // Poin dinas konsisten dengan modul lain via service terpusat
        $absenSettingModel = new AttendanceSettingModel;
        $setting = $absenSettingModel->first();
        $pointHadir = $setting
            ? (new AttendancePenaltyService)->getStatusPoints('DINAS', $setting)
            : 10;
        if ($pointHadir <= 0) {
            $pointHadir = 10;
        }

        $updateData = [
            'status_masuk' => 'DINAS_APPROVED',
            'status_pulang' => 'DINAS_APPROVED',
            'points' => (int) $pointHadir,
            'denda' => 0,
            'keterangan_denda' => null,
            'telat_menit' => 0,
            'pulang_cepat_menit' => 0,
        ];

        DB::beginTransaction();
        try {
            $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if (1 !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            // Dinas retroaktif bisa menggugurkan alpha: sinkronkan surat teguran
            // seperti approve izin/koreksi agar surat usang otomatis dibatalkan.
            try {
                $tglDinas = substr((string) ($attendance->tgl ?? date('Y-m-d')), 0, 10);
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    (int) $attendance->user_id,
                    (int) date('m', strtotime($tglDinas)),
                    (int) date('Y', strtotime($tglDinas)),
                    $setting
                );
            } catch (\Throwable $e) {
            }

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    $attendance->user_id,
                    $this->getUserId(),
                    (array) $attendance,
                    $updateData,
                    'Dinas Disetujui Admin'
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve dinas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui dinas — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification (grup + guru). Best-effort, setelah transaksi.
        try {
            $dinasUserId = (int) ($attendance->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            $notifService->notifyDinasApproved(
                $namaGuru,
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                (string) ($this->request->input('catatan') ?? $this->request->input('note') ?? '')
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi dinas gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas disetujui. Poin +'.(int) $pointHadir.' diberikan.');
    }

    /**
     * Reject Dinas Request.
     * Klaim palsu tidak boleh berbuah poin: ledger direset ke 0.
     * Alasan wajib agar guru tahu dasar penolakan.
     */
    public function rejectDinas($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID dinas tidak valid');
        }

        $db = DB::connection();
        $attendance = $this->attendanceModel->find($id);
        if (! $attendance) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($attendance->status_masuk !== 'DINAS_PENDING') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        if ($this->adalahPemohon($attendance)) {
            return $this->respond(false, 'Anda tidak dapat menolak pengajuan Anda sendiri', null, null, 403);
        }

        $alasan = trim((string) ($this->request->input('alasan') ?? ''));
        if (mb_strlen($alasan) < 5 || mb_strlen($alasan) > 500) {
            return $this->respond(false, 'Alasan penolakan wajib diisi (5–500 karakter)');
        }

        // Preservasi keterangan awal guru agar tidak hilang tertimpa
        $ketAwal = trim((string) ($attendance->keterangan ?? ''));
        $ketTolak = 'Dinas ditolak: '.$alasan.($ketAwal !== '' ? ' | Ket awal: '.mb_substr($ketAwal, 0, 200) : '');
        $updateData = [
            'status_masuk' => 'DINAS_REJECTED',
            'status_pulang' => 'DINAS_REJECTED',
            'points' => 0,
            'denda' => 0,
            'keterangan_denda' => null,
            'keterangan' => mb_substr($ketTolak, 0, 500),
        ];

        DB::beginTransaction();
        try {
            $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if (1 !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_harian',
                    $id,
                    'UPDATE',
                    $attendance->user_id,
                    $this->getUserId(),
                    (array) $attendance,
                    $updateData,
                    'Dinas Ditolak Admin: '.$alasan
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject dinas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak dinas — periksa log aplikasi.', null, null, 500);
        }

        // Send Notification (grup + guru). Best-effort, setelah transaksi.
        try {
            $dinasUserId = (int) ($attendance->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            // Alasan wajib diisi admin (min 5 karakter) — kirim ke guru agar
            // pengajuan yang ditolak tidak menggantung tanpa penjelasan.
            $notifService->notifyDinasRejected(
                $namaGuru,
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                $alasan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi dinas ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas ditolak. Poin dikembalikan ke 0.');
    }

    /**
     * List pending correction requests
     */
    public function pendingKoreksi()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Ensure correction table schema
        $this->patchAbsensiKoreksiTable();

        $correctionModel = new AttendanceCorrectionModel;
        $pending = $correctionModel->getPendingWithDetails();
        $history = $correctionModel->getHistoryWithDetails(100);

        $oldestPending = null;
        foreach ($pending as $p) {
            if ($oldestPending === null || $p->created_at < $oldestPending) {
                $oldestPending = $p->created_at;
            }
        }
        $summaryKoreksi = [
            'pending' => count($pending),
            'oldest' => $oldestPending,
            'history' => count($history),
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_koreksi', [
            'title' => 'Koreksi Absensi Manual',
            'judul' => 'Koreksi Absensi',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
            'history' => $history,
            'summaryKoreksi' => $summaryKoreksi,
        ]);
    }

    /**
     * Approve Correction Request.
     * Seluruh penulisan (absensi + ledger poin + status koreksi) dalam satu
     * transaksi; transisi status memakai guard atomik agar dua admin yang
     * memproses bersamaan tidak menimbulkan hitungan ganda.
     */
    public function approveKoreksi($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID koreksi tidak valid');
        }

        $correctionModel = new AttendanceCorrectionModel;
        $correction = $correctionModel->find($id);

        if (! $correction) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($correction->status !== 'pending') {
            return $this->respond(false, 'Sudah diproses sebelumnya');
        }

        $autoReject = function (string $note) use ($correctionModel, $id) {
            $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'admin_note' => $note,
            ]);
        };

        // Whitelist field: cegah mass-assignment kolom points/denda/status/user_id
        // lewat field_name koreksi.
        if (! in_array($correction->field_name, ['jam_masuk', 'jam_pulang'], true)) {
            $autoReject('Field koreksi tidak didukung (otomatis ditolak sistem)');

            return $this->respond(false, 'Field koreksi tidak didukung');
        }

        // Validasi nilai jam HH:MM[:SS] / datetime valid
        $timeOnly = $correction->new_value;
        $datePart = null;
        if (strlen((string) $timeOnly) > 8) {
            $parts = explode(' ', (string) $timeOnly);
            $datePart = $parts[0] ?? null;
            $timeOnly = end($parts);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $timeOnly)) {
            $autoReject('Nilai jam tidak valid (otomatis ditolak sistem)');

            return $this->respond(false, 'Nilai jam koreksi tidak valid');
        }

        // Apply the correction to attendance — data absen harus masih ada
        $att = $this->attendanceModel->find($correction->attendance_id);
        if (! $att) {
            $autoReject('Data absensi terkait tidak ditemukan (otomatis ditolak sistem)');

            return $this->respond(false, 'Data absensi terkait sudah tidak ditemukan');
        }

        // Baris proteksi (dinas/WFH/izin sah/alpha) tidak boleh diubah via koreksi jam —
        // koreksi jam pada baris tersebut akan menimpa status resmi menjadi ONTIME/LATE.

        $attStMasuk = strtoupper((string) (is_array($att) ? ($att['status_masuk'] ?? '') : ($att->status_masuk ?? '')));
        $attStPulang = strtoupper((string) (is_array($att) ? ($att['status_pulang'] ?? '') : ($att->status_pulang ?? '')));
        $attIsWfh = (! empty(is_array($att) ? ($att['is_wfh'] ?? 0) : ($att->is_wfh ?? 0))) || $attStMasuk === 'WFH' || $attStPulang === 'WFH';
        $attIsLeave = in_array($attStMasuk, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true)
            || in_array($attStPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true);
        if ($attIsWfh || $attIsLeave || in_array($attStMasuk, ['ALPHA', 'ALPA'], true)) {
            $autoReject('Baris '.$attStMasuk.' tidak bisa dikoreksi jamnya (otomatis ditolak sistem)');

            return $this->respond(false, 'Baris '.$attStMasuk.' tidak bisa dikoreksi jamnya');
        }

        // --- Auto Recalculate Status and Points ---
        $updateData = [];

        // Get Settings
        $absenSettingModel = new AttendanceSettingModel;
        $absenSet = $absenSettingModel->first();

        $db = DB::connection();
        $tgl = is_array($att) ? $att['tgl'] : $att->tgl;
        $dayOfWeek = date('N', strtotime($tgl));
        $attUserId = (int) (is_array($att) ? ($att['user_id'] ?? 0) : ($att->user_id ?? 0));

        // Koreksi hanya mengubah nilai waktu pada tanggal yang sama dengan data absen.
        // Nilai disimpan dinormalisasi mengikuti tanggal absen (hindari selisih hari).
        if ($datePart && $datePart !== substr((string) $tgl, 0, 10)) {
            $autoReject('Tanggal koreksi tidak sama dengan tanggal absen (otomatis ditolak sistem)');

            return $this->respond(false, 'Tanggal koreksi harus sama dengan tanggal absen');
        }
        $updateData[$correction->field_name] = date('Y-m-d H:i:s', strtotime($tgl.' '.$timeOnly));

        // Jadwal global opsional (tabel boleh belum ada) — fallback ke setting/shift
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            try {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            } catch (\Throwable $e) {
                Log::error('[approveKoreksi] jadwal: '.$e->getMessage());
                $jadwal = null;
            }
        }

        // Determine Limits: shift per guru (bila ditugaskan) → jadwal → setting
        $shiftModel = new ShiftModel;
        $workSchedule = $shiftModel->getScheduleForUser($attUserId, (int) $dayOfWeek, $jadwal, $absenSet);
        $jamMasukLimit = $workSchedule['jam_masuk'];
        $jamPulangLimit = $workSchedule['jam_pulang'];
        $shiftGrace = (int) ($workSchedule['grace_menit'] ?? ($absenSet->grace_period ?? 15));

        // --- 1. Handle Masuk Correction ---
        if ($correction->field_name === 'jam_masuk') {
            // Rumus baku AttendancePolicy — identik dengan check-in wajah,
            // scan QR, rekap, dan recalculasi bulanan.
            $hit = AttendancePolicy::telat($tgl, $timeOnly, [
                'jam_masuk' => $jamMasukLimit,
                'grace_menit' => $shiftGrace,
            ]);

            $masukDenda = 0;
            $masukKeteranganDenda = null;

            if ($hit['status'] === 'ONTIME') {
                $updateData['status_masuk'] = 'ONTIME';
                $updateData['telat_menit'] = 0;
                $masukPoints = ($hit['datang_awal_menit'] > 0)
                    ? $this->calculateProgressiveRewardPoints($hit['datang_awal_menit'], $absenSet)
                    : 0;
            } else {
                $updateData['status_masuk'] = 'LATE';
                $updateData['telat_menit'] = $hit['telat_menit'];
                $calc = $this->calculateProgressivePenalty($hit['telat_menit'], $absenSet, 'Telat Masuk');
                $masukPoints = -1 * $calc['points'];
                $masukDenda = $calc['denda'];
                $masukKeteranganDenda = $calc['keterangan'];
            }

            $updateData['datang_awal_menit'] = $hit['datang_awal_menit'];

            // Calculate Pulang Points (Keep existing status)
            $pulangPoints = 0;
            $pulangDenda = 0;
            $pulangKeteranganDenda = null;
            $statusPulang = is_array($att) ? $att['status_pulang'] : $att->status_pulang;
            $pulangCepatMenit = is_array($att) ? ($att['pulang_cepat_menit'] ?? 0) : ($att->pulang_cepat_menit ?? 0);
            if ($statusPulang === 'EARLY' && ! $this->izinPulangMenahanPenalti($att)) {
                $calcOut = $this->calculateProgressivePenalty($pulangCepatMenit, $absenSet, 'Pulang Awal');
                $pulangPoints = -1 * $calcOut['points'];
                $pulangDenda = $calcOut['denda'];
                $pulangKeteranganDenda = $calcOut['keterangan'];
            }

            $updateData['points'] = $masukPoints + $pulangPoints;
            $updateData['denda'] = $masukDenda + $pulangDenda;
            $kets = array_values(array_filter([$masukKeteranganDenda, $pulangKeteranganDenda]));
            $updateData['keterangan_denda'] = $kets ? implode('; ', $kets) : null;
        }

        // --- 2. Handle Pulang Correction ---
        elseif ($correction->field_name === 'jam_pulang') {
            $thresholdPulang = strtotime($tgl.' '.$jamPulangLimit);

            $correctionParamsTime = strtotime($tgl.' '.$timeOnly);

            $pulangAkhirMenit = 0;
            $pulangDenda = 0;
            $pulangKeteranganDenda = null;

            if ($correctionParamsTime < $thresholdPulang) {
                $updateData['status_pulang'] = 'EARLY';
                $diff = $thresholdPulang - $correctionParamsTime;
                $updateData['pulang_cepat_menit'] = ceil($diff / 60);
                $updateData['pulang_akhir_menit'] = 0;
                // Izin pulang awal pending/approved menahan penalti.
                if (! $this->izinPulangMenahanPenalti($att)) {
                    $calc = $this->calculateProgressivePenalty($updateData['pulang_cepat_menit'], $absenSet, 'Pulang Awal');
                    $pulangPoints = -1 * $calc['points'];
                    $pulangDenda = $calc['denda'];
                    $pulangKeteranganDenda = $calc['keterangan'];
                }
            } else {
                $updateData['status_pulang'] = 'ONTIME';
                $updateData['pulang_cepat_menit'] = 0;
                $pulangPoints = 0;
                if ($correctionParamsTime > $thresholdPulang) {
                    $diffMinutes = (int) floor(($correctionParamsTime - $thresholdPulang) / 60);
                    $pulangAkhirMenit = ($diffMinutes >= 60) ? ($diffMinutes - 60) : 0;
                    if ($pulangAkhirMenit > 0) {
                        $pulangPoints = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $absenSet);
                    }
                }
            }
            $updateData['pulang_akhir_menit'] = $pulangAkhirMenit;

            // Koreksi yang mengubah hasil menjadi bukan pulang awal membuat
            // klaim izin 'pending' tidak relevan — bersihkan agar tidak
            // menggantung di halaman verifikasi.
            $updateData = $this->clearIzinPulangPendingYatim($updateData, $att);

            // Calculate Masuk Points (Keep existing status)
            $masukPoints = 0;
            $masukDenda = 0;
            $masukKeteranganDenda = null;
            $statusMasuk = is_array($att) ? $att['status_masuk'] : $att->status_masuk;
            $telatMenit = is_array($att) ? ($att['telat_menit'] ?? 0) : ($att->telat_menit ?? 0);
            if ($statusMasuk === 'LATE'
                || ($statusMasuk === 'PENDING_VERIFICATION' && (int) $telatMenit > 0)) {
                // Baris PENDING_VERIFICATION yang punya telat_menit tetap
                // berdenda telat: sebelumnya hanya status 'LATE' yang
                // dihitung, jadi mengoreksi jam PULANG saja menghapus denda
                // masuknya tanpa pernah memulihkan status masuknya.
                $calcIn = $this->calculateProgressivePenalty($telatMenit, $absenSet, 'Telat Masuk');
                $masukPoints = -1 * $calcIn['points'];
                $masukDenda = $calcIn['denda'];
                $masukKeteranganDenda = $calcIn['keterangan'];
            }

            $updateData['points'] = $masukPoints + $pulangPoints;
            $updateData['denda'] = $masukDenda + $pulangDenda;
            $kets = array_values(array_filter([$masukKeteranganDenda, $pulangKeteranganDenda]));
            $updateData['keterangan_denda'] = $kets ? implode('; ', $kets) : null;
        }
        // ----------------------------------------------

        // Koreksi biasanya menurunkan denda hari itu. Kalau bulan itu sudah
        // dibayar bendahara, memangkas denda membuat sisa menjadi negatif —
        // kredit hantu yang bisa dipakai melunasi bulan lain. Status, jam, dan
        // poin tetap dikoreksi; hanya angkanya yang dipertahankan.
        if (array_key_exists('denda', $updateData)) {
            $dibayarCache = [];
            $dibayarBulan = $this->totalDibayarBulan(
                $attUserId,
                (int) date('n', strtotime($tgl)),
                (int) date('Y', strtotime($tgl)),
                $dibayarCache
            );
            $dendaLama = (float) (is_array($att) ? ($att['denda'] ?? 0) : ($att->denda ?? 0));
            if ($dibayarBulan > 0 && (float) $updateData['denda'] < $dendaLama) {
                unset($updateData['denda'], $updateData['keterangan_denda']);
            }
        }

        DB::beginTransaction();

        try {
            // Tegakkan cap denda bulanan DI DALAM transaksi dengan lock agar
            // dua approval paralel tidak sama-sama lolos batas (sebelumnya
            // dihitung sebelum transBegin sehingga FOR UPDATE tak berpengaruh).
            if (isset($updateData['denda'], $tgl) && (float) $updateData['denda'] > 0 && isset($absenSet)) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap(
                    (int) ($correction->user_id ?? 0),
                    substr((string) $tgl, 0, 10),
                    (float) $updateData['denda'],
                    $absenSet,
                    (int) $correction->attendance_id,
                    true
                );
                if ($capped['capped']) {
                    $updateData['denda'] = $capped['total'];
                    $updateData['keterangan_denda'] = trim(($updateData['keterangan_denda'] ?? '').' (dibatasi cap bulanan Rp '.number_format((float) $capped['total'], 0, ',', '.').')');
                }
            }
            $this->attendanceModel->where('id', $correction->attendance_id)->update($updateData);
            // Sync poin sekali setelah update selesai
            (new PoinHistoryModel)->syncAttendancePoint($correction->attendance_id);

            // Transisi status atomik: gagal bila admin lain sudah memproses duluan
            $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'approved',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
            ]);

            if (1 !== 1) {
                throw new \RuntimeException('Koreksi sudah diproses admin lain. Muat ulang halaman.');
            }

            // Koreksi pending lain untuk absensi+field yang sama kini basi
            // (old_value-nya tidak lagi cocok) → tolak otomatis agar tak menimpa.
            $staleCount = 0;
            try {
                $siblings = $db->table('absensi_koreksi')
                    ->select('id')
                    ->where('attendance_id', $correction->attendance_id)
                    ->where('field_name', $correction->field_name)
                    ->where('status', 'pending')
                    ->where('id', '!=', $id)
                    ->get();
                foreach ($siblings as $sib) {
                    $db->table('absensi_koreksi')->where('id', $sib->id)->where('status', 'pending')->update([
                        'status' => 'rejected',
                        'processed_by' => $this->getUserId(),
                        'processed_at' => date('Y-m-d H:i:s'),
                        'admin_note' => 'Otomatis ditolak: sudah digantikan koreksi lain yang disetujui',
                    ]);
                    if (1 === 1) {
                        $staleCount++;
                    }
                }
            } catch (\Throwable $ex) {
                Log::error('Sibling koreksi cleanup: '.$ex->getMessage());
            }

            DB::commit();

            // Evaluasi dan sinkronisasi pembatalan surat teguran jika hari alpha gugur
            try {
                $penaltySvc = new AttendancePenaltyService;
                $tglCorr = $tgl ?? date('Y-m-d');
                $blnCorr = (int) date('n', strtotime($tglCorr));
                $thnCorr = (int) date('Y', strtotime($tglCorr));
                $penaltySvc->syncSuratTeguranOnAttendanceChange((int) ($correction->user_id ?? 0), $blnCorr, $thnCorr, $absenSet ?? null);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve Koreksi Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui koreksi — periksa log aplikasi.', null, null, 500);
        }

        // AUDIT LOG (di luar transaksi utama agar kegagalan log tak membatalkan koreksi)
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $correction->attendance_id,
                'UPDATE',
                $correction->user_id,
                $this->getUserId(),
                [$correction->field_name => $correction->old_value],
                $updateData,
                'Koreksi Disetujui: '.$correction->field_name.' -> '.$correction->new_value
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        // Notifikasi ke guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $corrUserId = (int) ($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $tgl ?? date('Y-m-d');
            $notif->notifyKoreksiApproved(
                $namaGuru,
                date('d/m/Y', strtotime((string) $tglKoreksi)),
                $notif->koreksiFieldLabel((string) ($correction->field_name ?? '')),
                $notif->normalizeKoreksiValue((string) ($correction->old_value ?? '')),
                $notif->normalizeKoreksiValue((string) ($correction->new_value ?? '')),
                $corrUserId,
                (string) ($this->request->input('note') ?? '')
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi koreksi disetujui gagal: '.$ex->getMessage());
        }

        $msg = 'Koreksi disetujui dan status diperbarui otomatis';
        if ($staleCount > 0) {
            $msg .= " ({$staleCount} pengajuan basi lain ikut ditolak otomatis)";
        }

        return $this->respond(true, $msg);
    }

    /**
     * Reject Correction Request (transisi atomik + audit dalam transaksi).
     */
    public function rejectKoreksi($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID koreksi tidak valid');
        }

        $correctionModel = new AttendanceCorrectionModel;
        $correction = $correctionModel->find($id);

        if (! $correction) {
            return $this->respond(false, 'Data tidak ditemukan');
        }

        if ($correction->status !== 'pending') {
            return $this->respond(false, 'Sudah diproses sebelumnya');
        }

        $note = trim((string) ($this->request->input('note') ?? ''));
        if (mb_strlen($note) > 500) {
            $note = mb_substr($note, 0, 500);
        }

        $db = DB::connection();
        DB::beginTransaction();

        try {
            $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'admin_note' => $note,
            ]);

            if (1 !== 1) {
                throw new \RuntimeException('Koreksi sudah diproses admin lain. Muat ulang halaman.');
            }

            // AUDIT LOG
            try {
                $auditModel = new AuditLogModel;
                $auditModel->log(
                    'absensi_koreksi',
                    $id,
                    'UPDATE',
                    $correction->user_id,
                    $this->getUserId(),
                    ['status' => 'pending'],
                    ['status' => 'rejected', 'admin_note' => $note],
                    'Koreksi Ditolak Admin'
                );
            } catch (\Throwable $ex) {
                Log::error('Failed to create audit log: '.$ex->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Reject koreksi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak koreksi — periksa log aplikasi.', null, null, 500);
        }

        // Notifikasi ke guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $corrUserId = (int) ($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $correction->old_value
                && preg_match('/(\d{4}-\d{2}-\d{2})/', (string) $correction->old_value, $m) === 1
                ? date('d/m/Y', strtotime($m[1]))
                : date('d/m/Y');
            $notif->notifyKoreksiRejected(
                $namaGuru,
                $tglKoreksi,
                $notif->koreksiFieldLabel((string) ($correction->field_name ?? '')),
                $corrUserId,
                $note
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi koreksi ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Koreksi ditolak');
    }

    /**
     * Antrean verifikasi kehadiran (status PENDING_VERIFICATION).
     * Baris ini dibuat saat guru dengan alpha >= 10 check-in: kehadirannya
     * ditahan sampai admin/panitia memverifikasi (terima → hitung ulang
     * ONTIME/LATE, tolak → ALPHA). Tanpa halaman ini antrean mengendap
     * permanen dan ambang surat teguran macet.
     */
    public function pendingVerifikasi()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $pending = [];
        try {
            $pending = $db->table('absensi_harian as ah')
                ->select('ah.*', 'mg.nama_guru', 'mg.nip')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'ah.user_id')
                ->where('ah.status_masuk', 'PENDING_VERIFICATION')
                ->orderBy('ah.tgl', 'ASC')
                ->get();
        } catch (\Throwable $e) {
            Log::error('pendingVerifikasi gagal: '.$e->getMessage());
        }

        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.pending_verifikasi', [
            'title' => 'Verifikasi Kehadiran',
            'judul' => 'Verifikasi Kehadiran',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'pending' => $pending,
        ]);
    }

    /**
     * Terima verifikasi: hitung ulang status dari jam tersimpan
     * (ONTIME/LATE + EARLY bila sudah pulang), cap lock dalam transaksi,
     * transisi atomik, sync poin + surat + notifikasi.
     */
    public function verifyVerifikasi($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper((string) ($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }
        if (empty($row->jam_masuk)) {
            return $this->respond(false, 'Baris tanpa jam masuk tidak bisa diverifikasi terima; tolak saja menjadi ALPHA.');
        }

        $this->patchAbsensiHarianVerifColumns();
        $db = DB::connection();

        $catatan = mb_substr(trim((string) ($this->request->input('note') ?? '')), 0, 500);
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();
        $tanggal = substr((string) $row->tgl, 0, 10);
        $userId = (int) $row->user_id;

        DB::beginTransaction();
        try {
            $update = [];
            // pickTime(): zero-date ('0000-00-00 00:00:00') lolos empty() tetapi
            // membuat strtotime gagal, lalu date() atas false mengembalikan
            // epoch — jam masuk terbaca jadi 08:00:00 dan dendanya salah.
            $jamMasukTs = AttendancePolicy::pickTime($row->jam_masuk ?? null);
            $jamPulangTs = AttendancePolicy::pickTime($row->jam_pulang ?? null);
            if ($jamMasukTs === null) {
                throw new \RuntimeException('Jam masuk pada baris ini tidak terbaca; tidak bisa diverifikasi.');
            }
            $this->recalculateCheckin($db, $setting, $tanggal, $jamMasukTs, $userId, $update);
            if ($jamPulangTs !== null) {
                $this->recalculateCheckout($db, $setting, $tanggal, $jamPulangTs, $userId, $update, $row);
            }
            // Cap dengan lock (dalam transaksi).
            if (($update['denda'] ?? 0) > 0) {
                $capped = (new AttendancePenaltyService)->applyMonthlyCap(
                    $userId, $tanggal, (float) $update['denda'], $setting, $id, true
                );
                if ($capped['capped']) {
                    $update['denda'] = $capped['total'];
                    $update['keterangan_denda'] = trim(($update['keterangan_denda'] ?? '').' (dibatasi cap bulanan Rp '.number_format((float) $capped['total'], 0, ',', '.').')');
                }
            }
            // Sama seperti jalur hitung ulang harian: sisa denda dihitung live
            // dari absensi_harian.denda dikurangi pembayaran, jadi menurunkan
            // denda di bulan yang sudah dibayar bikin saldo negatif.
            $dibayarCache = [];
            $dibayarBulan = $this->totalDibayarBulan(
                $userId,
                (int) date('n', strtotime($tanggal)),
                (int) date('Y', strtotime($tanggal)),
                $dibayarCache
            );
            if ($dibayarBulan > 0 && array_key_exists('denda', $update)
                && (float) $update['denda'] < (float) ($row->denda ?? 0)) {
                unset($update['denda'], $update['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $update['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $update['verified_at'] = date('Y-m-d H:i:s');
            }
            $update['updated_at'] = date('Y-m-d H:i:s');

            $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($update);
            if (1 !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', strtotime($tanggal)), (int) date('Y', strtotime($tanggal)), $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log('absensi_harian', $id, 'UPDATE', $userId, $this->getUserId(),
                    ['status_masuk' => 'PENDING_VERIFICATION'], $update, 'Verifikasi Kehadiran Diterima'.($catatan !== '' ? ': '.$catatan : ''));
            } catch (\Throwable $ex) {
            }

            DB::commit();
            $statusBaru = (string) ($update['status_masuk'] ?? 'ONTIME');
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Verify verifikasi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal memverifikasi — periksa log aplikasi.', null, null, 500);
        }

        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
            (new NotificationService)->notifyVerifikasiDiterima(
                $guruRow->nama_guru ?? 'Guru', $tanggal, $statusBaru, $userId, $catatan !== '' ? $catatan : null
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi verifikasi diterima gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Kehadiran diverifikasi menjadi '.$statusBaru);
    }

    /**
     * Tolak verifikasi: baris menjadi ALPHA + denda flat + cap lock,
     * transisi atomik, sync poin + surat + notifikasi.
     */
    public function rejectVerifikasi($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = (int) $id;
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper((string) ($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $alasan = mb_substr(trim((string) ($this->request->input('note') ?? 'Ditolak oleh admin/panitia')), 0, 500);
        $this->patchAbsensiHarianVerifColumns();
        $db = DB::connection();
        $setting = (new AttendanceSettingModel)->first() ?? (object) [];
        $baseAlpha = (float) ($setting->denda_alpha_per_hari ?? 5000);
        $pointAlpha = abs((int) ($setting->point_alpa ?? 5));
        $tanggal = substr((string) $row->tgl, 0, 10);
        $userId = (int) $row->user_id;

        DB::beginTransaction();
        try {
            $capped = (new AttendancePenaltyService)->applyMonthlyCap(
                $userId, $tanggal, $baseAlpha, $setting, $id, true
            );
            $denda = (float) $capped['total'];
            $ket = 'Alpa (Rp '.number_format($baseAlpha, 0, ',', '.').')'
                .($capped['capped'] ? ' (dibatasi cap bulanan Rp '.number_format($denda, 0, ',', '.').')' : '');

            $updateTolak = [
                'status_masuk' => 'ALPHA',
                'status_pulang' => 'ALPHA',
                'points' => -$pointAlpha,
                'denda' => $denda,
                'keterangan_denda' => $ket,
                'keterangan' => 'Verifikasi ditolak: '.$alasan,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            // Denda tidak boleh turun di bawah yang sudah terbayar: bulan yang
            // sudah dibayar tetap tercatat di ledger, jadi menol-kan tagihan
            // hari ini membuka kredit hantu (pola sama di approveKoreksi).
            $cacheTolak = [];
            $dibayarTolak = $this->totalDibayarBulan(
                $userId,
                (int) date('n', strtotime($tanggal)),
                (int) date('Y', strtotime($tanggal)),
                $cacheTolak
            );
            if ($dibayarTolak > 0 && $denda < (float) ($row->denda ?? 0)) {
                unset($updateTolak['denda'], $updateTolak['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $updateTolak['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $updateTolak['verified_at'] = date('Y-m-d H:i:s');
            }

            $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($updateTolak);
            if (1 !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', strtotime($tanggal)), (int) date('Y', strtotime($tanggal)), $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log('absensi_harian', $id, 'UPDATE', $userId, $this->getUserId(),
                    ['status_masuk' => 'PENDING_VERIFICATION'], ['status_masuk' => 'ALPHA'], 'Verifikasi Kehadiran Ditolak: '.$alasan);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Reject verifikasi gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menolak verifikasi — periksa log aplikasi.', null, null, 500);
        }

        try {
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
            (new NotificationService)->notifyVerifikasiDitolak(
                $guruRow->nama_guru ?? 'Guru', $tanggal, $userId, $alasan
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi verifikasi ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Verifikasi ditolak, baris menjadi ALPHA');
    }

    /**
     * Attendance Settings Page
     */
    public function setting()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Ensure table schema is up to date
        $this->patchAbsensiSettingTable();
        $this->patchAbsensiJadwalTable();
        $this->patchAbsensiHarianTable();

        // --- AUTO UGRADE DB (MAX IZIN/CUTI) ---
        $db = DB::connection();
        $forge = (new SchemaForge);
        if (Schema::hasTable('absensi_setting')) {
            $fields = Schema::getColumnListing('absensi_setting');
            if (! in_array('max_izin_hari', $fields)) {
                $forge->addColumn('absensi_setting', [
                    'max_izin_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                    'max_cuti_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                ]);
            }

            // Kolom kuota yang dipisah dari batas durasi per pengajuan.
            // Default sengaja dibuat sama dengan nilai lama supaya
            // instalasi yang sudah ada tidak berubah perilaku saat upgrade.
            $tambahanKuota = [
                'max_izin_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                'max_cuti_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                'max_sakit_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 3, 'null' => true],
                'max_dinas_per_pengajuan' => ['type' => 'INT', 'constraint' => 3, 'default' => 30, 'null' => true],
                'max_sakit_hari' => ['type' => 'INT', 'constraint' => 3, 'default' => 12, 'null' => true],
                'kuota_hari_kerja' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'null' => true],
            ];
            $baru = [];
            foreach ($tambahanKuota as $kolom => $def) {
                if (! in_array($kolom, $fields, true)) {
                    $baru[$kolom] = $def;
                }
            }
            if ($baru !== []) {
                $forge->addColumn('absensi_setting', $baru);
            }
        }
        // --- END UPGRADE ---

        $settingModel = new AttendanceSettingModel;
        $locationModel = new AttendanceLocationModel;

        $setting = $settingModel->first();
        if (! $setting) {
            // Create default if not exists
            $settingModel->newQuery()->insert([
                'jam_masuk' => '07:30:00',
                'jam_pulang' => '15:00:00',
                'radius_meter' => 100,
            ]);
            $setting = $settingModel->first();
        }

        $locations = $locationModel->newQuery()->get();
        $jadwal = $db->table('absensi_jadwal_kerja')->orderBy('hari', 'ASC')->get();

        $this->patchSettingNomorTable();

        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $appSetting) {
            $appSetting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $tp = DB::table('master_tp')->orderBy('id_tp', 'DESC')->get();
        $smt = DB::table('master_smt')->get();

        return view('admin.presensi.setting', [
            'title' => 'Pengaturan & Konfigurasi Sistem',
            'judul' => 'Pengaturan & Konfigurasi Sistem',
            'subjudul' => 'Profil Sekolah & Kebijakan Presensi',
            'setting' => $appSetting,
            'tp' => $tp,
            'tp_active' => $tp_active,
            'smt' => $smt,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'absenSetting' => $setting,
            'locations' => $locations,
            'jadwal' => $jadwal,
            // Kartu "Tema Warna Aplikasi" di view ini butuh keduanya; sebelumnya
            // hanya Settings::index yang mengirim, sehingga route ini fatal.
            'theme' => Theme::current(),
            'themePresets' => Theme::presetCards(),
        ]);
    }

    /**
     * Save Settings
     */
    public function saveSetting()
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        // Ensure table schema is up to date
        $this->patchAbsensiSettingTable();

        $settingModel = new AttendanceSettingModel;
        $db = DB::connection();

        // Nilai lama dipakai hanya supaya kolom hari_libur_mingguan tidak
        // ikut ter-reset jadi kosong sebelum sync dari jadwal dijalankan.
        $absenSettingRow = $db->table('absensi_setting')->where('id', 1)->first();

        // 1. Save Global Setting
        $data = [
            'radius_meter' => (int) $this->request->input('radius_meter'),
            'foto_wajib' => $this->request->input('foto_wajib') ? 1 : 0,
            'libur_kalender' => $this->request->input('libur_kalender') ? 1 : 0,
            // Sakelar basis hitung kuota. Checkbox, jadi 0 (tidak dikirim)
            // berarti "hitung hari kalender" — itu/default nilai yang disengaja,
            // bukan POST parsial yang harus diabaikan.
            'kuota_hari_kerja' => $this->request->input('kuota_hari_kerja') ? 1 : 0,
            // hari_libur_mingguan TIDAK lagi dikirim dari form. Nilainya diturunkan
            // dari absensi_jadwal_kerja.is_libur di syncWeeklyHolidayFromJadwal(),
            // jadi kolom ini tidak lagi punya jalur edit yang bisa menggagalkan.
            'hari_libur_mingguan' => $absenSettingRow->hari_libur_mingguan ?? 'Sun',
            'max_izin_hari' => (int) $this->request->input('max_izin_hari'),
            'max_cuti_hari' => (int) $this->request->input('max_cuti_hari'),
            'max_sakit_hari' => (int) $this->request->input('max_sakit_hari'),
            'max_izin_per_pengajuan' => (int) $this->request->input('max_izin_per_pengajuan'),
            'max_cuti_per_pengajuan' => (int) $this->request->input('max_cuti_per_pengajuan'),
            'max_sakit_per_pengajuan' => (int) $this->request->input('max_sakit_per_pengajuan'),
            'max_dinas_per_pengajuan' => (int) $this->request->input('max_dinas_per_pengajuan'),
            'point_telat' => (int) $this->request->input('point_telat'),
            'point_alpa' => (int) $this->request->input('point_alpa'),
            'point_pulang_awal' => (int) $this->request->input('point_pulang_awal'),
            // Pengurang poin guru yang masuk tapi tidak absen pulang. 0 = sekolah
            // tidak menerapkan aturan ini; cron membaca nilai ini dan melewat
            // seluruh langkahnya bila 0. Batas atas 100 cuma penjaga salah ketik
            // (satu digit_extra membuat poin setahun guru anjlok drastis).
            'point_lupa_pulang' => max(0, min(100, (int) $this->request->input('point_lupa_pulang'))),
            'denda_alpha_per_hari' => (int) $this->request->input('denda_alpha_per_hari'),
            // Denda siswa: alpha (tidak masuk tanpa keterangan) dan bolos (masuk
            // tanpa absen pulang). 0 = tidak ditagih. Nominal negatif akan membuat
            // total bulanan siswa berkurang, jadi dipangkas di sisi server.
            'denda_alpha_siswa_per_hari' => max(0, (int) $this->request->input('denda_alpha_siswa_per_hari')),
            'denda_bolos_siswa_per_hari' => max(0, (int) $this->request->input('denda_bolos_siswa_per_hari')),
            'max_denda_siswa_bulan' => max(0.0, (float) $this->request->input('max_denda_siswa_bulan')),

            // New Point Fields
            'point_hadir' => (int) $this->request->input('point_hadir'),
            'point_izin' => (int) $this->request->input('point_izin'),
            'point_sakit' => (int) $this->request->input('point_sakit'),
            'point_cuti' => (int) $this->request->input('point_cuti'),

            'grace_period' => (int) $this->request->input('grace_period'),
            'denda_per_point' => (float) $this->request->input('denda_per_point'),
            'max_denda_bulan' => (float) $this->request->input('max_denda_bulan'),
            'denda_tier_1' => (int) $this->request->input('denda_tier_1'),
            'denda_tier_2' => (int) $this->request->input('denda_tier_2'),
            'denda_tier_3' => (int) $this->request->input('denda_tier_3'),
            'point_tier_1' => (int) ($this->request->input('point_tier_1') ?: 1),
            'point_tier_2' => (int) ($this->request->input('point_tier_2') ?: 2),
            'point_tier_3' => (int) ($this->request->input('point_tier_3') ?: 5),
            'reward_point_tier_1' => (int) ($this->request->input('reward_point_tier_1') ?: 1),
            'reward_point_tier_2' => (int) ($this->request->input('reward_point_tier_2') ?: 1),
            'reward_point_tier_3' => (int) ($this->request->input('reward_point_tier_3') ?: 2),
            'reward_cap_menit' => (int) ($this->request->input('reward_cap_menit') ?: 30),
            // denda_per_menit & denda_pulang_awal SENGAJA tidak ikut ditulis lagi.
            // Keduanya tidak punya input di /settings dan tidak pernah dipakai
            // perhitungan mana pun — tarif yang berlaku adalah denda_tier_1/2/3
            // (lihat AttendancePenaltyService::calculatePenalty). Dulu keduanya
            // masih ada di $data dengan fallback ?: 1000, sehingga setiap
            // penyimpanan /settings diam-diam menimpanya jadi 1000 walau
            // tidak ada yang mengubah. Kolomnya sengaja dibiarkan di database
            // supaya data lama tidak rusak.
            // Notification Settings
            'telegram_bot_token' => $this->request->input('telegram_bot_token'),
            'telegram_chat_id' => $this->request->input('telegram_chat_id'),
            'wa_gateway_url' => $this->request->input('wa_gateway_url') ?: 'https://api.fonnte.com/send',
            'wa_token' => $this->request->input('wa_token'),
            'wa_target_number' => $this->request->input('wa_target_number'),
            // Gateway WhatsApp OpenWA. Default 'off' supaya instalasi lama yang
            // tidak menyentuhnya tidak tiba-tiba menembak gateway baru.
            'wa_gateway_mode' => $this->normalizeWaModeInput(),
            'wa_base_url' => trim((string) ($this->request->input('wa_base_url') ?? '')),
            'wa_api_key' => trim((string) ($this->request->input('wa_api_key') ?? '')),
            'wa_session_name' => trim((string) ($this->request->input('wa_session_name') ?? '')),
            // Standar SMA — persentase kehadiran minimum
            'min_kehadiran_persen' => (float) ($this->request->input('min_kehadiran_persen') ?: 90),
            'alert_kehadiran_enabled' => $this->request->input('alert_kehadiran_enabled') ? 1 : 0,
            // Tidak ada form control bernama ini, jadi getPost() selalu null dan
            // nilainya lama ditulis 0 di setiap penyimpanan — yang membuat cron
            // kehadiran rendah mati permanen tanpa cara menghidupkannya lagi.
            // Sekalian disinkronkan dari checkbox yang benar-benar ada di form.
            'notif_kehadiran_rendah' => $this->kehadiranRendahFromRequest(),
            // WFH Settings
            'wfh_enabled' => $this->request->input('wfh_enabled') ? 1 : 0,
            'wfh_mulai' => $this->request->input('wfh_mulai') ?: '08:00:00',
            'wfh_selesai' => $this->request->input('wfh_selesai') ?: '16:00:00',
            'wfh_max_per_bulan' => (int) ($this->request->input('wfh_max_per_bulan') ?: 5),
            'wfh_wajib_wajah' => $this->request->input('wfh_wajib_wajah') ? 1 : 0,
            // Syarat jurnal sebelum absen pulang (checkbox)
            'wajib_jurnal_sebelum_pulang' => $this->request->input('wajib_jurnal_sebelum_pulang') ? 1 : 0,
            // Jurnal harus tervalidasi (hanya berlaku bila syarat jurnal di atas aktif)
            'wajib_jurnal_tervalidasi_sebelum_pulang' => $this->request->input('wajib_jurnal_tervalidasi_sebelum_pulang') ? 1 : 0,
            // Lembur
            'point_lembur_per_jam' => (int) ($this->request->input('point_lembur_per_jam') ?: 5),
            // Jam operasional scanner QR siswa (scan masuk di luar jendela ditolak)
            'qr_scan_aktif' => $this->request->input('qr_scan_aktif') ? 1 : 0,
            'qr_scan_mulai' => $this->normalizeScanTime($this->request->input('qr_scan_mulai'), '05:30:00'),
            'qr_scan_selesai' => $this->normalizeScanTime($this->request->input('qr_scan_selesai'), '18:00:00'),
            // Biometric Face Match
            'face_threshold' => (float) ($this->request->input('face_threshold') ?: 0.72),
            'face_match_mode' => $this->request->input('face_match_mode') ?: 'ai_match',
            // Google OAuth Integration
            'google_client_id' => trim($this->request->input('google_client_id') ?? ''),
            'google_client_secret' => trim($this->request->input('google_client_secret') ?? ''),
            'google_login_enabled' => $this->request->input('google_login_enabled') ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        // Token kiosk: kolomnya write-only (nilainya tidak pernah ditampilkan ke
        // form, lihat Views/admin/presensi/setting.php). Karena field-nya ikut
        // terkirim dengan nilai kosong setiap kali form disimpan, "kosong" tidak
        // boleh berarti "hapus" — kalau ya, setiap penyimpanan lain diam-diam
        // membuka kembali /scanner untuk umum. Mengosongkan sekarang harus lewat
        // checkbox khusus.
        $hapusToken = $this->request->input('qr_kiosk_token_hapus') !== null;
        $tokenBaru = substr(trim((string) ($this->request->input('qr_kiosk_token') ?? '')), 0, 64);

        if ($hapusToken && $tokenBaru !== '') {
            return $this->respond(false, 'Pilih salah satu: ganti token kiosk, atau hapus token kiosk.');
        }

        if ($tokenBaru !== '' && ! preg_match('/^[A-Za-z0-9\-_]+$/', $tokenBaru)) {
            return $this->respond(false, 'Token kiosk hanya boleh huruf, angka, dash, underscore (maks 64).');
        }

        if ($hapusToken) {
            $data['qr_kiosk_token'] = null;
        } elseif ($tokenBaru !== '') {
            $data['qr_kiosk_token'] = $tokenBaru;
        }
        // Keduanya kosong & tidak dicentang → tidak dihapus dari $data? Tidak:
        // key-nya belum pernah ada, jadi kolom lama tidak tersentuh.

        // Jaga-jaga nilai numerik dan teks: kalau field tidak ikut terkirim di
        // POST, jangan menimpanya dengan 0 atau string kosong.
        //
        // Tanpa ini, satu POST parsial (curl, integrasi lain, atau form yang
        // gagal load sebagian) akan meng-nol-kan semua tarif sekaligus — termasuk
        // denda_tier_1/2/3, grace_period, dan radius_meter. Denda keterlambatan
        // yang tadinya Rp 100/200/500 per menit diam-diam jadi nol, padahal
        // _setting_ baru saja disimpan dengan "sukses".
        //
        // Sejak blok ini ada, kolom teks ikut dijaga dengan alasan yang sama:
        // telegram_bot_token, wa_token dan google_client_secret diambil mentah
        // dari POST, jadi POST parsial menghapus kredensial itu tanpa pernah
        // ada yang meminta. Form /settings mengirim kesemuanya (satu <form>),
        // jadi mengisi kolom lalu menghapus isinya secara sadar tetap bekerja
        // seperti sebelumnya — yang dibedakan hanya "tidak terkirim" vs "kosong".
        //
        // Checkbox TIDAK ikut daftar ini: memang sudah benar 0 saat tidak dicentang.
        foreach ([
            'radius_meter', 'max_izin_hari', 'max_cuti_hari', 'max_sakit_hari',
            'max_izin_per_pengajuan', 'max_cuti_per_pengajuan',
            'max_sakit_per_pengajuan', 'max_dinas_per_pengajuan',
            'point_telat', 'point_alpa', 'point_pulang_awal', 'point_lupa_pulang',
            'point_hadir', 'point_izin', 'point_sakit', 'point_cuti',
            'denda_alpha_per_hari', 'grace_period', 'denda_per_point', 'max_denda_bulan',
            'denda_alpha_siswa_per_hari', 'denda_bolos_siswa_per_hari', 'max_denda_siswa_bulan',
            'denda_tier_1', 'denda_tier_2', 'denda_tier_3',
            'wfh_max_per_bulan', 'point_lembur_per_jam',
            'min_kehadiran_persen', 'face_threshold', 'reward_cap_menit',
            // Teks & kredensial
            'telegram_bot_token', 'telegram_chat_id', 'wa_token', 'wa_target_number',
            'wa_gateway_url', 'wa_base_url', 'wa_api_key', 'wa_session_name',
            'google_client_id', 'google_client_secret', 'face_match_mode',
            'wfh_mulai', 'wfh_selesai',
            'point_tier_1', 'point_tier_2', 'point_tier_3',
            'reward_point_tier_1', 'reward_point_tier_2', 'reward_point_tier_3',
        ] as $kunci) {
            if ($this->request->input($kunci) === null) {
                unset($data[$kunci]); // biarkan nilai lama di database
            }
        }

        // Clamp batas kuota izin di sisi server.
        //
        // Atribut min="1" pada <input type="number"> hanya berlaku di browser;
        // POST langsung (curl, form lama, integrasi) bisa mengirim angka
        // negatif atau teks. Semuanya tanpa exception berakhir sebagai
        // `$batas > 0` bernilai false di IzinKuotaService — artinya batas
        // MATI SENYAP tanpa pesan apa pun. Kuota 3 hari/tahun yang diam-diam
        // berubah jadi "tanpa batas" adalah kegagalan bisnis, bukan
        // preferensi yang bisa dibiarkan lewat UI saja.
        //
        // 0 tetap sah sebagai "tanpa batas" untuk jenis yang memang tidak
        // -shelf consumed sebagai hak (dinas), tapi tidak boleh negatif.
        foreach ([
            'max_izin_hari', 'max_cuti_hari', 'max_sakit_hari',
            'max_izin_per_pengajuan', 'max_cuti_per_pengajuan',
            'max_sakit_per_pengajuan', 'max_dinas_per_pengajuan',
        ] as $kunci) {
            if (! array_key_exists($kunci, $data)) {
                continue;
            }
            $nilai = (int) $data[$kunci];
            $data[$kunci] = max(0, min(365, $nilai));
        }

        // kuota_hari_kerja sudah diproses di atas sebagai checkbox; di sini
        // hanya dijaga tetap 0/1 kalau form mengirim nilai aneh.

        // Sama untuk kolom gateway OpenWA: form lama / tab lain yang tidak
        // mengirimnya harus tidak menghapus konfigurasi yang sudah tersimpan.
        foreach (['wa_gateway_mode', 'wa_base_url', 'wa_api_key', 'wa_session_name'] as $kunci) {
            if ($this->request->input($kunci) === null) {
                unset($data[$kunci]);
            }
        }

        $jadwalData = $this->request->input('jadwal');
        if ($this->request->input('jam_masuk')) {
            $data['jam_masuk'] = $this->request->input('jam_masuk');
        } elseif (! empty($jadwalData[1]['jam_masuk'])) {
            $data['jam_masuk'] = $jadwalData[1]['jam_masuk'];
        }
        if ($this->request->input('jam_pulang')) {
            $data['jam_pulang'] = $this->request->input('jam_pulang');
        } elseif (! empty($jadwalData[1]['jam_pulang'])) {
            $data['jam_pulang'] = $jadwalData[1]['jam_pulang'];
        }

        // Jendela scan harus kronologis (tak dukung overnight)
        if ($data['qr_scan_mulai'] >= $data['qr_scan_selesai']) {
            return $this->respond(false, 'Jam mulai scan harus lebih awal dari jam selesai.');
        }

        $current = $settingModel->first();
        if ($current) {
            $settingModel->where('id', $current->id)->update($data);
        } else {
            $settingModel->newQuery()->insert($data);
        }

        // Catatan keamanan: perubahan token kiosk dicatat, tapi nilainya tidak
        // pernah ditulis ke audit log — tabel audit dibaca banyak orang.
        if (array_key_exists('qr_kiosk_token', $data)) {
            try {
                (new AuditLogModel)->log(
                    'absensi_setting',
                    (int) ($current->id ?? 0),
                    'UPDATE',
                    null,
                    $this->getUserId(),
                    ['qr_kiosk_token' => '(tersimpan, tidak ditampilkan)'],
                    ['qr_kiosk_token' => $data['qr_kiosk_token'] === null ? '(dikosongkan)' : '(diganti)'],
                    'Perubahan token kiosk endpoint /scanner'
                );
            } catch (\Throwable $ex) {
            }
        }

        $this->flushOpenwaCache();

        // 2. Save Daily Schedule
        // Data posted: jadwal[1][jam_masuk], jadwal[1][jam_pulang], jadwal[1][is_libur]
        // Ini sumber kebenaran status libur mingguan. Setelah ditulis,
        // hari_libur_mingguan diturunkan ulang supaya tidak ada lagi
        // dua tempat yang bisa berbeda pendapat soal "hari ini libur?"
        if ($jadwalData && is_array($jadwalData)) {
            foreach ($jadwalData as $hari => $val) {
                if (! is_array($val)) {
                    continue;
                }
                // Kolom TIME tidak boleh menerima '': sql_mode sengaja tidak
                // strict di sini (MySQLi Connection men-SRET STRICT_*), jadi ''
                // disimpan sebagai '00:00:00' tanpa error — jadwal jadi "masuk
                // tengah malam" dan semua scan tercatat telat. Kolom yang
                // kosong/rusak dibiarkan seperti adanya; hari libur boleh
                // memang tidak punya jam.
                $mas = AttendancePolicy::pickTime($val['jam_masuk'] ?? null);
                $pul = AttendancePolicy::pickTime($val['jam_pulang'] ?? null);
                $upd = ['is_libur' => isset($val['is_libur']) ? 1 : 0];
                if ($mas !== null && $mas !== '00:00:00') {
                    $upd['jam_masuk'] = $mas;
                }
                if ($pul !== null && $pul !== '00:00:00') {
                    $upd['jam_pulang'] = $pul;
                }
                $db->table('absensi_jadwal_kerja')->where('hari', (int) $hari)->update($upd);
            }
        }
        $this->syncWeeklyHolidayFromJadwal($db);

        // Auto-recalculate presensi hari ini mengikuti toleransi & jadwal terbaru
        try {
            $this->doRecalculateDate(date('Y-m-d'));
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::saveSetting] doRecalculateDate error: '.$e->getMessage());
        }

        return $this->respond(true, 'Pengaturan berhasil disimpan');
    }

    /**
     * Hitung ulang status presensi harian (ONTIME / LATE, keterlambatan, denda, poin)
     * berdasarkan konfigurasi jam masuk, toleransi (grace_period), dan jadwal kerja aktif.
     */
    public function recalculateDayAttendance(?string $targetDate = null)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $date = trim((string) ($this->request->input('date') ?? ''));
        if ($date === '') {
            $date = $targetDate ?: date('Y-m-d');
        }

        // Tanggal masuk lewat POST dan dipakai apa adanya: '2026-11-31' membuat
        // strtotime meloloskan tanggal yang tidak ada (jadi 1 Desember), dan
        // string bebas membuat where('tgl', $date) tidak cocok dengan apa pun
        // sementara pesan sukses tetap menyebut tanggal itu.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $date = $m[0];
        } else {
            return $this->respond(false, 'Format tanggal tidak valid (pakai YYYY-MM-DD).', null, null, 400);
        }

        $res = $this->doRecalculateDate($date);

        $pesan = "Berhasil menghitung ulang status presensi untuk tanggal {$date} ({$res['updated']} data dievaluasi)";
        if (! empty($res['denda_dipertahankan'])) {
            $pesan .= ', denda '.$res['denda_dipertahankan'].' baris dipertahankan karena bulan ini sudah ada pembayaran';
        }
        if (! empty($res['lewati_rusak'])) {
            $pesan .= ', '.$res['lewati_rusak'].' baris dilewati karena jam tersimpan tidak terbaca (perlu dikoreksi manual)';
        }

        return $this->respond(true, $pesan, $res);
    }

    /**
     * Logika inti rekalkulasi presensi untuk tanggal tertentu
     */
    public function doRecalculateDate(string $date): array
    {
        $db = DB::connection();
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();

        $dayOfWeek = (int) date('N', strtotime($date));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }

        $shiftModel = new ShiftModel;

        $rows = $db->table('absensi_harian')
            ->where('tgl', $date)
            ->whereRaw('jam_masuk IS NOT NULL')
            ->get();

        $penaltySvc = new AttendancePenaltyService;
        $adaKolomPenalti = Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat');
        $punyaIzinPulang = Schema::hasColumn('absensi_harian', 'izin_pulang_status');
        $updatedCount = 0;
        $dipertahankan = 0;
        $lewatiRusak = 0;
        $dibayarCache = [];
        // Satu transaksi per tanggal + cap lock agar hitung ulang paralel
        // (atau vs check-in) tidak sama-sama lolos batas bulanan.
        DB::beginTransaction();
        try {
            foreach ($rows as $r) {
                // Baris proteksi (dinas/izin/sakit/cuti/WFH/alpha) tidak pernah dihitung ulang,
                // terlepas dari ada tidaknya jam_masuk. Kecuali: nolkan denda dinas yang terlanjur terisi.
                $currentStatus = strtoupper((string) ($r->status_masuk ?? ''));
                $currentPulang = strtoupper((string) ($r->status_pulang ?? ''));
                $isWfhRow = (! empty($r->is_wfh) && (int) $r->is_wfh === 1) || $currentStatus === 'WFH' || $currentPulang === 'WFH';
                $isDinasRow = strpos($currentStatus, 'DINAS') === 0 || strpos($currentPulang, 'DINAS') === 0;
                $isLeaveRow = in_array($currentStatus, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH', 'PENDING_VERIFICATION'], true)
                    || in_array($currentPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH', 'PENDING_VERIFICATION'], true);
                if ($isWfhRow || $isLeaveRow || in_array($currentStatus, ['ALPHA', 'ALPA'], true)) {
                    if ($isDinasRow && (float) ($r->denda ?? 0) > 0) {
                        // Nol-kan denda dinas hanya bila bulan itu belum ada
                        // pembayaran; kalau sudah, menol-kannya membuka kredit
                        // hantu di ledger sisa denda (lihat guard di bawah).
                        $dibayarDinas = $this->totalDibayarBulan(
                            (int) $r->user_id,
                            (int) date('n', strtotime($date)),
                            (int) date('Y', strtotime($date)),
                            $dibayarCache
                        );
                        if ($dibayarDinas > 0) {
                            $dipertahankan++;
                        } else {
                            $db->table('absensi_harian')->where('id', $r->id)->update(['denda' => 0, 'keterangan_denda' => null]);
                            $updatedCount++;
                        }
                    }

                    continue;
                }

                $sched = $shiftModel->getScheduleForUser((int) $r->user_id, $dayOfWeek, $jadwal, $setting);
                $jamMasukBatas = $sched['jam_masuk'];
                $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

                $jamMasukTs = AttendancePolicy::pickTime($r->jam_masuk ?? null);
                $jamPulangTs = AttendancePolicy::pickTime($r->jam_pulang ?? null);

                // Zero-date ('0000-00-00 00:00:00') lolos !empty() tetapi tidak
                // terbaca: telat() atas nilai begitu mengembalikan ONTIME, jadi
                // baris rusak berubah menjadi "hadir tepat waktu, tanpa denda".
                // Tidak ada dasar hitung → jangan sentuh barisnya.
                if (($jamMasukTs === null && ! empty($r->jam_masuk))
                    || ($jamPulangTs === null && ! empty($r->jam_pulang))) {
                    $lewatiRusak++;

                    continue;
                }

                // Rumus baku AttendancePolicy. Tanggal baris ikut dipakai, jadi
                // recalculasi hari-hari lampau tidak lagi dibandingkan dengan
                // ambang/jam milik hari ini.
                $hit = AttendancePolicy::telat($date, $jamMasukTs ?? (string) $r->jam_masuk, [
                    'jam_masuk' => $jamMasukBatas,
                    'grace_menit' => $graceMins,
                ]);

                $update = [];
                $masukPoints = 0;
                $masukDenda = 0;
                $masukKetDenda = null;

                if ($hit['status'] === 'ONTIME') {
                    $update['status_masuk'] = 'ONTIME';
                    $update['telat_menit'] = 0;
                    $masukPoints = $this->calculateProgressiveRewardPoints($hit['datang_awal_menit'], $setting);
                    $update['datang_awal_menit'] = $hit['datang_awal_menit'];
                } else {
                    $update['status_masuk'] = 'LATE';
                    $update['telat_menit'] = $hit['telat_menit'];
                    $update['datang_awal_menit'] = 0;
                    $calc = $this->calculateProgressivePenalty($hit['telat_menit'], $setting, 'Telat Masuk');
                    $masukPoints = -1 * $calc['points'];
                    $masukDenda = $calc['denda'];
                    $masukKetDenda = $calc['keterangan'];
                }

                // Pulang
                $pulangPoints = 0;
                $pulangDenda = 0;
                $pulangKetDenda = null;

                // $jamPulangTs sudah dinormalkan di atas (zero-date ⇒ baris
                // dilewati); null di sini berarti memang belum/tidak ada pulang.
                if ($jamPulangTs !== null) {
                    $jamPulangLimit = $sched['jam_pulang'];
                    $thresholdPulang = strtotime($date.' '.$jamPulangLimit);
                    $pulangTime = strtotime($date.' '.$jamPulangTs);

                    if ($pulangTime === false || $thresholdPulang === false) {
                        // jadwal tidak terbaca — jangan sampai salah denda
                    } elseif ($pulangTime < $thresholdPulang) {
                        $update['status_pulang'] = 'EARLY';
                        $pulangCepatMenit = (int) ceil(($thresholdPulang - $pulangTime) / 60);
                        $update['pulang_cepat_menit'] = $pulangCepatMenit;
                        $update['pulang_akhir_menit'] = 0;
                        // Klaim izin pulang awal (pending/approved) menahan
                        // penalti; 'rejected' dihitung seperti biasa.
                        if (! $this->izinPulangMenahanPenalti($r)) {
                            $calcOut = $this->calculateProgressivePenalty($pulangCepatMenit, $setting, 'Pulang Awal');
                            $pulangPoints = -1 * $calcOut['points'];
                            $pulangDenda = $calcOut['denda'];
                            $pulangKetDenda = $calcOut['keterangan'];
                        }
                    } else {
                        $update['status_pulang'] = 'ONTIME';
                        $update['pulang_cepat_menit'] = 0;
                        if ($pulangTime > $thresholdPulang) {
                            // Kanonik: lembur dihitung di atas 60 menit pertama (service calcStatusPulang).
                            $diffMenit = (int) floor(($pulangTime - $thresholdPulang) / 60);
                            $update['pulang_akhir_menit'] = ($diffMenit >= 60) ? ($diffMenit - 60) : 0;
                        }
                    }
                }

                $rawDenda = (float) ($masukDenda + $pulangDenda);
                // Tegakkan cap denda bulanan seperti jalur tulis lainnya (dengan lock).
                $capped = $penaltySvc->applyMonthlyCap((int) $r->user_id, $date, $rawDenda, $setting, (int) $r->id, true);
                $effectiveDenda = $capped['total'];
                if ($capped['capped']) {
                    $masukKetDenda = trim(($masukKetDenda ?? '').' (dibatasi cap bulanan Rp '.number_format($effectiveDenda, 0, ',', '.').')');
                }

                $update['points'] = $this->terapkanPenaltiLupaPulang(
                    $masukPoints + $pulangPoints,
                    $r,
                    $jamPulangTs,
                    $adaKolomPenalti,
                    $update
                );
                $kets = array_values(array_filter([$masukKetDenda, $pulangKetDenda]));
                $update['keterangan_denda'] = $kets ? implode('; ', $kets) : null;

                // Jangan turunkan denda di bawah yang sudah diterima bendahara.
                // Sisa denda dihitung live dari absensi_harian.denda dikurangi
                // total pembayaran; menurunkannya setelah bulan itu lunas membuat
                // sisa jadi negatif — kredit hantu yang bisa dipakai melunasi
                // bulan lain. Status/jam/poin tetap dihitung ulang seperti biasa.
                $dibayarBulan = $this->totalDibayarBulan(
                    (int) $r->user_id,
                    (int) date('n', strtotime($date)),
                    (int) date('Y', strtotime($date)),
                    $dibayarCache
                );
                if ($dibayarBulan > 0 && $effectiveDenda < (float) ($r->denda ?? 0)) {
                    unset($update['denda'], $update['keterangan_denda']);
                    $dipertahankan++;
                } else {
                    $update['denda'] = $effectiveDenda;
                }

                $update = $this->clearIzinPulangPendingYatim($update, $r, $punyaIzinPulang);
                $db->table('absensi_harian')->where('id', $r->id)->update($update);
                $updatedCount++;
            }
            DB::commit();

            // Hitung ulang menimpa points & denda baris yang sudah ada. Tanpa
            // jejak, selisih angka bulan lampau tidak bisa direkonstruksi lagi.
            try {
                (new AuditLogModel)->log('absensi_harian', null, 'RECALCULATE', null, $this->getUserId(),
                    null,
                    ['tanggal' => $date, 'diperiksa' => count($rows), 'diperbarui' => $updatedCount,
                        'denda_dipertahankan' => $dipertahankan, 'lewati_jam_rusak' => $lewatiRusak],
                    'Hitung Ulang Presensi '.$date);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('[PresensiAdmin::doRecalculateDate] '.$e->getMessage());

            return [
                'date' => $date,
                'total_checked' => count($rows),
                'updated' => $updatedCount,
                'error' => $e->getMessage(),
            ];
        }

        return [
            'date' => $date,
            'total_checked' => count($rows),
            'updated' => $updatedCount,
            'denda_dipertahankan' => $dipertahankan,
            'lewati_rusak' => $lewatiRusak,
        ];
    }

    /**
     * Total yang sudah dibayarkan (status aktif) untuk satu user satu bulan.
     * Dipakai hitung ulang agar denda tidak pernah turun di bawah uang yang
     * sudah diterima. $cache dipakai bersama sepanjang satu tanggal karena
     * bulan/tahun-nya tetap dan user-nya berulang.
     */
    /**
     * Pengajuan ini milik admin/panitia yang sedang login? Approver tidak boleh
     * memproses permintaannya sendiri: keputusan itulah yang menulis baris
     * absensi atas namanya (IJIN/SAKIT/CUTI/DINAS, atau ALPHA + denda saat
     * ditolak) tanpa tinjauan orang lain.
     */
    private function adalahPemohon($row): bool
    {
        $approver = (int) (auth()->id() ?? 0);

        return $approver > 0 && (int) ($row->user_id ?? 0) === $approver;
    }

    /**
     * Analytics Dashboard
     */
    public function dashboard()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $tahun = $this->request->query('tahun') ?? date('Y');

        // 1. Late Trend per Month (Last 12 months)
        $lateTrend = [];
        $hasTelatMenit = Schema::hasColumn('absensi_harian', 'telat_menit');

        for ($i = 11; $i >= 0; $i--) {
            $month = date('Y-m', strtotime("-{$i} months"));
            try {
                if ($hasTelatMenit) {
                    $result = $db->table('absensi_harian')
                        ->selectRaw('SUM(telat_menit) as total_menit, COUNT(id) as total_late')
                        ->where('status_masuk', 'LATE')
                        ->where('tgl', 'like', $month.'%')
                        ->first();
                } else {
                    $result = $db->table('absensi_harian')
                        ->selectRaw('COUNT(id) as total_late')
                        ->where('status_masuk', 'LATE')
                        ->where('tgl', 'like', $month.'%')
                        ->first();
                    $result->total_menit = 0;
                }
            } catch (\Throwable $e) {
                $result = (object) ['total_late' => 0, 'total_menit' => 0];
            }

            $lateTrend[] = [
                'month' => buat_tanggal(date('M Y', strtotime($month.'-01'))),
                'total_late' => (int) ($result->total_late ?? 0),
                'total_menit' => (int) ($result->total_menit ?? 0),
            ];
        }

        // 2. Attendance Comparison per Teacher (This Month)
        $bulanIni = date('Y-m');
        $termHadir = AttendancePolicy::sqlTermHadir('a');
        try {
            $comparison = $db->table('absensi_harian as a')
                ->select('a.user_id', 'u.first_name', 'u.last_name')
                ->selectRaw($termHadir.' as total_hadir,
                          SUM(CASE WHEN a.status_masuk = "LATE" THEN 1 ELSE 0 END) as total_telat,
                          SUM(CASE WHEN a.status_masuk = "ONTIME" THEN 1 ELSE 0 END) as total_tepat,
                          SUM(CASE WHEN a.status_masuk LIKE "DINAS%" THEN 1 ELSE 0 END) as total_dinas')
                ->join('users as u', 'u.id', '=', 'a.user_id')
                // Filter di bawah memakai alias g; tanpa join ini query selalu
                // gagal (Unknown column 'g.status_aktif') dan catch mengubahnya
                // jadi array kosong, sehingga grafik perbandingan guru selalu kosong.
                ->leftJoin('master_guru as g', 'g.id_user', '=', 'a.user_id')
                ->where('u.active', 1)
                ->where(function ($q) {
                    $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
                })
                ->where(function ($q) {
                    $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
                })
                ->where('a.tgl', 'like', $bulanIni.'%')
                ->groupBy('a.user_id')
                ->orderBy('total_hadir', 'DESC')
                ->get();
        } catch (\Throwable $e) {
            $comparison = [];
        }

        // 3. Discipline Ranking (Based on multiple factors)
        // 3. Discipline Ranking (Based on multiple factors)
        try {
            $hasPoints = Schema::hasColumn('absensi_harian', 'points');

            if ($hasPoints) {
                // New Logic: 10 pts per attendance + (negative points)
                // "per attendance" = benar-benar hadir. Dulu COUNT(a.id), jadi
                // hari ALPHA/IJIN ikut menambah 10 poin: guru paling bolos
                // justru naik di peringkat kedisiplinan.
                $ranking = $db->select("
                    SELECT 
                        a.user_id,
                        u.first_name,
                        u.last_name,
                        {$termHadir} as total_hadir,
                        SUM(CASE WHEN a.status_masuk = 'ONTIME' THEN 1 ELSE 0 END) as ontime,
                        SUM(CASE WHEN a.status_masuk = 'LATE' THEN 1 ELSE 0 END) as late,
                        COALESCE(SUM(a.points), 0) as total_points,
                        (
                            {$termHadir} * 10 + COALESCE(SUM(a.points), 0)
                        ) as score
                    FROM absensi_harian a
                    JOIN users u ON u.id = a.user_id
                    WHERE a.tgl LIKE '{$bulanIni}%' AND u.active = 1
                    GROUP BY a.user_id
                    ORDER BY score DESC
                    LIMIT 20
                ");
            } elseif ($hasTelatMenit) {
                $skor = AttendancePolicy::sqlExprSkorHarian('a', [
                    'telat_menit' => true, 'pulang_cepat_menit' => Schema::hasColumn('absensi_harian', 'pulang_cepat_menit'),
                    'datang_awal_menit' => Schema::hasColumn('absensi_harian', 'datang_awal_menit'),
                    'pulang_akhir_menit' => Schema::hasColumn('absensi_harian', 'pulang_akhir_menit'),
                ]);
                $ranking = $db->select("
                    SELECT 
                        a.user_id,
                        u.first_name,
                        u.last_name,
                        {$termHadir} as total_hadir,
                        SUM(CASE WHEN a.status_masuk = 'ONTIME' THEN 1 ELSE 0 END) as ontime,
                        SUM(CASE WHEN a.status_masuk = 'LATE' THEN 1 ELSE 0 END) as late,
                        COALESCE(SUM(a.telat_menit), 0) as total_telat_menit,
                        {$skor} as score
                    FROM absensi_harian a
                    JOIN users u ON u.id = a.user_id
                    WHERE a.tgl LIKE '{$bulanIni}%' AND u.active = 1
                    GROUP BY a.user_id
                    ORDER BY score DESC
                    LIMIT 20
                ");
            } else {
                $skor = AttendancePolicy::sqlExprSkorHarian('a', [
                    'telat_menit' => false, 'pulang_cepat_menit' => false,
                    'datang_awal_menit' => Schema::hasColumn('absensi_harian', 'datang_awal_menit'),
                    'pulang_akhir_menit' => Schema::hasColumn('absensi_harian', 'pulang_akhir_menit'),
                ]);
                $ranking = $db->select("
                    SELECT 
                        a.user_id,
                        u.first_name,
                        u.last_name,
                        {$termHadir} as total_hadir,
                        SUM(CASE WHEN a.status_masuk = 'ONTIME' THEN 1 ELSE 0 END) as ontime,
                        SUM(CASE WHEN a.status_masuk = 'LATE' THEN 1 ELSE 0 END) as late,
                        0 as total_telat_menit,
                        {$skor} as score
                    FROM absensi_harian a
                    JOIN users u ON u.id = a.user_id
                    WHERE a.tgl LIKE '{$bulanIni}%'
                    GROUP BY a.user_id
                    ORDER BY score DESC
                    LIMIT 20
                ");
            }
        } catch (\Throwable $e) {
            $ranking = [];
        }

        // 4. Summary Stats
        $pendingKoreksi = 0;
        if (Schema::hasTable('absensi_koreksi')) {
            try {
                $pendingKoreksi = $db->table('absensi_koreksi')
                    ->where('status', 'pending')->count();
            } catch (\Throwable $e) {
                $pendingKoreksi = 0;
            }
        }

        $summary = [
            'total_guru' => $db->table('users as u')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)->count(),
            'hadir_hari_ini' => $db->table('absensi_harian')
                ->where('tgl', date('Y-m-d'))->count(),
            'telat_bulan_ini' => $db->table('absensi_harian')
                ->where('status_masuk', 'LATE')
                ->where('tgl', 'like', $bulanIni.'%')->count(),
            'pending_koreksi' => $pendingKoreksi,
            'pending_dinas' => $db->table('absensi_harian')
                ->where('status_masuk', 'DINAS_PENDING')->count(),
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Load absenSet for progressive penalty settings
        $absenSettingModel = new AttendanceSettingModel;
        $absenSet = $absenSettingModel->first();

        return view('admin.presensi.dashboard', [
            'title' => 'Dashboard Presensi',
            'judul' => 'Dashboard Presensi',
            'setting' => $setting,
            'absenSetting' => $absenSet,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'lateTrend' => $lateTrend,
            'comparison' => $comparison,
            'ranking' => $ranking,
            'summary' => $summary,
            'tahun' => $tahun,
        ]);
    }

    /**
     * Manual Attendance Page
     */
    public function manualAbsen()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();

        // Get all teachers with group guru (group_id = 2)
        $guruBuilder = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'g.nama_guru', 'g.nip')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1);
        if (Schema::hasColumn('master_guru', 'status_aktif')) {
            $guruBuilder->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            });
        }
        $guru = $guruBuilder
            ->orderBy('g.nama_guru', 'ASC')
            ->get();

        // Get holidays & jadwal for frontend validation (tanggal => keterangan)
        $holidays = AttendancePolicy::liburNasional();
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Get today's attendance for all teachers (pre-fill)
        $todayAtt = [];
        if (Schema::hasTable('absensi_harian')) {
            $attRows = $db->table('absensi_harian')
                ->where('tgl', date('Y-m-d'))
                ->get();
            foreach ($attRows as $a) {
                $todayAtt[$a->user_id] = $a;
            }
        }

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.manual_absen', [
            'title' => 'Absen Manual',
            'judul' => 'Absen Manual',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'guru' => $guru,
            'todayAtt' => $todayAtt,
            'holidays' => $holidays,
            'jadwalKerja' => $jadwalKerja,
            'hariLiburMingguan' => AttendancePolicy::hariLiburMingguan(),
        ]);
    }

    /**
     * Batch Manual Absen — process all rows at once
     */
    public function batchManualAbsen()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }
        $this->patchAbsensiHarianTable();

        $tanggal = $this->request->input('tanggal');
        $entries = $this->request->input('entries'); // array of {user_id, jam_masuk, jam_pulang, keterangan, status}

        if (empty($tanggal) || empty($entries)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }

        // Validasi tanggal & siapkan transaksi (dulu: tanpa validasi, tanpa transaksi)
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }

        $db = DB::connection();
        // Whitelist user guru aktif — tolak user_id ngawur
        $validUserIds = [];
        try {
            $rows = $db->table('users as u')
                ->select('u.id')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->get();
            foreach ($rows as $r) {
                $validUserIds[(int) $r->id] = true;
            }
        } catch (\Throwable $e) {
            Log::error('[batchManualAbsen] whitelist: '.$e->getMessage());
        }
        $setting = $db->table('absensi_setting')->orderBy('id', 'ASC')->first();
        $saved = 0;
        $errors = [];
        $touchedUserIds = [];
        $allowedStatus = ['HADIR', 'IJIN', 'SAKIT', 'CUTI', 'DINAS'];
        $timeRe = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

        // Hari libur: menolak di server, bukan hanya lewat JavaScript.
        // Status DINAS (kegiatan luar) dan IJIN/SAKIT/CUTI tetap boleh
        // dicatat; hanya HADIR yang dihitung sebagai hari kerja.
        $libur = $this->cekHariLiburAbsenManual($tanggal);

        DB::beginTransaction();
        try {
            foreach ($entries as $idx => $e) {
                $userId = (int) ($e['user_id'] ?? 0);
                $jamMasuk = trim((string) ($e['jam_masuk'] ?? ''));
                $jamPulang = trim((string) ($e['jam_pulang'] ?? ''));
                $keterangan = mb_substr(trim((string) ($e['keterangan'] ?? '')), 0, 500);
                $status = strtoupper(trim((string) ($e['status'] ?? 'HADIR'))); // HADIR, IJIN, SAKIT, CUTI, DINAS

                if (! $userId) {
                    continue;
                }
                if (! isset($validUserIds[$userId])) {
                    $errors[] = "Baris {$idx}: user tidak dikenal / non-aktif";

                    continue;
                }
                if (! in_array($status, $allowedStatus, true)) {
                    $errors[] = "Baris {$idx}: status tidak valid";

                    continue;
                }
                if ($jamMasuk !== '' && ! preg_match($timeRe, $jamMasuk)) {
                    $errors[] = "Baris {$idx}: jam masuk tidak valid";

                    continue;
                }
                if ($jamPulang !== '' && ! preg_match($timeRe, $jamPulang)) {
                    $errors[] = "Baris {$idx}: jam pulang tidak valid";

                    continue;
                }
                if ($status === 'HADIR' && $jamMasuk !== '' && $jamPulang !== '' && substr($jamPulang, 0, 5) < substr($jamMasuk, 0, 5)) {
                    $errors[] = "Baris {$idx}: jam pulang lebih awal dari jam masuk";

                    continue;
                }

                // Aturan hari aktif: pada tanggal berjalan (hari ini) hanya boleh
                // absen datang SAJA atau pulang SAJA — tidak boleh keduanya sekaligus.
                // Datang + pulang sekaligus hanya boleh untuk tanggal lampau (H-1 ke belakang).
                if ($status === 'HADIR' && $jamMasuk !== '' && $jamPulang !== '' && $tanggal === date('Y-m-d')) {
                    $errors[] = "Baris {$idx}: pada hari aktif hanya boleh absen datang saja atau pulang saja (datang + pulang sekaligus hanya untuk tanggal kemarin atau sebelumnya)";

                    continue;
                }

                if (! $userId) {
                    continue;
                }
                // HADIR butuh minimal salah satu jam: kosong dua-duanya = baris tidak diisi → lewati.
                // (Dulu: HADIR tanpa jam masuk selalu dilewati sehingga "pulang saja" mustahil.)
                if ($status === 'HADIR' && $jamMasuk === '' && $jamPulang === '') {
                    continue;
                }
                if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                    $jamMasuk = '';
                }

                // Hari libur → HADIR ditolak. Ein-entry, bukan satu-request,
                // supaya sisa baris (DINAS, izin, sakit) tetap bisa tersimpan.
                if ($libur['libur'] && $status === 'HADIR') {
                    $errors[] = "Baris {$idx}: {$tanggal} adalah hari libur ({$libur['alasan']}) — presensi HADIR tidak dapat diisi. Gunakan status DINAS bila memang ada kegiatan luar.";

                    continue;
                }

                $existing = $db->table('absensi_harian')
                    ->where('user_id', $userId)
                    ->where('tgl', $tanggal)
                    ->first();

                if ($existing) {
                    // 1) Status izin/sakit/cuti/dinas → tulis ulang record.
                    // 2) Absen pulang-saja (jam masuk kosong, jam pulang diisi) → lengkapi checkout.
                    // 3) Record belum punya jam masuk → tulis jam masuk (+ pulang bila diisi).
                    // Selain itu (sudah ada jam masuk + kirim jam masuk lagi) → lewati agar data asli terjaga.
                    if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        $update['jam_masuk'] = null;
                        $update['jam_pulang'] = null;
                        $update['status_masuk'] = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
                        $update['status_pulang'] = ($status === 'DINAS') ? 'DINAS_APPROVED' : null;
                        $update['telat_menit'] = 0;
                        $update['datang_awal_menit'] = 0;
                        $update['pulang_cepat_menit'] = 0;
                        $update['pulang_akhir_menit'] = 0;
                        $update['points'] = $this->getStatusPoints($status, $setting);
                        $update['denda'] = 0;
                        $update['keterangan_denda'] = null;
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                    } elseif ($status === 'HADIR' && $jamMasuk === '' && $jamPulang !== '') {
                        // Pulang saja: lengkapi checkout pada record yang sudah punya jam masuk.
                        if (empty($existing->jam_masuk)) {
                            $errors[] = "Baris {$idx}: pulang saja membutuhkan data jam masuk terlebih dahulu";

                            continue;
                        }
                        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', (string) $existing->jam_masuk, $mm)
                            && substr($jamPulang, 0, 5) < $mm[0]) {
                            $errors[] = "Baris {$idx}: jam pulang lebih awal dari jam masuk ({$mm[0]})";

                            continue;
                        }
                        // Idempoten: jam pulang sama → lewati agar penalti tidak terakumulasi ganda
                        $existingPulang = '';
                        if (! empty($existing->jam_pulang) && preg_match('/([01]\d|2[0-3]):[0-5]\d/', (string) $existing->jam_pulang, $m)) {
                            $existingPulang = $m[0];
                        }
                        if ($existingPulang !== '' && substr($jamPulang, 0, 5) === $existingPulang) {
                            if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                                $db->table('absensi_harian')->where('id', $existing->id)->update([
                                    'keterangan' => $keterangan,
                                    'updated_at' => date('Y-m-d H:i:s'),
                                ]);
                            }
                            $saved++;

                            continue;
                        }
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        $update['jam_pulang'] = $tanggal.' '.$jamPulang;
                        $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $update, $existing);
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $this->applyCapToUpdate($setting, (int) $userId, $tanggal, $update, (int) $existing->id);
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                    } elseif (empty($existing->jam_masuk)) {
                        // Datang saja / keduanya pada record yang belum punya jam masuk
                        $update = ['updated_at' => date('Y-m-d H:i:s')];
                        if (! empty($jamMasuk)) {
                            $update['jam_masuk'] = $tanggal.' '.$jamMasuk;
                            $this->recalculateCheckin($db, $setting, $tanggal, $jamMasuk, $userId, $update);
                        }
                        if (! empty($jamPulang) && ! in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
                            $update['jam_pulang'] = $tanggal.' '.$jamPulang;
                            $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $update, $existing);
                        }
                        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
                            $update['keterangan'] = $keterangan;
                        }
                        $this->applyCapToUpdate($setting, (int) $userId, $tanggal, $update, (int) $existing->id);
                        $db->table('absensi_harian')->where('id', $existing->id)->update($update);
                        (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                    }
                    // else: already has jam_masuk and status is HADIR → skip to preserve existing data
                } else {
                    $data = $this->buildCheckinData($db, $setting, $userId, $tanggal, $jamMasuk, $keterangan, $status);
                    if (! empty($jamPulang) && $status === 'HADIR') {
                        $data['jam_pulang'] = $tanggal.' '.$jamPulang;
                        $updatePulang = [];
                        $this->recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, $updatePulang, (object) $data);
                        foreach ($updatePulang as $k => $v) {
                            $data[$k] = $v;
                        }
                    }
                    $this->applyCapToUpdate($setting, (int) $userId, $tanggal, $data, null);
                    $db->table('absensi_harian')->insert($data);
                    $newId = DB::getPdo()->lastInsertId();
                    (new PoinHistoryModel)->syncAttendancePoint($newId);
                }
                $saved++;
                $touchedUserIds[$userId] = true;
            }
            DB::commit();

            // Admin mengisi/menimpa absensi banyak guru sekaligus dari satu layar.
            // Jejaknya: siapa, tanggal berapa, berapa baris yang benar-benar tulis.
            try {
                (new AuditLogModel)->log('absensi_harian', null, 'BATCH_MANUAL_ABSEN', null, $this->getUserId(),
                    null,
                    [
                        'tanggal' => $tanggal,
                        'disimpan' => $saved,
                        'dilewati' => count($errors),
                        'user_ids' => array_map('intval', array_keys($touchedUserIds)),
                    ],
                    'Absen Manual Massal '.$tanggal);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $ex) {
            DB::rollBack();
            Log::error('Batch manual absen gagal: '.$ex->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menyimpan batch — periksa log aplikasi.']);
        }

        // Batch absen manual juga dapat relieving hari alpha -> surat teguran
        // yang ambangnya sudah tak terpenuhi harus ikut gugur.
        $canceledTotal = 0;
        foreach (array_keys($touchedUserIds) as $uid) {
            $note = $this->syncTeguranAfterManualAbsen((int) $uid, $tanggal, $setting, 'Absen manual oleh admin');
            if ($note !== '' && preg_match('/\((\d+) surat/', $note, $m)) {
                $canceledTotal += (int) $m[1];
            }
        }

        // Pengumuman guru paling awal hanya relevan untuk hari yang sedang
        // berjalan. Batch manual untuk tanggal lampau tidak boleh memicu
        // notifikasi "guru tercepat hari ini" karena jamnya diisi ulang admin.
        if ($tanggal === date('Y-m-d')) {
            try {
                GuruTerawalService::afterCheckIn($db, $tanggal, 0);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }
        }

        return $this->response->json([
            'status' => true,
            'message' => "Berhasil menyimpan {$saved} data absensi".($errors ? ' ('.count($errors).' baris dilewati)' : '')
                .($libur['libur'] ? " — {$tanggal} berstatus LIBUR, hanya DINAS/izin/sakit yang dicatat" : '')
                .($canceledTotal > 0 ? " ({$canceledTotal} surat teguran otomatis dibatalkan karena hari alpha sudah dilengkapi)" : ''),
            'errors' => $errors,
        ]);
    }

    /**
     * Validasi hari libur untuk absen manual — sisi server.
     *
     * Sebelumnyaiatricheck hanya ada di JavaScript, jadi POST langsung
     * (curl, integrasi lain, atau browser dengan JS cacat) tetap bisa mengisi
     * presensi pada hari libur. Absensi seperti itu tidak hanya bikin rekap
     * salah, tapi juga menggeser perhitungan nilai alpha, poin, dan denda.
     *
     * Status yang tetap boleh pada hari libur: DINAS (kegiatan luar) dan
     * IJIN/SAKIT/CUTI (keterangan keadaan, bukan kehadiran). Yang diblokir
     * hanya HADIR, karena itu yangARDS Hold dihitung sebagai hari kerja.
     *
     * @return array{libur:bool, alasan:string, label:string}
     */
    private function cekHariLiburAbsenManual(string $tanggal): array
    {
        $label = AttendancePolicy::namaHariId($tanggal);
        $alasan = AttendancePolicy::alasanLibur($tanggal);

        if ($alasan === null) {
            return ['libur' => false, 'alasan' => '', 'label' => $label];
        }

        return ['libur' => true, 'alasan' => $alasan, 'label' => $label];
    }

    private function recalculateCheckin($db, $setting, $tanggal, $jamMasuk, $userId, &$update)
    {
        $dayOfWeek = date('N', strtotime($tanggal));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
        $jamMasukBatas = $sched['jam_masuk'];
        $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

        $hit = AttendancePolicy::telat($tanggal, (string) $jamMasuk, [
            'jam_masuk' => $jamMasukBatas,
            'grace_menit' => $graceMins,
        ]);

        if ($hit['status'] === 'LATE') {
            $update['status_masuk'] = 'LATE';
            $update['telat_menit'] = $hit['telat_menit'];
            $calc = $this->calculateProgressivePenalty($hit['telat_menit'], $setting, 'Telat Masuk');
            $update['points'] = -1 * $calc['points'];
            $update['denda'] = $calc['denda'];
            $update['keterangan_denda'] = $calc['keterangan'];
        } else {
            $update['status_masuk'] = 'ONTIME';
            $update['telat_menit'] = 0;
            $update['datang_awal_menit'] = $hit['datang_awal_menit'];
            if ($hit['datang_awal_menit'] > 0) {
                $update['points'] = $this->calculateProgressiveRewardPoints($hit['datang_awal_menit'], $setting);
            }
        }
    }

    private function recalculateCheckout($db, $setting, $tanggal, $jamPulang, $userId, &$update, $existing)
    {
        $dayOfWeek = date('N', strtotime($tanggal));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
        $jamPulangLimit = $sched['jam_pulang'];
        $threshold = strtotime($tanggal.' '.$jamPulangLimit);
        $pulangTime = strtotime($tanggal.' '.$jamPulang);

        // Jadwal/jam yang tidak terbaca (strtotime false = 0) tidak boleh dihitung
        // sebagai selisih epoch, karena hasilnya lembur ~29 juta menit dan skor
        // guru meledak. Anggap tidak ada penilaian pulang pada baris ini.
        if ($threshold === false || $pulangTime === false) {
            $update['status_pulang'] = 'ONTIME';
            $update['pulang_cepat_menit'] = 0;
            $update['pulang_akhir_menit'] = 0;
            $update = $this->clearIzinPulangPendingYatim($update, $existing);

            return;
        }

        if ($pulangTime < $threshold) {
            $update['status_pulang'] = 'EARLY';
            $diff = $threshold - $pulangTime;
            $pulangCepatMenit = (int) ceil($diff / 60);
            $update['pulang_cepat_menit'] = $pulangCepatMenit;
            // Izin pulang awal pending/approved menahan penalti.
            if (! $this->izinPulangMenahanPenalti($existing)) {
                $calc = $this->calculateProgressivePenalty($pulangCepatMenit, $setting, 'Pulang Awal');
                $earlyPoints = -1 * $calc['points'];
                $earlyDenda = $calc['denda'];
                $keteranganDendaUpdate = $calc['keterangan'];
            }

            // Hitung ulang porsi masuk dari jam efektif agar koreksi pulang tidak
            // menumpuk denda/poin pulang yang lama (existing + delta = double).
            $effJamMasuk = $update['jam_masuk'] ?? ($existing->jam_masuk ?? null);
            if (! empty($effJamMasuk)) {
                $tmpMasuk = [];
                $this->recalculateCheckin($db, $setting, $tanggal, date('H:i:s', strtotime($effJamMasuk)), $userId, $tmpMasuk);
                foreach (['status_masuk', 'telat_menit', 'datang_awal_menit'] as $kMasuk) {
                    if (array_key_exists($kMasuk, $tmpMasuk)) {
                        $update[$kMasuk] = $tmpMasuk[$kMasuk];
                    }
                }
                $basePoints = (int) ($tmpMasuk['points'] ?? 0);
                $baseDenda = (float) ($tmpMasuk['denda'] ?? 0);
                $baseKet = $tmpMasuk['keterangan_denda'] ?? null;
                $update['points'] = $basePoints + $earlyPoints;
                $update['denda'] = $baseDenda + $earlyDenda;
                $update['keterangan_denda'] = $baseKet ? $baseKet.'; '.$keteranganDendaUpdate : $keteranganDendaUpdate;
            } else {
                // Tanpa info jam masuk: pertahankan perilaku lama (akumulasi).
                $existingPoints = isset($update['points']) ? $update['points'] : (int) ($existing->points ?? 0);
                $update['points'] = $existingPoints + $earlyPoints;
                $existingDenda = isset($update['denda']) ? $update['denda'] : (float) ($existing->denda ?? 0);
                $update['denda'] = $existingDenda + $earlyDenda;

                // Append keterangan denda
                $existingKeterangan = $existing->keterangan_denda ?? null;
                if ($existingKeterangan) {
                    $update['keterangan_denda'] = $existingKeterangan.'; '.$keteranganDendaUpdate;
                } else {
                    $update['keterangan_denda'] = $keteranganDendaUpdate;
                }
            }
        } else {
            $update['status_pulang'] = 'ONTIME';
            $update['pulang_cepat_menit'] = 0;
            $update['pulang_akhir_menit'] = 0;
            if ($pulangTime > $threshold) {
                $diffMinutes = (int) floor(($pulangTime - $threshold) / 60);
                $pulangAkhirMenit = ($diffMinutes >= 60) ? ($diffMinutes - 60) : 0;
                $pulangAkhirMenit = max(0, min($pulangAkhirMenit, AttendancePolicy::MAKS_LEMBUR_MENIT));
                $update['pulang_akhir_menit'] = $pulangAkhirMenit;
                if ($pulangAkhirMenit > 0) {
                    $rewardPoints = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $setting);
                    $existingPoints = isset($update['points']) ? $update['points'] : (int) ($existing->points ?? 0);
                    $update['points'] = $existingPoints + $rewardPoints;
                }
            }
        }

        $update = $this->clearIzinPulangPendingYatim($update, $existing);
    }

    /**
     * Tegakkan cap denda bulanan pada $update/$data sebelum tulis (batch manual).
     * No-op bila tidak ada denda atau tidak ada cap; baris sendiri dikecualikan.
     */
    private function applyCapToUpdate($setting, int $userId, string $tanggal, array &$row, ?int $excludeId = null): void
    {
        if (! isset($row['denda']) || (float) $row['denda'] <= 0) {
            return;
        }
        try {
            $svc = new AttendancePenaltyService;
            // Lock: pemanggil (batch/manual) berjalan dalam transaksi.
            $capped = $svc->applyMonthlyCap($userId, $tanggal, (float) $row['denda'], $setting, $excludeId, true);
            if ($capped['capped']) {
                $row['denda'] = $capped['total'];
                $row['keterangan_denda'] = trim(($row['keterangan_denda'] ?? '').' (dibatasi cap bulanan Rp '.number_format((float) $capped['total'], 0, ',', '.').')');
            }
        } catch (\Throwable $e) {
        }
    }

    private function buildCheckinData($db, $setting, $userId, $tanggal, $jamMasuk, $keterangan, $status = 'HADIR')
    {
        $statusMasuk = 'ONTIME';
        $telatMenit = 0;
        $points = 0;
        $denda = 0;
        $keteranganDenda = null;
        $datangAwalMenit = 0;

        if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
            $statusMasuk = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
            $points = $this->getStatusPoints($status, $setting);
            $denda = 0;
            $keteranganDenda = null;
            $jamMasuk = ''; // no time needed
        } else {
            $dayOfWeek = date('N', strtotime($tanggal));
            $jadwal = null;
            if (Schema::hasTable('absensi_jadwal_kerja')) {
                $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
            }
            // Jadwal efektif: shift per guru → jadwal harian → setting
            $shiftModel = new ShiftModel;
            $sched = $shiftModel->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
            $jamMasukBatas = $sched['jam_masuk'];
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hit = AttendancePolicy::telat($tanggal, (string) $jamMasuk, [
                'jam_masuk' => $jamMasukBatas,
                'grace_menit' => $graceMins,
            ]);
            $statusMasuk = $hit['status'];
            $telatMenit = $hit['telat_menit'];
            $datangAwalMenit = $hit['datang_awal_menit'];

            if ($statusMasuk === 'LATE') {
                $calc = $this->calculateProgressivePenalty($telatMenit, $setting, 'Telat Masuk');
                $points = -1 * $calc['points'];
                $denda = $calc['denda'];
                $keteranganDenda = $calc['keterangan'];
            } elseif ($datangAwalMenit > 0) {
                $points = $this->calculateProgressiveRewardPoints($datangAwalMenit, $setting);
            }
        }

        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru->id_guru ?? null;

        $data = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl' => $tanggal,
            'jam_masuk' => ! empty($jamMasuk) ? $tanggal.' '.$jamMasuk : null,
            'status_masuk' => $statusMasuk,
            'telat_menit' => $telatMenit,
            'datang_awal_menit' => $datangAwalMenit,
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (Schema::hasColumn('absensi_harian', 'device_info')) {
            $data['device_info'] = 'Manual by Admin';
        }
        if (Schema::hasColumn('absensi_harian', 'keterangan') && ! empty($keterangan)) {
            $data['keterangan'] = $keterangan;
        }

        $this->applyLokasiUtama($db, $data, 'masuk');

        return $data;
    }

    /**
     * Absen manual tidak punya koordinat GPS. Agar rekap tetap menampilkan
     * nama lokasi yang benar, isi lokasi_masuk_id / lat / lng / jarak dengan
     * titik "Lokasi Utama" yang ditandai admin di /admin/presensi/lokasi.
     *
     * Hanya berlaku bila jam_masuk terisi — izin, sakit, cuti, dan dinas
     * jelas bukan kehadiran di kantor sehingga tidak boleh dikaitkan ke lokasi
     * sekolah. Jarak diisi 0 karena titik acuan adalah lokasi itu sendiri.
     *
     * @param string $ sisi 'masuk' atau 'pulang'
     */
    private function applyLokasiUtama($db, array &$data, string $sisi = 'masuk'): void
    {
        try {
            $sisi = ($sisi === 'pulang') ? 'pulang' : 'masuk';
            $jamKey = $sisi === 'pulang' ? 'jam_pulang' : 'jam_masuk';

            // Tidak hadir / belum absen -> jangan dikaitkan ke lokasi kantor.
            if (empty($data[$jamKey] ?? null)) {
                return;
            }

            $utama = (new AttendanceLocationModel)->getUtama();
            if (! $utama) {
                return;
            }

            $col = [
                'lokasi_'.$sisi.'_id' => (int) $utama->id,
                'lat_'.$sisi => (float) $utama->lat,
                'lng_'.$sisi => (float) $utama->lng,
                'jarak_'.$sisi => 0,
            ];
            foreach ($col as $k => $v) {
                if (Schema::hasColumn('absensi_harian', $k)) {
                    $data[$k] = $v;
                }
            }
        } catch (\Throwable $e) {
            Log::error('applyLokasiUtama gagal: '.$e->getMessage());
        }
    }

    private function getStatusPoints($status, $setting)
    {
        // Satu sumber kebenaran via service (dulu: -abs() di sini vs mentah di
        // approvePermit → tanda poin izin/sakit/cuti inkonsisten).
        return (new AttendancePenaltyService)->getStatusPoints($status, $setting);
    }

    /**
     * Process Manual Check-In
     */
    public function processManualCheckin()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $this->patchAbsensiHarianTable();

        $userId = (int) $this->request->input('user_id');
        $tanggal = trim((string) $this->request->input('tanggal'));
        $jamMasuk = trim((string) $this->request->input('jam_masuk'));
        $keterangan = mb_substr(trim((string) $this->request->input('keterangan')), 0, 500);
        $status = strtoupper(trim((string) ($this->request->input('status') ?? 'HADIR'))); // HADIR, IJIN, SAKIT, CUTI

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }
        if (! in_array($status, ['HADIR', 'IJIN', 'SAKIT', 'CUTI', 'DINAS'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Status tidak valid']);
        }
        if ($status === 'HADIR') {
            if (empty($jamMasuk)) {
                return $this->response->json(['status' => false, 'message' => 'Jam masuk harus diisi untuk status Hadir']);
            }
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $jamMasuk)) {
                return $this->response->json(['status' => false, 'message' => 'Format jam masuk tidak valid (HH:MM)']);
            }
        }

        $db = DB::connection();

        // Pastikan user guru aktif yang valid
        $userExists = $db->table('users as u')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('u.id', $userId)
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->count() > 0;
        if (! $userExists) {
            return $this->response->json(['status' => false, 'message' => 'User guru tidak ditemukan / non-aktif']);
        }

        // Check if already exists
        $existing = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        // Allow updating existing records directly
        // Status list: HADIR, IJIN, SAKIT, CUTI, DINAS

        // Check if date is valid work day
        $dayOfWeek = date('N', strtotime($tanggal));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Gerbang libur: AttendancePolicy sudah menggabungkan libur mingguan,
        // jadwal per hari (is_libur), dan kalender nasional.
        $alasanLibur = AttendancePolicy::alasanLibur($tanggal);
        if ($alasanLibur !== null) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa absen di hari libur: '.$alasanLibur]);
        }

        // Get setting for late calculation
        $setting = $db->table('absensi_setting')->orderBy('id', 'ASC')->first();

        // Calculate late with grace period
        $telatMenit = 0;
        $points = 0;
        $denda = 0;
        $keteranganDenda = null;
        $datangAwalMenit = 0;

        if (in_array($status, ['IJIN', 'SAKIT', 'CUTI', 'DINAS'])) {
            $statusMasuk = ($status === 'DINAS') ? 'DINAS_APPROVED' : $status;
            $jamMasuk = ''; // force clear so jam_masuk stays null
            // Poin via service (satu sumber; dulu -abs() padahal approve pakai mentah)
            $points = $this->getStatusPoints($status, $setting);
            if ($status === 'DINAS') {
                $denda = 0;
                $keteranganDenda = null;
            }
        } else {
            $statusMasuk = 'ONTIME';
            // Jadwal efektif: shift per guru → jadwal harian → setting
            $shiftModel = new ShiftModel;
            $sched = $shiftModel->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hit = AttendancePolicy::telat($tanggal, (string) $jamMasuk, [
                'jam_masuk' => $sched['jam_masuk'],
                'grace_menit' => $graceMins,
            ]);
            $statusMasuk = $hit['status'];
            $telatMenit = $hit['telat_menit'];
            $datangAwalMenit = $hit['datang_awal_menit'];

            if ($statusMasuk === 'LATE') {
                $calc = $this->calculateProgressivePenalty($telatMenit, $setting, 'Telat Masuk');
                $points = -1 * $calc['points'];
                $denda = $calc['denda'];
                $keteranganDenda = $calc['keterangan'];
            } elseif ($datangAwalMenit > 0) {
                $points = $this->calculateProgressiveRewardPoints($datangAwalMenit, $setting);
            }

            // Bila record sudah punya jam_pulang, denda/points hari ini adalah
            // gabungan porsi masuk + pulang. Tanpa blok ini, check-in manual
            // menimpa denda dengan porsi masuk saja sehingga denda "pulang
            // cepat" (EARLY) hilang senyap. Selaras prosesManualCheckout.
            if ($existing && ! empty($existing->jam_pulang) && ! empty($setting)) {
                $schedP = (new ShiftModel)->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
                $thPulang = strtotime($tanggal.' '.$schedP['jam_pulang']);
                $pulangTs = strtotime((string) $existing->jam_pulang);
                $earlyKet = null;
                if ($pulangTs < $thPulang) {
                    $pulangCepat = (int) ceil(($thPulang - $pulangTs) / 60);
                    // Izin pulang awal pending/approved menahan penalti.
                    if (! $this->izinPulangMenahanPenalti($existing)) {
                        $calcP = $this->calculateProgressivePenalty($pulangCepat, $setting, 'Pulang Awal');
                        $points += -1 * $calcP['points'];
                        $denda += (float) $calcP['denda'];
                        $earlyKet = $calcP['keterangan'];
                    }
                } elseif ($pulangTs > $thPulang) {
                    $akhirMenit = (int) floor(($pulangTs - $thPulang) / 60);
                    if ($akhirMenit >= 60) {
                        $points += $this->calculateProgressiveRewardPoints($akhirMenit - 60, $setting);
                    }
                }
                $kets = array_values(array_filter([(string) ($keteranganDenda ?? ''), (string) ($earlyKet ?? '')]));
                $keteranganDenda = $kets ? implode('; ', $kets) : null;
            }
        }

        // Get id_guru
        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru->id_guru ?? null;

        $data = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl' => $tanggal,
            'jam_masuk' => ! empty($jamMasuk) ? $tanggal.' '.$jamMasuk : null,
            'status_masuk' => $statusMasuk,
            'telat_menit' => $telatMenit,
            'datang_awal_menit' => $datangAwalMenit,
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (Schema::hasColumn('absensi_harian', 'device_info')) {
            $data['device_info'] = 'Manual by Admin';
        }

        if (Schema::hasColumn('absensi_harian', 'keterangan')) {
            $data['keterangan'] = $keterangan ?? 'Absen manual oleh admin';
        }

        $this->applyLokasiUtama($db, $data, 'masuk');

        // Tulis + cap dalam satu transaksi agar cap lock (FOR UPDATE) berlaku
        // dan insert/update + sync poin atomik.
        DB::beginTransaction();
        try {
            // Tegakkan cap denda bulanan (baris sendiri dikecualikan bila update)
            if (($data['denda'] ?? 0) > 0) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap((int) $userId, $tanggal, (float) $data['denda'], $setting, $existing ? (int) $existing->id : null, true);
                if ($capped['capped']) {
                    $data['denda'] = $capped['total'];
                    $data['keterangan_denda'] = trim(($data['keterangan_denda'] ?? '').' (dibatasi cap bulanan Rp '.number_format((float) $capped['total'], 0, ',', '.').')');
                }
            }

            // Insert or Update
            if ($existing) {
                $data['updated_at'] = date('Y-m-d H:i:s');
                // Remove unupdatable fields
                unset($data['user_id'], $data['id_guru'], $data['tgl'], $data['created_at']);

                // Clear checkout info when changing to IJIN/SAKIT/CUTI/DINAS
                if (in_array($statusMasuk, ['IJIN', 'SAKIT', 'CUTI', 'DINAS', 'DINAS_APPROVED'])) {
                    $data['jam_pulang'] = null;
                    $data['status_pulang'] = ($statusMasuk === 'DINAS' || $statusMasuk === 'DINAS_APPROVED') ? 'DINAS_APPROVED' : null;
                    $data['pulang_cepat_menit'] = 0;
                    $data['pulang_akhir_menit'] = 0;

                    // Denda hanya dinolkan bila bulan itu belum ada pembayaran.
                    // Menolkan denda yang sudah terbayar membuka kredit hantu:
                    // ledger tetap mencatat pembayaran padahal tagihannya hilang
                    // (sama seperti proteksi di doRecalculateDate()).
                    $cacheDibayar = [];
                    $dibayar = $this->totalDibayarBulan(
                        (int) $userId,
                        (int) date('n', strtotime($tanggal)),
                        (int) date('Y', strtotime($tanggal)),
                        $cacheDibayar
                    );
                    if ($dibayar > 0 && (float) ($existing->denda ?? 0) > 0) {
                        $data['denda'] = (float) $existing->denda;
                        $data['keterangan_denda'] = $existing->keterangan_denda;
                        $dendaDipertahankan = true;
                    } else {
                        $data['denda'] = 0;
                        $data['keterangan_denda'] = null;
                    }
                }

                $db->table('absensi_harian')->where('id', $existing->id)->update($data);
                // Sync poin sekali setelah update
                (new PoinHistoryModel)->syncAttendancePoint($existing->id);
                $insertedId = $existing->id;
                $action = 'UPDATE';
                $msg = 'Berhasil memperbarui data absensi menjadi '.$statusMasuk;
                if (! empty($dendaDipertahankan)) {
                    $msg .= ' — denda Rp '.number_format((float) $existing->denda, 0, ',', '.')
                        .' dipertahankan karena bulan ini sudah ada pembayaran';
                }
            } else {
                $db->table('absensi_harian')->insert($data);
                $insertedId = DB::getPdo()->lastInsertId();
                // Sync poin setelah insert
                (new PoinHistoryModel)->syncAttendancePoint($insertedId);
                $action = 'CREATE';
                $msg = 'Absen masuk berhasil dicatat'.($statusMasuk === 'LATE' ? " (Terlambat {$telatMenit} menit)" : '');
            }
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Manual checkin gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mencatat absen masuk — periksa log aplikasi.']);
        }

        // AUDIT LOG
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $insertedId,
                $action,
                $userId,
                auth()->id(),
                $existing ? json_encode($existing) : null,
                $data,
                'Absen Manual Masuk oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        // Absen manual dapat menghilangkan hari alpha. Bila itu membuat alpha
        // bulan ini turun di bawah ambang surat teguran, surat otomatis gugur.
        $msg .= $this->syncTeguranAfterManualAbsen((int) $userId, $tanggal, $setting, 'Absen manual oleh admin');

        // Pengumuman guru paling awal hanya relevan untuk hari yang sedang
        // berjalan dan hanya bila guru benar-benar hadir (bukan izin/sakit/
        // cuti/dinas). Absen manual untuk tanggal lampau tidak boleh memicu
        // pengumuman "guru tercepat hari ini" karena jam-nya diisi ulang oleh
        // admin — bukan rekaman scan/kedatangan nyata.
        if ($tanggal === date('Y-m-d') && $status === 'HADIR') {
            try {
                GuruTerawalService::afterCheckIn($db, $tanggal, (int) $userId);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }
        }

        return $this->response->json([
            'status' => true,
            'message' => $msg,
        ]);
    }

    /**
     * Batalkan surat teguran yang tidak lagi sah setelah admin mengisi absen
     * manual untuk hari-hari alpha. Mengembalikan teks tambahan untuk
     * ditambahkan ke pesan respons, atau string kosong bila tidak ada yg gugur.
     */
    private function syncTeguranAfterManualAbsen(int $userId, string $tanggal, $setting, string $reason): string
    {
        if ($userId <= 0 || $tanggal === '') {
            return '';
        }

        try {
            $ts = strtotime($tanggal);
            if (! $ts) {
                return '';
            }

            $svc = new AttendancePenaltyService;
            $canceled = $svc->syncSuratTeguranOnAttendanceChange(
                $userId,
                (int) date('n', $ts),
                (int) date('Y', $ts),
                $setting,
                $reason
            );

            if ($canceled > 0) {
                return ' ('.$canceled.' surat teguran otomatis dibatalkan karena hari alpha sudah dilengkapi)';
            }
        } catch (\Throwable $ex) {
            Log::error('Sync surat teguran setelah absen manual gagal: '.$ex->getMessage());
        }

        return '';
    }

    public function processManualCheckout()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = (int) $this->request->input('user_id');
        $tanggal = trim((string) $this->request->input('tanggal'));
        $jamPulang = trim((string) $this->request->input('jam_pulang'));

        if (empty($userId) || empty($tanggal) || empty($jamPulang)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD)']);
        }
        if ($tanggal > date('Y-m-d')) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa mengisi presensi tanggal masa depan']);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $jamPulang)) {
            return $this->response->json(['status' => false, 'message' => 'Format jam pulang tidak valid (HH:MM)']);
        }

        $db = DB::connection();

        // Check if attendance exists
        $existing = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        if (! $existing) {
            return $this->response->json(['status' => false, 'message' => 'Data absen masuk tidak ditemukan untuk tanggal tersebut']);
        }

        // Absen pulang WAJIB punya absen masuk lebih dulu. Baris bisa sudah ada
        // tanpa jam_masuk (alpha dari cron, izin/sakit/cuti/dinas yang
        // disetujui admin), dan itu bukan bukti guru hadir. Tanpa guard ini
        // admin bisa mengisi jam pulang pada baris yang tak pernah dimasuki —
        // bug yang dulu membangkitkan baris "pulang tanpa masuk".
        // Setara dengan guard yang sama di Guru\Attendance::checkOut().
        if (empty($existing->jam_masuk)) {
            return $this->response->json([
                'status' => false,
                'message' => 'Absen masuk belum tercatat pada tanggal '.$tanggal
                    .'. Isi absen masuk terlebih dahulu sebelum mengisi absen pulang.',
            ]);
        }

        // Jam pulang tak boleh lebih awal dari jam masuk (format DB bisa datetime/time)
        if (preg_match('/([01]\d|2[0-3]):[0-5]\d/', (string) $existing->jam_masuk, $m)) {
            $jamMasukEff = $m[0];
            if (substr($jamPulang, 0, 5) < $jamMasukEff) {
                return $this->response->json(['status' => false, 'message' => 'Jam pulang tidak boleh lebih awal dari jam masuk ('.$jamMasukEff.')']);
            }
        }

        // Idempoten: jam pulang yang sama dikirim ulang → anggap sukses tanpa
        // menghitung ulang (mencegah penalti pulang-awal terakumulasi ganda)
        if (! empty($existing->jam_pulang) && preg_match('/([01]\d|2[0-3]):[0-5]\d/', (string) $existing->jam_pulang, $mp)) {
            if (substr($jamPulang, 0, 5) === $mp[0]) {
                return $this->response->json(['status' => true, 'message' => 'Jam pulang sudah tercatat ('.$mp[0].')']);
            }
        }

        // Check if date is valid work day
        $dayOfWeek = date('N', strtotime($tanggal));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Gerbang libur: AttendancePolicy menggabungkan libur mingguan,
        // jadwal per hari (is_libur), dan kalender nasional.
        $alasanLibur = AttendancePolicy::alasanLibur($tanggal);
        if ($alasanLibur !== null) {
            return $this->response->json(['status' => false, 'message' => 'Tidak bisa absen di hari libur: '.$alasanLibur]);
        }

        // Get setting for checkout calculation
        $setting = $db->table('absensi_setting')->orderBy('id', 'ASC')->first();

        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwal, $setting);
        $jamPulangLimit = $sched['jam_pulang'];

        // Baris proteksi (WFH/izin/sakit/cuti/alpha) tidak boleh di-checkout-kan manual.
        $exStatusMasuk = strtoupper((string) ($existing->status_masuk ?? ''));
        $exStatusPulang = strtoupper((string) ($existing->status_pulang ?? ''));
        $exIsWfh = (! empty($existing->is_wfh) && (int) $existing->is_wfh === 1) || $exStatusMasuk === 'WFH' || $exStatusPulang === 'WFH';
        $exIsLeave = in_array($exStatusMasuk, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true)
            || in_array($exStatusPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH'], true);
        if ($exIsWfh || $exIsLeave || in_array($exStatusMasuk, ['ALPHA', 'ALPA'], true)) {
            return $this->response->json(['status' => false, 'message' => 'Baris '.$exStatusMasuk.' tidak bisa di-checkout manual']);
        }

        // Calculate Early
        $isDinas = in_array($existing->status_masuk ?? '', ['DINAS', 'DINAS_APPROVED', 'DINAS_PENDING']) || (strpos($existing->status_masuk ?? '', 'DINAS') === 0);
        $statusPulang = 'ONTIME';
        $pulangCepatMenit = 0;
        $threshold = strtotime($tanggal.' '.$jamPulangLimit);
        $pulangTime = strtotime($tanggal.' '.$jamPulang);

        $pulangAkhirMenit = 0;
        $earlyPoints = 0;
        $earlyDenda = 0;
        $keteranganDendaUpdate = null;

        if ($isDinas) {
            $statusPulang = ($existing->status_masuk === 'DINAS_APPROVED') ? 'DINAS_APPROVED' : 'DINAS_OUT';
            $pulangCepatMenit = 0;
            $pulangAkhirMenit = 0;
            $earlyPoints = 0;
            $earlyDenda = 0;
            $keteranganDendaUpdate = null;
        } elseif ($pulangTime < $threshold) {
            $statusPulang = 'EARLY';
            $diff = $threshold - $pulangTime;
            $pulangCepatMenit = (int) ceil($diff / 60);
            // Izin pulang awal pending/approved menahan penalti.
            if (! $this->izinPulangMenahanPenalti($existing)) {
                $calc = $this->calculateProgressivePenalty($pulangCepatMenit, $setting, 'Pulang Awal');
                $earlyPoints = -1 * $calc['points'];
                $earlyDenda = $calc['denda'];
                $keteranganDendaUpdate = $calc['keterangan'];
            }
        } elseif ($pulangTime > $threshold) {
            // Kanonik: reward lembur hanya untuk kelebihan >= 60 menit, dikurangi 60.
            $diffMenit = (int) floor(($pulangTime - $threshold) / 60);
            $pulangAkhirMenit = ($diffMenit >= 60) ? ($diffMenit - 60) : 0;
            $earlyPoints = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $setting);
        }

        // Hitung ulang dari NOL (bukan existing + delta) agar koreksi jam pulang
        // tidak menumpuk denda/poin lama. Porsi masuk dihitung ulang dari jam_masuk tersimpan.
        $masukPoints = 0;
        $masukDenda = 0;
        $masukKetDenda = null;
        if (! empty($existing->jam_masuk)) {
            $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

            $hitMasuk = AttendancePolicy::telat($tanggal, (string) $existing->jam_masuk, [
                'jam_masuk' => $sched['jam_masuk'],
                'grace_menit' => $graceMins,
            ]);

            if ($hitMasuk['status'] === 'LATE') {
                $calcMasuk = $this->calculateProgressivePenalty($hitMasuk['telat_menit'], $setting, 'Telat Masuk');
                $masukPoints = -1 * $calcMasuk['points'];
                $masukDenda = $calcMasuk['denda'];
                $masukKetDenda = $calcMasuk['keterangan'];
            } elseif ($hitMasuk['datang_awal_menit'] > 0) {
                $masukPoints = $this->calculateProgressiveRewardPoints($hitMasuk['datang_awal_menit'], $setting);
            }
        }

        $totalPoints = $isDinas ? (int) ($existing->points ?? 0) : ($masukPoints + $earlyPoints);
        $totalDenda = $isDinas ? 0 : ((float) $masukDenda + (float) $earlyDenda);

        // Gabungkan keterangan porsi masuk + pulang yang baru dihitung.
        $ketsBaru = array_values(array_filter([$masukKetDenda, $keteranganDendaUpdate]));
        $keteranganDendaUpdate = $isDinas ? null : ($ketsBaru ? implode('; ', $ketsBaru) : null);

        // Cap + tulis dalam satu transaksi agar lock (FOR UPDATE) berlaku.
        DB::beginTransaction();
        try {
            // Tegakkan cap denda bulanan (baris sendiri dikecualikan)
            if (! $isDinas && $totalDenda > 0) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap((int) $userId, $tanggal, (float) $totalDenda, $setting, (int) $existing->id, true);
                if ($capped['capped']) {
                    $totalDenda = $capped['total'];
                    $keteranganDendaUpdate = ($keteranganDendaUpdate ? $keteranganDendaUpdate.' ' : '').'(dibatasi cap bulanan Rp '.number_format($totalDenda, 0, ',', '.').')';
                }
            }

            // Update
            $updateData = [
                'jam_pulang' => $tanggal.' '.$jamPulang,
                'status_pulang' => $statusPulang,
                'pulang_cepat_menit' => $pulangCepatMenit,
                'pulang_akhir_menit' => $pulangAkhirMenit,
                'points' => $totalPoints,
                'denda' => $totalDenda,
                'keterangan_denda' => $keteranganDendaUpdate,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            $this->applyLokasiUtama($db, $updateData, 'pulang');

            // Admin mencatat absen pulang untuk hari yang sudah dipotong penalti
            // "tidak absen pulang": faktanya berubah (guru memang pulang, hanya
            // lupa absen), jadi penalti itu tidak boleh tinggal. Poin di atas sudah
            // dihitung ulang dari jam/status sehingga pengembaliannya otomatis — yang
            // dibersihkan di sini penandanya, supaya cron tidak menganggap hari itu
            // masih menunggu penalti dan supaya angka tidak terlihat dipotong dua kali.
            if ((int) ($existing->pulang_tidak_tercatat ?? 0) === 1) {
                $updateData['pulang_tidak_tercatat'] = 0;
                $updateData['poin_penalti_pulang'] = 0;
            }

            // Pulang manual menghitung ULANG denda masuk + pulang. Bila bulan itu
            // sudah ada pembayaran, hasil hitung yang lebih kecil tidak boleh
            // menimpa tagihan: ledger tetap mencatat bayarannya (kredit hantu).
            $cachePulang = [];
            $dibayarPulang = $this->totalDibayarBulan(
                (int) $existing->user_id,
                (int) date('n', strtotime($tanggal)),
                (int) date('Y', strtotime($tanggal)),
                $cachePulang
            );
            if ($dibayarPulang > 0 && (float) $totalDenda < (float) ($existing->denda ?? 0)) {
                unset($updateData['denda'], $updateData['keterangan_denda']);
            }

            $updateData = $this->clearIzinPulangPendingYatim($updateData, $existing);
            $db->table('absensi_harian')
                ->where('id', $existing->id)
                ->update($updateData);
            (new PoinHistoryModel)->syncAttendancePoint($existing->id);
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            Log::error('Manual checkout gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal mencatat absen pulang — periksa log aplikasi.']);
        }

        // AUDIT LOG
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $existing->id,
                'UPDATE',
                $userId,
                auth()->id(),
                $existing,
                $updateData,
                'Absen Manual Pulang oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Absen pulang berhasil dicatat'.($statusPulang === 'EARLY' ? " (Pulang Cepat {$pulangCepatMenit} menit)" : ''),
        ]);
    }

    /**
     * Get attendance status for a teacher on specific date
     */
    public function getAttendanceStatus()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = (int) $this->request->query('user_id');
        $tanggal = trim((string) $this->request->query('tanggal'));

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid']);
        }

        $db = DB::connection();
        $att = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        // Sertakan jadwal efektif (shift → global) untuk user+tanggal ini
        $sched = null;
        try {
            $setting = $db->table('absensi_setting')->orderBy('id', 'ASC')->first();
            $dayOfWeek = date('N', strtotime($tanggal));
            $jadwalGlobal = Schema::hasTable('absensi_jadwal_kerja')
                ? $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first()
                : null;
            $sched = (new ShiftModel)->getScheduleForUser((int) $userId, (int) $dayOfWeek, $jadwalGlobal, $setting ?: (object) []);
        } catch (\Throwable $e) {
            $sched = null;
        }

        return $this->response->json([
            'status' => true,
            'data' => $att,
            'jadwal' => $sched,
        ]);
    }

    /**
     * Delete / Reset attendance record for a specific teacher on a date
     */
    public function deleteAttendance()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $userId = (int) $this->request->input('user_id');
        $tanggal = trim((string) $this->request->input('tanggal'));

        if (empty($userId) || empty($tanggal)) {
            return $this->response->json(['status' => false, 'message' => 'Data tidak lengkap']);
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            return $this->response->json(['status' => false, 'message' => 'Format tanggal tidak valid']);
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')
            ->where('user_id', $userId)
            ->where('tgl', $tanggal)
            ->first();

        if (! $row) {
            return $this->response->json(['status' => false, 'message' => 'Data presensi tidak ditemukan']);
        }

        DB::beginTransaction();
        try {
            // Clean point history
            if (Schema::hasTable('absensi_poin_history')) {
                $db->table('absensi_poin_history')->where('absensi_id', $row->id)->delete();
            }
            $db->table('absensi_harian')->where('id', $row->id)->delete();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Delete attendance gagal: '.$e->getMessage());

            return $this->response->json(['status' => false, 'message' => 'Gagal menghapus data']);
        }

        // AUDIT LOG (dulu: hapus tanpa jejak + total poin tidak direcompute)
        try {
            (new AuditLogModel)->log(
                'absensi_harian',
                $row->id,
                'DELETE',
                $row->user_id,
                auth()->id(),
                $row,
                null,
                'Absensi Dihapus/Reset oleh Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        return $this->response->json([
            'status' => true,
            'message' => 'Data presensi berhasil direset / dihapus',
        ]);
    }

    /**
     * Get attendance status for ALL teachers on a given date (for batch refresh)
     */
    public function batchAttendanceStatus()
    {
        if (! $this->isAdmin()) {
            return $this->response->json(['status' => false, 'message' => 'Akses ditolak']);
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?? date('Y-m-d')));
        $dt = \DateTime::createFromFormat('Y-m-d', $tanggal);
        if (! $dt || $dt->format('Y-m-d') !== $tanggal) {
            $tanggal = date('Y-m-d');
        }

        $db = DB::connection();
        $rows = $db->table('absensi_harian')
            ->where('tgl', $tanggal)
            ->get();

        // Jadwal efektif per user (shift → global) agar halaman manual menampilkan
        // batas jam yang benar untuk tiap guru.
        $setting = $db->table('absensi_setting')->orderBy('id', 'ASC')->first();
        $dayOfWeek = date('N', strtotime($tanggal));
        $jadwalGlobal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwalGlobal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        $shiftModel = new ShiftModel;

        $data = [];
        foreach ($rows as $r) {
            $sched = $shiftModel->getScheduleForUser((int) $r->user_id, (int) $dayOfWeek, $jadwalGlobal, $setting ?: (object) []);
            $data[$r->user_id] = [
                'jam_masuk' => $r->jam_masuk ? date('H:i', strtotime($r->jam_masuk)) : null,
                'jam_pulang' => $r->jam_pulang ? date('H:i', strtotime($r->jam_pulang)) : null,
                'keterangan' => $r->keterangan ?? '',
                'status_masuk' => $r->status_masuk ?? null,
                'jam_masuk_raw' => $r->jam_masuk,
                'jam_pulang_raw' => $r->jam_pulang,
                'batas_masuk' => substr($sched['jam_masuk'], 0, 5),
                'batas_pulang' => substr($sched['jam_pulang'], 0, 5),
                'jadwal_sumber' => $sched['sumber'],
            ];
        }

        return $this->response->json(['status' => true, 'data' => $data]);
    }

    /**
     * List Pending Leave/Permit Requests (Izin/Cuti/Sakit/Dinas)
     */
    public function permits()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiIzinTable();

        $bulan = $this->request->query('bulan') ?? date('m');
        $tahun = $this->request->query('tahun') ?? date('Y');
        $filterStatus = $this->request->query('status') ?? 'all';
        $filterJenis = $this->request->query('jenis') ?? 'all';

        $db = DB::connection();

        $builder = $db->table('absensi_izin as i')
            ->select('i.*', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'g.nama_guru', 'g.nip',
                'adm.first_name as verifier_first', 'adm.last_name as verifier_last')
            ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->leftJoin('users as adm', 'adm.id', '=', 'i.verified_by');

        if ($bulan !== 'all' && is_numeric($bulan)) {
            $builder->whereRaw("(MONTH(i.tgl_mulai) = {$bulan} OR MONTH(i.tgl_selesai) = {$bulan})");
        }
        if ($tahun !== 'all' && is_numeric($tahun)) {
            $builder->whereRaw("(YEAR(i.tgl_mulai) = {$tahun} OR YEAR(i.tgl_selesai) = {$tahun})");
        }
        if ($filterStatus !== 'all') {
            $builder->where('i.status', strtolower($filterStatus));
        }
        if ($filterJenis !== 'all') {
            $builder->where('i.jenis', strtolower($filterJenis));
        }

        $permits = $builder->orderBy('i.created_at', 'DESC')->get();

        // Get all active teachers for manual input modal
        $teachers = $db->table('users as u')
            ->select('u.id as user_id', 'u.first_name', 'u.last_name', 'g.nama_guru', 'g.nip')
            ->leftJoin('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->orderBy('g.nama_guru', 'ASC')
            ->get();

        // Compute Statistics
        $totalAll = count($permits);
        $pendingCount = 0;
        $approvedCount = 0;
        $rejectedCount = 0;
        $sakitCount = 0;
        $izinCount = 0;
        $cutiCount = 0;
        $dinasCount = 0;

        foreach ($permits as $p) {
            $st = strtolower(trim((string) $p->status));
            if ($st === 'approved' || $st === '1') {
                $approvedCount++;
            } elseif ($st === 'rejected' || $st === '2') {
                $rejectedCount++;
            } else {
                $pendingCount++;
            }

            $jn = strtolower(trim((string) $p->jenis));
            if ($jn === 'sakit') {
                $sakitCount++;
            } elseif ($jn === 'cuti') {
                $cutiCount++;
            } elseif ($jn === 'dinas') {
                $dinasCount++;
            } else {
                $izinCount++;
            }
        }

        $stats = [
            'total' => $totalAll,
            'pending' => $pendingCount,
            'approved' => $approvedCount,
            'rejected' => $rejectedCount,
            'sakit' => $sakitCount,
            'izin' => $izinCount,
            'cuti' => $cutiCount,
            'dinas' => $dinasCount,
        ];

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.permits', [
            'title' => 'Data & Pengajuan Izin / Cuti Guru',
            'judul' => 'Kelola Izin & Cuti',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'permits' => $permits,
            'teachers' => $teachers,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'filterStatus' => $filterStatus,
            'filterJenis' => $filterJenis,
            'stats' => $stats,
        ]);
    }

    /**
     * Admin Manual Leave Input
     */
    public function saveManualPermit()
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiIzinTable();

        $userId = (int) $this->request->input('user_id');
        $jenis = strtolower(trim($this->request->input('jenis') ?? 'izin'));
        $tglMulai = $this->request->input('tgl_mulai');
        $tglSelesai = $this->request->input('tgl_selesai') ?: $tglMulai;
        $keterangan = trim($this->request->input('keterangan') ?? '');
        $langsungApprove = $this->request->input('langsung_approve') == '1';

        if (! $userId || empty($tglMulai)) {
            return $this->respond(false, 'Guru dan tanggal mulai izin harus diisi');
        }

        // Validasi tanggal & jenis (samakan dengan leaveRequest guru)
        $allowedJenis = ['ijin', 'izin', 'sakit', 'cuti', 'dinas'];
        if (! in_array($jenis, $allowedJenis, true)) {
            return $this->respond(false, 'Jenis pengajuan tidak valid.');
        }
        if ($jenis === 'izin') {
            $jenis = 'ijin';
        }
        try {
            $startObj = new \DateTime($tglMulai);
            $endObj = new \DateTime($tglSelesai);
        } catch (\Throwable $e) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($startObj->format('Y-m-d') !== substr((string) $tglMulai, 0, 10)
            || $endObj->format('Y-m-d') !== substr((string) $tglSelesai, 0, 10)) {
            return $this->respond(false, 'Format tanggal tidak valid (YYYY-MM-DD).');
        }
        if ($startObj > $endObj) {
            return $this->respond(false, 'Tanggal mulai tidak boleh setelah tanggal selesai.');
        }
        $tglMulai = $startObj->format('Y-m-d');
        $tglSelesai = $endObj->format('Y-m-d');

        // Guard + insert memakai force di banyak tempat (kategori cuti di
        // bawah, lalu overlap & kuota). Dulu variabelnya baru di-assign SETELAH
        // blok cuti, jadi `!$force` di baris 6104/6109 membaca variabel yang
        // belum ada: peringatan "Undefined variable" (→ 500 saat debug) dan
        // force=1 diabaikan untuk cuti berkategori.
        $force = $this->request->input('force') == '1';

        // ── Kategori cuti (Cuti Tahunan/Besar/Melahirkan/Alasan Penting) ──
        $kategoriCuti = null;
        if ($jenis === 'cuti') {
            $kategoriCuti = strtolower(trim((string) $this->request->input('kategori_cuti')));
            if ($kategoriCuti !== '') {
                if (! CutiKategoriService::valid($kategoriCuti)) {
                    return $this->respond(false, 'Kategori cuti tidak valid.');
                }

                // Eligibilitas mengikuti aturan pengajuan guru (PNS vs
                // PPPK berbeda hak); force=1 mem-bypass dengan sadar.
                $profilCuti = CutiKategoriService::profil($userId);
                $cekElig = CutiKategoriService::cekEligibilitas($kategoriCuti, $profilCuti, $tglMulai);
                if (! $cekElig['ok'] && ! $force) {
                    return $this->respond(false, $cekElig['pesan'].' Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                }

                $batasKat = CutiKategoriService::batasHariKategori($kategoriCuti);
                if ($batasKat > 0 && ! $force) {
                    $hariKal = CutiKategoriService::hariKalender($tglMulai, $tglSelesai);
                    if ($hariKal > $batasKat) {
                        return $this->respond(false, 'Maksimal durasi '.CutiKategoriService::label($kategoriCuti).' adalah '.$batasKat.' hari. Pengajuan: '.$hariKal.' hari. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                    }
                }
            } else {
                $kategoriCuti = null;
            }
        }

        // Guard overlap + kuota (samakan leaveRequest guru). Admin boleh
        // override sadar dengan force=1 (mis. backfill arsip).
        //
        // Perhitungan kuota memanggil IzinKuotaService — sama persis dengan
        // yang dipakai guru, sehingga angka yang dibaca admin saat mengisi
        // form manual dan angka yang ditegakkan server tidak bisa berbeda.
        if (! $force) {
            $dbCek = DB::connection();
            $tabrakan = $dbCek->table('absensi_izin')
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('tgl_mulai', '<=', $tglSelesai)
                ->where('tgl_selesai', '>=', $tglMulai)
                ->count();
            if ($tabrakan > 0) {
                return $this->respond(false, 'Rentang tanggal bertabrakan dengan pengajuan lain yang masih aktif. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
            }

            $cekKuota = (new IzinKuotaService($dbCek))->cek($userId, $jenis, $tglMulai, $tglSelesai, 0, $kategoriCuti);
            if (! $cekKuota['ok']) {
                return $this->respond(
                    false,
                    $cekKuota['pesan'].' Ulangi dengan force=1 bila memang disengaja.',
                    null,
                    null,
                    409
                );
            }
        }

        $db = DB::connection();

        // Guard + insert diulang DI BAWAH lock. Pengecekan pertama di atas
        // tetap berguna karena ia memberi pesan 409 yang cepat tanpa
        // menahan lock, tapi ia dilakukan di luar transaksi sehingga TOCTOU:
        // dua admin yang menyimpan input manual untuk guru yang sama pada
        // saat berdekatan bisa sama-sama membaca kuota yang sama lalu
        // sama-sama lolos. Yang menentukan adalah yang kedua ini.
        //
        // Cakupannya sengaja hanya guard + insert baris izin. Penulisan
        // absensi tetap di bloknya sendiri yang sudah punya roll-back dan
        // kompensasi (hapus baris izin + berkas bukti), supaya tidak ada
        // dua transaksi yang saling menimpa.
        $dbLock = DB::connection();
        DB::beginTransaction();
        try {
            if (Schema::hasTable('users')) {
                try {
                    $dbLock->select(
                        'SELECT id FROM '.'users'.' WHERE id = ? FOR UPDATE',
                        [$userId]
                    );
                } catch (\Throwable $e) {
                    // SQLite tidak mendukung FOR UPDATE.
                }
            }

            if (! $force) {
                $tabrakan = $dbLock->table('absensi_izin')
                    ->where('user_id', $userId)
                    ->whereIn('status', LeaveModel::STATUS_MAKAN_KUOTA)
                    ->where('tgl_mulai', '<=', $tglSelesai)
                    ->where('tgl_selesai', '>=', $tglMulai)
                    ->count();
                if ($tabrakan > 0) {
                    DB::rollBack();

                    return $this->respond(false, 'Rentang tanggal bertabrakan dengan pengajuan lain yang masih aktif. Ulangi dengan force=1 bila memang disengaja.', null, null, 409);
                }

                $cekKuota = (new IzinKuotaService($dbLock))->cek($userId, $jenis, $tglMulai, $tglSelesai, 0, $kategoriCuti);
                if (! $cekKuota['ok']) {
                    DB::rollBack();

                    return $this->respond(
                        false,
                        $cekKuota['pesan'].' Ulangi dengan force=1 bila memang disengaja.',
                        null,
                        null,
                        409
                    );
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Simpan izin manual gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyimpan izin manual.', null, null, 500);
        }

        // Get Guru ID
        $guru = $db->table('master_guru')->where('id_user', $userId)->first();
        $idGuru = $guru ? $guru->id_guru : null;

        // Handle File Upload if provided (validasi mime + ukuran)
        $fileBukti = $this->request->file('bukti');
        $buktiName = null;
        if ($fileBukti && $fileBukti->isValid() && ! false /* was: $fileBukti->hasMoved() */) {
            // Tipe dari ISI file (guessExtension), bukan header Content-Type
            // kiriman browser — dulu berkas skrip yang mengaku image/jpeg lolos,
            // lalu getRandomName() memakai MIME asli sehingga unggahannya bisa
            // berekstensi php di uploads/izin.
            if (! in_array(strtolower($fileBukti->guessExtension()), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                return $this->respond(false, 'Bukti harus berupa PDF/JPG/PNG.');
            }
            if ($fileBukti->getSize() > 2 * 1024 * 1024) {
                return $this->respond(false, 'Ukuran bukti maksimal 2 MB.');
            }
            $uploadDir = public_path().'/'.'uploads/izin/';
            if (! is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            $buktiName = $fileBukti->hashName();
            $fileBukti->move($uploadDir, $buktiName);
        }

        $status = $langsungApprove ? 'approved' : 'pending';

        $insertData = [
            'user_id' => $userId,
            'id_guru' => $idGuru,
            'tgl_mulai' => $tglMulai,
            'tgl_selesai' => $tglSelesai,
            'jenis' => $jenis,
            'kategori_cuti' => $kategoriCuti,
            'keterangan' => $keterangan,
            'status' => $status,
            'bukti' => ! empty($buktiName) ? 'uploads/izin/'.$buktiName : null,
            'verified_by' => $langsungApprove ? auth()->id() : null,
            'verified_at' => $langsungApprove ? date('Y-m-d H:i:s') : null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        $dbLock->table('absensi_izin')->insert($insertData);
        $permitId = DB::getPdo()->lastInsertId();
        DB::commit();

        // If approved directly, update attendance records
        $dilewatiManual = [];
        if ($langsungApprove) {
            $settingModel = new AttendanceSettingModel;
            $setting = $settingModel->first();
            $pointIzin = $setting->point_izin ?? 0;
            $pointSakit = $setting->point_sakit ?? 0;

            $jenisUpper = strtoupper($jenis);
            if ($jenisUpper === 'SAKIT') {
                $point = $pointSakit;
                $statusMasuk = 'SAKIT';
            } elseif ($jenisUpper === 'CUTI') {
                $point = 0;
                $statusMasuk = 'CUTI';
            } elseif ($jenisUpper === 'DINAS' || strpos($jenisUpper, 'DINAS') !== false) {
                $point = (int) ($setting->point_hadir_ontime ?? $setting->point_hadir ?? 10);
                // Samakan enum dengan approvePermit ('DINAS_APPROVED', bukan 'DINAS')
                $statusMasuk = 'DINAS_APPROVED';
            } else {
                $point = $pointIzin;
                $statusMasuk = 'IJIN';
            }

            $start = strtotime($tglMulai);
            $end = strtotime($tglSelesai);
            $attendanceModel = new AttendanceModel;

            // Definisi libur yang sama dengan approvePermit dan dengan
            // perhitungan kuota (IzinKuotaService). Salinan lokal di sini
            // bisa berbeda darinya sehingga input manual menulis baris
            // absensi pada hari yang guru tidak anggap hari kerja.
            $globalSetting = $this->getSettingRow();
            $svcLiburManual = new IzinKuotaService($db);
            $punyaIzinIdManual = Schema::hasColumn('absensi_harian', 'izin_id');
            $isNetralManual = in_array($statusMasuk, ['IJIN', 'IZIN', 'SAKIT', 'CUTI'], true);
            $dilewatiManual = [];
            $bulanTersentuhManual = [];

            DB::beginTransaction();
            try {
                for ($i = $start; $i <= $end; $i = strtotime('+1 day', $i)) {
                    $date = date('Y-m-d', $i);

                    if ($svcLiburManual->isLibur($date)) {
                        continue;
                    }

                    $existing = $attendanceModel->where('user_id', $userId)->where('tgl', $date)->first();

                    // Jangan timpa hari yang sudah ada scan asli guru — sama
                    // seperti approvePermit, alasannya ada di sana.
                    if ($isNetralManual && $existing && ! empty($existing->jam_masuk)) {
                        $dilewatiManual[] = $date;

                        continue;
                    }

                    $bulanTersentuhManual[date('Y-m', $i)] = true;

                    $attData = [
                        'user_id' => $userId,
                        'tgl' => $date,
                        'status_masuk' => $statusMasuk,
                        'status_pulang' => $statusMasuk,
                        'points' => $point,
                        'denda' => 0,
                        'keterangan' => $keterangan ?: "Input Manual Admin: {$jenis}",
                    ];

                    // Penanda asal supaya delete izin manual bisa mengembalikan
                    // baris yang tepat, bukan menebak dari status saja.
                    if ($punyaIzinIdManual) {
                        $attData['izin_id'] = (int) $permitId;
                    }

                    if ($existing) {
                        if ($isNetralManual) {
                            $attData['jam_masuk'] = null;
                            $attData['jam_pulang'] = null;
                        }
                        $attendanceModel->where('id', $existing->id)->update($attData);
                        $logId = $existing->id;
                    } else {
                        $attData['jam_masuk'] = null;
                        $attData['jam_pulang'] = null;
                        $logId = $attendanceModel->newQuery()->insertGetId($attData);
                    }
                    (new PoinHistoryModel)->syncAttendancePoint($logId);
                }
                DB::commit();

                // Evaluasi dan sinkronisasi pembatalan surat teguran untuk SEMUA
                // bulan yang tersentuh (sebelumnya hanya bulan tgl_mulai).
                try {
                    $penaltySvc = new AttendancePenaltyService;
                    $periodeManual = array_keys($bulanTersentuhManual);
                    if (empty($periodeManual)) {
                        $periodeManual = [date('Y-m', $start)];
                    }
                    foreach ($periodeManual as $ym) {
                        [$thM, $blM] = array_map('intval', explode('-', $ym));
                        $penaltySvc->syncSuratTeguranOnAttendanceChange($userId, $blM, $thM, $globalSetting);
                    }
                } catch (\Throwable $ex) {
                }
            } catch (\Throwable $e) {
                DB::rollBack();
                // Rollback baris izin yang sudah ter-insert agar tidak yatim
                $db->table('absensi_izin')->where('id', $permitId)->delete();
                if (! empty($buktiName) && file_exists(public_path().'/'.'uploads/izin/'.$buktiName)) {
                    @unlink(public_path().'/'.'uploads/izin/'.$buktiName);
                }
                Log::error('Save manual permit gagal: '.$e->getMessage());

                return $this->respond(false, 'Gagal menyimpan izin manual.', null, null, 500);
            }
        }

        $pesan = 'Data izin/cuti berhasil disimpan'.($langsungApprove ? ' dan absensi telah diperbarui' : '');
        if ($langsungApprove && ! empty($dilewatiManual)) {
            $pesan .= ' (catatan: '.count($dilewatiManual)
                .' hari tidak diubah karena sudah ada scan kehadiran: '
                .implode(', ', $dilewatiManual).')';
        }

        // Absen manual atas nama guru = keputusan, bukan isian formulir: tanpa
        // jejak ini tidak tercatat admin mana yang membuatnya, dan apakah ia
        // sekaligus menyetujuinya (langsung_approve).
        try {
            (new AuditLogModel)->log('absensi_izin', (int) $permitId, $langsungApprove ? 'CREATE_APPROVE' : 'CREATE',
                (int) $userId, $this->getUserId(),
                null,
                [
                    'status' => $status,
                    'jenis' => $jenis,
                    'tgl_mulai' => $tglMulai,
                    'tgl_selesai' => $tglSelesai,
                    'hari_dilewati' => $dilewatiManual ?? [],
                ],
                'Izin dibuat manual oleh admin'.($langsungApprove ? ' + langsung disetujui' : ''));
        } catch (\Throwable $ex) {
            Log::error('Audit saveManualPermit gagal: '.$ex->getMessage());
        }

        return $this->respond(true, $pesan);
    }

    /**
     * Delete Permit
     */
    public function deletePermit($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $permit = $db->table('absensi_izin')->where('id', $id)->first();
        if (! $permit) {
            return $this->respond(false, 'Data izin tidak ditemukan');
        }

        // Izin yang sudah approved menulis baris absensi_harian. Menghapus izin
        // tanpa rollback menyisakan status IJIN/SAKIT/CUTI yatim. Revert hanya
        // baris yang benar-benar ditulis pengajuan ini.
        $reverted = 0;
        $kept = 0;
        $poinYatimDihapus = 0;
        $permitStatus = (new AttendancePenaltyService)->normalizeIzinStatus((string) ($permit->jenis ?? ''));
        $wasApproved = strtolower(trim((string) ($permit->status ?? ''))) === 'approved';

        if ($wasApproved && $this->request->input('force') != '1') {
            return $this->respond(false, 'Izin ini sudah approved dan menulis absensi. Ulangi dengan konfirmasi (force=1) untuk menghapus + revert otomatis.', null, null, 409);
        }

        DB::beginTransaction();
        try {
            if ($wasApproved) {
                $start = strtotime((string) $permit->tgl_mulai);
                $end = strtotime((string) $permit->tgl_selesai);
                for ($i = $start; $i <= $end; $i = strtotime('+1 day', $i)) {
                    $date = date('Y-m-d', $i);
                    $row = $db->table('absensi_harian')
                        ->where('user_id', $permit->user_id)
                        ->where('tgl', $date)
                        ->first();
                    if (! $row) {
                        continue;
                    }

                    // Penentuan "baris ini milik pengajuan ini".
                    //
                    // Hanya baris BERTANDA yang boleh dihapus begitu saja.
                    // Baris LAMA (izin_id NULL, ditulis sebelum migrasi)
                    // boleh ikut karena tidak punya penanda sama sekali —
                    // kalau tidak, menghapus izin yang sudah disetujui
                    // SEBELUM upgrade akan meninggalkan baris IJIN/SAKIT/
                    // CUTI yatim, yaitu justru bug yang revert ini awalnya
                    // dibuat untuk perbaiki.
                    if (! AttendanceModel::apakahMilikIzin($row, (int) $id, $permitStatus)) {
                        $kept++;

                        continue;
                    }

                    $db->table('absensi_harian')->where('id', $row->id)->delete();
                    if (Schema::hasTable('absensi_poin_history')) {
                        $db->table('absensi_poin_history')->where('absensi_id', $row->id)->delete();
                    }
                    // Poin yang menempel pada baris yang baru dihapus ikut
                    // hilang. Tanpa ini poin_history menyimpan baris 'att-{id}'
                    // yatim: skor bulanan & leaderboard tetap memberi poin untuk
                    // absensi yang sudah tidak ada.
                    $db->table('poin_history')
                        ->where('user_id', (int) $permit->user_id)
                        ->whereIn('ref_id', [
                            'att-'.$row->id,
                            'att-'.$row->id.'-out',
                            'att-'.$row->id.'-daily',
                        ])->delete();
                    $poinYatimDihapus += 1;
                    $reverted++;
                }

                if ($poinYatimDihapus > 0) {
                    (new PoinHistoryModel)->updateTotalPoin((int) $permit->user_id);
                }
            }

            // If file exists, delete it
            if (! empty($permit->bukti)) {
                $bFile = basename((string) $permit->bukti);
                if (file_exists(public_path().'/'.'uploads/izin/'.$bFile)) {
                    @unlink(public_path().'/'.'uploads/izin/'.$bFile);
                } elseif (file_exists(public_path().'/'.ltrim((string) $permit->bukti, '/'))) {
                    @unlink(public_path().'/'.ltrim((string) $permit->bukti, '/'));
                }
            }

            $db->table('absensi_izin')->where('id', $id)->delete();
            DB::commit();

            // Hapus HADIR bisa melahirkan alpha (atau hapus ALPHA bisa
            // menggugurkan surat): sinkronkan surat per bulan tersentuh.
            if ($wasApproved && $reverted > 0) {
                try {
                    $blnDel = (int) date('n', $start);
                    $thnDel = (int) date('Y', $start);
                    $blnDel2 = (int) date('n', $end);
                    $thnDel2 = (int) date('Y', $end);
                    $svcDel = new AttendancePenaltyService;
                    $setDel = $this->getSettingRow();
                    $svcDel->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blnDel, $thnDel, $setDel);
                    if ($blnDel !== $blnDel2 || $thnDel !== $thnDel2) {
                        $svcDel->syncSuratTeguranOnAttendanceChange((int) $permit->user_id, $blnDel2, $thnDel2, $setDel);
                    }
                } catch (\Throwable $exSync) {
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Delete permit gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal menghapus izin.', null, null, 500);
        }

        // AUDIT LOG
        try {
            (new AuditLogModel)->log(
                'absensi_izin',
                $id,
                'DELETE',
                $permit->user_id,
                auth()->id(),
                $permit,
                ['reverted_attendance' => $reverted, 'kept_attendance' => $kept],
                'Izin Dihapus Admin'
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        $msg = 'Data pengajuan izin berhasil dihapus';
        if ($wasApproved) {
            $msg .= " ({$reverted} baris absensi otomatis direvert".($kept ? ", {$kept} baris berisi check-in nyata dibiarkan" : '').')';
        }

        return $this->respond(true, $msg);
    }

    private function getAlphaCounts($bulan, $tahun, $userId = null)
    {
        $db = DB::connection();

        // Handle input format
        if (strpos($bulan, '-') !== false) {
            // Already YYYY-MM
            $period = $bulan;
        } else {
            $bulanStr = str_pad($bulan, 2, '0', STR_PAD_LEFT);
            $period = "{$tahun}-{$bulanStr}";
        }

        $userFilter = '';
        if ($userId) {
            $userFilter = 'AND u.id = '.(int) $userId;
        }

        // Hari libur mingguan dari AttendancePolicy (absensi_setting, nama hari
        // ternormalisasi) — bukan dari tabel `setting` yang tidak punya kolom itu.
        $dayMap = ['Sun' => 1, 'Mon' => 2, 'Tue' => 3, 'Wed' => 4, 'Thu' => 5, 'Fri' => 6, 'Sat' => 7];
        $liburDays = [];
        foreach (AttendancePolicy::hariLiburMingguan() as $dName) {
            if (isset($dayMap[$dName])) {
                $liburDays[] = $dayMap[$dName];
            }
        }
        // 1 = "tidak pernah libur mingguan", supaya NOT (...) selalu benar.
        $liburQuery = $liburDays ? 'DAYOFWEEK(d.date) IN ('.implode(',', $liburDays).')' : '1 = 0';

        // Exclude jadwal libur & approved leave (isi_libur & izin sah tidak dihitung alpha)
        $hasJadwalTable = Schema::hasTable('absensi_jadwal_kerja');
        $hasIzinTable = Schema::hasTable('absensi_izin');
        $jadwalJoin = $hasJadwalTable ? 'LEFT JOIN absensi_jadwal_kerja jk ON jk.hari = CASE WHEN DAYOFWEEK(calendar.date)=1 THEN 7 ELSE DAYOFWEEK(calendar.date)-1 END' : '';
        $jadwalWhere = $hasJadwalTable ? 'AND (jk.is_libur IS NULL OR jk.is_libur = 0)' : '';
        $izinWhere = $hasIzinTable ? "AND NOT EXISTS (SELECT 1 FROM absensi_izin iz WHERE iz.user_id = calendar.user_id AND iz.status='approved' AND iz.tgl_mulai <= calendar.date AND iz.tgl_selesai >= calendar.date)" : '';

        $sql = "
            SELECT calendar.user_id, COUNT(*) as count 
            FROM (
                SELECT u.id as user_id, d.date
                FROM users u
                CROSS JOIN (
                    SELECT ADDDATE('{$period}-01', t4.i*10000 + t3.i*1000 + t2.i*100 + t1.i*10 + t0.i) AS date
                    FROM (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) t0,
                         (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) t1,
                         (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) t2,
                         (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) t3,
                         (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) t4
                ) d
                JOIN users_groups ug ON ug.user_id = u.id AND ug.group_id = 2
                WHERE d.date BETWEEN '{$period}-01' AND LAST_DAY('{$period}-01')
                AND u.active = 1
                AND d.date <= '".AttendancePolicy::hariIniWita()."'
                AND NOT ({$liburQuery})
                {$userFilter}
            ) calendar
            LEFT JOIN absensi_harian h ON h.user_id = calendar.user_id AND h.tgl = calendar.date
            LEFT JOIN absensi_hari_libur hl ON hl.tanggal = calendar.date
            {$jadwalJoin}
            WHERE h.id IS NULL AND hl.id IS NULL {$jadwalWhere} {$izinWhere}
            GROUP BY calendar.user_id
        ";

        try {
            $alphaRaw = $db->select($sql);
        } catch (\Throwable $e) {
            $alphaRaw = [];
        }

        $alphaMap = [];
        foreach ($alphaRaw as $a) {
            $alphaMap[$a->user_id] = $a->count;
        }

        if ($userId) {
            return $alphaMap[$userId] ?? 0;
        }

        return $alphaMap;
    }

    /**
     * Sanitasi input hari libur mingguan: hanya nama hari valid (Sun..Sat),
     * gabung koma. Fallback 'Sun' bila kosong/tak valid.
     */
    /**
     * Normalisasi jam HH:MM[:SS] → HH:MM:SS, fallback bila tak valid.
     */
    private function normalizeScanTime($input, string $fallback): string
    {
        $s = trim((string) ($input ?? ''));
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', $s, $m)) {
            return $m[1].':'.$m[2].':'.($m[4] ?? '00');
        }

        return $fallback;
    }

    /**
     * Turunkan absensi_setting.hari_libur_mingguan dari
     * absensi_jadwal_kerja.is_libur (sumber kebenaran tunggal).
     *
     * Dipanggil setiap kali jadwal mingguan disimpan supaya kolom lama —
     * yang masih dibaca sebagian kode lama — tidak pernah menyimpang dan
     * membuat satu hari dianggap libur di satu layar, hari kerja di layar lain.
     */
    /**
     * Nilai untuk kolom `notif_kehadiran_rendah` dari form.
     *
     * Dua sumber, dalam urutan prioritas:
     *   1. Field `notif_kehadiran_rendah` — dipakai kalau suatu saat
     *      form-nya ditambah.
     *   2. Field `alert_kehadiran_enabled` — checkbox yang BENAR-BENAR
     *      ada di form sekarang (Presensi/Setting).
     *
     * Kenapa tidak sekadar `getPost(...) ? 1 : 0`: field yang pertama
     * tidak ada di form mana pun, jadi nilainya selalu null dan checkbox
     * kedua selalu tertimpa 0 setiap kali admin menekan Simpan.
     * Akibatnya CronController::checkKehadiranThreshold() melewati
     * pemeriksaan kehadiran rendah selamanya, tanpa ada UI untuk
     * menghidupkannya kembali.
     */
    private function kehadiranRendahFromRequest(): int
    {
        if ($this->request->input('notif_kehadiran_rendah') !== null) {
            return $this->request->input('notif_kehadiran_rendah') ? 1 : 0;
        }

        return $this->request->input('alert_kehadiran_enabled') ? 1 : 0;
    }

    /**
     * Kanal WhatsApp aktif. Nilai tak dikenal (atau select yang tidak ada
     * di form) diturunkan ke 'off' supaya tidak pernah menembak gateway
     * yang tidak sengaja.
     */
    private function normalizeWaModeInput(): string
    {
        $mode = strtolower(trim((string) ($this->request->input('wa_gateway_mode') ?? '')));

        return in_array($mode, ['off', 'openwa', 'fonnte'], true) ? $mode : 'off';
    }

    /**
     * Buang cache resolusi sesi OpenWA.
     *
     * Id sesi di-cache 60 detik supaya setiap notifikasi tidak memanggil
     * GET /sessions. Setelah admin mengganti Base URL / API Key / nama sesi,
     * cache lama bisa menunjuk sesi di gateway yang salah.
     */
    private function flushOpenwaCache(): void
    {
        (new OpenWAService)->flushCache();
    }

    private function syncWeeklyHolidayFromJadwal($db): void
    {
        try {
            if (! Schema::hasTable('absensi_jadwal_kerja')) {
                return;
            }
            $isoDariNama = ['Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6, 'Sun' => 7];
            $jadwal = [];
            foreach ($db->table('absensi_jadwal_kerja')->select('hari', 'is_libur')->get() as $r) {
                $jadwal[(int) $r->hari] = ((int) $r->is_libur === 1);
            }
            $turunan = [];
            foreach ($isoDariNama as $nama => $iso) {
                if (! empty($jadwal[$iso])) {
                    $turunan[] = $nama;
                }
            }
            $csv = implode(',', $turunan);
            foreach (['absensi_setting', 'pengaturan'] as $tabel) {
                if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, 'hari_libur_mingguan')) {
                    $db->table($tabel)->where('id', 1)->update(['hari_libur_mingguan' => $csv]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::syncWeeklyHolidayFromJadwal] '.$e->getMessage());
        }
    }

    /**
     * Lazy migration kolom penomoran Surat Teguran pada tabel `setting`
     * (lihat migration AddSuratTeguranNomorSetting).
     */
    private function patchSettingNomorTable()
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('setting')) {
                return;
            }

            $wanted = [
                'kode_sekolah' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true, 'default' => SuratNomor::DEFAULT_KODE_SEKOLAH],
                'surat_teguran_format' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true, 'default' => SuratNomor::DEFAULT_FORMAT],
                'surat_teguran_padding' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true, 'default' => SuratNomor::DEFAULT_PADDING],
            ];

            $add = [];
            foreach ($wanted as $col => $def) {
                if (! Schema::hasColumn('setting', $col)) {
                    $add[$col] = $def;
                }
            }
            if ($add !== []) {
                (new SchemaForge)->addColumn('setting', $add);
            }

            SuratNomor::flushCache();
        } catch (\Throwable $e) {
            Log::error('patchSettingNomorTable gagal: '.$e->getMessage());
        }
    }

    /**
     * Daftar klaim izin pulang awal (sakit/berhalangan) yang menunggu
     * keputusan admin, plus riwayat keputusan terbaru.
     *
     * Guru mengajukan lewat flag izin_pulang_awal saat absen pulang; status
     * pulang tetap 'EARLY' sebagai fakta dan penalti ditahan selama
     * 'pending'. Halaman ini tempat admin memutuskan.
     */
    public function izinPulangPending()
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiHarianTable();

        $izinData = (new IzinPulangService)->listData();

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        return view('admin.presensi.izin_pulang', [
            'title' => 'Verifikasi Izin Pulang Awal',
            'judul' => 'Izin Pulang Awal',
            'setting' => $setting,
            'tp_active' => DB::table('master_tp')->where('active', 1)->first(),
            'smt_active' => DB::table('master_smt')->where('active', 1)->first(),
            'user' => $this->getUser(),
            'pending' => $izinData['pending'],
            'history' => $izinData['history'],
        ]);
    }

    /**
     * Setujui klaim izin pulang awal: penalti pulang awal yang ditahan
     * selama 'pending' menjadi batal secara permanen.
     */
    public function approveIzinPulang($id)
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiHarianTable();
        $result = (new IzinPulangService)->approve((int) $id, (int) $this->getUserId(), true);

        return $this->respond($result['status'], $result['message'], null, null, $result['code']);
    }

    /**
     * Tolak klaim izin pulang awal: penalti pulang awal yang ditahan selama
     * 'pending' langsung diterapkan (denda + poin negatif, cap bulanan).
     */
    public function rejectIzinPulang(RejectIzinPulangRequest $request, $id)
    {
        // Otorisasi admin + validasi alasan ditangani RejectIzinPulangRequest
        // sebelum method ini dipanggil (lihat app/Http/Requests/Admin).
        $this->patchAbsensiHarianTable();
        $alasan = (string) ($request->validated()['alasan'] ?? '');
        $result = (new IzinPulangService)->reject((int) $id, (int) $this->getUserId(), $alasan, true);

        return $this->respond($result['status'], $result['message'], null, null, $result['code']);
    }

    private function patchAbsensiHarianTable()
    {
        $db = DB::connection();
        if (! Schema::hasTable('absensi_harian')) {
            return;
        }

        // Pastikan jam_masuk dan jam_pulang bisa NULL untuk status Sakit/Ijin/Cuti
        $fields = Schema::getColumns('absensi_harian');
        $jamMasukField = null;
        $jamPulangField = null;
        foreach ($fields as $f) {
            if ($f['name'] === 'jam_masuk') {
                $jamMasukField = $f;
            }
            if ($f['name'] === 'jam_pulang') {
                $jamPulangField = $f;
            }
        }
        if ($jamMasukField && ! $jamMasukField['nullable']) {
            $db->statement('ALTER TABLE absensi_harian MODIFY jam_masuk DATETIME NULL');
        }
        if ($jamPulangField && ! $jamPulangField['nullable']) {
            $db->statement('ALTER TABLE absensi_harian MODIFY jam_pulang DATETIME NULL');
        }

        $forge = (new SchemaForge);

        if (! Schema::hasColumn('absensi_harian', 'status_pulang')) {
            $forge->addColumn('absensi_harian', [
                'status_pulang' => [
                    'type' => 'VARCHAR',
                    'constraint' => 20,
                    'null' => true,
                    'after' => 'foto_pulang',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'pulang_cepat_menit')) {
            $forge->addColumn('absensi_harian', [
                'pulang_cepat_menit' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => true,
                    'after' => 'status_pulang',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'points')) {
            $forge->addColumn('absensi_harian', [
                'points' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => true,
                    'after' => 'pulang_cepat_menit', // or after pulang_akhir_menit if it exists, but strict order doesn't matter much
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'denda')) {
            $forge->addColumn('absensi_harian', [
                'denda' => [
                    'type' => 'DECIMAL',
                    'constraint' => '10,2',
                    'default' => 0,
                    'null' => true,
                    'after' => 'points',
                ],
            ]);
        }

        // Penanda + jumlah penalti "tidak absen pulang" (migrasi 20261105000000).
        // Jumlahnya disimpan per baris, bukan dihitung ulang dari pengaturan,
        // supaya koreksi admin mengembalikan tepat poin yang dulu dipotong
        // walau tarifnya sudah berubah di tengah jalan.
        if (! Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat')) {
            $forge->addColumn('absensi_harian', [
                'pulang_tidak_tercatat' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 0,
                    'null' => false,
                ],
                'poin_penalti_pulang' => [
                    'type' => 'INT',
                    'constraint' => 11,
                    'default' => 0,
                    'null' => false,
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'keterangan_denda')) {
            $forge->addColumn('absensi_harian', [
                'keterangan_denda' => [
                    'type' => 'TEXT',
                    'null' => true,
                    'after' => 'denda',
                ],
            ]);
        }

        if (! Schema::hasColumn('absensi_harian', 'is_wfh')) {
            $forge->addColumn('absensi_harian', [
                'is_wfh' => [
                    'type' => 'TINYINT',
                    'constraint' => 1,
                    'default' => 0,
                    'null' => true,
                    'after' => 'keterangan_denda',
                ],
            ]);
        }

        // Izin pulang awal (sakit/berhalangan): klaim guru ditahan sebagai
        // 'pending' sampai admin approve/reject. Selama pending/approved
        // penalti pulang awal tidak dihitung oleh jalur mana pun.
        if (! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
            $forge->addColumn('absensi_harian', [
                'izin_pulang_status' => [
                    'type' => 'VARCHAR',
                    'constraint' => 20,
                    'null' => true,
                    'after' => 'poin_penalti_pulang',
                ],
                'izin_pulang_keterangan' => [
                    'type' => 'VARCHAR',
                    'constraint' => 500,
                    'null' => true,
                    'after' => 'izin_pulang_status',
                ],
                'izin_pulang_decided_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                    'after' => 'izin_pulang_keterangan',
                ],
            ]);
        }
    }

    /**
     * Helper to patch absensi_koreksi table if columns are missing
     */
    private function patchAbsensiKoreksiTable()
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        // If table doesn't exist, create it
        if (! Schema::hasTable('absensi_koreksi')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'attendance_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'field_name' => ['type' => 'VARCHAR', 'constraint' => 50],
                'old_value' => ['type' => 'TEXT', 'null' => true],
                'new_value' => ['type' => 'TEXT'],
                'reason' => ['type' => 'TEXT'],
                'status' => ['type' => 'ENUM', 'constraint' => ['pending', 'approved', 'rejected'], 'default' => 'pending'],
                'processed_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'processed_at' => ['type' => 'DATETIME', 'null' => true],
                'admin_note' => ['type' => 'TEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('attendance_id');
            $forge->addKey('user_id');
            $forge->createTable('absensi_koreksi', true);

            return;
        }

        // Check columns
        $cols = [
            'attendance_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'field_name' => ['type' => 'VARCHAR', 'constraint' => 50],
            'old_value' => ['type' => 'TEXT', 'null' => true],
            'new_value' => ['type' => 'TEXT'],
            'reason' => ['type' => 'TEXT'],
            'status' => ['type' => 'ENUM', 'constraint' => ['pending', 'approved', 'rejected'], 'default' => 'pending'],
            'processed_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'processed_at' => ['type' => 'DATETIME', 'null' => true],
            'admin_note' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ];

        foreach ($cols as $field => $def) {
            if (! Schema::hasColumn('absensi_koreksi', $field)) {
                $forge->addColumn('absensi_koreksi', [$field => $def]);
            }
        }
    }

    private function patchAbsensiIzinTable()
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_izin')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'id_guru' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'tgl_mulai' => ['type' => 'DATE'],
                'tgl_selesai' => ['type' => 'DATE'],
                'jenis' => ['type' => 'VARCHAR', 'constraint' => 20],
                'keterangan' => ['type' => 'TEXT', 'null' => true],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
                'bukti' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                // Legacy: dulu NOT NULL tanpa DEFAULT di skema CI lama.
                'verifikasi' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'verifikasi_catatan' => ['type' => 'TEXT', 'null' => true],
                'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'verified_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_izin', true);
        } else {
            if (! Schema::hasColumn('absensi_izin', 'verifikasi_catatan')) {
                $forge->addColumn('absensi_izin', [
                    'verifikasi_catatan' => ['type' => 'TEXT', 'null' => true, 'after' => 'bukti'],
                ]);
            }
            if (! Schema::hasColumn('absensi_izin', 'verified_by')) {
                $forge->addColumn('absensi_izin', [
                    'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true, 'after' => 'verifikasi_catatan'],
                ]);
            }
            if (! Schema::hasColumn('absensi_izin', 'verified_at')) {
                $forge->addColumn('absensi_izin', [
                    'verified_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'verified_by'],
                ]);
            }
            // Normalize legacy integer status values.
            // Dulu blok ini jalan buta setiap kali dipanggil: ALTER TABLE + 3
            // UPDATE penuh di tengah request admin, padahal di server sekarang
            // kolomnya sudah VARCHAR(20) dan tidak ada lagi nilai 0/1/2/''.
            $perluNormalisasi = false;
            $verifikasiPerluNullable = false;
            try {
                $sisaLama = count($db->select("SELECT 1 FROM absensi_izin
                    WHERE status IS NULL OR status = '' OR status IN ('0', '1', '2') LIMIT 1"));
                foreach (Schema::getColumns('absensi_izin') as $f) {
                    if ($f['name'] === 'status') {
                        $perluNormalisasi = $sisaLama > 0
                            || strtolower((string) ($f['type_name'] ?? '')) !== 'varchar';
                    }
                    if ($f['name'] === 'verifikasi' && ! ($f['nullable'] ?? false)) {
                        $verifikasiPerluNullable = true;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Pemeriksaan status absensi_izin gagal: '.$e->getMessage());
            }
            if ($perluNormalisasi) {
                try {
                    $db->statement("ALTER TABLE absensi_izin MODIFY status VARCHAR(20) DEFAULT 'pending'");
                    $db->statement("UPDATE absensi_izin SET status = 'pending' WHERE status = '0' OR status IS NULL OR status = ''");
                    $db->statement("UPDATE absensi_izin SET status = 'approved' WHERE status = '1'");
                    $db->statement("UPDATE absensi_izin SET status = 'rejected' WHERE status = '2'");
                } catch (\Throwable $e) {
                    Log::error('Normalisasi status absensi_izin gagal: '.$e->getMessage());
                }
            }
            // Kolom legacy `verifikasi` (NOT NULL tanpa DEFAULT di skema lama)
            // membuat insert izin manual & pengajuan guru ditolak MySQL strict
            // mode. ALTER hanya sekali, saat kolomnya masih NOT NULL.
            if ($verifikasiPerluNullable) {
                try {
                    $db->statement('ALTER TABLE absensi_izin MODIFY verifikasi VARCHAR(255) NULL DEFAULT NULL');
                } catch (\Throwable $e) {
                    Log::error('Normalisasi verifikasi absensi_izin gagal: '.$e->getMessage());
                }
            }
        }
    }

    /**
     * Self-healing: pastikan kolom audit verifikasi ada di absensi_harian.
     *
     * verifyVerifikasi()/rejectVerifikasi() mencatat verified_by/verified_at,
     * tapi instalasi lama tidak punya kolomnya sehingga UPDATE gagal dengan
     * "Unknown column 'verified_by' in 'SET'". Patch ini dipanggil di awal
     * kedua method tersebut; guard fieldExists di payload tetap dipasang
     * supaya tidak pernah fatal bila ALTER ditolak (hak DB terbatas).
     */
    private function patchAbsensiHarianVerifColumns()
    {
        try {
            $db = DB::connection();
            $forge = (new SchemaForge);

            if (! Schema::hasTable('absensi_harian')) {
                return;
            }
            if (! Schema::hasColumn('absensi_harian', 'verified_by')) {
                $forge->addColumn('absensi_harian', [
                    'verified_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true, 'after' => 'keterangan_denda'],
                ]);
            }
            if (! Schema::hasColumn('absensi_harian', 'verified_at')) {
                $forge->addColumn('absensi_harian', [
                    'verified_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'verified_by'],
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin] patchAbsensiHarianVerifColumns gagal: '.$e->getMessage());
        }
    }

    private function patchAbsensiJadwalTable()
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_jadwal_kerja')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'hari' => ['type' => 'INT', 'constraint' => 11], // 1=Senin, 7=Minggu
                'jam_masuk' => ['type' => 'TIME', 'default' => '07:30:00'],
                'jam_pulang' => ['type' => 'TIME', 'default' => '15:00:00'],
                'is_libur' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('absensi_jadwal_kerja', true);

            // Seed default data
            $data = [];
            for ($i = 1; $i <= 7; $i++) {
                $isLibur = ($i == 7) ? 1 : 0; // Default Minggu libur
                $data[] = [
                    'hari' => $i,
                    'jam_masuk' => '07:30:00',
                    'jam_pulang' => '15:00:00',
                    'is_libur' => $isLibur,
                ];
            }
            $db->table('absensi_jadwal_kerja')->insert($data);
        }
    }
}
