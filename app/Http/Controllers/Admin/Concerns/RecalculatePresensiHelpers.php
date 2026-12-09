<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\ShiftModel;
use App\Services\AttendancePolicy;
use Illuminate\Support\Facades\Schema;

/**
 * Hitung ulang status check-in/checkout dari state yang sudah ada.
 */
trait RecalculatePresensiHelpers
{
    use AttendancePenaltyHelpers;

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
}
