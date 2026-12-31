<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper persetujuan dinas luar dan verifikasi kehadiran (PENDING_VERIFICATION).
 */
trait PersetujuanDinasVerifikasiHelpers
{
    /**
     * List pending Dinas requests.
     * LEFT JOIN + fallback nama agar baris tetap tampil walau data guru
     * terhapus sebagian (kasus tsb tetap bisa diproses/ditolak).
     */
    public function pendingDinas(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        $db = DB::connection();
        $bulanIni = date('m');
        $tahunIni = date('Y');
        [$awalBulanIni, $akhirBulanIni] = $this->rentangBulanTgl(static::intVal($bulanIni), static::intVal($tahunIni));

        $pending = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->where('a.status_masuk', 'DINAS_PENDING')
            ->orderBy('a.created_at', 'desc')
            ->limit(200)
            ->get();

        // Riwayat dinas yang sudah diverifikasi pada bulan berjalan
        $history = $db->table('absensi_harian as a')
            ->select('a.*', 'u.username', 'u.foto', 'mg.nip')->selectRaw('COALESCE(mg.nama_guru, TRIM(CONCAT_WS(\' \', u.first_name, u.last_name)), u.username) as nama_guru')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('master_guru as mg', 'mg.id_user', '=', 'u.id')
            ->whereIn('a.status_masuk', ['DINAS_APPROVED', 'DINAS_REJECTED', 'DINAS'])
            ->where('a.tgl', '>=', $awalBulanIni)
            ->where('a.tgl', '<', $akhirBulanIni)
            ->orderBy('a.updated_at', 'desc')
            ->limit(100)
            ->get();

        // Hitung statistik dinas
        $countPending = count($pending);
        $countApproved = $db->table('absensi_harian')
            ->whereIn('status_masuk', ['DINAS_APPROVED', 'DINAS'])
            ->where('tgl', '>=', $awalBulanIni)
            ->where('tgl', '<', $akhirBulanIni)
            ->count();
        $countRejected = $db->table('absensi_harian')
            ->where('status_masuk', 'DINAS_REJECTED')
            ->where('tgl', '>=', $awalBulanIni)
            ->where('tgl', '<', $akhirBulanIni)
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
     * Approve Dinas Request.
     * Transisi atomik dalam transaksi: gagal di tengah tak menyisakan
     * absensi terupdate tanpa status, atau status tanpa ledger poin.
     */
    public function approveDinas(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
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
            'points' => static::intVal($pointHadir),
            'denda' => 0,
            'keterangan_denda' => null,
            'telat_menit' => 0,
            'pulang_cepat_menit' => 0,
        ];

        DB::beginTransaction();
        try {
            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            // Dinas retroaktif bisa menggugurkan alpha: sinkronkan surat teguran
            // seperti approve izin/koreksi agar surat usang otomatis dibatalkan.
            try {
                $tglDinas = substr((string) ($attendance->tgl ?? date('Y-m-d')), 0, 10);
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    static::intVal($attendance->user_id),
                    (int) date('m', (strtotime(static::strVal($tglDinas)) ?: time())),
                    (int) date('Y', (strtotime(static::strVal($tglDinas)) ?: time())),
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
            $dinasUserId = static::intVal($attendance->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $dinasUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $notifService = new NotificationService;
            $notifService->notifyDinasApproved(
                $namaGuru,
                (string) ($attendance->tgl ?? date('Y-m-d')),
                $dinasUserId,
                static::strVal($this->request->input('catatan') ?? $this->request->input('note'))
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi dinas gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Dinas disetujui. Poin +'.static::intVal($pointHadir).' diberikan.');
    }

    /**
     * Reject Dinas Request.
     * Klaim palsu tidak boleh berbuah poin: ledger direset ke 0.
     * Alasan wajib agar guru tahu dasar penolakan.
     */
    public function rejectDinas(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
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

        $alasan = trim(static::strVal($this->request->input('alasan') ?? ''));
        if (mb_strlen(static::strVal($alasan)) < 5 || mb_strlen(static::strVal($alasan)) > 500) {
            return $this->respond(false, 'Alasan penolakan wajib diisi (5–500 karakter)');
        }

        // Preservasi keterangan awal guru agar tidak hilang tertimpa
        $ketAwal = trim(static::strVal($attendance->keterangan ?? ''));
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
            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'DINAS_PENDING')
                ->update($updateData);

            if ($affected !== 1) {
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
            $dinasUserId = static::intVal($attendance->user_id ?? 0);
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
     * Antrean verifikasi kehadiran (status PENDING_VERIFICATION).
     * Baris ini dibuat saat guru dengan alpha >= 10 check-in: kehadirannya
     * ditahan sampai admin/panitia memverifikasi (terima → hitung ulang
     * ONTIME/LATE, tolak → ALPHA). Tanpa halaman ini antrean mengendap
     * permanen dan ambang surat teguran macet.
     */
    public function pendingVerifikasi(): mixed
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
                ->orderBy('ah.tgl', 'asc')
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
    public function verifyVerifikasi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper(static::strVal($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }
        if (empty($row->jam_masuk)) {
            return $this->respond(false, 'Baris tanpa jam masuk tidak bisa diverifikasi terima; tolak saja menjadi ALPHA.');
        }

        $db = DB::connection();

        $catatan = mb_substr(trim(static::strVal($this->request->input('note') ?? '')), 0, 500);
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();
        $tanggal = substr(static::strVal($row->tgl), 0, 10);
        $userId = static::intVal($row->user_id);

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
                    $userId, $tanggal, static::floatVal($update['denda']), $setting, $id, true
                );
                if ($capped['capped']) {
                    $update['denda'] = $capped['total'];
                    $update['keterangan_denda'] = trim((static::strVal($update['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
                }
            }
            // Sama seperti jalur hitung ulang harian: sisa denda dihitung live
            // dari absensi_harian.denda dikurangi pembayaran, jadi menurunkan
            // denda di bulan yang sudah dibayar bikin saldo negatif.
            $dibayarCache = [];
            $dibayarBulan = $this->totalDibayarBulan(
                $userId,
                (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                $dibayarCache
            );
            if ($dibayarBulan > 0 && array_key_exists('denda', $update)
                && static::floatVal($update['denda']) < static::floatVal($row->denda ?? 0)) {
                unset($update['denda'], $update['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $update['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $update['verified_at'] = date('Y-m-d H:i:s');
            }
            $update['updated_at'] = date('Y-m-d H:i:s');

            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($update);
            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())), (int) date('Y', ((strtotime(static::strVal($tanggal)) ?: time()) ?: time())), $setting
                );
            } catch (\Throwable $ex) {
            }

            try {
                (new AuditLogModel)->log('absensi_harian', $id, 'UPDATE', $userId, $this->getUserId(),
                    ['status_masuk' => 'PENDING_VERIFICATION'], $update, 'Verifikasi Kehadiran Diterima'.($catatan !== '' ? ': '.$catatan : ''));
            } catch (\Throwable $ex) {
            }

            DB::commit();
            $statusBaru = static::strVal($update['status_masuk'] ?? 'ONTIME');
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
    public function rejectVerifikasi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
        if ($id <= 0) {
            return $this->respond(false, 'ID tidak valid');
        }

        $db = DB::connection();
        $row = $db->table('absensi_harian')->where('id', $id)->first();
        if (! $row) {
            return $this->respond(false, 'Data tidak ditemukan');
        }
        if (strtoupper(static::strVal($row->status_masuk ?? '')) !== 'PENDING_VERIFICATION') {
            return $this->respond(false, 'Status sudah diproses sebelumnya');
        }

        $alasan = mb_substr(trim(static::strVal($this->request->input('note') ?? 'Ditolak oleh admin/panitia')), 0, 500);
        $db = DB::connection();
        $setting = (new AttendanceSettingModel)->first() ?? (object) [];
        $baseAlpha = (float) ($setting->denda_alpha_per_hari ?? 5000);
        $pointAlpha = abs(static::intVal($setting->point_alpa ?? 5));
        $tanggal = substr(static::strVal($row->tgl), 0, 10);
        $userId = static::intVal($row->user_id);

        DB::beginTransaction();
        try {
            $capped = (new AttendancePenaltyService)->applyMonthlyCap(
                $userId, $tanggal, $baseAlpha, $setting, $id, true
            );
            $denda = static::floatVal($capped['total']);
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
                (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tanggal)) ?: time())),
                $cacheTolak
            );
            if ($dibayarTolak > 0 && $denda < static::floatVal($row->denda ?? 0)) {
                unset($updateTolak['denda'], $updateTolak['keterangan_denda']);
            }
            if (Schema::hasColumn('absensi_harian', 'verified_by')) {
                $updateTolak['verified_by'] = auth()->id();
            }
            if (Schema::hasColumn('absensi_harian', 'verified_at')) {
                $updateTolak['verified_at'] = date('Y-m-d H:i:s');
            }

            $affected = $db->table('absensi_harian')
                ->where('id', $id)->where('status_masuk', 'PENDING_VERIFICATION')
                ->update($updateTolak);
            if ($affected !== 1) {
                throw new \RuntimeException('Status sudah diproses admin lain. Muat ulang halaman.');
            }

            (new PoinHistoryModel)->syncAttendancePoint($id);

            try {
                (new AttendancePenaltyService)->syncSuratTeguranOnAttendanceChange(
                    $userId, (int) date('n', (strtotime(static::strVal($tanggal)) ?: time())), (int) date('Y', ((strtotime(static::strVal($tanggal)) ?: time()) ?: time())), $setting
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
}
