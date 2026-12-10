<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Http\Controllers\Guru\Concerns\AttendanceSettingsHelper;
use App\Http\Controllers\Guru\Concerns\PatchAbsensiGuruTables;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuthModel;
use App\Models\LeaveModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\AvatarService;
use App\Services\RekapPdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guru Controller untuk rincian denda, rekap denda, dan ranking presensi guru yang login.
 *
 * Dipisahkan dari AttendanceController. Helper bersama modul lain
 * tetap satu sumber lewat trait di folder Concerns.
 */
class DendaGuruController extends BaseController
{
    use AttendanceSettingsHelper;
    use PatchAbsensiGuruTables;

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

    /**
     * Rekap absensi bulanan seluruh guru (PDF) dari halaman home mobile.
     * Render-nya memakai RekapPdfService yang sama dengan kiriman cron
     * agar format dokumen konsisten.
     */
    public function rekapGuruPdf(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $bulan = (string) ($this->request->query('bulan') ?? date('m'));
        $tahun = (string) ($this->request->query('tahun') ?? date('Y'));
        $bulan = str_pad($bulan, 2, '0', STR_PAD_LEFT);
        if (! preg_match('/^(0[1-9]|1[0-2])$/', $bulan)) {
            $bulan = date('m');
        }
        if (! preg_match('/^\d{4}$/', $tahun)) {
            $tahun = date('Y');
        }

        try {
            $rekap = (new RekapPdfService)->buildRekapBulananPdf($bulan, $tahun);
        } catch (\Throwable $e) {
            Log::error('[rekapGuruPdf] '.$e->getMessage());

            return $this->response->statusCode(500)
                ->body('Gagal membuat PDF rekap guru. Silakan coba lagi.');
        }

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$rekap['filename'].'"')
            ->body($rekap['pdf']);
    }

    public function ranking(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $db = DB::connection();
        $this->patchAbsensiHarianTable();
        $monthPrefix = date('Y-m');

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

        try {
            $ranking = $db->table('absensi_harian as a')
                ->select('a.user_id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto as user_foto', 'mg.nama_guru', 'mg.foto as guru_foto')
                ->selectRaw(AttendancePolicy::sqlTermHadir('a').' as total_hadir')
                ->selectRaw("SUM(CASE WHEN a.status_masuk NOT LIKE 'DINAS%' AND (a.status_pulang IS NULL OR a.status_pulang NOT LIKE 'DINAS%') THEN 1 ELSE 0 END) as hadir_reguler")
                ->selectRaw("SUM(CASE WHEN a.status_masuk LIKE 'DINAS%' OR a.status_pulang LIKE 'DINAS%' THEN 1 ELSE 0 END) as hadir_dinas")
                ->selectRaw("SUM(CASE WHEN a.status_masuk = 'ONTIME' OR a.status_masuk LIKE 'DINAS%' THEN 1 ELSE 0 END) as ontime")
                ->selectRaw("SUM(CASE WHEN a.status_masuk = 'LATE' AND a.status_masuk NOT LIKE 'DINAS%' THEN 1 ELSE 0 END) as late")
                ->selectRaw($hasTelatMenit ? "COALESCE(SUM(CASE WHEN a.status_masuk LIKE 'DINAS%' THEN 0 ELSE a.telat_menit END), 0) as total_telat_menit" : '0 as total_telat_menit')
                ->selectRaw($hasDatangAwal ? 'COALESCE(SUM(a.datang_awal_menit), 0) as total_datang_awal' : '0 as total_datang_awal')
                ->selectRaw($hasPulangAkhir ? 'COALESCE(SUM(a.pulang_akhir_menit), 0) as total_pulang_akhir' : '0 as total_pulang_akhir')
                ->selectRaw("SUM(COALESCE(CASE WHEN a.status_masuk LIKE 'DINAS%' OR a.status_pulang LIKE 'DINAS%' THEN 0 ELSE a.denda END, 0)) as total_denda")
                ->selectRaw("$scoreExpr as score", [AttendancePolicy::hariIniWita()])
                ->join('users as u', 'u.id', '=', 'a.user_id')
                ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
                ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
                ->where('ug.group_id', 2)
                ->where('u.active', 1)
                ->where('a.tgl', 'like', $monthPrefix.'%')
                ->groupBy('a.user_id', 'u.first_name', 'u.last_name', 'u.username', 'u.foto', 'mg.nama_guru', 'mg.foto')
                ->orderBy('score', 'desc')
                ->get();
        } catch (\Throwable $e) {
            Log::error('Ranking API query gagal: '.$e->getMessage());

            return $this->respond(false, 'Data ranking belum dapat dimuat.', null, null, 500);
        }

        try {
            $setting = $this->settingModel->first();
        } catch (\Throwable $e) {
            $setting = $this->getDefaultSettings();
        }

        try {
            $alphaFine = static::intVal($setting->denda_alpha_per_hari ?? 0);
            if ($ranking->isNotEmpty()) {
                $userIds = array_map(static fn ($r) => static::intVal($r->user_id ?? 0), $ranking->all());
                $userIds = array_values(array_filter(array_unique($userIds)));

                if ($alphaFine > 0) {
                    $penaltySvcMonth = new AttendancePenaltyService;
                    $mStart = $monthPrefix.'-01';
                    $mEnd = date('Y-m-t', (strtotime(static::strVal($mStart)) ?: time()));
                    foreach ($ranking as $r) {
                        $uid = static::intVal($r->user_id ?? 0);
                        $missMonth = $penaltySvcMonth->missingAlphaFines($uid, $mStart, $mEnd, $setting, false);
                        $alphaCount = static::intVal($missMonth['count']);
                        $r->alpha = $alphaCount;
                        $r->alpha_denda = static::floatVal($missMonth['total']);
                        $r->total_denda = static::floatVal($r->total_denda ?? 0) + static::floatVal($missMonth['total']);
                    }
                }

                // Calculate 1-Year YTD Fine, Payments (Cash vs Poin), and Sisa
                $yearPrefix = date('Y');
                $yearStart = $yearPrefix.'-01-01';
                $yearEnd = date('Y-m-d');

                $ytdFines = [];
                if (Schema::hasTable('absensi_harian')) {
                    $ytdRows = $db->table('absensi_harian')
                        ->select('user_id')->selectRaw('SUM(COALESCE(denda, 0)) as total_denda_harian')
                        ->where('tgl', '>=', $yearStart)
                        ->where('tgl', '<=', $yearEnd)
                        ->groupBy('user_id')
                        ->get();
                    foreach ($ytdRows as $yr) {
                        $ytdFines[static::intVal($yr->user_id)] = static::floatVal($yr->total_denda_harian);
                    }
                }

                $cashPayments = [];
                $poinPayments = [];
                $saldoPayments = [];
                if (Schema::hasTable('absensi_pembayaran_denda')) {
                    $pays = $db->table('absensi_pembayaran_denda')
                        ->where('tahun', $yearPrefix)
                        ->where('status', '!=', 'batal')
                        ->get();
                    foreach ($pays as $p) {
                        $uid = static::intVal($p->user_id);
                        $nom = (float) (! empty($p->nominal_bayar) ? $p->nominal_bayar : $p->total_denda);
                        $kelas = AttendancePenaltyService::kelasPembayaranDenda($p->metode_bayar, $p->keterangan ?? null);
                        if ($kelas === 'POIN') {
                            $poinPayments[$uid] = ($poinPayments[$uid] ?? 0.0) + $nom;
                        } elseif ($kelas === 'SALDO') {
                            $saldoPayments[$uid] = ($saldoPayments[$uid] ?? 0.0) + $nom;
                        } else {
                            $cashPayments[$uid] = ($cashPayments[$uid] ?? 0.0) + $nom;
                        }
                    }
                }

                if (Schema::hasTable('reward_redemptions') && Schema::hasTable('rewards')) {
                    try {
                        $hasRedemptionLink = Schema::hasTable('absensi_pembayaran_denda') && Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id');
                        $sql = "SELECT rr.user_id, COALESCE(r.nominal, 0) as nominal 
                                FROM reward_redemptions rr 
                                JOIN rewards r ON rr.reward_id = r.id 
                                WHERE rr.status = 'APPROVED' AND YEAR(rr.updated_at) = '{$yearPrefix}'";
                        if ($hasRedemptionLink) {
                            $sql .= ' AND rr.id NOT IN (SELECT COALESCE(reward_redemption_id, 0) FROM absensi_pembayaran_denda WHERE reward_redemption_id IS NOT NULL)';
                        }
                        $rws = $db->select($sql);
                        foreach ($rws as $rw) {
                            $uid = static::intVal($rw->user_id);
                            $poinPayments[$uid] = ($poinPayments[$uid] ?? 0.0) + static::floatVal($rw->nominal);
                        }
                    } catch (\Throwable $e) {
                    }
                }

                // Progressive alpha YTD — SATU rentang penuh agar streak kontinu
                // + filter recorded agar tidak double-count denda yang sudah ada di absensi_harian.
                $userAlphaMapYear = [];
                $userAlphaDendaMapYear = [];
                if ($alphaFine > 0) {
                    $penaltyRanking = new AttendancePenaltyService;
                    $scanStartRank = date('Y-m-d', (strtotime($yearStart.' -62 days') ?: time()));
                    try {
                        $allSummaryRank = $penaltyRanking->calculateAllUsersPeriodAlphaSummary($scanStartRank, $yearEnd, $setting);
                    } catch (\Throwable $e) {
                        $allSummaryRank = [];
                    }

                    // Recorded: tanggal yang sudah ada denda di absensi_harian — skip agar tidak double-count
                    $recordedRank = [];
                    try {
                        $recRowsRank = $db->table('absensi_harian')
                            ->select('user_id', 'tgl')
                            ->where('tgl', '>=', $yearStart)
                            ->where('tgl', '<=', $yearEnd)
                            ->where('denda', '>', 0)
                            ->get();
                        foreach ($recRowsRank as $rr) {
                            $recordedRank[static::intVal($rr->user_id)][substr(static::strVal($rr->tgl), 0, 10)] = true;
                        }
                    } catch (\Throwable $e) {
                    }

                    $todayRank = date('Y-m-d');
                    foreach ($allSummaryRank as $uidTmp => $infoTmp) {
                        $uidTmp = static::intVal($uidTmp);
                        $missDenda = 0.0;
                        $missCount = 0;
                        foreach ($infoTmp['items'] as $it) {
                            $t = substr(static::strVal($it['tgl'] ?? ''), 0, 10);
                            if ($t < $yearStart || $t > $yearEnd || $t >= $todayRank) {
                                continue;
                            }
                            if (isset($recordedRank[$uidTmp][$t])) {
                                continue;
                            }
                            $missDenda += static::floatVal($it['denda'] ?? 0);
                            $missCount++;
                        }
                        if ($missCount > 0) {
                            $userAlphaMapYear[$uidTmp] = $missCount;
                            $userAlphaDendaMapYear[$uidTmp] = $missDenda;
                        }
                    }
                }

                foreach ($ranking as $r) {
                    $uid = static::intVal($r->user_id ?? 0);
                    $totDendaHarian = $ytdFines[$uid] ?? 0.0;
                    $totAlphaYear = static::floatVal($userAlphaDendaMapYear[$uid] ?? 0);
                    $totalYtd = $totDendaHarian + $totAlphaYear;

                    $cash = $cashPayments[$uid] ?? 0.0;
                    $poin = $poinPayments[$uid] ?? 0.0;
                    $saldo = $saldoPayments[$uid] ?? 0.0;
                    $dibayar = $cash + $poin + $saldo;
                    $sisa = max(0, $totalYtd - $dibayar);

                    $r->total_denda_ytd = $totalYtd;
                    $r->total_dibayar_ytd = $dibayar;
                    $r->dibayar_cash_ytd = $cash;
                    $r->dibayar_poin_ytd = $poin;
                    $r->dibayar_saldo_ytd = $saldo;
                    $r->sisa_denda_ytd = $sisa;
                }
            }
        } catch (\Throwable $e) {
        }

        // Foto dan nama diselesaikan sekali di sini: view dan tab Leaderboard
        // tinggal memakai, tidak lagi menebak letak file di disk.
        foreach ($ranking as $r) {
            $r->nama = AvatarService::namaUtama($r);
            $r->avatar = AvatarService::untukBaris($r);
        }

        return $this->respond(true, 'Ranking data', $ranking);
    }

    public function dendaDetail(): mixed
    {
        if (! $this->inGroup('guru')) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $targetUserId = (int) ($this->request->query('user_id') ?? 0);
        if ($targetUserId <= 0) {
            $targetUserId = (int) auth()->id();
        }
        if ($targetUserId <= 0) {
            return $this->respond(false, 'Parameter user_id tidak valid', null, null, 400);
        }
        $sessionUid = (int) auth()->id();
        if ($targetUserId !== $sessionUid && ! $this->isAdmin() && ! $this->inGroup('admin')) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $month = (string) ($this->request->query('month') ?? date('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }

        $db = DB::connection();
        $this->patchAbsensiHarianTable();

        if (! Schema::hasTable('absensi_harian') || ! Schema::hasTable('users_groups')) {
            return $this->respond(true, 'Detail denda', [
                'user_id' => $targetUserId,
                'month' => $month,
                'total_denda' => 0,
                'items' => [],
            ]);
        }

        $hasTelatMenit = Schema::hasColumn('absensi_harian', 'telat_menit');
        $hasPulangCepat = Schema::hasColumn('absensi_harian', 'pulang_cepat_menit');

        $rows = $db->table('absensi_harian as a')
            ->select('a.tgl')
            ->selectRaw('COALESCE(a.denda, 0) as denda')
            ->selectRaw('COALESCE(a.points, 0) as points')
            ->addSelect('a.keterangan_denda')
            ->selectRaw($hasTelatMenit ? 'COALESCE(a.telat_menit, 0) as telat_menit' : '0 as telat_menit')
            ->selectRaw($hasPulangCepat ? 'COALESCE(a.pulang_cepat_menit, 0) as pulang_cepat_menit' : '0 as pulang_cepat_menit')
            ->addSelect('u.first_name', 'u.last_name', 'u.username')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('a.user_id', $targetUserId)
            ->where('a.tgl', 'like', $month.'%')
            ->where('a.denda', '>', 0)
            ->orderBy('a.tgl', 'asc')
            ->get();

        $items = [];
        $totalDenda = 0.0;
        $displayName = '';
        $existingDates = [];
        foreach ($rows as $r) {
            $totalDenda += static::floatVal($r->denda ?? 0);
            if (! empty($r->tgl)) {
                $existingDates[$r->tgl] = true;
            }
            $displayName = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
            if ($displayName === '') {
                $displayName = $r->username ?? '';
            }

            $items[] = [
                'tgl' => $r->tgl ?? null,
                'denda' => static::floatVal($r->denda ?? 0),
                'points' => static::intVal($r->points ?? 0),
                'telat_menit' => static::intVal($r->telat_menit ?? 0),
                'pulang_cepat_menit' => static::intVal($r->pulang_cepat_menit ?? 0),
                'keterangan_denda' => $r->keterangan_denda ?? '',
            ];
        }

        $setting = null;
        try {
            $setting = $this->settingModel->first();
        } catch (\Throwable $e) {
            $setting = null;
        }
        if (! $setting) {
            $setting = $this->getDefaultSettings();
        }

        $alphaFine = static::intVal($setting->denda_alpha_per_hari ?? 0);
        $alphaCount = 0;
        if ($alphaFine > 0) {
            // Estimasi kanonik tanggal bolong (recorded-aware, streak kontinu, tanpa hari ini).
            $startM = $month.'-01';
            $endM = date('Y-m-t', (strtotime(static::strVal($startM)) ?: time()));
            $penaltySvcDenda = new AttendancePenaltyService;
            $miss = $penaltySvcDenda->missingAlphaFines($targetUserId, $startM, $endM, $setting, false);
            $alphaCount = static::intVal($miss['count']);
            foreach ($miss['items'] as $mi) {
                $items[] = [
                    'tgl' => $mi['tgl'],
                    'denda' => static::floatVal($mi['denda'] ?? 0),
                    'points' => -abs((int) ($setting->point_alpa ?? 5)),
                    'telat_menit' => 0,
                    'pulang_cepat_menit' => 0,
                    'keterangan_denda' => (static::strVal($mi['keterangan'] ?? null)).' — Belum tercatat di absensi_harian',
                ];
                $totalDenda += static::floatVal($mi['denda'] ?? 0);
            }
        }

        if ($displayName === '') {
            try {
                $u = $db->table('users')->select('first_name', 'last_name', 'username')->where('id', $targetUserId)->first();
                if ($u) {
                    $displayName = trim(($u->first_name ?? '').' '.($u->last_name ?? ''));
                    if ($displayName === '') {
                        $displayName = $u->username ?? '';
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        usort($items, static fn ($a, $b) => strcmp(static::strVal($a['tgl'] ?? ''), static::strVal($b['tgl'] ?? '')));

        return $this->respond(true, 'Detail denda', [
            'user_id' => $targetUserId,
            'display_name' => $displayName,
            'month' => $month,
            'total_denda' => $totalDenda,
            'alpha' => $alphaCount,
            'items' => $items,
        ]);
    }

    public function rekapDenda(): mixed
    {
        if (! $this->inGroup('guru')) {
            return redirect()->to('auth');
        }

        $userId = auth()->id();
        $db = DB::connection();
        $this->patchAbsensiHarianTable();

        $yearPrefix = date('Y');
        $startDate = $yearPrefix.'-01-01';
        $endDate = date('Y-m-d');

        // Get basic setting
        $setting = null;
        try {
            $setting = $this->settingModel->first();
        } catch (\Throwable $e) {
        }
        if (! $setting) {
            $setting = $this->getDefaultSettings();
        }

        // Items array untuk timeline rekap denda (alpha flat per hari)
        $items = [];
        $totalYtd = 0.0;
        $penaltySvc = new AttendancePenaltyService;
        $baseAlpha = (float) ($setting->denda_alpha_per_hari ?? 5000);

        if (Schema::hasTable('absensi_harian')) {
            $records = $db->table('absensi_harian')
                ->where('user_id', $userId)
                ->where('tgl', '>=', $startDate)
                ->where('tgl', '<=', $endDate)
                ->where('denda', '>', 0)
                ->orderBy('tgl', 'desc')
                ->get();

            foreach ($records as $r) {
                $totalYtd += static::floatVal($r->denda);
                $statusUpper = strtoupper(trim(static::strVal($r->status_masuk ?? '')));
                $isAlphaRecord = in_array($statusUpper, ['ALPHA', 'ALPA'], true);

                if ($isAlphaRecord) {
                    // Alpha yang sudah tercatat (oleh cron/manual) — tarif flat
                    $ketDenda = trim(static::strVal($r->keterangan_denda ?? ''));
                    if ($ketDenda === '') {
                        $ketDenda = 'Alpa (Rp '.number_format($baseAlpha, 0, ',', '.').')';
                    }

                    $items[] = [
                        'tgl' => $r->tgl,
                        'jenis' => 'Alpha / Tanpa Keterangan',
                        'nominal' => static::floatVal($r->denda),
                        'keterangan' => $ketDenda,
                        'is_alpha' => true,
                        'alpha_hari_ke' => 1,
                        'alpha_multiplier' => 1.0,
                        'alpha_base' => $baseAlpha,
                        'status' => $statusUpper,
                    ];
                } else {
                    // Keterlambatan / pulang cepat — label asli
                    $keterangan = [];
                    if (isset($r->telat_menit) && $r->telat_menit > 0) {
                        $keterangan[] = "Telat {$r->telat_menit} menit";
                    }
                    if (isset($r->pulang_cepat_menit) && $r->pulang_cepat_menit > 0) {
                        $keterangan[] = "Cepat pulang {$r->pulang_cepat_menit} menit";
                    }
                    if (! empty($r->status_masuk) && $r->status_masuk !== 'ONTIME') {
                        $keterangan[] = "Status: {$r->status_masuk}";
                    }
                    // gunakan keterangan_denda jika ada (sudah berisi breakdown progresif telat)
                    $keteranganDenda = trim(static::strVal($r->keterangan_denda ?? ''));
                    $keteranganStr = $keteranganDenda !== '' ? $keteranganDenda : (empty($keterangan) ? '-' : implode(', ', $keterangan));

                    $items[] = [
                        'tgl' => $r->tgl,
                        'jenis' => 'Keterlambatan / Cepat Pulang',
                        'nominal' => static::floatVal($r->denda),
                        'keterangan' => $keteranganStr,
                        'is_alpha' => false,
                        'status' => $statusUpper,
                        'telat_menit' => static::intVal($r->telat_menit ?? 0),
                        'pulang_cepat_menit' => static::intVal($r->pulang_cepat_menit ?? 0),
                    ];
                }
            }
        }

        // Alpha yang belum tercatat (missing row) — estimasi kanonik flat:
        // hanya tanggal bolong (tanpa hari ini).
        $alphaFineInt = static::intVal($setting->denda_alpha_per_hari ?? 0);
        if ($alphaFineInt > 0 && Schema::hasTable('absensi_harian')) {
            $miss = $penaltySvc->missingAlphaFines(static::intVal($userId), $startDate, $endDate, $setting, false);
            foreach ($miss['items'] as $mi) {
                $fineDenda = static::floatVal($mi['denda'] ?? 0);
                $items[] = [
                    'tgl' => $mi['tgl'],
                    'jenis' => 'Alpha / Tanpa Keterangan',
                    'nominal' => $fineDenda,
                    'keterangan' => (static::strVal($mi['keterangan'] ?? null)).' — Belum tercatat di absensi_harian',
                    'is_alpha' => true,
                    'alpha_hari_ke' => 1,
                    'alpha_multiplier' => 1.0,
                    'alpha_base' => $baseAlpha,
                    'is_missing' => true,
                    'status' => 'ALPHA',
                ];
                $totalYtd += $fineDenda;
            }
        }

        // Sort items by date desc
        usort($items, static fn ($a, $b) => strcmp(static::strVal($b['tgl'] ?? ''), static::strVal($a['tgl'] ?? '')));

        // Get all payments (TUNAI, POIN, SALDO)
        $totalDibayar = 0.0;
        if (Schema::hasTable('absensi_pembayaran_denda')) {
            $allPayments = $db->table('absensi_pembayaran_denda')
                ->where('user_id', $userId)
                ->where('tahun', $yearPrefix)
                ->where('status', '!=', 'batal')
                ->orderBy('created_at', 'desc')
                ->get();

            foreach ($allPayments as $p) {
                $nom = (float) (! empty($p->nominal_bayar) ? $p->nominal_bayar : $p->total_denda);
                $totalDibayar += $nom;
                $metode = strtoupper(trim(static::strVal($p->metode_bayar ?? 'TUNAI')));
                $tgl = ! empty($p->tanggal_bayar) ? $p->tanggal_bayar : substr($p->created_at ?? date('Y-m-d'), 0, 10);
                $label = ! empty($p->keterangan) ? $p->keterangan : ('Pembayaran Denda ('.$metode.')');
                $items[] = [
                    'tgl' => $tgl,
                    'jenis' => $label,
                    'nominal' => (-1) * abs($nom),
                    'keterangan' => 'Periode: Bln '.$p->bulan.'/'.$p->tahun,
                ];
            }
        }

        // 4. Calculate Potongan Reward
        $potonganReward = 0.0;
        if (Schema::hasTable('reward_redemptions') && Schema::hasTable('rewards')) {
            try {
                $userIdQuery = static::intVal($userId);
                $hasNominal = Schema::hasColumn('rewards', 'nominal');
                $nominalCol = $hasNominal ? 'COALESCE(r.nominal, 0)' : '0';

                // Cegah pemotongan ganda: voucher yang sudah masuk ke absensi_pembayaran_denda
                // tidak dihitung ulang di potonganReward
                $hasRedemptionLink = Schema::hasTable('absensi_pembayaran_denda') && Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id');
                $excludeRedeemedSql = $hasRedemptionLink
                    ? " AND rr.id NOT IN (SELECT COALESCE(reward_redemption_id, 0) FROM absensi_pembayaran_denda WHERE user_id = {$userIdQuery} AND reward_redemption_id IS NOT NULL)"
                    : '';

                $rewardRedemptions = $db->select("
                    SELECT rr.updated_at as created_at, {$nominalCol} as nominal, r.nama as keterangan
                    FROM reward_redemptions rr
                    JOIN rewards r ON rr.reward_id = r.id
                    WHERE rr.user_id = {$userIdQuery} AND rr.status = 'APPROVED' AND YEAR(rr.updated_at) = '{$yearPrefix}'
                    {$excludeRedeemedSql}
                ");

                foreach ($rewardRedemptions as $rr) {
                    $potonganReward += static::floatVal($rr->nominal);
                    $items[] = [
                        'tgl' => substr(static::strVal($rr->created_at), 0, 10),
                        'jenis' => 'Potongan Reward',
                        'nominal' => (-1) * abs(static::floatVal($rr->nominal)),
                        'keterangan' => 'Reward: '.$rr->keterangan,
                    ];
                }
            } catch (\Throwable $e) {
            }
        }

        $sisaDenda = $totalYtd - $totalDibayar - $potonganReward;
        if ($sisaDenda < 0) {
            $sisaDenda = 0;
        }

        // Re-sort items by date desc
        usort($items, static fn ($a, $b) => strcmp(static::strVal($b['tgl'] ?? ''), static::strVal($a['tgl'] ?? '')));

        return view('members.guru.rekap_denda', [
            'setting' => $setting,
            'totalYtd' => $totalYtd,
            'totalDibayar' => $totalDibayar,
            'sisaDenda' => $sisaDenda,
            'items' => $items,
            'year' => $yearPrefix,
        ]);
    }

    public function dendaYtd(): mixed
    {
        if (! $this->inGroup(['guru', 'admin']) && ! $this->isAdmin()) {
            return $this->respond(false, 'Unauthorized', null, null, 401);
        }

        $targetUserId = (int) ($this->request->query('user_id') ?? auth()->id());
        if ($targetUserId <= 0) {
            return $this->respond(false, 'Parameter user_id tidak valid', null, null, 400);
        }
        $sessionUid2 = (int) auth()->id();
        if ($targetUserId !== $sessionUid2 && ! $this->isAdmin() && ! $this->inGroup('admin')) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $db = DB::connection();
        $this->patchAbsensiHarianTable();

        $yearPrefix = date('Y');
        $startDate = $yearPrefix.'-01-01';
        $endDate = date('Y-m-d');

        // 1. Calculate YTD Denda from absensi_harian
        $totalYtd = 0.0;
        if (Schema::hasTable('absensi_harian')) {
            $row = $db->table('absensi_harian')
                ->selectRaw('SUM(COALESCE(denda, 0)) as total')
                ->where('user_id', $targetUserId)
                ->where('tgl', '>=', $startDate)
                ->where('tgl', '<=', $endDate)
                ->first();
            $totalYtd += static::floatVal($row->total ?? 0);
        }

        // 2. Calculate YTD Alpha — flat per hari (via service)
        $setting = null;
        try {
            $setting = $this->settingModel->first();
        } catch (\Throwable $e) {
        }
        if (! $setting) {
            $setting = $this->getDefaultSettings();
        }

        $penaltyYtd = new AttendancePenaltyService;
        if (Schema::hasTable('absensi_harian')) {
            // Estimasi kanonik: hanya tanggal bolong (recorded-aware, tanpa hari ini).
            $missYtd = $penaltyYtd->missingAlphaFines(static::intVal($targetUserId), $startDate, $endDate, $setting, false);
            $totalAlphaProg = static::floatVal($missYtd['total']);
            $totalYtd += $totalAlphaProg;
        }

        // 3. Calculate Total Dibayar (Cash vs Poin/Voucher vs Saldo)
        $dibayarCash = 0.0;
        $dibayarPoin = 0.0;
        $dibayarSaldo = 0.0;
        if (Schema::hasTable('absensi_pembayaran_denda')) {
            $records = $db->table('absensi_pembayaran_denda')
                ->where('user_id', $targetUserId)
                ->where('tahun', $yearPrefix)
                ->where('status', '!=', 'batal')
                ->get();

            foreach ($records as $pay) {
                $nominal = (float) (! empty($pay->nominal_bayar) ? $pay->nominal_bayar : $pay->total_denda);
                $kelas = AttendancePenaltyService::kelasPembayaranDenda($pay->metode_bayar, $pay->keterangan ?? null);
                if ($kelas === 'POIN') {
                    $dibayarPoin += $nominal;
                } elseif ($kelas === 'SALDO') {
                    $dibayarSaldo += $nominal;
                } else {
                    $dibayarCash += $nominal;
                }
            }
        }

        // 4. Calculate Potongan Reward from reward_redemptions (if not linked)
        $potonganReward = 0.0;
        if (Schema::hasTable('reward_redemptions') && Schema::hasTable('rewards')) {
            try {
                $hasRedemptionLink = Schema::hasTable('absensi_pembayaran_denda') && Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id');
                if ($hasRedemptionLink) {
                    $rewardRedemptions = $db->select("
                        SELECT COALESCE(r.nominal, 0) as nominal
                        FROM reward_redemptions rr
                        JOIN rewards r ON rr.reward_id = r.id
                        WHERE rr.user_id = {$targetUserId} AND rr.status = 'APPROVED' AND YEAR(rr.updated_at) = '{$yearPrefix}'
                          AND rr.id NOT IN (SELECT COALESCE(reward_redemption_id, 0) FROM absensi_pembayaran_denda WHERE user_id = {$targetUserId} AND reward_redemption_id IS NOT NULL)
                    ");
                } else {
                    $rewardRedemptions = $db->select("
                        SELECT COALESCE(r.nominal, 0) as nominal
                        FROM reward_redemptions rr
                        JOIN rewards r ON rr.reward_id = r.id
                        WHERE rr.user_id = {$targetUserId} AND rr.status = 'APPROVED' AND YEAR(rr.updated_at) = '{$yearPrefix}'
                    ");
                }

                foreach ($rewardRedemptions as $rr) {
                    $potonganReward += static::floatVal($rr->nominal ?? 0);
                }
            } catch (\Throwable $e) {
            }
        }
        $dibayarPoin += $potonganReward;
        $totalDibayar = $dibayarCash + $dibayarPoin + $dibayarSaldo;

        // Klamp sama seperti RekapPdfService::getYTDDendaStats(). Bayar lebih
        // (voucher Rp 50k untuk tunggakan Rp 20k, atau pembayaran tahun lalu
        // yang tercatat di tahun ini) jangan tampil sebagai "sisa denda -Rp 30rb".
        $sisaDenda = max(0, $totalYtd - $totalDibayar);
        // 5. Calculate Denda Bulan Ini (Harian + Alpha Bulan Ini) agar identik dengan Admin
        $monthStart = date('Y-m-01');
        $monthEnd = date('Y-m-t');
        $dendaHarianBulanIni = 0.0;
        if (Schema::hasTable('absensi_harian')) {
            $rowBln = $db->table('absensi_harian')
                ->selectRaw('SUM(COALESCE(denda, 0)) as total')
                ->where('user_id', $targetUserId)
                ->where('tgl', '>=', $monthStart)
                ->where('tgl', '<=', $monthEnd)
                ->first();
            $dendaHarianBulanIni = static::floatVal($rowBln->total ?? 0);
        }
        $missBln = $penaltyYtd->missingAlphaFines(static::intVal($targetUserId), $monthStart, $monthEnd, $setting, false);
        $dendaBulanIni = $dendaHarianBulanIni + static::floatVal($missBln['total']);

        return $this->respond(true, 'Data Denda YTD', [
            'denda_bulan_ini' => $dendaBulanIni,
            'total_denda_ytd' => $totalYtd,
            'total_dibayar' => $totalDibayar,
            'dibayar_cash' => $dibayarCash,
            'dibayar_poin' => $dibayarPoin,
            'dibayar_saldo' => $dibayarSaldo,
            'sisa_denda' => $sisaDenda,
        ]);
    }
}
