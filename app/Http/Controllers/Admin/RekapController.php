<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RekapPeriodeHelpers;
use App\Http\Controllers\BaseController;
use App\Http\Controllers\CronJobController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\DashboardModel;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\RekapPdfService;
use App\Support\Attendance\Workday;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk rekap presensi bulanan dan semester guru.
 *
 * Dipisahkan dari PresensiAdminController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class RekapController extends BaseController
{
    use RekapPeriodeHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Monthly Attendance Report
     */
    public function rekap(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        [$bulan, $tahun] = $this->periodeRekap(
            $this->request->query('bulan') ?? date('m'),
            $this->request->query('tahun') ?? date('Y')
        );

        $db = DB::connection();

        $users = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'g.nip', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        // Get attendance data for the month
        $attendances = $db->table('absensi_harian')
            ->where('tgl', '>=', $this->rentangBulanTgl($bulan, $tahun)[0])
            ->where('tgl', '<', $this->rentangBulanTgl($bulan, $tahun)[1])
            ->get();

        // Map attendance by user_id
        $mapByUser = [];
        foreach ($attendances as $att) {
            if (! isset($mapByUser[$att->user_id])) {
                $mapByUser[$att->user_id] = [];
            }
            $mapByUser[$att->user_id][$att->tgl] = $att;
        }

        // Get holidays for the month (peta libur AttendancePolicy)
        $holidays = AttendancePolicy::liburNasional();

        // Get setting & active year/semester
        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Jadwal kerja dari AttendancePolicy (peta hari ISO => baris jadwal).
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Get lunas status
        $lunasMap = [];
        if (Schema::hasTable('absensi_pembayaran_denda')) {
            $lunasRows = $db->table('absensi_pembayaran_denda')
                ->where('bulan', $bulan)
                ->where('tahun', $tahun)
                ->where('status', 'lunas')
                ->get();
            foreach ($lunasRows as $lr) {
                $lunasMap[$lr->user_id] = $lr;
            }
        }

        // Peta izin approved bulan ini agar rekap tidak menghitung alpha pada
        // tanggal dispensasi (konsisten dengan halaman denda via service).
        $leaveMap = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
                $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));
                $leaveRows = $db->table('absensi_izin')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $endDate)
                    ->where('tgl_selesai', '>=', $startDate)
                    ->get();
                foreach ($leaveRows as $l) {
                    $cur = (strtotime(max($startDate, static::strVal($l->tgl_mulai))) ?: time());
                    $end = strtotime(min($endDate, static::strVal($l->tgl_selesai)));
                    while ($cur <= $end) {
                        $leaveMap[static::intVal($l->user_id)][date('Y-m-d', $cur)] = true;
                        $cur = (strtotime('+1 day', $cur) ?: time());
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        return view('admin.presensi.rekap', [
            'title' => 'Rekap Presensi Bulanan',
            'judul' => 'Rekap Presensi',
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'users' => $users,
            'mapByUser' => $mapByUser,
            'holidays' => $holidays,
            'jadwalKerja' => $jadwalKerja,
            'hariLiburMingguan' => AttendancePolicy::hariLiburMingguan(),
            'bulan' => $bulan,
            'tahun' => $tahun,
            'lunasMap' => $lunasMap,
            'leaveMap' => $leaveMap,
        ]);
    }

    /**
     * Export Rekap to Excel (XLS)
     */
    public function exportRekap(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        [$bulan, $tahun] = $this->periodeRekap(
            $this->request->query('bulan') ?? date('m'),
            $this->request->query('tahun') ?? date('Y')
        );

        $db = DB::connection();

        // Get all users
        // Get Setting for Sorting Kepsek
        $sData = $this->getSettingRow();
        $kepsekNip = trim(static::strVal($sData->nip ?? ''));

        // Get all users
        $users = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'g.nip', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->get()
            ->all();

        usort($users, function ($a, $b) use ($kepsekNip) {
            $isA = ! empty($kepsekNip) && trim(static::strVal($a->nip)) == $kepsekNip;
            $isB = ! empty($kepsekNip) && trim(static::strVal($b->nip)) == $kepsekNip;

            if ($isA && ! $isB) {
                return -1;
            }
            if (! $isA && $isB) {
                return 1;
            }

            return strcasecmp($a->nama_guru, $b->nama_guru);
        });

        // Get attendance
        $attendances = $db->table('absensi_harian')
            ->where('tgl', '>=', $this->rentangBulanTgl($bulan, $tahun)[0])
            ->where('tgl', '<', $this->rentangBulanTgl($bulan, $tahun)[1])
            ->get();

        $mapByUser = [];
        foreach ($attendances as $att) {
            if (! isset($mapByUser[$att->user_id])) {
                $mapByUser[$att->user_id] = [];
            }
            $mapByUser[$att->user_id][$att->tgl] = $att;
        }

        // Get Holidays (peta libur AttendancePolicy)
        $holidays = AttendancePolicy::liburNasional();

        $filename = 'Rekap_Presensi_'.sprintf('%02d-%04d', $bulan, $tahun).'.xls';

        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['nama_sekolah' => 'absensi by ikasmedia'];
        }

        // Jadwal kerja dari AttendancePolicy (peta hari ISO => baris jadwal).
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Peta izin approved bulan ini. Tanpa ini view Excel menandai guru yang
        // izinnya sudah disetujui sebagai ALPHA, padahal halaman Rekap dan PDF
        // sudah menampilkannya sebagai kolom kosong.
        $leaveMap = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
                $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));
                $leaveRows = $db->table('absensi_izin')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $endDate)
                    ->where('tgl_selesai', '>=', $startDate)
                    ->get();
                foreach ($leaveRows as $l) {
                    $cur = (strtotime(max($startDate, static::strVal($l->tgl_mulai))) ?: time());
                    $end = strtotime(min($endDate, static::strVal($l->tgl_selesai)));
                    while ($cur <= $end) {
                        $leaveMap[static::intVal($l->user_id)][date('Y-m-d', $cur)] = true;
                        $cur = (strtotime('+1 day', $cur) ?: time());
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[exportRekap] leaveMap: '.$e->getMessage());
            }
        }

        $data = [
            'users' => $users,
            'mapByUser' => $mapByUser,
            'holidays' => $holidays,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'jadwalKerja' => $jadwalKerja,
            'leaveMap' => $leaveMap,
        ];

        // Render view first
        $body = view('admin.presensi.rekap_excel', $data);

        return $this->response
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($body);
    }

    /**
     * Export Rekap to PDF
     */
    public function exportPdf(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        [$bulan, $tahun] = $this->periodeRekap(
            $this->request->query('bulan') ?? date('m'),
            $this->request->query('tahun') ?? date('Y')
        );

        $db = DB::connection();

        // Get all users
        // Get Setting for Sorting Kepsek
        $sData = $this->getSettingRow();
        $kepsekNip = trim(static::strVal($sData->nip ?? ''));

        // Get all users
        $users = $db->table('users as u')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.username', 'g.nip', 'g.nama_guru')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->where(function ($q) {
                $q->where('g.status_aktif', 'Aktif')->orWhereRaw('g.status_aktif IS NULL')->orWhere('g.status_aktif', '');
            })
            ->get()
            ->all();

        usort($users, function ($a, $b) use ($kepsekNip) {
            $isA = ! empty($kepsekNip) && trim(static::strVal($a->nip)) == $kepsekNip;
            $isB = ! empty($kepsekNip) && trim(static::strVal($b->nip)) == $kepsekNip;

            if ($isA && ! $isB) {
                return -1;
            }
            if (! $isA && $isB) {
                return 1;
            }

            return strcasecmp($a->nama_guru, $b->nama_guru);
        });

        // Get attendance
        $attendances = $db->table('absensi_harian')
            ->where('tgl', '>=', $this->rentangBulanTgl($bulan, $tahun)[0])
            ->where('tgl', '<', $this->rentangBulanTgl($bulan, $tahun)[1])
            ->get();

        $mapByUser = [];
        foreach ($attendances as $att) {
            if (! isset($mapByUser[$att->user_id])) {
                $mapByUser[$att->user_id] = [];
            }
            $mapByUser[$att->user_id][$att->tgl] = $att;
        }

        // Get Holidays (peta libur AttendancePolicy)
        $holidays = AttendancePolicy::liburNasional();

        $setting = $this->getSettingRow();
        if (! $setting) {
            $setting = (object) ['nama_sekolah' => 'absensi by ikasmedia'];
        }

        $filename = 'Rekap_Presensi_'.sprintf('%02d-%04d', $bulan, $tahun);

        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();

        // Jadwal kerja dari AttendancePolicy (peta hari ISO => baris jadwal).
        $jadwalKerja = AttendancePolicy::jadwalKerja();

        // Peta izin approved bulan ini (konsisten dengan halaman rekap & denda)
        $leaveMap = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
                $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));
                $leaveRows = $db->table('absensi_izin')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $endDate)
                    ->where('tgl_selesai', '>=', $startDate)
                    ->get();
                foreach ($leaveRows as $l) {
                    $cur = (strtotime(max($startDate, static::strVal($l->tgl_mulai))) ?: time());
                    $end = strtotime(min($endDate, static::strVal($l->tgl_selesai)));
                    while ($cur <= $end) {
                        $leaveMap[static::intVal($l->user_id)][date('Y-m-d', $cur)] = true;
                        $cur = (strtotime('+1 day', $cur) ?: time());
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        // Peta detail izin approved bulan ini per user per tanggal,
        // untuk Lampiran Keterangan (alasan dinas, ijin, sakit, cuti).
        $izinMap = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $startDateIz = sprintf('%04d-%02d-01', $tahun, $bulan);
                $endDateIz = date('Y-m-t', (strtotime(static::strVal($startDateIz)) ?: time()));
                $izinRows = $db->table('absensi_izin')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $endDateIz)
                    ->where('tgl_selesai', '>=', $startDateIz)
                    ->get();
                foreach ($izinRows as $iz) {
                    $jenis = strtolower(trim(static::strVal($iz->jenis ?? 'ijin')));
                    if (! in_array($jenis, ['dinas', 'ijin', 'izin', 'sakit', 'cuti'], true)) {
                        continue;
                    }
                    $cur = (strtotime(max($startDateIz, static::strVal($iz->tgl_mulai))) ?: time());
                    $end = strtotime(min($endDateIz, static::strVal($iz->tgl_selesai)));
                    while ($cur <= $end) {
                        $d = date('Y-m-d', $cur);
                        $izinMap[static::intVal($iz->user_id)][$d] = [
                            'jenis' => $jenis === 'izin' ? 'ijin' : $jenis,
                            'keterangan' => trim(static::strVal($iz->keterangan ?? '-')),
                        ];
                        $cur = (strtotime('+1 day', $cur) ?: time());
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $data = [
            'users' => $users,
            'mapByUser' => $mapByUser,
            'holidays' => $holidays,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'jadwalKerja' => $jadwalKerja,
            'leaveMap' => $leaveMap,
            'izinMap' => $izinMap,
        ];

        $html = view('admin.presensi.rekap_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        // $dompdf->stream($filename, ["Attachment" => false]);

        $output = $dompdf->output();

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$filename.'.pdf"')
            ->body($output);
    }

    /**
     * Halaman rekap kehadiran per semester (standar SMA / Dinas Pendidikan).
     */
    public function rekapSemester(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $curYear = (int) date('Y');
        $tahun = (int) ($this->request->query('tahun') ?? $curYear);
        $semester = (int) ($this->request->query('semester') ?? ((date('m') >= 7) ? 1 : 2));

        // Validasi + clamp agar tak ada periode mustahil
        if ($tahun < Workday::tahunTertua() || $tahun > $curYear + 1) {
            $tahun = $curYear;
        }
        if (! in_array($semester, [1, 2], true)) {
            $semester = ((int) date('m') >= 7) ? 1 : 2;
        }

        $db = DB::connection();

        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();
        $minPersen = (float) ($absenSetting->min_kehadiran_persen ?? 90.0);

        $rekap = [];
        if (Schema::hasTable('absensi_rekap_semester')) {
            $rekap = $db->table('absensi_rekap_semester as rs')
                ->select('rs.*', 'mg.nip', 'mg.foto')->selectRaw('COALESCE(mg.nama_guru, u.username) as nama_guru')
                ->leftJoin('users as u', 'u.id', '=', 'rs.user_id')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'rs.user_id')
                ->where('rs.tahun', $tahun)
                ->where('rs.semester', $semester)
                ->get()
                ->all();

            // Urutkan: tidak_layak -> perhatian -> layak, lalu nama guru
            $statusOrder = ['tidak_layak' => 0, 'perhatian' => 1, 'layak' => 2];
            usort($rekap, function ($a, $b) use ($statusOrder) {
                $sa = $statusOrder[$a->status_kelayakan] ?? 2;
                $sb = $statusOrder[$b->status_kelayakan] ?? 2;
                if ($sa !== $sb) {
                    return $sa <=> $sb;
                }

                return strcmp(static::strVal($a->nama_guru ?? ''), static::strVal($b->nama_guru ?? ''));
            });
        }

        $summary = [
            'guru' => count($rekap),
            'layak' => 0,
            'perhatian' => 0,
            'tidak_layak' => 0,
            'rata_kehadiran' => 0.0,
        ];
        if ($rekap) {
            $rata = 0;
            foreach ($rekap as $r) {
                $rata += static::floatVal($r->persentase_kehadiran);
                if ($r->status_kelayakan === 'tidak_layak') {
                    $summary['tidak_layak']++;
                } elseif ($r->status_kelayakan === 'perhatian') {
                    $summary['perhatian']++;
                } else {
                    $summary['layak']++;
                }
            }
            $summary['rata_kehadiran'] = round($rata / count($rekap), 1);
        }

        // Meta: total guru aktif, kesegaran data, dan rentang periode
        $startBulan = ($semester === 1) ? 7 : 1;
        $endBulan = ($semester === 1) ? 12 : 6;
        $startDate = sprintf('%04d-%02d-01', $tahun, $startBulan);
        $endDate = date('Y-m-t', (mktime(0, 0, 0, $endBulan, 1, $tahun) ?: time()));
        $today = date('Y-m-d');
        $isPartial = $endDate > $today;

        $totalGuruAktif = 0;
        try {
            $totalGuruAktif = (int) $db->table('users as u')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->where('ug.group_id', 2)->where('u.active', 1)
                ->count();
        } catch (\Throwable $e) {
        }

        $generatedAt = null;
        $maxAbsensiTgl = null;
        $isStale = false;
        try {
            if (Schema::hasTable('absensi_rekap_semester')) {
                $gRow = $db->table('absensi_rekap_semester')
                    ->selectRaw('MAX(generated_at) as maks')
                    ->where('tahun', $tahun)->where('semester', $semester)
                    ->first();
                $generatedAt = $gRow->maks ?? null;
            }
            if (Schema::hasTable('absensi_harian')) {
                $aRow = $db->table('absensi_harian')
                    ->selectRaw('MAX(tgl) as maks')
                    ->where('tgl', '>=', $startDate)->where('tgl', '<=', min($endDate, $today))
                    ->first();
                $maxAbsensiTgl = $aRow->maks ?? null;
            }
            // Stale: ada absensi lebih baru dari waktu generate, atau guru aktif > baris rekap
            if ($generatedAt && $maxAbsensiTgl && $maxAbsensiTgl > substr(static::strVal($generatedAt), 0, 10)) {
                $isStale = true;
            }
            if ($totalGuruAktif > count($rekap)) {
                $isStale = true;
            }
        } catch (\Throwable $e) {
        }

        $semLabel = ($semester === 1) ? 'Ganjil' : 'Genap';
        $tpStart = ($semester === 1) ? $tahun : $tahun - 1;
        $meta = [
            'periode' => ($semester === 1) ? "Juli {$tahun} – Desember {$tahun}" : "Januari {$tahun} – Juni {$tahun}",
            'tahunAjaran' => "{$tpStart}/".($tpStart + 1),
            'semLabel' => $semLabel,
            'isPartial' => $isPartial,
            'totalGuru' => $totalGuruAktif,
            'generatedAt' => $generatedAt,
            'maxAbsensi' => $maxAbsensiTgl,
            'isStale' => $isStale && ! empty($rekap),
        ];

        $appSetting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        return view('admin.presensi.rekap_semester', [
            'title' => 'Rekap Semester',
            'judul' => 'Rekap Kehadiran Per Semester',
            'setting' => $appSetting ?: (object) ['nama_aplikasi' => 'absensi by ikasmedia'],
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'rekap' => $rekap,
            'summary' => $summary,
            'tahun' => $tahun,
            'semester' => $semester,
            'minPersen' => $minPersen,
            'meta' => $meta,
        ]);
    }

    /**
     * Generate / update rekap semester via tombol di view (bukan cron).
     * Dijalankan langsung dalam proses ini (tanpa HTTP/curl) agar tidak
     * membocorkan secret key lewat URL dan tidak tergantung koneksi loopback.
     */
    public function generateRekapSemester(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $curYear = (int) date('Y');
        // Route generate adalah POST (mutasi DB → dilindungi CSRF global).
        $tahun = static::intVal($this->request->input('tahun') ?: $curYear);
        $semester = static::intVal($this->request->input('semester') ?: ((date('m') >= 7) ? 1 : 2));

        if ($tahun < Workday::tahunTertua() || $tahun > $curYear + 1 || ! in_array($semester, [1, 2], true)) {
            return redirect()
                ->to(url('admin/presensi/rekap-semester'))
                ->with('error', 'Parameter tahun/semester tidak valid.');
        }

        try {
            $cron = new CronJobController;
            $body = $cron->runSemesterRecap($tahun, $semester);

            // runSemesterRecap() mengembalikan string status, bukan melempar
            // exception. Tanpa pemeriksaan ini, admin melihat
            // "berhasil di-generate (GAGAL: tabel ... tidak ada)".
            if (str_starts_with($body, 'GAGAL:')) {
                Log::error('generateRekapSemester: '.$body);

                return redirect()
                    ->to(url("admin/presensi/rekap-semester?tahun={$tahun}&semester={$semester}"))
                    ->with('error', 'Rekap semester gagal di-generate — periksa log aplikasi.');
            }

            $message = 'Rekap semester berhasil di-generate ('.$body.').';
        } catch (\Throwable $e2) {
            Log::error('generateRekapSemester: '.$e2->getMessage());

            return redirect()
                ->to(url("admin/presensi/rekap-semester?tahun={$tahun}&semester={$semester}"))
                ->with('error', 'Rekap semester gagal di-generate — periksa log aplikasi.');
        }

        return redirect()
            ->to(url("admin/presensi/rekap-semester?tahun={$tahun}&semester={$semester}"))
            ->with('success', $message);
    }

    /**
     * Export rekap semester ke Excel.
     */
    public function exportRekapSemester(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        $semester = (int) ($this->request->query('semester') ?? 1);
        $curYear = (int) date('Y');
        if ($tahun < Workday::tahunTertua() || $tahun > $curYear + 1) {
            $tahun = $curYear;
        }
        if (! in_array($semester, [1, 2], true)) {
            $semester = 1;
        }
        $export = $this->fetchRekapSemesterData($tahun, $semester);
        $rekap = $export['rekap'];
        $minPersen = $export['minPersen'];
        $semLabel = $export['semLabel'];
        $appSetting = $export['setting'];

        if (empty($rekap)) {
            return redirect()
                ->to(url("admin/presensi/rekap-semester?tahun={$tahun}&semester={$semester}"))
                ->with('error', "Belum ada data rekap semester {$semLabel} {$tahun}. Klik Generate Rekap terlebih dahulu.");
        }

        $rata = round(array_sum(array_map(fn ($r) => static::floatVal($r->persentase_kehadiran), $rekap)) / count($rekap), 1);

        $html = view('admin.presensi.rekap_semester_excel', [
            'rekap' => $rekap,
            'tahun' => $tahun,
            'semester' => $semester,
            'semLabel' => $semLabel,
            'minPersen' => $minPersen,
            'rata' => $rata,
            'setting' => $appSetting ?: (object) ['nama_sekolah' => 'Sekolah'],
        ]);

        $filename = "Rekap_Semester_{$semLabel}_{$tahun}.xls";

        return $this->response
            ->header('Content-Type', 'application/vnd.ms-excel; charset=UTF-8')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->header('Cache-Control', 'max-age=0, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->body("\xEF\xBB\xBF".$html);
    }

    /**
     * Ambil data rekap semester terurut + meta export.
     * Dipakai bersama oleh export Excel & PDF supaya kedua dokumen
     * selalu menampilkan baris dan urutan yang sama.
     *
     * @return array{rekap: array<int, \stdClass>, minPersen: float, semLabel: string, setting: ?\stdClass}
     */
    private function fetchRekapSemesterData(int $tahun, int $semester): array
    {
        $db = DB::connection();

        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();
        $minPersen = (float) ($absenSetting->min_kehadiran_persen ?? 90.0);
        $semLabel = ($semester === 1) ? 'Ganjil' : 'Genap';

        $rekap = [];
        if (Schema::hasTable('absensi_rekap_semester')) {
            $rekap = $db->table('absensi_rekap_semester as rs')
                ->select('rs.*', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, u.username) as nama_guru')
                ->leftJoin('users as u', 'u.id', '=', 'rs.user_id')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'rs.user_id')
                ->where('rs.tahun', $tahun)
                ->where('rs.semester', $semester)
                ->get()
                ->all();

            // Urutkan: tidak_layak -> perhatian -> layak, lalu nama guru
            $statusOrder = ['tidak_layak' => 0, 'perhatian' => 1, 'layak' => 2];
            usort($rekap, function ($a, $b) use ($statusOrder) {
                $sa = $statusOrder[$a->status_kelayakan] ?? 2;
                $sb = $statusOrder[$b->status_kelayakan] ?? 2;
                if ($sa !== $sb) {
                    return $sa <=> $sb;
                }

                return strcmp(static::strVal($a->nama_guru ?? ''), static::strVal($b->nama_guru ?? ''));
            });
        }

        return [
            'rekap' => $rekap,
            'minPersen' => $minPersen,
            'semLabel' => $semLabel,
            'setting' => $this->getSettingRow(),
        ];
    }

    /**
     * Download rekap semester ke PDF (Dompdf A4 landscape, lampiran).
     */
    public function exportRekapSemesterPdf(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $tahun = (int) ($this->request->query('tahun') ?? date('Y'));
        $semester = (int) ($this->request->query('semester') ?? 1);
        $curYear = (int) date('Y');
        if ($tahun < Workday::tahunTertua() || $tahun > $curYear + 1) {
            $tahun = $curYear;
        }
        if (! in_array($semester, [1, 2], true)) {
            $semester = 1;
        }

        $export = $this->fetchRekapSemesterData($tahun, $semester);
        $rekap = $export['rekap'];

        if (empty($rekap)) {
            return redirect()
                ->to(url("admin/presensi/rekap-semester?tahun={$tahun}&semester={$semester}"))
                ->with('error', "Belum ada data rekap semester {$export['semLabel']} {$tahun}. Klik Generate Rekap terlebih dahulu.");
        }

        $rata = round(array_sum(array_map(fn ($r) => static::floatVal($r->persentase_kehadiran), $rekap)) / count($rekap), 1);

        $html = view('admin.presensi.rekap_semester_pdf', [
            'rekap' => $rekap,
            'tahun' => $tahun,
            'semester' => $semester,
            'semLabel' => $export['semLabel'],
            'minPersen' => $export['minPersen'],
            'rata' => $rata,
            'setting' => $export['setting'] ?: (object) ['nama_sekolah' => 'Sekolah'],
        ]);

        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $filename = "Rekap_Semester_{$export['semLabel']}_{$tahun}.pdf";

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->header('Cache-Control', 'max-age=0, no-cache, must-revalidate')
            ->body($dompdf->output());
    }

    // ============================================
    // FACE REGISTRATION APPROVAL
    // ============================================

    /**
     * Helper: render rekap_pdf.php menjadi string PDF (via Dompdf).
     *
     * Pola sama dengan buildDendaPdf() — gambar logo/kop di-inline
     * sebagai base64 supaya Dompdf tidak perlu akses jaringan.
     *
     * @return array{pdf:string, filename:string, bulan:string, tahun:string, jumlah_guru:int}
     *
     * @throws \RuntimeException bila Dompdf tidak menghasilkan output
     */
    private function buildRekapBulananPdf(string $bulan, string $tahun): array
    {
        return (new RekapPdfService)->buildRekapBulananPdf($bulan, $tahun);
    }

    /**
     * Kirim PDF rekap bulanan absensi guru ke grup WhatsApp dan Telegram.
     *
     * POST /admin/presensi/rekap/kirim
     * Body: bulan (1–12), tahun (YYYY)
     */
    public function kirimRekapBulanan(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $bulan = $this->normalizeBulan(static::strVal($this->request->input('bulan')) ?: date('m'));
        $tahun = $this->normalizeTahun(static::strVal($this->request->input('tahun')) ?: date('Y'));

        if (static::intVal($bulan) < 1 || static::intVal($bulan) > 12
            || static::intVal($tahun) < 2000 || static::intVal($tahun) > 2100) {
            return $this->respond(false, 'Periode tidak valid. Gunakan bulan 1–12 dan tahun 2000–2100.');
        }

        try {
            $hasil = $this->buildRekapBulananPdf($bulan, $tahun);
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::kirimRekapBulanan] gagal membuat PDF: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyusun PDF rekap bulanan — periksa log aplikasi.', null, null, 500);
        }

        if ($hasil['jumlah_guru'] === 0) {
            return $this->respond(
                false,
                'Tidak ada guru aktif untuk periode '.$bulan.'/'.$tahun.' sehingga PDF kosong.'
            );
        }

        // Tulis ke file sementara — Telegram (multipart) dan OpenWA (base64)
        // keduanya membaca dari path, bukan dari string.
        $dir = storage_path('app').'/'.'uploads';
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Prefix acak: tidak bisa ditebak dari luar dan tidak bentrok
        // dengan request yang berjalan bersamaan.
        $path = $dir.'/rekap_bulanan_'.bin2hex(random_bytes(8)).'.pdf';

        if (@file_put_contents($path, $hasil['pdf']) === false) {
            Log::error('[PresensiAdmin::kirimRekapBulanan] gagal menulis '.$path);

            return $this->respond(false, 'Gagal menyimpan PDF sementara untuk dikirim.', null, null, 500);
        }

        $namaBulan = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $namaGrup = $namaBulan[static::intVal($bulan)].' '.$tahun;

        $caption = "<b>📋 REKAP PRESENSI GURU</b>\n"
            ."Periode: {$namaGrup}\n"
            .'Total guru: '.$hasil['jumlah_guru'].' orang';

        try {
            $svc = new NotificationService;
            $hasilKirim = $svc->sendDokumenToGrup(
                'rekap_bulanan',
                $path,
                $hasil['filename'],
                $caption
            );
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::kirimRekapBulanan] error saat kirim: '.$e->getMessage());

            return $this->respond(false, 'Gagal mengirim rekap — periksa log aplikasi.', null, null, 500);
        } finally {
            // PDF memuat data kehadiran tiap guru — hapus segera setelah
            // terkirim (atau gagal), tidak boleh tertinggal di disk.
            $this->hapusPdfSementara($path);
        }

        $berhasil = $hasilKirim['telegram'] || $hasilKirim['whatsapp'];

        $rincian = [];
        $rincian[] = 'Telegram: '.($hasilKirim['telegram']
            ? 'terkirim'
            : 'GAGAL — '.$hasilKirim['telegram_error']);
        $rincian[] = 'WhatsApp: '.($hasilKirim['whatsapp']
            ? 'terkirim'
            : 'GAGAL — '.$hasilKirim['whatsapp_error']);

        return $this->respond(
            $berhasil,
            $berhasil
                ? 'Rekap '.$namaGrup.' berhasil dikirim. '.implode(' | ', $rincian)
                : 'Rekap tidak terkirim ke kanal mana pun. '.implode(' | ', $rincian),
            [
                'bulan' => $bulan,
                'tahun' => $tahun,
                'jumlah_guru' => $hasil['jumlah_guru'],
                'filename' => $hasil['filename'],
                'telegram' => $hasilKirim['telegram'],
                'whatsapp' => $hasilKirim['whatsapp'],
            ],
            null,
            $berhasil ? 200 : 500
        );
    }
}
