<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\AttendanceCorrectionModel;
use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Alur persetujuan koreksi absensi manual untuk PersetujuanController:
 * daftar pending, setujui koreksi jam, dan tolak koreksi.
 */
trait KoreksiApprovalHelpers
{
    /**
     * List pending correction requests
     */
    public function pendingKoreksi(): mixed
    {
        if (! $this->isAdmin()) {
            return redirect()->to('auth')->with('error', 'Akses ditolak');
        }

        // Ensure correction table schema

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
    public function approveKoreksi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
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
        if (strlen(static::strVal($timeOnly)) > 8) {
            $parts = explode(' ', static::strVal($timeOnly));
            $datePart = $parts[0];
            $timeOnly = end($parts);
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', static::strVal($timeOnly))) {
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

        $attStMasuk = strtoupper(static::strVal($att->status_masuk ?? ''));
        $attStPulang = strtoupper(static::strVal($att->status_pulang ?? ''));
        $attIsWfh = (! empty($att->is_wfh ?? 0)) || $attStMasuk === 'WFH' || $attStPulang === 'WFH';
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
        $tgl = $att->tgl;
        $dayOfWeek = date('N', (strtotime(static::strVal($tgl)) ?: time()));
        $attUserId = static::intVal($att->user_id ?? 0);

        // Koreksi hanya mengubah nilai waktu pada tanggal yang sama dengan data absen.
        // Nilai disimpan dinormalisasi mengikuti tanggal absen (hindari selisih hari).
        if ($datePart && $datePart !== substr(static::strVal($tgl), 0, 10)) {
            $autoReject('Tanggal koreksi tidak sama dengan tanggal absen (otomatis ditolak sistem)');

            return $this->respond(false, 'Tanggal koreksi harus sama dengan tanggal absen');
        }
        $updateData[$correction->field_name] = date('Y-m-d H:i:s', (strtotime($tgl.' '.$timeOnly) ?: time()));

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
        $workSchedule = $shiftModel->getScheduleForUser($attUserId, static::intVal($dayOfWeek), $jadwal, $absenSet);
        $jamMasukLimit = $workSchedule['jam_masuk'];
        $jamPulangLimit = $workSchedule['jam_pulang'];
        $shiftGrace = (int) ($workSchedule['grace_menit'] ?? ($absenSet->grace_period ?? 15));

        // --- 1. Handle Masuk Correction ---
        if ($correction->field_name === 'jam_masuk') {
            // Rumus baku AttendancePolicy — identik dengan check-in wajah,
            // scan QR, rekap, dan recalculasi bulanan.
            $hit = AttendancePolicy::telat($tgl, $timeOnly ?? '', [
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
            $statusPulang = $att->status_pulang;
            $pulangCepatMenit = $att->pulang_cepat_menit ?? 0;
            if ($statusPulang === 'EARLY' && ! $this->izinPulangMenahanPenalti($att)) {
                $calcOut = $this->calculateProgressivePenalty($pulangCepatMenit, $absenSet, 'Pulang Awal');
                $pulangPoints = -1 * $calcOut['points'];
                $pulangDenda = $calcOut['denda'];
                $pulangKeteranganDenda = $calcOut['keterangan'];
            } elseif ($statusPulang === 'ONTIME' && static::intVal($att->pulang_akhir_menit ?? 0) > 0) {
                // Porsi pulang akhir ikut dipertahankan: dulu koreksi jam
                // masuk menghapus reward pulang akhir karena $pulangPoints
                // hanya diisi untuk status EARLY.
                $pulangPoints = $this->calculateProgressiveRewardPoints(static::intVal($att->pulang_akhir_menit), $absenSet);
            }

            $updateData['points'] = $this->terapkanPenaltiLupaPulang(
                $masukPoints + $pulangPoints,
                $att,
                AttendancePolicy::pickTime($att->jam_pulang ?? null),
                Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat'),
                $updateData
            );
            $updateData['denda'] = $masukDenda + $pulangDenda;
            $kets = array_values(array_filter([$masukKeteranganDenda, $pulangKeteranganDenda]));
            $updateData['keterangan_denda'] = $kets ? implode('; ', $kets) : null;
        }

        // --- 2. Handle Pulang Correction ---
        elseif ($correction->field_name === 'jam_pulang') {
            $thresholdPulang = strtotime($tgl.' '.$jamPulangLimit);

            $correctionParamsTime = strtotime($tgl.' '.$timeOnly);

            $pulangAkhirMenit = 0;
            $pulangPoints = 0;
            $pulangDenda = 0;
            $pulangKeteranganDenda = null;

            if ($correctionParamsTime < $thresholdPulang) {
                $updateData['status_pulang'] = 'EARLY';
                $diff = $thresholdPulang - $correctionParamsTime;
                $updateData['pulang_cepat_menit'] = (int) ceil($diff / 60);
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
            $statusMasuk = $att->status_masuk;
            $telatMenit = $att->telat_menit ?? 0;
            if ($statusMasuk === 'LATE'
                || ($statusMasuk === 'PENDING_VERIFICATION' && static::intVal($telatMenit) > 0)) {
                // Baris PENDING_VERIFICATION yang punya telat_menit tetap
                // berdenda telat: sebelumnya hanya status 'LATE' yang
                // dihitung, jadi mengoreksi jam PULANG saja menghapus denda
                // masuknya tanpa pernah memulihkan status masuknya.
                $calcIn = $this->calculateProgressivePenalty($telatMenit, $absenSet, 'Telat Masuk');
                $masukPoints = -1 * $calcIn['points'];
                $masukDenda = $calcIn['denda'];
                $masukKeteranganDenda = $calcIn['keterangan'];
            } elseif ($statusMasuk === 'ONTIME' && static::intVal($att->datang_awal_menit ?? 0) > 0) {
                // Porsi datang awal ikut dipertahankan: dulu koreksi jam
                // pulang menghapus reward datang awal guru.
                $masukPoints = $this->calculateProgressiveRewardPoints(static::intVal($att->datang_awal_menit), $absenSet);
            }

            $updateData['points'] = $this->terapkanPenaltiLupaPulang(
                $masukPoints + $pulangPoints,
                $att,
                AttendancePolicy::pickTime($updateData['jam_pulang'] ?? ($att->jam_pulang ?? null)),
                Schema::hasColumn('absensi_harian', 'pulang_tidak_tercatat'),
                $updateData
            );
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
                (int) date('n', (strtotime(static::strVal($tgl)) ?: time())),
                (int) date('Y', (strtotime(static::strVal($tgl)) ?: time())),
                $dibayarCache
            );
            $dendaLama = static::floatVal($att->denda ?? 0);
            if ($dibayarBulan > 0 && static::floatVal($updateData['denda']) < $dendaLama) {
                unset($updateData['denda'], $updateData['keterangan_denda']);
            }
        }

        DB::beginTransaction();

        try {
            // Tegakkan cap denda bulanan DI DALAM transaksi dengan lock agar
            // dua approval paralel tidak sama-sama lolos batas (sebelumnya
            // dihitung sebelum transBegin sehingga FOR UPDATE tak berpengaruh).
            if (isset($updateData['denda']) && static::floatVal($updateData['denda']) > 0 && isset($absenSet)) {
                $capService = new AttendancePenaltyService;
                $capped = $capService->applyMonthlyCap(
                    static::intVal($correction->user_id ?? 0),
                    substr(static::strVal($tgl), 0, 10),
                    static::floatVal($updateData['denda']),
                    $absenSet,
                    static::intVal($correction->attendance_id),
                    true
                );
                if ($capped['capped']) {
                    $updateData['denda'] = $capped['total'];
                    $updateData['keterangan_denda'] = trim((static::strVal($updateData['keterangan_denda'] ?? null)).' (dibatasi cap bulanan Rp '.number_format(static::floatVal($capped['total']), 0, ',', '.').')');
                }
            }
            $this->attendanceModel->where('id', $correction->attendance_id)->update($updateData);
            // Sync poin sekali setelah update selesai
            (new PoinHistoryModel)->syncAttendancePoint($correction->attendance_id);

            // Transisi status atomik: gagal bila admin lain sudah memproses duluan
            $affected = $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'approved',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
            ]);

            if ($affected !== 1) {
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
                    $affected = $db->table('absensi_koreksi')->where('id', $sib->id)->where('status', 'pending')->update([
                        'status' => 'rejected',
                        'processed_by' => $this->getUserId(),
                        'processed_at' => date('Y-m-d H:i:s'),
                        'admin_note' => 'Otomatis ditolak: sudah digantikan koreksi lain yang disetujui',
                    ]);
                    if ($affected === 1) {
                        $staleCount++;
                    }
                }
            } catch (\Throwable $ex) {
                Log::error('Sibling koreksi cleanup: '.$ex->getMessage());
            }

            // AUDIT LOG di dalam transaksi yang sama: koreksi adalah aksi
            // finansial (mengubah denda), jadi kegagalan menulis audit
            // wajib membatalkan koreksi — bukan commit tanpa jejak.
            (new AuditLogModel)->log(
                'absensi_harian',
                $correction->attendance_id,
                'UPDATE',
                $correction->user_id,
                $this->getUserId(),
                [$correction->field_name => $correction->old_value],
                $updateData,
                'Koreksi Disetujui: '.$correction->field_name.' -> '.$correction->new_value
            );

            DB::commit();

            // Evaluasi dan sinkronisasi pembatalan surat teguran jika hari alpha gugur
            try {
                $penaltySvc = new AttendancePenaltyService;
                $tglCorr = $tgl;
                $blnCorr = (int) date('n', (strtotime(static::strVal($tglCorr)) ?: time()));
                $thnCorr = (int) date('Y', (strtotime(static::strVal($tglCorr)) ?: time()));
                $penaltySvc->syncSuratTeguranOnAttendanceChange(static::intVal($correction->user_id ?? 0), $blnCorr, $thnCorr, $absenSet ?? null);
            } catch (\Throwable $ex) {
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve Koreksi Error: '.$e->getMessage());

            return $this->respond(false, 'Gagal menyetujui koreksi — periksa log aplikasi.', null, null, 500);
        }

        // Audit log koreksi sudah ditulis di dalam transaksi di atas.

        // Notifikasi ke guru + grup. Best-effort, setelah transaksi selesai.
        try {
            $notif = new NotificationService;
            $corrUserId = static::intVal($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $tgl;
            $notif->notifyKoreksiApproved(
                $namaGuru,
                date('d/m/Y', (strtotime(static::strVal($tglKoreksi)) ?: time())),
                $notif->koreksiFieldLabel(static::strVal($correction->field_name ?? '')),
                $notif->normalizeKoreksiValue(static::strVal($correction->old_value ?? '')),
                $notif->normalizeKoreksiValue(static::strVal($correction->new_value ?? '')),
                $corrUserId,
                static::strVal($this->request->input('note') ?? '')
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
    public function rejectKoreksi(int $id): mixed
    {
        if (! $this->isAdmin()) {
            return $this->respond(false, 'Akses ditolak', null, null, 403);
        }

        $id = static::intVal($id);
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

        $note = trim(static::strVal($this->request->input('note') ?? ''));
        if (mb_strlen(static::strVal($note)) > 500) {
            $note = mb_substr($note, 0, 500);
        }

        $db = DB::connection();
        DB::beginTransaction();

        try {
            $affected = $correctionModel->where('id', $id)->where('status', 'pending')->update([
                'status' => 'rejected',
                'processed_by' => $this->getUserId(),
                'processed_at' => date('Y-m-d H:i:s'),
                'admin_note' => $note,
            ]);

            if ($affected !== 1) {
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
            $corrUserId = static::intVal($correction->user_id ?? 0);
            $guruRow = $db->table('master_guru')->select('nama_guru')->where('id_user', $corrUserId)->first();
            $namaGuru = $guruRow->nama_guru ?? 'Guru';
            $tglKoreksi = $correction->old_value
                && preg_match('/(\d{4}-\d{2}-\d{2})/', static::strVal($correction->old_value), $m) === 1
                ? date('d/m/Y', (strtotime(static::strVal($m[1])) ?: time()))
                : date('d/m/Y');
            $notif->notifyKoreksiRejected(
                $namaGuru,
                $tglKoreksi,
                $notif->koreksiFieldLabel(static::strVal($correction->field_name ?? '')),
                $corrUserId,
                $note
            );
        } catch (\Throwable $ex) {
            Log::error('Notifikasi koreksi ditolak gagal: '.$ex->getMessage());
        }

        return $this->respond(true, 'Koreksi ditolak');
    }
}
