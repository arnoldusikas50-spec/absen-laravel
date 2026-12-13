<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\Admin\Concerns\PatchAbsensiSettingTable;
use App\Http\Controllers\Admin\Concerns\RekapPeriodeHelpers;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\DashboardModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\RekapPdfService;
use App\Support\SchemaForge;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Controller untuk modul denda guru.
 *
 * Dipisahkan dari PresensiAdminController agar controller presensi tidak
 * terus membengkak. Helper yang dipakai bersama modul presensi inti
 * (penalti, patch tabel setting, periode rekap) tetap satu sumber lewat
 * trait di folder Concerns dan dipakai kedua controller.
 */
class DendaController extends BaseController
{
    use AttendancePenaltyHelpers;
    use PatchAbsensiSettingTable;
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
     * Daftar Denda per Guru per Bulan
     */
    public function daftarDenda(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $this->patchAbsensiPembayaranDendaTable();
        $this->patchAbsensiSettingTable();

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

        $attendances = $db->table('absensi_harian')
            ->where('tgl', '>=', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[0])
            ->where('tgl', '<', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[1])
            ->get();

        $mapByUser = [];
        foreach ($attendances as $att) {
            if (! isset($mapByUser[$att->user_id])) {
                $mapByUser[$att->user_id] = [];
            }
            $mapByUser[$att->user_id][$att->tgl] = $att;
        }

        $holidays = AttendancePolicy::liburNasional();

        $setting = $this->getSettingRow();
        $absenSettingModel = new AttendanceSettingModel;
        $absenSetting = $absenSettingModel->first();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        $jadwalKerja = AttendancePolicy::jadwalKerja();

        $pembayaranList = $db->table('absensi_pembayaran_denda')
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->where('status', '!=', 'batal')
            ->get();

        $lunasMap = [];
        $bayarTunaiMap = [];
        $potonganPoinMap = [];
        $potonganSaldoMap = [];
        $poinDigunakanMap = [];

        foreach ($pembayaranList as $p) {
            $nominalActual = (float) ($p->nominal_bayar ?: $p->total_denda);
            if ($p->status === 'lunas') {
                $lunasMap[$p->user_id] = $p;
            }
            $kelas = AttendancePenaltyService::kelasPembayaranDenda($p->metode_bayar, $p->keterangan ?? null);
            if ($kelas === 'POIN') {
                $potonganPoinMap[$p->user_id] = ($potonganPoinMap[$p->user_id] ?? 0) + $nominalActual;
                $poinDigunakanMap[$p->user_id] = ($poinDigunakanMap[$p->user_id] ?? 0) + static::intVal($p->poin_digunakan ?? 0);
            } elseif ($kelas === 'SALDO') {
                $potonganSaldoMap[$p->user_id] = ($potonganSaldoMap[$p->user_id] ?? 0) + $nominalActual;
            } else {
                $bayarTunaiMap[$p->user_id] = ($bayarTunaiMap[$p->user_id] ?? 0) + $nominalActual;
            }
        }

        // Payment history (all statuses, with admin/user name)
        $paymentHistory = $db->table('absensi_pembayaran_denda as pd')
            ->select('pd.*', 'u.first_name', 'u.last_name')
            ->leftJoin('users as u', 'u.id', '=', 'pd.paid_by')
            ->where('pd.bulan', $bulan)
            ->where('pd.tahun', $tahun)
            ->orderBy('pd.paid_at', 'desc')
            ->get();

        $historyByUser = [];
        foreach ($paymentHistory as $h) {
            $historyByUser[$h->user_id][] = $h;
        }

        // Get Current Active Points for all teachers
        $poinModel = new PoinHistoryModel;
        $saldoPoinMap = [];
        foreach ($users as $u) {
            $saldoPoinMap[$u->id] = $poinModel->getSaldo($u->id);
        }

        // Get Saldo Denda for all teachers
        $saldoDendaMap = [];
        if (Schema::hasTable('absensi_saldo_denda')) {
            $saldoRaw = $db->table('absensi_saldo_denda')
                ->select('user_id')->selectRaw('SUM(nominal) as total_saldo')
                ->groupBy('user_id')
                ->get();
            foreach ($saldoRaw as $sr) {
                $saldoDendaMap[$sr->user_id] = max(0, static::floatVal($sr->total_saldo));
            }
        }

        // Get Alpha Counts & Progressive Alpha details — peta tersaring kanonik:
        // item/total hanya tanggal bolong, tanpa hari ini, streak kontinu.
        $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
        $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));
        $alphaDetailMap = $this->filteredAlphaMonthMap($startDate, $endDate, $absenSetting);
        $alphaMap = [];
        $alphaMissingMap = [];
        foreach ($alphaDetailMap as $uId => $aInfo) {
            $alphaMap[$uId] = $aInfo['count'];
            $alphaMissingMap[$uId] = $aInfo['missing_count'];
        }

        // Fetch YTD Stats
        $ytdStats = $this->getYTDDendaStats($tahun);

        return view('admin.presensi.denda', [
            'title' => 'Denda Presensi',
            'judul' => 'Denda Bulanan',
            'setting' => $setting,
            'absenSetting' => $absenSetting,
            'dendaPerPoin' => $this->tarifDendaPerPoin(),
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'users' => $users,
            'mapByUser' => $mapByUser,
            'alphaMap' => $alphaMap,
            'alphaDetailMap' => $alphaDetailMap,
            'holidays' => $holidays,
            'jadwalKerja' => $jadwalKerja,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'lunasMap' => $lunasMap,
            'bayarTunaiMap' => $bayarTunaiMap,
            'potonganPoinMap' => $potonganPoinMap,
            'potonganSaldoMap' => $potonganSaldoMap,
            'poinDigunakanMap' => $poinDigunakanMap,
            'saldoPoinMap' => $saldoPoinMap,
            'saldoDendaMap' => $saldoDendaMap,
            'historyByUser' => $historyByUser,
            'alphaMissingMap' => $alphaMissingMap,
            'ytdStats' => $ytdStats,
        ]);
    }

    /**
     * Unduh rekap denda periode terpilih sebagai PDF.
     *
     * GET /admin/presensi/denda/pdf?bulan=MM&tahun=YYYY
     */
    public function exportDendaPdf(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // normalizeBulan/normalizeTahun membereskan format ('2026-11' → '11'),
        // periodeRekap membereskan nilai di luar rentang ('13' → bulan berjalan).
        [$bulanInt, $tahunInt] = $this->periodeRekap(
            $this->normalizeBulan((string) ($this->request->query('bulan') ?? date('m'))),
            $this->normalizeTahun((string) ($this->request->query('tahun') ?? date('Y')))
        );
        $bulan = sprintf('%02d', $bulanInt);
        $tahun = static::strVal($tahunInt);

        $hasil = $this->buildDendaPdf($bulan, $tahun);

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$hasil['filename'].'"')
            ->body($hasil['pdf']);
    }

    /**
     * Kirim file rekap denda ke grup WhatsApp dan grup Telegram.
     *
     * POST /admin/presensi/denda/kirim-rekap
     * Body: bulan, tahun
     *
     * PDF yang dikirim adalah hasil render yang sama dengan tombol
     * "Cetak PDF" — bukan dokumen terpisah yang bisa formatnya melenceng.
     *
     * Dua kanal dicoba terpisah dan dilaporkan terpisah, jadi admin tahu
     * kalau hanya salah satu yang gagal. Kegagalan satu kanal tidak
     * membatalkan kanal lain.
     */
    public function kirimRekapDenda(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        if (strtolower($this->request->method()) !== 'post') {
            return $this->respond(false, 'Method tidak diizinkan', null, null, 405);
        }

        $bulan = $this->normalizeBulan(static::strVal($this->request->input('bulan') ?: date('m')));
        $tahun = $this->normalizeTahun(static::strVal($this->request->input('tahun') ?: date('Y')));

        if (static::intVal($bulan) < 1 || static::intVal($bulan) > 12 || static::intVal($tahun) < 2000 || static::intVal($tahun) > 2100) {
            return $this->respond(false, 'Periode tidak valid. Gunakan bulan 1-12 dan tahun 2000-2100.');
        }

        try {
            $hasil = $this->buildDendaPdf($bulan, $tahun);
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::kirimRekapDenda] gagal membuat PDF: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyusun PDF rekap denda — periksa log aplikasi.', null, null, 500);
        }

        if ($hasil['jumlah_guru'] === 0) {
            return $this->respond(
                false,
                'Tidak ada guru aktif untuk periode '.$bulan.'/'.$tahun.' sehingga PDF kosong.'
            );
        }

        // PDF perlu file di disk: Telegram multipart dan OpenWA base64
        // keduanya membaca dari path, bukan dari string.
        $dir = storage_path('app').'/'.'uploads';
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Nama file pakai prefix acak supaya tidak bisa ditebak dari luar
        // dan tidak bentrok dengan request bersamaan.
        $path = $dir.'/rekap_denda_'.bin2hex(random_bytes(8)).'.pdf';

        if (@file_put_contents($path, $hasil['pdf']) === false) {
            Log::error('[PresensiAdmin::kirimRekapDenda] gagal menulis '.$path);

            return $this->respond(false, 'Gagal menyimpan PDF sementara untuk dikirim.', null, null, 500);
        }

        $namaGrup = $this->bulanNama(static::intVal($bulan)).' '.$tahun;
        $caption = "<b>📄 REKAP DENDA PRESENSI</b>\n"
            ."Periode: {$namaGrup}\n"
            .'Total guru: '.$hasil['jumlah_guru'].' orang';

        try {
            $svc = new NotificationService;
            $hasilKirim = $svc->sendDokumenToGrup(
                'rekap_denda_bulanan',
                $path,
                $hasil['filename'],
                $caption
            );
        } catch (\Throwable $e) {
            Log::error('[PresensiAdmin::kirimRekapDenda] error saat kirim: '.$e->getMessage());

            return $this->respond(false, 'Gagal mengirim rekap — periksa log aplikasi.', null, null, 500);
        } finally {
            // PDF memuat catatan kehadiran dan nominal denda tiap guru —
            // tidak boleh tertinggal di disk lebih lama dari yang perlu.
            // finally dipakai (bukan hanya di jalur sukses) supaya file
            // terhapus bahkan saat gateway melempar exception.
            $this->hapusPdfSementara($path);
        }

        $berhasil = $hasilKirim['telegram'] || $hasilKirim['whatsapp'];

        $rincian = [];
        $rincian[] = 'Telegram: '.($hasilKirim['telegram'] ? 'terkirim' : 'GAGAL — '.$hasilKirim['telegram_error']);
        $rincian[] = 'WhatsApp: '.($hasilKirim['whatsapp'] ? 'terkirim' : 'GAGAL — '.$hasilKirim['whatsapp_error']);

        return $this->respond(
            $berhasil,
            $berhasil
                ? 'Rekap denda '.$namaGrup.' dikirim. '.implode(' | ', $rincian)
                : 'Rekap denda tidak terkirim ke kanal mana pun. '.implode(' | ', $rincian),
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

    /**
     * Hitung ulang seluruh denda presensi untuk periode (bulan & tahun) tertentu
     * - Mengevaluasi keterlambatan masuk & toleransi (grace period)
     * - Mengevaluasi pulang awal (early departure)
     * - Mengevaluasi denda alpa flat per hari
     * - Memperbarui tabel absensi_harian
     */
    public function recalculateMonthlyDenda(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $bulanReq = static::intVal($this->request->input('bulan') ?: date('m'));
        $tahunReq = static::intVal($this->request->input('tahun') ?: date('Y'));

        // KUNCI BULAN AKTIF: hitung ulang hanya untuk bulan berjalan agar tidak
        // mengaduk data arsip bulan lampau (sumber inkonsistensi denda).
        $bulanAktif = (int) date('m');
        $tahunAktif = (int) date('Y');
        if ($bulanReq !== $bulanAktif || $tahunReq !== $tahunAktif) {
            return $this->respond(false, 'Hitung ulang hanya diperbolehkan untuk bulan aktif ('.$bulanAktif.'/'.$tahunAktif.'). Data bulan lampau dikunci sebagai arsip.');
        }
        $bulan = $bulanAktif;
        $tahun = $tahunAktif;

        $db = DB::connection();
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();
        if (! $setting) {
            return $this->respond(false, 'Konfigurasi absensi tidak ditemukan');
        }

        $shiftModel = new ShiftModel;
        $penaltyService = new AttendancePenaltyService;
        $adaKolomPenalti = Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat');
        $punyaIzinPulang = Schema::hasColumn('absensi_harian', 'izin_pulang_status');

        // Load work schedules
        $jadwalKerja = [];
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jRows = $db->table('absensi_jadwal_kerja')->get();
            foreach ($jRows as $jr) {
                $jadwalKerja[static::intVal($jr->hari)] = $jr;
            }
        }

        $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
        $endDate = date('Y-m-t', (strtotime(static::strVal($startDate)) ?: time()));
        $maxDendaBulan = static::floatVal($setting->max_denda_bulan ?? 0);
        // Status yang diproteksi: tidak pernah ditulis ulang oleh hitung ulang.
        // (Dinas/WFH/izin sah dimiliki alur approval & checkout; recalc hanya
        //  boleh MENOLKAN denda dinas yang terlanjur terisi, bukan menimpa status.)
        $leaveStatuses = ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH', 'PENDING_VERIFICATION'];
        // Seed akumulator cap dengan baris yang dilewati loop di bawah (hari ini +
        // baris proteksi) agar basisnya sama dengan applyMonthlyCap (SUM DB).
        // Tanpa seed, recalc memberi allowance penuh padahal DB sudah berisi denda.
        $userMonthlyDenda = [];
        $todayStr = date('Y-m-d');
        try {
            $statusList = implode(',', array_fill(0, count($leaveStatuses), '?'));
            $wfhCond = Schema::hasColumn('absensi_harian', 'is_wfh') ? ' OR is_wfh = 1' : '';
            $seedRows = $db->table('absensi_harian')
                ->select('user_id')->selectRaw('SUM(denda) as s')
                ->where('tgl', '>=', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[0])
                ->where('tgl', '<', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[1])
                ->whereRaw(
                    '(tgl >= ? OR (tgl < ? AND (status_masuk IN ('.$statusList.') OR status_pulang IN ('.$statusList.')'.$wfhCond.')))',
                    array_merge([$todayStr, $todayStr], $leaveStatuses, $leaveStatuses)
                )
                ->groupBy('user_id')->get();
            foreach ($seedRows as $sr) {
                $userMonthlyDenda[static::intVal($sr->user_id)] = static::floatVal($sr->s ?? 0);
            }
        } catch (\Throwable $e) {
        }

        // 1. Recalculate attendance records in absensi_harian for this month
        $attendances = $db->table('absensi_harian')
            ->where('tgl', '>=', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[0])
            ->where('tgl', '<', $this->rentangBulanTgl(static::intVal($bulan), static::intVal($tahun))[1])
            ->orderBy('tgl', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $updatedAttendanceCount = 0;
        $skippedUnchangedCount = 0;
        $dendaDipertahankan = 0;
        $dibayarCache = [];
        $activeAlphaRecords = [];
        // User yang barisnya benar-benar berubah — untuk sync surat teguran.
        $userTersentuhRecalc = [];

        foreach ($attendances as $r) {
            $uid = static::intVal($r->user_id);
            if (! isset($userMonthlyDenda[$uid])) {
                $userMonthlyDenda[$uid] = 0.0;
            }

            // Hari berjalan milik cron/checkout — jangan rebut tulis (bagian alpha
            // di bawah juga melewati today).
            if (substr(static::strVal($r->tgl ?? ''), 0, 10) >= $todayStr) {
                $skippedUnchangedCount++;

                continue;
            }

            $currentStatus = strtoupper(static::strVal($r->status_masuk ?? ''));
            $currentPulang = strtoupper(static::strVal($r->status_pulang ?? ''));
            $isWfhRow = (! empty($r->is_wfh) && static::intVal($r->is_wfh) === 1) || $currentStatus === 'WFH' || $currentPulang === 'WFH';
            $isDinasRow = strpos($currentStatus, 'DINAS') === 0 || strpos($currentPulang, 'DINAS') === 0;
            $isLeaveRow = in_array($currentStatus, $leaveStatuses, true) || in_array($currentPulang, $leaveStatuses, true);

            // Baris proteksi: lewati total (kecuali pastikan denda dinas = 0).
            if ($isWfhRow || $isLeaveRow) {
                if ($isDinasRow && static::floatVal($r->denda ?? 0) > 0) {
                    $db->table('absensi_harian')->where('id', $r->id)->update(['denda' => 0, 'keterangan_denda' => null]);
                    $updatedAttendanceCount++;
                } else {
                    $skippedUnchangedCount++;
                }

                continue;
            }

            // If recorded ALPHA
            $jamMasukTs = AttendancePolicy::pickTime($r->jam_masuk ?? null);
            $jamPulangTs = AttendancePolicy::pickTime($r->jam_pulang ?? null);

            // ALPHA tidak pernah dinilai ulang dari jam, ada atau tidak jam_masuk.
            // Baris ALPHA yang punya jam_masuk nyata berasal dari keputusan admin
            // (verifikasi ditolak / cron finalisasi pending) — menghitung ulangnya
            // dari jam akan mengubah vonis alpha menjadi ONTIME/LATE dan menukar
            // denda alpha dengan denda telat. Sama seperti doRecalculateDate().
            if (in_array($currentStatus, ['ALPHA', 'ALPA'], true)) {
                $activeAlphaRecords[$uid][$r->tgl] = $r;

                continue;
            }

            // Nilai waktu ada tapi tidak terbaca (zero-date hasil impor/form
            // kosong): tidak ada dasar untuk menilai telat atau pulang awal, dan
            // menulis denda = 0 di baris yang memang berdenda sama saja merusak
            // tagihan. Lewati barisnya, jangan karang angkanya.
            if (($jamMasukTs === null && ! empty($r->jam_masuk))
                || ($jamPulangTs === null && ! empty($r->jam_pulang))) {
                $skippedUnchangedCount++;

                continue;
            }

            // Recalculate check-in
            $dayOfWeek = (int) date('N', (strtotime(static::strVal($r->tgl)) ?: time()));
            $jadwal = $jadwalKerja[$dayOfWeek] ?? null;
            $sched = $shiftModel->getScheduleForUser($uid, $dayOfWeek, $jadwal, $setting);

            $update = [];
            $masukPoints = 0;
            $masukDenda = 0;
            $masukKetDenda = null;

            // Baris tanpa check-in (mis. alpha yang belum dinormalkan di atas)
            // tidak punya dasar perhitungan masuk.
            if ($jamMasukTs !== null) {
                $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

                // Rumus baku AttendancePolicy + tanggal baris, bukan tanggal hari ini.
                $hit = AttendancePolicy::telat($r->tgl, $jamMasukTs, [
                    'jam_masuk' => $sched['jam_masuk'],
                    'grace_menit' => $graceMins,
                ]);

                if ($hit['status'] === 'ONTIME') {
                    $update['status_masuk'] = 'ONTIME';
                    $update['telat_menit'] = 0;
                    $update['datang_awal_menit'] = $hit['datang_awal_menit'];
                    $masukPoints = $this->calculateProgressiveRewardPoints($hit['datang_awal_menit'], $setting);
                } else {
                    $update['status_masuk'] = 'LATE';
                    $update['telat_menit'] = $hit['telat_menit'];
                    $update['datang_awal_menit'] = 0;
                    $calc = $this->calculateProgressivePenalty($hit['telat_menit'], $setting, 'Telat Masuk');
                    $masukPoints = -1 * $calc['points'];
                    $masukDenda = $calc['denda'];
                    $masukKetDenda = $calc['keterangan'];
                }
            }

            // Recalculate check-out
            $pulangPoints = 0;
            $pulangDenda = 0;
            $pulangKetDenda = null;

            if ($jamPulangTs !== null) {
                $jamPulangLimit = $sched['jam_pulang'];
                $thresholdPulang = strtotime($r->tgl.' '.$jamPulangLimit);
                $pulangTime = strtotime($r->tgl.' '.$jamPulangTs);

                if ($pulangTime === false || $thresholdPulang === false) {
                    // jadwal tidak terbaca — jangan sampai salah denda
                } elseif ($pulangTime < $thresholdPulang) {
                    $update['status_pulang'] = 'EARLY';
                    $pulangCepatMenit = (int) ceil(($thresholdPulang - $pulangTime) / 60);
                    $update['pulang_cepat_menit'] = $pulangCepatMenit;
                    $update['pulang_akhir_menit'] = 0;
                    // Izin pulang awal pending/approved menahan penalti.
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
                        // Kanonik: lembur dihitung di atas 60 menit pertama.
                        $diffMenit = (int) floor(($pulangTime - $thresholdPulang) / 60);
                        $update['pulang_akhir_menit'] = ($diffMenit >= 60) ? ($diffMenit - 60) : 0;
                    }
                }
            }

            $rawDenda = (float) ($masukDenda + $pulangDenda);
            $effectiveDenda = $rawDenda;

            // Enforce monthly cap if set
            if ($maxDendaBulan > 0) {
                $allowed = max(0, $maxDendaBulan - $userMonthlyDenda[$uid]);
                if ($effectiveDenda > $allowed) {
                    $effectiveDenda = $allowed;
                    $masukKetDenda .= ' (dibatasi cap bulanan Rp '.number_format($effectiveDenda, 0, ',', '.').')';
                }
            }
            $userMonthlyDenda[$uid] += $effectiveDenda;

            $update['points'] = $this->terapkanPenaltiLupaPulang(
                $masukPoints + $pulangPoints,
                $r,
                $jamPulangTs,
                $adaKolomPenalti,
                $update
            );
            $update['denda'] = $effectiveDenda;
            $kets = array_values(array_filter([$masukKetDenda, $pulangKetDenda]));
            $update['keterangan_denda'] = $kets ? implode('; ', $kets) : null;

            // Sama seperti doRecalculateDate(): hitung ulang bulanan tidak boleh
            // menurunkan denda di bawah uang yang sudah diterima bendahara,
            // kalau tidak sisa denda user jadi negatif (kredit hantu).
            if ($effectiveDenda < static::floatVal($r->denda ?? 0)) {
                $dibayarBulan = $this->totalDibayarBulan($uid, $bulan, $tahun, $dibayarCache);
                if ($dibayarBulan > 0) {
                    unset($update['denda'], $update['keterangan_denda']);
                    $userMonthlyDenda[$uid] += static::floatVal($r->denda ?? 0) - $effectiveDenda;
                    $dendaDipertahankan++;
                }
            }

            $update = $this->clearIzinPulangPendingYatim($update, $r, $punyaIzinPulang);

            // Write-guard idempotensi: tulis hanya bila ada yang berubah agar
            // tekan ulang tidak mengaduk data & hitungan "dievaluasi" jujur.
            $needsWrite = false;
            foreach (['status_masuk', 'telat_menit', 'datang_awal_menit', 'status_pulang', 'pulang_cepat_menit', 'pulang_akhir_menit', 'points', 'denda', 'keterangan_denda', 'izin_pulang_status', 'izin_pulang_keterangan', 'izin_pulang_decided_at'] as $col) {
                if (! array_key_exists($col, $update)) {
                    continue;
                }
                $old = $r->$col ?? null;
                $new = $update[$col];
                if (in_array($col, ['telat_menit', 'datang_awal_menit', 'pulang_cepat_menit', 'pulang_akhir_menit', 'points'], true)) {
                    if (static::intVal($old ?? 0) !== static::intVal($new)) {
                        $needsWrite = true;
                        break;
                    }
                } elseif ($col === 'denda') {
                    if (abs(static::floatVal($old ?? 0) - static::floatVal($new)) > 0.0001) {
                        $needsWrite = true;
                        break;
                    }
                } else {
                    if (static::strVal($old ?? '') !== static::strVal($new ?? '')) {
                        $needsWrite = true;
                        break;
                    }
                }
            }
            if (! $needsWrite) {
                $skippedUnchangedCount++;

                continue;
            }
            $db->table('absensi_harian')->where('id', $r->id)->update($update);
            // Ledger poin mengikuti points yang baru ditulis ulang.
            (new PoinHistoryModel)->syncAttendancePoint(static::intVal($r->id));
            $updatedAttendanceCount++;
            $userTersentuhRecalc[$uid] = true;
        }

        // 2. Recalculate & Sync Alpha Fines (flat per hari)
        // Item disaring ke bulan ini.
        $scanStartAlpha = date('Y-m-d', (strtotime($startDate.' -62 days') ?: time()));
        $alphaSummary = $penaltyService->calculateAllUsersPeriodAlphaSummary($scanStartAlpha, $endDate, $setting);
        $updatedAlphaCount = 0;
        $pointAlpha = abs(static::intVal($setting->point_alpa ?? 5));

        // Peta izin approved bulan ini (memutus streak & melindungi baris cuti).
        $leaveCoveredDates = [];
        if (Schema::hasTable('absensi_izin')) {
            try {
                $leaveRowsAlpha = $db->table('absensi_izin')
                    ->select('user_id', 'tgl_mulai', 'tgl_selesai')
                    ->where('status', 'approved')
                    ->where('tgl_mulai', '<=', $endDate)
                    ->where('tgl_selesai', '>=', $startDate)
                    ->get();
                foreach ($leaveRowsAlpha as $lv) {
                    $c = (strtotime(max($startDate, static::strVal($lv->tgl_mulai))) ?: time());
                    $eLv = strtotime(min($endDate, static::strVal($lv->tgl_selesai)));
                    while ($c <= $eLv) {
                        $leaveCoveredDates[static::intVal($lv->user_id)][date('Y-m-d', $c)] = true;
                        $c = (strtotime('+1 day', $c) ?: time());
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        foreach ($alphaSummary as $uid => $summary) {
            if (! isset($userMonthlyDenda[$uid])) {
                $userMonthlyDenda[$uid] = 0.0;
            }

            foreach ($summary['items'] as $item) {
                $tglAlpha = substr(static::strVal($item['tgl'] ?? ''), 0, 10);
                // Hanya bulan yang diminta; masa depan/today bukan urusan recalc bulan lampau,
                // dan hari ini milik cron/checkout (hindari rebutan tulis).
                if ($tglAlpha === '' || $tglAlpha < $startDate || $tglAlpha > $endDate) {
                    continue;
                }
                if ($tglAlpha >= $todayStr) {
                    continue;
                }
                $dendaAlpha = static::floatVal($item['denda']);
                $ketAlpha = static::strVal($item['keterangan'] ?? null);

                // Enforce monthly cap
                if ($maxDendaBulan > 0) {
                    $allowed = max(0, $maxDendaBulan - $userMonthlyDenda[$uid]);
                    if ($dendaAlpha > $allowed) {
                        $dendaAlpha = $allowed;
                        $ketAlpha .= ' (dibatasi cap bulanan Rp '.number_format($dendaAlpha, 0, ',', '.').')';
                    }
                }

                // Akumulator cap hanya bertambah bila denda tanggal ini benar-benar
                // tercatat (update/insert) atau sudah tercatat tak berubah — bukan
                // saat baris existing non-alpha dipertahankan (dendanya sudah masuk
                // via loop presensi di atas).
                // Check if existing record in absensi_harian
                if (isset($activeAlphaRecords[$uid][$tglAlpha])) {
                    $rec = $activeAlphaRecords[$uid][$tglAlpha];
                    if (static::strVal($rec->status_masuk ?? '') === 'ALPHA'
                        && static::intVal($rec->points ?? 0) === -$pointAlpha
                        && abs(static::floatVal($rec->denda ?? 0) - $dendaAlpha) < 0.0001
                        && static::strVal($rec->keterangan_denda ?? '') === static::strVal($ketAlpha)) {
                        $userMonthlyDenda[$uid] += $dendaAlpha;
                        $skippedUnchangedCount++;

                        continue;
                    }
                    $recId = $rec->id;
                    $db->table('absensi_harian')->where('id', $recId)->update([
                        'status_masuk' => 'ALPHA',
                        'points' => -$pointAlpha,
                        'denda' => $dendaAlpha,
                        'keterangan_denda' => $ketAlpha,
                    ]);
                    (new PoinHistoryModel)->syncAttendancePoint(static::intVal($recId));
                    $userMonthlyDenda[$uid] += $dendaAlpha;
                    $updatedAlphaCount++;
                    $userTersentuhRecalc[$uid] = true;
                } else {
                    $existingRow = $db->table('absensi_harian')->where('user_id', $uid)->where('tgl', $tglAlpha)->first();
                    if (! $existingRow) {
                        $db->table('absensi_harian')->insert([
                            'user_id' => $uid,
                            'tgl' => $tglAlpha,
                            'status_masuk' => 'ALPHA',
                            'status_pulang' => null,
                            'points' => -$pointAlpha,
                            'denda' => $dendaAlpha,
                            'keterangan_denda' => $ketAlpha,
                            'created_at' => date('Y-m-d H:i:s'),
                        ]);
                        (new PoinHistoryModel)->syncAttendancePoint((int) DB::getPdo()->lastInsertId());
                        $userMonthlyDenda[$uid] += $dendaAlpha;
                        $updatedAlphaCount++;
                        $userTersentuhRecalc[$uid] = true;
                    } elseif (empty($existingRow->jam_masuk)
                        && ! in_array(strtoupper(static::strVal($existingRow->status_masuk ?? '')), ['ONTIME', 'LATE', 'WFH', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'DINAS', 'DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS_OUT', 'ALPHA', 'ALPA'], true)
                        && empty($leaveCoveredDates[$uid][$tglAlpha])) {
                        // Baris zombie (status kosong/tak dikenal, tanpa jam, tanpa izin):
                        // normalkan menjadi ALPHA agar state konvergen, bukan diestimasi terus.
                        $db->table('absensi_harian')->where('id', $existingRow->id)->update([
                            'status_masuk' => 'ALPHA',
                            'points' => -$pointAlpha,
                            'denda' => $dendaAlpha,
                            'keterangan_denda' => $ketAlpha,
                        ]);
                        (new PoinHistoryModel)->syncAttendancePoint(static::intVal($existingRow->id));
                        $userMonthlyDenda[$uid] += $dendaAlpha;
                        $updatedAlphaCount++;
                        $userTersentuhRecalc[$uid] = true;
                    } else {
                        $skippedUnchangedCount++;
                    }
                }
            }
        }

        // Hitung ulang bisa melahirkan alpha baru (atau menggugurkan yang lama):
        // sinkronkan surat teguran user yang berubah, bulan aktif saja
        // (fungsi ini dikunci ke bulan berjalan). Best-effort per user.
        $suratTersinkron = 0;
        foreach (array_keys($userTersentuhRecalc) as $uidSync) {
            try {
                $penaltyService->syncSuratTeguranOnAttendanceChange(static::intVal($uidSync), $bulan, $tahun, $setting);
                $suratTersinkron++;
            } catch (\Throwable $eSync) {
            }
        }

        $namaBulanList = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $namaBulan = $namaBulanList[$bulan];
        $msg = "Berhasil menghitung ulang denda presensi periode {$namaBulan} {$tahun}. "
             ."({$updatedAttendanceCount} data presensi dievaluasi, {$updatedAlphaCount} data alpa disinkronkan, {$skippedUnchangedCount} data sudah sesuai dilewati"
             .($dendaDipertahankan > 0 ? ", {$dendaDipertahankan} denda dipertahankan karena sudah dibayar" : '').').';

        return $this->respond(true, $msg, [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'updated_attendance' => $updatedAttendanceCount,
            'updated_alpha' => $updatedAlphaCount,
            'skipped_unchanged' => $skippedUnchangedCount,
            'denda_dipertahankan' => $dendaDipertahankan,
        ]);
    }

    public function markLunas(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiPembayaranDendaTable();

        $userId = static::intVal($this->request->input('user_id'));
        $bulan = static::strVal($this->request->input('bulan'));
        $tahun = is_numeric($this->request->input('tahun')) ? (int) $this->request->input('tahun') : null;
        $keterangan = static::strVal($this->request->input('keterangan'));
        $tanggalBayar = static::strVal($this->request->input('tanggal_bayar')) ?: date('Y-m-d');
        $metodeBayar = strtoupper(trim(static::strVal($this->request->input('metode_bayar') ?? 'TUNAI')));
        if (! in_array($metodeBayar, ['TUNAI', 'POIN', 'SALDO'])) {
            $metodeBayar = 'TUNAI';
        }
        $poinDigunakan = static::intVal($this->request->input('poin_digunakan') ?? 0);

        if (empty($userId) || empty($bulan) || empty($tahun)) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        $db = DB::connection();

        // Baca-sisa-lalu-tulis: kunci dulu pembayarannya per guru.
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Pembayaran lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        // Sisa bulan target diambil dari getSisaDendaPerBulan agar konsisten dengan
        // tampilan & FIFO: sudah termasuk fallback nominal legacy (COALESCE) dan
        // pengurangan kredit lebih-bayar dari bulan lain.
        $sisaList = $this->getSisaDendaPerBulan($userId, $tahun);
        $match = null;
        foreach ($sisaList as $sRow) {
            if (static::intVal($sRow['bulan']) === static::intVal($bulan) && static::intVal($sRow['tahun']) === static::intVal($tahun)) {
                $match = $sRow;
                break;
            }
        }
        if ($match === null) {
            return $this->respond(false, 'Denda bulan ini sudah lunas');
        }
        $calculatedDenda = static::floatVal($match['total_denda']);
        $sisaDenda = static::floatVal($match['sisa']);

        if ($sisaDenda <= 0) {
            return $this->respond(false, 'Denda bulan ini sudah lunas');
        }

        // Pelunasan POIN memakai tarif Rupiah-per-poin dari pengaturan, dan
        // jumlahnya dihitung server. Dulu `poin_digunakan` diambil apa adanya
        // dari modal sementara nominal_bayar selalu sisa penuh, jadi 1 poin
        // cukup untuk melunasi Rp 500.000 dan ledger poin tidak lagi
        // mencerminkan uang yang hilang. Angka di UI hanya saran.
        if ($metodeBayar === 'POIN') {
            $tarifPoin = $this->tarifDendaPerPoin();
            $poinDigunakan = (int) ceil($sisaDenda / $tarifPoin);
        }

        // Idempotensi klik ganda: kunci unik per aksi bayar (lihat
        // denda.php: UUID baru tiap buka modal). Aksi yang sama dikirim
        // ulang menjawab sukses tanpa menulis ganda.
        $idemKey = $this->normalisasiIdempotencyKey();
        if ($idemKey !== null && $this->pembayaranKunciSudahAda($idemKey)) {
            return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') sudah tercatat sebelumnya');
        }

        DB::beginTransaction();
        try {
            // If paid via SALDO, verify & deduct from absensi_saldo_denda
            if ($metodeBayar === 'SALDO') {
                $saldoDenda = $this->getSaldoDenda($userId);
                if ($saldoDenda < $sisaDenda) {
                    DB::rollBack();

                    return $this->respond(false, 'Saldo denda guru tidak mencukupi (Saldo: Rp '.number_format($saldoDenda, 0, ',', '.').', Dibutuhkan: Rp '.number_format($sisaDenda, 0, ',', '.').')');
                }
                $this->potongSaldoDenda($userId, $sisaDenda, null, 'Pelunasan Denda Periode '.$bulan.'/'.$tahun.(! empty($keterangan) ? ' ('.$keterangan.')' : ''));
            }

            // If paid via POIN and poinDigunakan is set, verify & deduct points
            $poinModel = new PoinHistoryModel;
            if ($metodeBayar === 'POIN') {
                $saldo = $poinModel->getSaldo($userId);
                if ($saldo < $poinDigunakan) {
                    DB::rollBack();

                    return $this->respond(false, 'Poin guru tidak mencukupi (Saldo: '.number_format($saldo).' pts, Dibutuhkan: '.number_format($poinDigunakan).' pts untuk Rp '.number_format($sisaDenda, 0, ',', '.').' pada tarif '.number_format($tarifPoin, 0, ',', '.').' Rp/poin)');
                }

                $tercatat = $poinModel->newQuery()->insertGetId([
                    'user_id' => $userId,
                    'poin' => -1 * abs($poinDigunakan),
                    'tipe' => 'REDEEM',
                    'keterangan' => 'Potong Denda Periode '.$bulan.'/'.$tahun.(! empty($keterangan) ? ' ('.$keterangan.')' : ''),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if (! $tercatat) {
                    // insert — tanpanya denda dianggap lunas tanpa poin terpakai.
                    DB::rollBack();
                    Log::error('[PresensiAdmin] insert poin REDEEM ditolak DB user#'.$userId.' periode '.$bulan.'/'.$tahun);

                    return $this->respond(false, 'Poin belum berhasil dikurangi, sehingga pembayaran denda dibatalkan. Silakan coba lagi.');
                }
                $poinModel->updateTotalPoin($userId);
            }

            $defaultKet = 'Pelunasan Tunai/Transfer';
            if ($metodeBayar === 'POIN') {
                $defaultKet = 'Pelunasan via Potongan Poin';
            }
            if ($metodeBayar === 'SALDO') {
                $defaultKet = 'Pelunasan via Potongan Saldo Denda';
            }

            $db->table('absensi_pembayaran_denda')->insert([
                'user_id' => $userId,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'total_denda' => $calculatedDenda,
                'nominal_bayar' => $sisaDenda,
                'metode_bayar' => $metodeBayar,
                'poin_digunakan' => ($metodeBayar === 'POIN') ? $poinDigunakan : 0,
                'idempotency_key' => $idemKey,
                'status' => 'lunas',
                'keterangan' => $keterangan ?: $defaultKet,
                'tanggal_bayar' => $tanggalBayar,
                'paid_at' => date('Y-m-d H:i:s'),
                'paid_by' => auth()->id(),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            // Pembayaran uang tanpa jejak siapa yang mencatat = tidak bisa
            // direkonstruksi saat selisih. Baris audit ini yang jadi jejaknya.
            try {
                (new AuditLogModel)->log('absensi_pembayaran_denda', (int) DB::getPdo()->lastInsertId(), 'INSERT', static::intVal($userId), $this->getUserId(),
                    null,
                    [
                        'bulan' => $bulan,
                        'tahun' => $tahun,
                        'total_denda' => $calculatedDenda,
                        'nominal_bayar' => $sisaDenda,
                        'metode_bayar' => $metodeBayar,
                        'poin_digunakan' => $poinDigunakan,
                    ],
                    'Pelunasan Denda '.$bulan.'/'.$tahun.' via '.$metodeBayar);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            // Balapan tulis: kunci unik menolak INSERT kedua. Karena
            // potongan poin/saldo ikut rollback, cukup jawab sudah tercatat.
            if ($idemKey !== null && stripos($e->getMessage(), 'uplicate') !== false && $this->pembayaranKunciSudahAda($idemKey)) {
                return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') sudah tercatat sebelumnya');
            }
            Log::error('markLunas gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal mencatat pembayaran — periksa log aplikasi.', null, null, 500);
        }

        return $this->respond(true, 'Pembayaran denda ('.$metodeBayar.') berhasil dicatat'
            .($metodeBayar === 'POIN' ? ' — poin dipotong '.number_format($poinDigunakan).' pts' : ''));
    }

    public function batalLunas(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiPembayaranDendaTable();

        $userId = static::intVal($this->request->input('user_id'));
        $bulan = static::strVal($this->request->input('bulan'));
        $tahun = is_numeric($this->request->input('tahun')) ? (int) $this->request->input('tahun') : null;

        if (empty($userId) || empty($bulan) || empty($tahun)) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        $db = DB::connection();

        // Refund poin/saldo juga baca-lalu-tulis; pakai kunci yang sama dengan
        // jalur bayar supaya pembatalan tidak bersilang dengan pelunasan.
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Transaksi denda lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        // Batalkan SEMUA baris non-batal bulan ini (bayar nominal bisa membuat
        // >1 baris: sebagian + lunas). Refund poin/saldo per baris.
        $existingRows = $db->table('absensi_pembayaran_denda')
            ->where('user_id', $userId)
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->where('status', '!=', 'batal')
            ->get();

        if ($existingRows->isNotEmpty()) {
            DB::beginTransaction();
            try {
                $poinModel = new PoinHistoryModel;
                foreach ($existingRows as $existing) {
                    $redemptionId = static::intVal($existing->reward_redemption_id ?? 0);
                    if ($redemptionId > 0 && Schema::hasTable('reward_redemptions')) {
                        // Pembayaran voucher: poin sudah ditukar menjadi voucher saat
                        // redeem — baris ini hanya penerapan voucher ke denda.
                        // Pembatalan mengembalikan redemption CLAIMED → APPROVED
                        // (voucher bisa dipakai lagi), BUKAN refund poin. Refund poin
                        // di sini akan menggandakan nilai voucher (poin kembali DAN
                        // voucher hidup lagi), dan untuk baris lama yang
                        // poin_digunakan-nya 0 refund memang tidak pernah tercatat.
                        $updateRedemption = ['status' => 'APPROVED'];
                        if (Schema::hasColumn('reward_redemptions', 'claimed_at')) {
                            $updateRedemption['claimed_at'] = null;
                        }
                        if (Schema::hasColumn('reward_redemptions', 'updated_at')) {
                            $updateRedemption['updated_at'] = date('Y-m-d H:i:s');
                        }
                        $db->table('reward_redemptions')
                            ->where('id', $redemptionId)
                            ->where('status', 'CLAIMED')
                            ->update($updateRedemption);
                    } elseif (($existing->metode_bayar === 'POIN' || ! empty($existing->poin_digunakan)) && static::intVal($existing->poin_digunakan) > 0) {
                        // Pembayaran POIN langsung (tanpa voucher): refund poin yang dipotong.
                        $tercatatRefund = $poinModel->newQuery()->insertGetId([
                            'user_id' => $userId,
                            'poin' => abs(static::intVal($existing->poin_digunakan)),
                            'tipe' => 'MANUAL_ADD',
                            'keterangan' => 'Pengembalian Poin (Pembatalan Pelunasan Denda '.$bulan.'/'.$tahun.')',
                            'created_at' => date('Y-m-d H:i:s'),
                        ]);
                        if (! $tercatatRefund) {
                            // Pembatalan tanpa pencatatan refund = poin guru
                            // hilang diam. Batalkan seluruh pembatalan.
                            DB::rollBack();
                            Log::error('[PresensiAdmin] insert refund poin ditolak DB user#'.$userId.' periode '.$bulan.'/'.$tahun);

                            return $this->respond(false, 'Poin pengembalian belum berhasil dicatat, pembatalan dibatalkan. Silakan coba lagi.');
                        }
                        $poinModel->updateTotalPoin($userId);
                    }

                    // If payment was made with SALDO, refund saldo denda
                    if ($existing->metode_bayar === 'SALDO') {
                        $nominalRefund = (float) ($existing->nominal_bayar ?: $existing->total_denda);
                        $this->tambahSaldoDenda($userId, $nominalRefund, $existing->id, 'Pengembalian Saldo Denda (Pembatalan Pelunasan Periode '.$bulan.'/'.$tahun.')');
                    }

                    // Lepas tautan ke redemption: vouchernya hidup lagi
                    // (APPROVED), sedangkan UNIQUE(reward_redemption_id)
                    // menolak baris pembayaran kedua untuk voucher yang sama.
                    // Tanpa ini voucher yang dibatalkan tidak bisa diterapkan
                    // ulang dan hilang dari daftar "voucher tersedia".
                    $db->table('absensi_pembayaran_denda')
                        ->where('id', $existing->id)
                        ->update([
                            'status' => 'batal',
                            'reward_redemption_id' => null,
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);

                    try {
                        (new AuditLogModel)->log('absensi_pembayaran_denda', $existing->id, 'UPDATE', static::intVal($userId), $this->getUserId(),
                            ['status' => $existing->status, 'nominal_bayar' => $existing->nominal_bayar, 'poin_digunakan' => $existing->poin_digunakan],
                            ['status' => 'batal'],
                            'Pembatalan Pelunasan Denda '.$bulan.'/'.$tahun);
                    } catch (\Throwable $ex) {
                    }
                }
                DB::commit();
            } catch (\Throwable $e) {
                try {
                    DB::rollBack();
                } catch (\Throwable $e2) {
                }
                Log::error('batalLunas gagal: '.$e->getMessage());

                return $this->respond(false, 'Gagal membatalkan pelunasan — periksa log aplikasi.', null, null, 500);
            }
        }

        return $this->respond(true, 'Status lunas berhasil dibatalkan');
    }

    /**
     * Bayar denda dengan nominal tertentu, auto-distribusi FIFO ke bulan yang belum lunas.
     * POST: user_id, nominal_bayar, metode_bayar, tanggal_bayar, keterangan, poin_digunakan
     */
    public function bayarDendaNominal(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $this->patchAbsensiPembayaranDendaTable();

        $userId = static::intVal($this->request->input('user_id'));
        $nominalBayar = static::floatVal($this->request->input('nominal_bayar') ?? 0);
        $metodeBayar = strtoupper(trim(static::strVal($this->request->input('metode_bayar') ?? 'TUNAI')));
        $tanggalBayar = $this->request->input('tanggal_bayar') ?: date('Y-m-d');
        $keterangan = static::strVal($this->request->input('keterangan'));
        $poinDigunakan = static::intVal($this->request->input('poin_digunakan') ?? 0);
        // Lintas tahun: satu pembayaran melunasi tunggakan tertua dulu
        // tanpa memandang tahun (baris distribusi membawa tahunnya
        // masing-masing). Param tahun lama diabaikan agar arsip ikut lunas.
        $tahunFilter = null;

        if (! in_array($metodeBayar, ['TUNAI', 'POIN', 'SALDO'])) {
            $metodeBayar = 'TUNAI';
        }

        if (empty($userId) || $nominalBayar <= 0) {
            return $this->respond(false, 'Data tidak lengkap. Pastikan user dan nominal bayar terisi.');
        }

        // Idempotensi klik ganda (kunci unik per aksi, sufiks per bulan).
        $idemKey = $this->normalisasiIdempotencyKey();
        if ($idemKey !== null && $this->pembayaranKunciSudahAda($idemKey)) {
            return $this->respond(true, 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' sudah tercatat sebelumnya');
        }

        // If paying via SALDO (Saldo Denda), verify balance
        if (! $this->cobaKunciTulisDenda(static::intVal($userId))) {
            return $this->respond(false, 'Pembayaran lain untuk guru ini masih diproses, ulangi sebentar lagi.', null, null, 409);
        }

        if ($metodeBayar === 'SALDO') {
            $saldoDenda = $this->getSaldoDenda($userId);
            if ($saldoDenda < $nominalBayar) {
                return $this->respond(false, 'Saldo denda guru tidak mencukupi (Saldo: Rp '.number_format($saldoDenda, 0, ',', '.').', Dibutuhkan: Rp '.number_format($nominalBayar, 0, ',', '.').')');
            }
        }

        // Get unpaid months FIFO
        $sisaPerBulan = $this->getSisaDendaPerBulan($userId, $tahunFilter);

        // If no unpaid months, but teacher pays TUNAI, top up directly to Saldo Denda
        if (empty($sisaPerBulan)) {
            if ($metodeBayar === 'SALDO') {
                return $this->respond(false, 'Guru ini tidak memiliki tunggakan denda.');
            }
            $saldoBaru = $this->tambahSaldoDenda($userId, $nominalBayar, null, 'Setoran Saldo Denda (Tidak ada tunggakan denda)');

            return $this->respond(true, 'Guru tidak memiliki tunggakan denda. Nominal Rp '.number_format($nominalBayar, 0, ',', '.').' telah disimpan menjadi Saldo Denda guru (Total Saldo: Rp '.number_format($saldoBaru, 0, ',', '.').').');
        }

        // Total remaining fines
        $totalSisaAll = array_sum(array_column($sisaPerBulan, 'sisa'));

        // When paying via SALDO, payment is capped at total sisa
        if ($metodeBayar === 'SALDO' && $nominalBayar > $totalSisaAll) {
            $nominalBayar = $totalSisaAll;
        }

        // Bayar dengan POIN: nominal yang menentukan, poin dihitung server
        // dari tarif denda_per_point. Sama seperti markLunas — dulu kolom poin
        // di modal bisa diketik berapa saja sementara Rp-nya tetap penuh,
        // sehingga 1 poin bisa "membayar" ratusan ribu.
        $db = DB::connection();
        $poinModel = new PoinHistoryModel;
        if ($metodeBayar === 'POIN') {
            $tarifPoin = $this->tarifDendaPerPoin();
            $poinDigunakan = (int) ceil($nominalBayar / $tarifPoin);
            $saldo = $poinModel->getSaldo($userId);
            if ($poinDigunakan <= 0 || $saldo < $poinDigunakan) {
                return $this->respond(false, 'Poin guru tidak mencukupi (Saldo: '.number_format($saldo).' pts, Dibutuhkan: '.number_format($poinDigunakan).' pts untuk Rp '.number_format($nominalBayar, 0, ',', '.').' pada tarif '.number_format($tarifPoin, 0, ',', '.').' Rp/poin)');
            }
        }

        // Distribute payment FIFO
        $sisaNominal = $nominalBayar;
        $distribusi = [];
        $bulanTerbayar = [];

        foreach ($sisaPerBulan as $item) {
            if ($sisaNominal <= 0) {
                break;
            }

            $bayarBulanIni = min($sisaNominal, $item['sisa']);
            $statusBulanIni = ($bayarBulanIni >= $item['sisa']) ? 'lunas' : 'sebagian';

            $distribusi[] = [
                'bulan' => $item['bulan'],
                'tahun' => $item['tahun'],
                'total_denda' => $item['total_denda'],
                'nominal_bayar' => $bayarBulanIni,
                'status' => $statusBulanIni,
            ];

            $sisaNominal -= $bayarBulanIni;
            $bulanTerbayar[] = str_pad(static::strVal($item['bulan']), 2, '0', STR_PAD_LEFT).'/'.$item['tahun'];
        }

        // Semua tulis (poin/saldo/payment) dalam satu transaksi agar double-submit
        // tidak menghasilkan potongan ganda atau baris pembayaran ganda.
        DB::beginTransaction();
        try {
            // Deduct points once for the whole payment if POIN method
            if ($metodeBayar === 'POIN') {
                $bulanStr = implode(', ', $bulanTerbayar);
                $tercatat = $poinModel->newQuery()->insertGetId([
                    'user_id' => $userId,
                    'poin' => -1 * abs($poinDigunakan),
                    'tipe' => 'REDEEM',
                    'keterangan' => 'Potong Denda Periode '.$bulanStr.(! empty($keterangan) ? ' ('.$keterangan.')' : ''),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if (! $tercatat) {
                    DB::rollBack();
                    Log::error('[PresensiAdmin] insert poin REDEEM ditolak DB user#'.$userId.' periode '.$bulanStr);

                    return $this->respond(false, 'Poin belum berhasil dikurangi, sehingga pembayaran denda dibatalkan. Silakan coba lagi.');
                }
                $poinModel->updateTotalPoin($userId);
            }

            // Handle excess payment or saldo deduction
            $lebihBayar = max(0, $nominalBayar - $totalSisaAll);
            $saldoAkhir = 0;

            if ($metodeBayar === 'SALDO') {
                $nominalPakai = min($nominalBayar, $totalSisaAll);
                $saldoAkhir = $this->potongSaldoDenda($userId, $nominalPakai, null, 'Pembayaran denda periode '.implode(', ', $bulanTerbayar));
            } elseif ($lebihBayar > 0) {
                $saldoAkhir = $this->tambahSaldoDenda($userId, $lebihBayar, null, 'Kelebihan pembayaran denda tanggal '.date('d/m/Y', (strtotime(static::strVal($tanggalBayar)) ?: time())));
            }

            // Default keterangan
            $defaultKet = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' - distribusi otomatis';
            if ($metodeBayar === 'SALDO') {
                $defaultKet = 'Pembayaran via Potongan Saldo Denda';
            }

            // Insert payment records per month — poin_digunakan didistribusikan
            // proporsional per baris agar batalLunas bisa refund per baris
            // (sebelumnya selalu 0 → poin FIFO hangus saat dibatalkan).
            $totalDistribusi = array_sum(array_column($distribusi, 'nominal_bayar'));
            $sisaPoin = static::intVal($poinDigunakan);
            $nDist = count($distribusi);
            foreach ($distribusi as $idx => $d) {
                $poinBaris = 0;
                if ($metodeBayar === 'POIN' && $totalDistribusi > 0 && $sisaPoin > 0) {
                    if ($idx === $nDist - 1) {
                        $poinBaris = $sisaPoin;
                    } else {
                        $poinBaris = (int) floor($d['nominal_bayar'] / $totalDistribusi * $poinDigunakan);
                        $sisaPoin -= $poinBaris;
                    }
                }
                $db->table('absensi_pembayaran_denda')->insert([
                    'user_id' => $userId,
                    'bulan' => $d['bulan'],
                    'tahun' => $d['tahun'],
                    'total_denda' => $d['total_denda'],
                    'nominal_bayar' => $d['nominal_bayar'],
                    'metode_bayar' => $metodeBayar,
                    'poin_digunakan' => $poinBaris,
                    'idempotency_key' => $idemKey !== null ? $idemKey.':'.$d['tahun'].'-'.str_pad(static::strVal($d['bulan']), 2, '0', STR_PAD_LEFT) : null,
                    'status' => $d['status'],
                    'keterangan' => $keterangan ?: $defaultKet,
                    'tanggal_bayar' => $tanggalBayar,
                    'paid_at' => date('Y-m-d H:i:s'),
                    'paid_by' => auth()->id(),
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            try {
                (new AuditLogModel)->log('absensi_pembayaran_denda', null, 'INSERT', static::intVal($userId), $this->getUserId(),
                    null,
                    [
                        'nominal_bayar' => $nominalBayar,
                        'metode_bayar' => $metodeBayar,
                        'poin_digunakan' => $poinDigunakan,
                        'distribusi' => array_map(
                            static fn ($d) => ['bulan' => $d['bulan'], 'tahun' => $d['tahun'], 'nominal' => $d['nominal_bayar'], 'status' => $d['status']],
                            $distribusi
                        ),
                    ],
                    'Pembayaran Nominal Denda Rp '.number_format($nominalBayar, 0, ',', '.').' via '.$metodeBayar);
            } catch (\Throwable $ex) {
            }

            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            // Balapan tulis: kunci unik menolak baris kedua. Potongan
            // poin/saldo ikut rollback, cukup jawab sudah tercatat.
            if ($idemKey !== null && stripos($e->getMessage(), 'uplicate') !== false && $this->pembayaranKunciSudahAda($idemKey)) {
                return $this->respond(true, 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' sudah tercatat sebelumnya');
            }
            Log::error('bayarDendaNominal gagal: '.$e->getMessage());

            return $this->respond(false, 'Gagal mencatat pembayaran — periksa log aplikasi.', null, null, 500);
        }

        // Build summary message
        $bulanStr = implode(', ', $bulanTerbayar);
        if ($lebihBayar > 0) {
            $msg = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' ('.$metodeBayar.') berhasil dicatat. Seluruh denda ('.$bulanStr.') telah lunas, dan kelebihan sebesar Rp '.number_format($lebihBayar, 0, ',', '.').' disimpan sebagai Saldo Denda guru (Total Saldo: Rp '.number_format($saldoAkhir, 0, ',', '.').').';
        } else {
            $msg = 'Pembayaran Rp '.number_format($nominalBayar, 0, ',', '.').' ('.$metodeBayar.') berhasil dicatat untuk '.count($distribusi).' bulan: '.$bulanStr;
            if ($metodeBayar === 'SALDO') {
                $msg .= ' (Sisa Saldo Denda: Rp '.number_format($saldoAkhir, 0, ',', '.').')';
            }
        }

        return $this->respond(true, $msg, ['distribusi' => $distribusi, 'lebih_bayar' => $lebihBayar]);
    }

    /**
     * AJAX: Preview distribusi pembayaran nominal ke bulan-bulan belum lunas (FIFO)
     */
    public function previewDistribusi(): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $userId = static::intVal($this->request->query('user_id') ?? $this->request->input('user_id'));
        $nominalBayar = static::floatVal($this->request->query('nominal_bayar') ?? $this->request->input('nominal_bayar') ?? 0);

        if (empty($userId) || $nominalBayar <= 0) {
            return $this->respond(false, 'Data tidak lengkap');
        }

        // Lintas tahun seperti bayarDendaNominal agar preview = realisasi.
        $sisaPerBulan = $this->getSisaDendaPerBulan($userId, null);
        $totalSisa = array_sum(array_column($sisaPerBulan, 'sisa'));
        $saldoDendaSekarang = $this->getSaldoDenda($userId);

        if (empty($sisaPerBulan)) {
            return $this->respond(true, 'Tidak ada tunggakan', [
                'distribusi' => [],
                'total_sisa' => 0,
                'nominal_bayar' => $nominalBayar,
                'alokasi_denda' => 0,
                'lebih_bayar' => $nominalBayar,
                'sisa_setelah_bayar' => 0,
                'saldo_denda_sekarang' => $saldoDendaSekarang,
            ]);
        }

        // Simulate FIFO distribution
        $sisaNominal = $nominalBayar;
        $distribusi = [];

        foreach ($sisaPerBulan as $item) {
            if ($sisaNominal <= 0) {
                break;
            }

            $bayarBulanIni = min($sisaNominal, $item['sisa']);
            $distribusi[] = [
                'bulan' => $item['bulan'],
                'tahun' => $item['tahun'],
                'total_denda' => $item['total_denda'],
                'sisa_sebelum' => $item['sisa'],
                'nominal_bayar' => $bayarBulanIni,
                'sisa_sesudah' => $item['sisa'] - $bayarBulanIni,
                'status' => ($bayarBulanIni >= $item['sisa']) ? 'LUNAS' : 'SEBAGIAN',
            ];

            $sisaNominal -= $bayarBulanIni;
        }

        $alokasiDenda = min($nominalBayar, $totalSisa);
        $lebihBayar = max(0, $nominalBayar - $totalSisa);
        $sisaSetelahBayar = max(0, $totalSisa - $nominalBayar);

        return $this->respond(true, 'Preview distribusi', [
            'distribusi' => $distribusi,
            'total_sisa' => $totalSisa,
            'nominal_bayar' => $nominalBayar,
            'alokasi_denda' => $alokasiDenda,
            'lebih_bayar' => $lebihBayar,
            'sisa_setelah_bayar' => $sisaSetelahBayar,
            'saldo_denda_sekarang' => $saldoDendaSekarang,
        ]);
    }

    /**
     * Laporan Pembayaran Denda - with filters for teacher, date range, method
     */
    public function laporanPembayaran(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $data = $this->getLaporanPembayaranData();

        return view('admin.presensi.laporan_pembayaran', $data);
    }

    /**
     * Unduh Laporan Pembayaran Denda sebagai PDF (filter ikut terbawa).
     */
    public function exportLaporanPdf(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $data = $this->getLaporanPembayaranData();

        $html = view('admin.presensi.laporan_pembayaran_pdf', $data);

        $dompdf = new Dompdf;
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $filename = 'Laporan_Pembayaran_Denda_'.(is_scalar($data['filterTglDari'] ?? null) ? (string) $data['filterTglDari'] : date('Y-m-d'))
            .'_sd_'.(is_scalar($data['filterTglSampai'] ?? null) ? (string) $data['filterTglSampai'] : date('Y-m-d')).'.pdf';

        return $this->response
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"')
            ->body($dompdf->output());
    }

    private function patchAbsensiPembayaranDendaTable(): void
    {
        $db = DB::connection();
        $forge = (new SchemaForge);

        if (! Schema::hasTable('absensi_pembayaran_denda')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'bulan' => ['type' => 'INT', 'constraint' => 2],
                'tahun' => ['type' => 'INT', 'constraint' => 4],
                'total_denda' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
                'nominal_bayar' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
                'metode_bayar' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'TUNAI'],
                'poin_digunakan' => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'reward_redemption_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'lunas'],
                'keterangan' => ['type' => 'TEXT', 'null' => true],
                'tanggal_bayar' => ['type' => 'DATE', 'null' => true],
                'paid_at' => ['type' => 'DATETIME', 'null' => true],
                'paid_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'idempotency_key' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('user_id');
            $forge->createTable('absensi_pembayaran_denda', true);
        } else {
            $fields = [];
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'idempotency_key')) {
                $fields['idempotency_key'] = ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true];
            }
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'metode_bayar')) {
                $fields['metode_bayar'] = ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'TUNAI'];
            }
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'poin_digunakan')) {
                $fields['poin_digunakan'] = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
            }
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'reward_redemption_id')) {
                $fields['reward_redemption_id'] = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true];
            }
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'nominal_bayar')) {
                $fields['nominal_bayar'] = ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0];
            }
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'tanggal_bayar')) {
                $fields['tanggal_bayar'] = ['type' => 'DATE', 'null' => true];
            }
            if (! empty($fields)) {
                $forge->addColumn('absensi_pembayaran_denda', $fields);
            }
        }

        // Migrate ENUM status to VARCHAR to support 'sebagian', lalu perbaiki
        // baris legacy — keduanya hanya bila masih ada yang perlu diperbaiki.
        // Dijaga dengan pemeriksaan murah karena metode ini dipanggil dari
        // banyak endpoint (halaman denda, laporan, bayar nominal): ALTER + 4
        // UPDATE tanpa syarat mengunci seluruh ledger pada setiap page load.
        $kebutuhan = $this->kebutuhanMigrasiPembayaranDenda();
        if ($kebutuhan['alter']) {
            try {
                $db->select("ALTER TABLE absensi_pembayaran_denda MODIFY COLUMN status VARCHAR(20) DEFAULT 'lunas'");
            } catch (\Throwable $e) {
                Log::error('Migrasi status absensi_pembayaran_denda gagal: '.$e->getMessage());
            }
        }

        if ($kebutuhan['update']) {
            try {
                // Baris lama tanpa metode tapi tertaut redemption: itu voucher,
                // bukan tunai — signal kuat, jadi boleh dikoreksi.
                $db->select("
                    UPDATE absensi_pembayaran_denda
                    SET metode_bayar = 'POIN'
                    WHERE reward_redemption_id IS NOT NULL
                      AND (metode_bayar IS NULL OR metode_bayar = '' OR metode_bayar = 'TUNAI')
                ");
                // Metode kosong: baru boleh ditebak dari keterangan. Baris yang
                // secara sadar dicatat TUNAI tidak pernah ditulis ulang hanya
                // karena keterangannya menyebut kata "poin"/"voucher" — dulu
                // itu mengubah kas tunai menjadi potong poin secara permanen.
                $db->select("
                    UPDATE absensi_pembayaran_denda
                    SET metode_bayar = 'POIN'
                    WHERE (metode_bayar IS NULL OR metode_bayar = '')
                      AND (keterangan LIKE '%voucher%' OR keterangan LIKE '%poin%')
                ");
                $db->select("
                    UPDATE absensi_pembayaran_denda
                    SET metode_bayar = 'TUNAI'
                    WHERE metode_bayar IS NULL OR metode_bayar = ''
                ");
                // Backfill nominal_bayar from total_denda for legacy records
                $db->select("
                    UPDATE absensi_pembayaran_denda
                    SET nominal_bayar = total_denda
                    WHERE (nominal_bayar IS NULL OR nominal_bayar = 0) AND total_denda > 0 AND status = 'lunas'
                ");
                // Backfill tanggal_bayar from paid_at for legacy records
                $db->select('
                    UPDATE absensi_pembayaran_denda
                    SET tanggal_bayar = DATE(paid_at)
                    WHERE tanggal_bayar IS NULL AND paid_at IS NOT NULL
                ');
            } catch (\Throwable $e) {
                Log::error('Perbaikan data legacy pembayaran denda gagal: '.$e->getMessage());
            }
        }

        // Table for Saldo Denda (Deposit/Kelebihan Pembayaran Denda)
        if (! Schema::hasTable('absensi_saldo_denda')) {
            $forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'tipe' => ['type' => 'VARCHAR', 'constraint' => 30], // LEBIH_BAYAR, POTONG_DENDA, MANUAL_ADJUST
                'nominal' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
                'saldo_akhir' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
                'pembayaran_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'keterangan' => ['type' => 'TEXT', 'null' => true],
                'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->addKey('user_id');
            $forge->createTable('absensi_saldo_denda', true);
        }
    }

    /**
     * Perlu tidaknya migrasi/perbaikan legacy pada ledger pembayaran denda.
     *
     * @return array{alter:bool, update:bool}
     */
    private function kebutuhanMigrasiPembayaranDenda(): array
    {
        $out = ['alter' => false, 'update' => false];
        $db = DB::connection();
        if (! Schema::hasTable('absensi_pembayaran_denda')) {
            return $out;
        }

        try {
            foreach (Schema::getColumns('absensi_pembayaran_denda') as $f) {
                if ($f['name'] === 'status') {
                    $out['alter'] = strtolower(static::strVal($f['type_name'])) !== 'varchar';
                    break;
                }
            }
            $sisaLegacy = count($db->select("SELECT 1 FROM absensi_pembayaran_denda
                WHERE metode_bayar IS NULL OR metode_bayar = ''
                   OR (reward_redemption_id IS NOT NULL AND metode_bayar = 'TUNAI')
                   OR ((nominal_bayar IS NULL OR nominal_bayar = 0) AND total_denda > 0 AND status = 'lunas')
                   OR (tanggal_bayar IS NULL AND paid_at IS NOT NULL)
                LIMIT 1"));
            $out['update'] = $sisaLegacy > 0;
        } catch (\Throwable $e) {
            // Pemeriksaan gagal = jangan menjalankan ALTER/UPDATE buta;
            // kegagalan struktur akan tetap terlihat di log.
            Log::error('Pemeriksaan legacy absensi_pembayaran_denda gagal: '.$e->getMessage());
        }

        return $out;
    }

    /** @return array<array-key, array{total_denda: float|int, dibayar_tunai: float|int, potongan_poin: float|int, potongan_saldo: float|int, total_dibayar: float|int, sisa: float|int}> */
    private function getYTDDendaStats(mixed $tahun): array
    {
        return (new RekapPdfService)->getYTDDendaStats($tahun);
    }

    /**
     * Tarif Rupiah per poin untuk pelunasan denda metode POIN.
     *
     * Kolom `denda_per_point` sudah lama ada di Pengaturan > Presensi tetapi
     * tidak pernah dibaca kode mana pun, sementara modal denda memakai angka
     * tetap 1000. Nilai 0/kosong berarti belum pernah diisi, jadi tetap 1000
     * supaya instalasi lama tidak tiba-tiba mengubah harga poin.
     */
    private function tarifDendaPerPoin(): float
    {
        try {
            $row = DB::connection()->table('absensi_setting')->orderBy('id', 'asc')->first();
            $tarif = static::floatVal($row->denda_per_point ?? 0);

            return $tarif > 0 ? $tarif : 1000.0;
        } catch (\Throwable $e) {
            return 1000.0;
        }
    }

    /**
     * Susun rekap denda satu periode menjadi PDF (isi mentah, bukan unduhan).
     *
     * Dipisah dari exportDendaPdf() supaya isi yang sama bisa dipakai untuk
     * dua hal: diunduh lewat browser (stream) dan dikirim ke grup WhatsApp /
     * Telegram sebagai lampiran. Kalau logikanya diduplikasi, rekap yang
     * terkirim ke grup bisa berbeda dari yang dicetak admin — dan tidak ada
     * yang mengetahuinya.
     *
     * @return array{pdf:string, filename:string, bulan:string, tahun:string, jumlah_guru:int}
     */
    private function buildDendaPdf(string $bulan, string $tahun): array
    {
        return (new RekapPdfService)->buildDendaPdf($bulan, $tahun);
    }

    /** "09" -> "September" untuk judul caption. */
    private function bulanNama(int $bulan): string
    {
        $nama = [
            1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];

        return $nama[$bulan] ?? static::strVal($bulan);
    }

    /**
     * Serialisasi tulis-denda per guru.
     *
     * markLunas / bayarDendaNominal / batalLunas membaca saldo atau sisa denda
     * dengan SELECT biasa, baru kemudian menulis di dalam transaksi. Dua request
     * yang datang bersamaan — klik ganda admin, atau admin + jalur mobile —
     * bisa sama-sama melihat "saldo cukup" lalu sama-sama memotong, atau sama-
     * sama melihat bulan masih berbaki dan mencatat pelunasan dua kali.
     *
     * GET_LOCK per user menutup jendela itu tanpa butuh hak istimewa DB.
     * Timeout 5 detik: klik ganda cukup antre sebentar, lalu membaca keadaan
     * yang sudah final dan menjawab "sudah lunas" — bukan gagal yang membingungkan.
     *
     * Lock melekat pada koneksi; 'pConnect' => false membuat koneksi ditutup di
     * akhir request, jadi lock lepas sendiri tanpa RELEASE eksplisit.
     *
     * @return bool true = silakan lanjut menulis; false = writer lain masih sibuk.
     */
    private function cobaKunciTulisDenda(int $userId): bool
    {
        $nama = 'absen:denda:'.$userId;
        try {
            $row = DB::connection()->select('SELECT GET_LOCK(?, 5) AS l', [$nama])[0] ?? null;
        } catch (\Throwable $e) {
            Log::error("[denda] GET_LOCK({$nama}) gagal: ".$e->getMessage());

            // Mekanisme lock bukan syarat benar/salahnya pembukuan; kalau query
            // GET_LOCK ditolak, biarkan pembayaran tetap jalan seperti sebelumnya.
            return true;
        }

        if (static::intVal($row->l ?? 0) === 1) {
            return true;
        }

        Log::warning("[denda] pembayaran user {$userId} ditunda: writer lain masih memegang lock.");

        return false;
    }

    /**
     * Get sisa (remaining) denda per bulan for a given user, ordered oldest first (FIFO).
     * Returns array of ['bulan'=>int, 'tahun'=>int, 'total_denda'=>float, 'sudah_dibayar'=>float, 'sisa'=>float]
     *
     * @return array<int, array{bulan: int, tahun: int, total_denda: float, sudah_dibayar: float, sisa: float}>
     */
    private function getSisaDendaPerBulan(int $userId, ?int $tahun = null): array
    {
        // Sumber tunggal: AttendancePenaltyService::sisaDendaPerBulan().
        // $tahun null = lintas tahun (dipakai bayar nominal + preview agar
        // tunggakan lama ikut terlunasi sekaligus). Bentuk kembalian sama:
        // list bulan {bulan,tahun,total_denda,sudah_dibayar,sisa}.
        return (new AttendancePenaltyService)->sisaDendaPerBulan(static::intVal($userId), $tahun);
    }

    /**
     * Validasi kunci idempotensi dari client (UUID/unik per aksi bayar).
     * NULL = client lama tanpa kunci → alur lama (tanpa proteksi ganda).
     */
    private function normalisasiIdempotencyKey(): ?string
    {
        $key = trim(static::strVal($this->request->input('idempotency_key') ?? ''));
        if ($key === '') {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9-]{8,80}$/', $key)) {
            return null;
        }

        return $key;
    }

    /**
     * Cek apakah aksi bayar dengan kunci ini sudah tercatat (klik ganda /
     * retry). Mencakup baris FIFO berkunci `key:YYYY-MM`.
     */
    private function pembayaranKunciSudahAda(string $key): bool
    {
        try {
            $db = DB::connection();
            if (! Schema::hasColumn('absensi_pembayaran_denda', 'idempotency_key')) {
                return false;
            }

            return $db->table('absensi_pembayaran_denda')
                ->where('status', '!=', 'batal')
                ->where(function ($q) use ($key) {
                    $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':'.'%');
                })
                ->count() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get current active Saldo Denda (fine deposit/balance) for a user
     */
    private function getSaldoDenda(int $userId): float|int
    {
        $db = DB::connection();
        if (! Schema::hasTable('absensi_saldo_denda')) {
            return 0;
        }
        $row = $db->table('absensi_saldo_denda')
            ->selectRaw('SUM(nominal) as total_saldo')
            ->where('user_id', $userId)
            ->first();

        return max(0, static::floatVal($row->total_saldo ?? 0));
    }

    /**
     * Potong Saldo Denda (misal digunakan bayar denda)
     */
    private function potongSaldoDenda(int $userId, float|int $nominal, ?int $pembayaranId = null, string $keterangan = ''): float|int
    {
        if ($nominal <= 0) {
            return 0;
        }
        $this->patchAbsensiPembayaranDendaTable();
        $db = DB::connection();
        $currentSaldo = $this->getSaldoDenda($userId);
        $newSaldo = max(0, $currentSaldo - $nominal);
        $db->table('absensi_saldo_denda')->insert([
            'user_id' => $userId,
            'tipe' => 'POTONG_DENDA',
            'nominal' => -1 * abs($nominal),
            'saldo_akhir' => $newSaldo,
            'pembayaran_id' => $pembayaranId,
            'keterangan' => $keterangan ?: 'Penggunaan saldo untuk denda',
            'created_by' => auth()->id(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $newSaldo;
    }

    /**
     * Tambah Saldo Denda (misal kelebihan pembayaran)
     */
    private function tambahSaldoDenda(int $userId, float|int $nominal, ?int $pembayaranId = null, string $keterangan = ''): float|int
    {
        if ($nominal <= 0) {
            return 0;
        }
        $this->patchAbsensiPembayaranDendaTable();
        $db = DB::connection();
        $currentSaldo = $this->getSaldoDenda($userId);
        $newSaldo = $currentSaldo + $nominal;
        $db->table('absensi_saldo_denda')->insert([
            'user_id' => $userId,
            'tipe' => 'LEBIH_BAYAR',
            'nominal' => $nominal,
            'saldo_akhir' => $newSaldo,
            'pembayaran_id' => $pembayaranId,
            'keterangan' => $keterangan ?: 'Kelebihan pembayaran denda',
            'created_by' => auth()->id(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $newSaldo;
    }

    /**
     * Query laporan pembayaran + ringkasan (dipakai halaman & PDF).
     *
     * @return array<string, mixed>
     */
    private function getLaporanPembayaranData(): array
    {
        $this->patchAbsensiPembayaranDendaTable();

        $db = DB::connection();

        $filterUserId = $this->request->query('user_id');
        $filterTglDari = $this->request->query('tgl_dari') ?: date('Y-m-01');
        $filterTglSampai = $this->request->query('tgl_sampai') ?: date('Y-m-d');
        $filterMetode = $this->request->query('metode');

        $builder = $db->table('absensi_pembayaran_denda as pd')
            ->select('pd.*', 'mg.nama_guru', 'mg.nip', 'admin.first_name as admin_first', 'admin.last_name as admin_last')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'pd.user_id')
            ->leftJoin('users as admin', 'admin.id', '=', 'pd.paid_by')
            ->where('pd.status', '!=', 'batal');

        if ($filterUserId) {
            $builder->where('pd.user_id', $filterUserId);
        }
        $builder->where('pd.tanggal_bayar', '>=', $filterTglDari);
        $builder->where('pd.tanggal_bayar', '<=', $filterTglSampai);
        if ($filterMetode && in_array(strtoupper(static::strVal($filterMetode)), ['TUNAI', 'POIN', 'SALDO'])) {
            $builder->where('pd.metode_bayar', strtoupper(static::strVal($filterMetode)));
        }

        $payments = $builder->orderBy('pd.tanggal_bayar', 'desc')
            ->orderBy('pd.paid_at', 'desc')
            ->get();

        // Summary
        $totalNominal = 0;
        $totalTunai = 0;
        $totalPoin = 0;
        $totalSaldo = 0;
        foreach ($payments as $p) {
            $nominal = (float) ($p->nominal_bayar ?: $p->total_denda);
            $totalNominal += $nominal;
            switch (AttendancePenaltyService::kelasPembayaranDenda($p->metode_bayar, $p->keterangan ?? null)) {
                case 'POIN':
                    $totalPoin += $nominal;
                    break;
                case 'SALDO':
                    $totalSaldo += $nominal;
                    break;
                default:
                    $totalTunai += $nominal;
            }
        }

        // Guru list for filter dropdown
        $guruList = $db->table('users as u')
            ->select('u.id', 'g.nama_guru', 'g.nip')
            ->join('master_guru as g', 'g.id_user', '=', 'u.id')
            ->join('users_groups as ug', 'ug.user_id', '=', 'u.id')
            ->where('ug.group_id', 2)
            ->where('u.active', 1)
            ->orderBy('g.nama_guru', 'asc')
            ->get();

        $setting = $this->getSettingRow();
        $tp_active = DB::table('master_tp')->where('active', 1)->first();
        $smt_active = DB::table('master_smt')->where('active', 1)->first();

        if (! $setting) {
            $setting = (object) ['logo_kiri' => null, 'nama_aplikasi' => 'absensi by ikasmedia'];
        }

        // Nama guru terfilter (untuk judul PDF)
        $filterGuruNama = null;
        if ($filterUserId) {
            foreach ($guruList as $g) {
                if (static::strVal($g->id) === static::strVal($filterUserId)) {
                    $filterGuruNama = $g->nama_guru;
                    break;
                }
            }
        }

        return [
            'title' => 'Laporan Pembayaran Denda',
            'judul' => 'Laporan Pembayaran',
            'setting' => $setting,
            'tp_active' => $tp_active,
            'smt_active' => $smt_active,
            'user' => $this->getUser(),
            'payments' => $payments,
            'guruList' => $guruList,
            'filterUserId' => $filterUserId,
            'filterGuruNama' => $filterGuruNama,
            'filterTglDari' => $filterTglDari,
            'filterTglSampai' => $filterTglSampai,
            'filterMetode' => $filterMetode,
            'totalNominal' => $totalNominal,
            'totalTunai' => $totalTunai,
            'totalPoin' => $totalPoin,
            'totalSaldo' => $totalSaldo,
        ];
    }
}
