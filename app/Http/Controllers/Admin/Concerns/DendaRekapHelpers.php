<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\AttendanceSettingModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use App\Services\RekapPdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper denda untuk DendaController (DendaRekapHelpers).
 */
trait DendaRekapHelpers
{
    public function daftarDenda(): mixed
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
}
