<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\AttendanceSettingModel;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Hitung ulang status check-in/checkout dari state yang sudah ada.
 */
trait RecalculatePresensiHelpers
{
    use AttendancePenaltyHelpers;

    /** @param array<string, mixed> $update */
    private function recalculateCheckin(Connection $db, ?object $setting, string $tanggal, string $jamMasuk, int $userId, array &$update): void
    {
        $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
        $jamMasukBatas = $sched['jam_masuk'];
        $graceMins = (int) ($sched['grace_menit'] ?? ($setting->grace_period ?? 15));

        $hit = AttendancePolicy::telat($tanggal, static::strVal($jamMasuk), [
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

    /** @param array<string, mixed> $update */
    private function recalculateCheckout(Connection $db, ?object $setting, string $tanggal, string $jamPulang, int $userId, array &$update, mixed $existing): void
    {
        if (! is_object($existing)) {
            $existing = (object) [];
        }
        $dayOfWeek = date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwal = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwal = $db->table('absensi_jadwal_kerja')->where('hari', $dayOfWeek)->first();
        }
        // Jadwal efektif: shift per guru → jadwal harian → setting
        $shiftModel = new ShiftModel;
        $sched = $shiftModel->getScheduleForUser(static::intVal($userId), static::intVal($dayOfWeek), $jadwal, $setting);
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
            // Izin pulang awal pending/approved menahan penalti: porsi
            // pulang awalnya 0 bila ditahan.
            $earlyPoints = 0;
            $earlyDenda = 0;
            $keteranganDendaUpdate = null;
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
                $this->recalculateCheckin($db, $setting, $tanggal, date('H:i:s', (strtotime(static::strVal($effJamMasuk)) ?: time())), $userId, $tmpMasuk);
                foreach (['status_masuk', 'telat_menit', 'datang_awal_menit'] as $kMasuk) {
                    if (array_key_exists($kMasuk, $tmpMasuk)) {
                        $update[$kMasuk] = $tmpMasuk[$kMasuk];
                    }
                }
                $basePoints = static::intVal($tmpMasuk['points'] ?? 0);
                $baseDenda = static::floatVal($tmpMasuk['denda'] ?? 0);
                $baseKet = $tmpMasuk['keterangan_denda'] ?? null;
                $update['points'] = $basePoints + $earlyPoints;
                $update['denda'] = $baseDenda + $earlyDenda;
                $update['keterangan_denda'] = $baseKet ? static::strVal($baseKet).'; '.$keteranganDendaUpdate : $keteranganDendaUpdate;
            } else {
                // Tanpa info jam masuk: pertahankan perilaku lama (akumulasi).
                $existingPoints = isset($update['points']) ? static::intVal($update['points']) : static::intVal($existing->points ?? 0);
                $update['points'] = $existingPoints + $earlyPoints;
                $existingDenda = isset($update['denda']) ? static::floatVal($update['denda']) : static::floatVal($existing->denda ?? 0);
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
                    $existingPoints = isset($update['points']) ? static::intVal($update['points']) : static::intVal($existing->points ?? 0);
                    $update['points'] = $existingPoints + $rewardPoints;
                }
            }
        }

        $update = $this->clearIzinPulangPendingYatim($update, $existing);
    }

    /** @return array{date: string, total_checked: int, updated: int, denda_dipertahankan?: int, lewati_rusak?: int, error?: string} */
    public function doRecalculateDate(string $date): array
    {
        $db = DB::connection();
        $settingModel = new AttendanceSettingModel;
        $setting = $settingModel->first();

        $dayOfWeek = (int) date('N', (strtotime(static::strVal($date)) ?: time()));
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
                $currentStatus = strtoupper(static::strVal($r->status_masuk ?? ''));
                $currentPulang = strtoupper(static::strVal($r->status_pulang ?? ''));
                $isWfhRow = (! empty($r->is_wfh) && static::intVal($r->is_wfh) === 1) || $currentStatus === 'WFH' || $currentPulang === 'WFH';
                $isDinasRow = strpos($currentStatus, 'DINAS') === 0 || strpos($currentPulang, 'DINAS') === 0;
                $isLeaveRow = in_array($currentStatus, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH', 'PENDING_VERIFICATION'], true)
                    || in_array($currentPulang, ['DINAS_APPROVED', 'DINAS_PENDING', 'DINAS_REJECTED', 'DINAS', 'DINAS_OUT', 'IJIN', 'IZIN', 'SAKIT', 'CUTI', 'WFH', 'PENDING_VERIFICATION'], true);
                if ($isWfhRow || $isLeaveRow || in_array($currentStatus, ['ALPHA', 'ALPA'], true)) {
                    if ($isDinasRow && static::floatVal($r->denda ?? 0) > 0) {
                        // Nol-kan denda dinas hanya bila bulan itu belum ada
                        // pembayaran; kalau sudah, menol-kannya membuka kredit
                        // hantu di ledger sisa denda (lihat guard di bawah).
                        $dibayarDinas = $this->totalDibayarBulan(
                            static::intVal($r->user_id),
                            (int) date('n', (strtotime(static::strVal($date)) ?: time())),
                            (int) date('Y', (strtotime(static::strVal($date)) ?: time())),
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

                $sched = $shiftModel->getScheduleForUser(static::intVal($r->user_id), $dayOfWeek, $jadwal, $setting);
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
                $hit = AttendancePolicy::telat($date, $jamMasukTs ?? static::strVal($r->jam_masuk), [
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
                $capped = $penaltySvc->applyMonthlyCap(static::intVal($r->user_id), $date, $rawDenda, $setting, static::intVal($r->id), true);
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
                    static::intVal($r->user_id),
                    (int) date('n', (strtotime(static::strVal($date)) ?: time())),
                    (int) date('Y', (strtotime(static::strVal($date)) ?: time())),
                    $dibayarCache
                );
                if ($dibayarBulan > 0 && $effectiveDenda < static::floatVal($r->denda ?? 0)) {
                    unset($update['denda'], $update['keterangan_denda']);
                    $dipertahankan++;
                } else {
                    $update['denda'] = $effectiveDenda;
                }

                $update = $this->clearIzinPulangPendingYatim($update, $r, $punyaIzinPulang);
                $db->table('absensi_harian')->where('id', $r->id)->update($update);
                // Ledger poin mengikuti points baris yang baru ditulis ulang —
                // tanpa sync ini saldo guru basi sampai ada edit manual.
                (new PoinHistoryModel)->syncAttendancePoint(static::intVal($r->id));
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
     * Manual Attendance Page
     */
}
