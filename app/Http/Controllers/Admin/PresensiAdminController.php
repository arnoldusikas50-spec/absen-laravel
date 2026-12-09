<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\DashboardModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\HariSekolahService;
use App\Support\Attendance\IndonesianDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller for Attendance Management
 * Handles Dinas verification and attendance reports
 */
class PresensiAdminController extends BaseController
{
    use Concerns\AttendancePenaltyHelpers;
    use Concerns\PatchAbsensiHarianTable;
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

        $hariSekolah = new HariSekolahService;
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
                'month' => IndonesianDate::buatTanggal(date('M Y', strtotime($month.'-01'))),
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
}
