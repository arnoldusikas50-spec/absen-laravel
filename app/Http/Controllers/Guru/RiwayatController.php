<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Services\AttendancePolicy;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk riwayat dan log presensi guru yang login.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class RiwayatController extends BaseController
{
    protected AttendanceModel $attendanceModel;

    protected AttendanceSettingModel $settingModel;

    protected LeaveModel $leaveModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->settingModel = new AttendanceSettingModel;
        $this->leaveModel = new LeaveModel;
        $this->authModel = new AuthModel;
    }

    public function logPage(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        return view('members.guru.absen_log');
    }

    public function logPdf(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $userId = $this->getUserId() ?? 0;
        $user = $this->authModel->user($userId);

        $month = $this->request->query('month') ?? date('Y-m');
        $start = $month.'-01';
        $end = date('Y-m-t', (strtotime(static::strVal($start)) ?: time()));

        $data = $this->attendanceModel
            ->where('user_id', $userId)
            ->where('tgl', '>=', $start)
            ->where('tgl', '<=', $end)
            ->orderBy('tgl', 'asc')
            ->get();

        $dompdf = new Dompdf;
        $html = view('members.guru.pdf_log', [
            'user' => $user,
            'data' => $data,
            'month' => $month,
        ]);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $dompdf->stream('Rekap_Absensi_'.($user->username ?? 'Guru').'_'.$month.'.pdf', ['Attachment' => true]);
        exit;
    }

    /**
     * JSON history (weekly & monthly) + warnings + calendar data
     */
    public function history(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $userId = $this->getUserId() ?? 0;
        if (! $userId) {
            return $this->respond(false, 'Sesi tidak valid', null, null, 401);
        }

        $today = date('Y-m-d');
        $weekStart = date('Y-m-d', strtotime('-6 days'));

        // Support optional ?month=YYYY-MM param for browsing past months
        $monthParam = $this->request->query('month');
        if ($monthParam && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            $monthStart = $monthParam.'-01';
            $monthEnd = date('Y-m-t', (strtotime(static::strVal($monthStart)) ?: time()));
        } else {
            $monthStart = date('Y-m-01');
            $monthEnd = date('Y-m-t');
        }

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        $recordsWeek = [];
        $recordsMonth = [];
        try {
            if ($db && Schema::hasTable('absensi_harian')) {
                $recordsWeek = $this->attendanceModel
                    ->where('user_id', $userId)
                    ->where('tgl', '>=', $weekStart)
                    ->get();
                $recordsMonth = $this->attendanceModel
                    ->where('user_id', $userId)
                    ->where('tgl', '>=', $monthStart)
                    ->get();
            }
        } catch (\Throwable $e) {
            $recordsWeek = [];
            $recordsMonth = [];
        }

        // Map by date
        $mapWeek = [];
        foreach ($recordsWeek as $r) {
            $mapWeek[static::strVal($r->tgl)] = $r;
        }
        $mapMonth = [];
        foreach ($recordsMonth as $r) {
            $mapMonth[static::strVal($r->tgl)] = $r;
        }

        // count absent days in last 7 days
        $absentConsecutive = 0;
        $warningAbsent = false;
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            if (isset($mapWeek[$d])) {
                $absentConsecutive = 0;
            } else {
                $absentConsecutive++;
            }
            if ($absentConsecutive >= 3) {
                $warningAbsent = true;
                break;
            }
        }

        $jamMasuk = '07:00:00';
        $jamPulang = '15:00:00';
        try {
            if ($db && Schema::hasTable('absensi_setting')) {
                $setting = $this->settingModel->first();
                if ($setting) {
                    $jamMasuk = $setting->jam_masuk ?? $jamMasuk;
                    $jamPulang = $setting->jam_pulang ?? $jamPulang;
                }
            }
        } catch (\Throwable $e) {
        }

        $todayRec = $mapWeek[$today] ?? null;
        $warningLate = $todayRec && $todayRec->status_masuk === 'LATE';
        $warningEarly = $todayRec && $todayRec->status_pulang === 'EARLY';
        $thanksOver = $todayRec && strtotime(static::strVal($todayRec->jam_pulang ?? '')) > strtotime(date('Y-m-d ').static::strVal($jamPulang)) + 3600;

        // Fetch Approved Leaves (Overlapping Month)
        $leavesMonth = [];
        $izinBulan = [];
        try {
            if ($db && Schema::hasTable('absensi_izin')) {
                $izinBulan = $this->leaveModel
                    ->where('user_id', $userId)
                    ->where('status', 'approved')
                    ->where(function ($q) use ($monthStart, $monthEnd) {
                        $q->whereRaw('tgl_mulai <= ?', [$monthEnd])->whereRaw('tgl_selesai >= ?', [$monthStart]);
                    })
                    ->get();
            }
        } catch (\Throwable $e) {
            $izinBulan = [];
        }

        // Calculate Stats
        $stats = [
            'hadir' => count($recordsMonth),
            'telat_kali' => 0,
            'telat_menit' => 0,
            'dinas' => 0,
            'izin_hari' => 0,
            'percentage' => 0,
        ];

        foreach ($recordsMonth as $r) {
            $statusMasuk = $r->status_masuk ?? '';
            $telatMenit = $r->telat_menit ?? 0;

            if ($statusMasuk === 'LATE' || $telatMenit > 0) {
                $stats['telat_kali']++;
                $stats['telat_menit'] += $telatMenit;
            }
            if (strpos($statusMasuk, 'DINAS') !== false) {
                $stats['dinas']++;
            }
        }

        // Map Leave Days
        $leaveMap = [];
        foreach ($izinBulan as $iz) {
            $start = strtotime(static::strVal($iz->tgl_mulai)) ?: 0;
            $end = strtotime(static::strVal($iz->tgl_selesai)) ?: 0;

            $currL = $start;
            while ($currL <= $end) {
                $d = date('Y-m-d', $currL);
                if ($d >= $monthStart && $d <= $monthEnd) {
                    $leaveMap[$d] = true;
                }
                $currL = (strtotime('+1 day', $currL) ?: time());
            }
        }
        $stats['izin_hari'] = count($leaveMap);

        // Percentage Calculation
        $effectiveWorkDays = 0;
        $currentTime = (strtotime(static::strVal($monthStart)) ?: time());
        $nowTime = strtotime(static::strVal($today));

        while ($currentTime <= $nowTime) {
            $dateStr = date('Y-m-d', $currentTime);

            // Libur = mingguan + jadwal sekolah (is_libur) + kalender,
            // satu sumber dengan modul absensi lain.
            if (! AttendancePolicy::isLibur($dateStr)) {
                if (! isset($leaveMap[$dateStr])) {
                    $effectiveWorkDays++;
                }
            }
            $currentTime = (strtotime('+1 day', $currentTime) ?: time());
        }

        if ($effectiveWorkDays > 0) {
            $stats['percentage'] = round(($stats['hadir'] / $effectiveWorkDays) * 100, 1);
            if ($stats['percentage'] > 100) {
                $stats['percentage'] = 100;
            }
        } else {
            $stats['percentage'] = $stats['hadir'] > 0 ? 100 : 0;
        }

        $disciplineRank = null;
        try {
            if ($db && Schema::hasTable('absensi_harian') && Schema::hasTable('users_groups')) {
                $monthPrefix = substr(static::strVal($monthStart), 0, 7);
                $hasTelatMenit = Schema::hasColumn('absensi_harian', 'telat_menit');
                $hasPulangCepat = Schema::hasColumn('absensi_harian', 'pulang_cepat_menit');
                $hasDatangAwal = Schema::hasColumn('absensi_harian', 'datang_awal_menit');
                $hasPulangAkhir = Schema::hasColumn('absensi_harian', 'pulang_akhir_menit');

                $scoreExpr = AttendancePolicy::sqlExprSkorHarian('a', [
                    'telat_menit' => $hasTelatMenit,
                    'pulang_cepat_menit' => $hasPulangCepat,
                    'datang_awal_menit' => $hasDatangAwal,
                    'pulang_akhir_menit' => $hasPulangAkhir,
                ]);

                $userAgg = $db->table('absensi_harian as a')
                    ->select('a.user_id')
                    ->selectRaw("SUM(CASE WHEN a.status_masuk = 'ONTIME' OR a.status_masuk LIKE 'DINAS%' THEN 1 ELSE 0 END) as ontime")
                    ->selectRaw("SUM(CASE WHEN a.status_masuk = 'LATE' AND a.status_masuk NOT LIKE 'DINAS%' THEN 1 ELSE 0 END) as late")
                    ->selectRaw($hasTelatMenit ? "COALESCE(SUM(CASE WHEN a.status_masuk LIKE 'DINAS%' THEN 0 ELSE a.telat_menit END), 0) as total_telat_menit" : '0 as total_telat_menit')
                    ->selectRaw($hasDatangAwal ? 'COALESCE(SUM(a.datang_awal_menit), 0) as total_datang_awal' : '0 as total_datang_awal')
                    ->selectRaw($hasPulangAkhir ? 'COALESCE(SUM(a.pulang_akhir_menit), 0) as total_pulang_akhir' : '0 as total_pulang_akhir')
                    ->selectRaw("$scoreExpr as score", [AttendancePolicy::hariIniWita()])
                    ->join('users_groups as ug', 'ug.user_id', '=', 'a.user_id')
                    ->where('ug.group_id', 2)
                    ->where('a.user_id', $userId)
                    ->where('a.tgl', '>=', $monthPrefix.'-01')
                    ->where('a.tgl', '<', date('Y-m-01', strtotime($monthPrefix.'-01 +1 month') ?: time()))
                    ->groupBy('a.user_id')
                    ->first();

                if ($userAgg) {
                    $monthStart = $monthPrefix.'-01';
                    $monthEnd = date('Y-m-01', strtotime($monthStart.' +1 month') ?: time());
                    $baseFrom = 'FROM absensi_harian a JOIN users_groups ug ON ug.user_id = a.user_id WHERE ug.group_id = 2 AND a.tgl >= ? AND a.tgl < ?';

                    $totalSql = "SELECT COUNT(*) as total FROM (SELECT a.user_id $baseFrom GROUP BY a.user_id) t";
                    $totalRow = $db->select($totalSql, [$monthStart, $monthEnd])[0] ?? null;
                    $total = static::intVal($totalRow->total ?? 0);

                    $rankSql = "SELECT COUNT(*) + 1 as rank FROM (SELECT a.user_id, $scoreExpr as score $baseFrom GROUP BY a.user_id) t WHERE t.score > ?";
                    $rankRow = $db->select($rankSql, [AttendancePolicy::hariIniWita(), $monthStart, $monthEnd, static::floatVal($userAgg->score)])[0] ?? null;
                    $rank = static::intVal($rankRow->rank ?? 0);

                    $disciplineRank = [
                        'rank' => $rank,
                        'total' => $total,
                        'score' => static::floatVal($userAgg->score),
                        'ontime' => static::intVal($userAgg->ontime),
                        'late' => static::intVal($userAgg->late),
                        'telat_menit' => static::intVal($userAgg->total_telat_menit),
                        'datang_awal' => static::intVal($userAgg->total_datang_awal),
                        'pulang_akhir' => static::intVal($userAgg->total_pulang_akhir),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $disciplineRank = null;
        }

        // Build Calendar
        $calendarData = [];
        $currentDate = (strtotime(static::strVal($monthStart)) ?: time());
        $endDate = strtotime(static::strVal($monthEnd));

        while ($currentDate <= $endDate) {
            $dateStr = date('Y-m-d', $currentDate);
            $dayName = date('D', $currentDate);
            $dayData = [
                'date' => $dateStr,
                'day' => date('j', $currentDate),
                'dayName' => $dayName,
                'status' => 'none',
                'color' => '#e5e7eb', // gray
            ];

            // Holiday (mingguan + jadwal sekolah + kalender)
            if (AttendancePolicy::isLibur($dateStr)) {
                $dayData['status'] = 'holiday';
                $dayData['color'] = '#94a3b8';
            }

            // Attendance
            if (isset($mapMonth[$dateStr])) {
                $rec = $mapMonth[$dateStr];
                $status = $rec->status_masuk ?? '';

                if (strpos($status, 'DINAS') !== false) {
                    $dayData['status'] = 'dinas';
                    $dayData['color'] = '#3b82f6';
                } elseif ($status === 'LATE') {
                    $dayData['status'] = 'late';
                    $dayData['color'] = '#f59e0b';
                } elseif ($status === 'ONTIME') {
                    $dayData['status'] = 'present';
                    $dayData['color'] = '#10b981';
                }
            }

            if ($currentDate > time()) {
                $dayData['status'] = 'future';
                $dayData['color'] = '#f3f4f6';
            }

            $calendarData[] = $dayData;
            $currentDate = (strtotime('+1 day', $currentDate) ?: time());
        }

        // Serialisasi Carbon ke string lokal agar JS tidak perlu konversi timezone UTC
        $serializeRecord = function ($r) {
            $arr = $r->toArray();
            $arr['tgl'] = $r->getRawOriginal('tgl');
            $arr['jam_masuk'] = $r->getRawOriginal('jam_masuk');
            $arr['jam_pulang'] = $r->getRawOriginal('jam_pulang');

            return $arr;
        };

        $weekSerialized = collect($recordsWeek)->map($serializeRecord)->values();
        $monthSerialized = collect($recordsMonth)->map($serializeRecord)->values();

        return $this->respond(true, 'Data history', [
            'week' => $weekSerialized,
            'month' => $monthSerialized,
            'stats' => $stats,
            'discipline_rank' => $disciplineRank,
            'calendar' => $calendarData,
            'warning_absent' => $warningAbsent,
            'warning_late' => $warningLate,
            'warning_early' => $warningEarly,
            'thanks_over' => $thanksOver,
        ]);
    }
}
