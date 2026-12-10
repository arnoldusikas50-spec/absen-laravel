<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\AttendanceModel;
use App\Models\AuditLogModel;
use App\Models\PoinHistoryModel;
use App\Services\AttendancePenaltyService;
use App\Services\NotificationService;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper checkout bersama jalur check-out manual/face dan QR. Memakai AttendancePenaltyHelpers untuk kalkulasi.
 */
trait CheckoutHelpers
{
    /**
     * Notifikasi denda pulang awal (hanya porsi baru hari ini, best-effort).
     * Dipakai jalur check-out face maupun QR agar efek sampingnya sama.
     */
    private function notifyEarlyCheckoutDenda(
        int $userId,
        int $idGuru,
        bool $isDinas,
        bool $isWfh,
        string $statusPulang,
        int $pulangCepatMenit,
        float $totalDenda,
        float $existingDenda,
        string $namaGuru = ''
    ): void {
        if ($isDinas || $isWfh || $statusPulang !== 'EARLY') {
            return;
        }
        $dendaBaru = $totalDenda - $existingDenda;
        if ($dendaBaru <= 0) {
            return;
        }

        if ($namaGuru === '') {
            try {
                $db = DB::connection();
                if ($idGuru > 0) {
                    $row = $db->table('master_guru')->select('nama_guru')->where('id_guru', $idGuru)->first();
                    $namaGuru = trim(static::strVal($row->nama_guru ?? ''));
                }
                if ($namaGuru === '') {
                    $row = $db->table('users')->select('first_name', 'last_name')->where('id', $userId)->first();
                    $namaGuru = trim((static::strVal($row->first_name ?? '')).' '.(static::strVal($row->last_name ?? '')));
                }
            } catch (\Throwable $e) {
                $namaGuru = '';
            }
        }

        try {
            (new NotificationService)->notifyDenda(
                $namaGuru !== '' ? $namaGuru : ('User '.$userId),
                $dendaBaru,
                'Pulang Awal '.$pulangCepatMenit.' menit',
                $userId
            );
        } catch (\Throwable $e) {
            Log::error('Notifikasi denda pulang awal gagal: '.$e->getMessage());
        }
    }

    /**
     * Sesi jadwal hari ini yang menahan absen pulang.
     *
     * Aturan aslinya ada di WajibJurnalPulangService agar scanner kiosk menilai
     * hal yang sama; di sini hanya dibacakan dengan $setting milik jalur guru.
     *
     * @return array<int, \stdClass>
     */
    private function getSessionsBlockingCheckout(
        int $idGuru,
        string $checkOutDate,
        int $dayOfWeek,
        string $now,
        ?object $setting
    ): array {
        return WajibJurnalPulangService::sesiYangMenahan(
            $idGuru,
            $checkOutDate,
            $setting,
            $now,
            $dayOfWeek
        );
    }

    /**
     * Pesan + payload sesi yang menghalangi absen pulang.
     *
     * Pada mode ketat, nama guru piket penanggung jawab validasi ikut disebut
     * agar guru tahu harus minta persetujuan ke siapa.
     *
     * @param  array<int, \stdClass>  $sesiKurang
     * @return array{message:string,data:array<string, mixed>}
     */
    private function formatBlockingSessions(array $sesiKurang, ?object $setting = null, string $tanggal = ''): array
    {
        $petugas = WajibJurnalPulangService::butuhValidasi($setting)
            ? WajibJurnalPulangService::petugasValidasi($tanggal)
            : [];

        return WajibJurnalPulangService::pesanLengkap($sesiKurang, $petugas);
    }

    /**
     * Hitung status/poin/denda lalu tulis jam_pulang secara idempoten.
     * Dipakai jalur face dan QR agar aturan pulang tidak bercabang.
     *
     * @return array{ok:bool,message:string,status_pulang:string,pulang_cepat_menit:int,total_denda:float,existing_denda:float,izin_pulang_pending:bool}
     */
    private function storeCheckout(
        int $userId,
        \stdClass|AttendanceModel $todayAttendance,
        string $checkOutDate,
        string $recordedTime,
        string $jamPulangLimit,
        bool $isWfh,
        bool $isDinas,
        float $lat,
        float $lng,
        ?int $lokasiId,
        float|int|null $validDistance,
        ?string $fotoPath,
        float $accuracy,
        int $isMockLocation,
        ?string $keterangan,
        object $setting,
        string $auditNote,
        bool $izinPulangAwal = false
    ): array {
        $db = DB::connection();

        $threshold = strtotime($checkOutDate.' '.$jamPulangLimit);
        $checkTime = strtotime(static::strVal($recordedTime));

        $earlyPoints = 0;
        $earlyDenda = 0;
        $rewardPointsOut = 0;
        $pulangAkhirMenit = 0;
        $pulangCepatMenit = 0;
        $keteranganDendaUpdate = null;
        $izinPulangPending = false;

        if ($isDinas) {
            // Dinas: tidak dinilai cepat/lamban, status mengikuti check-in.
            $statusPulang = ($todayAttendance->status_masuk === 'DINAS_APPROVED') ? 'DINAS_APPROVED' : 'DINAS_OUT';
        } elseif ($checkTime < $threshold) {
            // Pulang cepat kini dihitung terhadap batas pulang yang berlaku
            // termasuk WFH (wfh_selesai). Sebelumnya WFH dipaksa
            // pulangCepatMenit=0 berapa pun waktunya sehingga kepulangan
            // sebelum jadwal tak pernah tercatat. Status 'WFH' dipertahankan
            // agar laporan tidak berubah, dan denda tetap hanya untuk
            // kepulangan cepat non-WFH (kebijakan lama tidak diubah).
            $pulangCepatMenit = (int) ceil(($threshold - $checkTime) / 60);
            if ($isWfh) {
                $statusPulang = 'WFH';
            } else {
                $statusPulang = 'EARLY';
                if ($izinPulangAwal) {
                    // Izin pulang awal (sakit/berhalangan): alasan self-declared
                    // belum tentu sah, jadi penalti TIDAK langsung dibebaskan —
                    // dicatat 'pending' dan baru diputuskan admin
                    // (approveIzinPulang / rejectIzinPulang). Sampai diputuskan,
                    // semua jalur hitung ulang juga menahan denda untuk status
                    // pending/approved (lihat guard izin_pulang_status).
                    $izinPulangPending = true;
                } else {
                    $calc = $this->calculateProgressivePenalty($pulangCepatMenit, $setting, 'Pulang Awal');
                    $earlyPoints = -1 * $calc['points'];
                    $earlyDenda = $calc['denda'];
                    $keteranganDendaUpdate = $calc['keterangan'];
                }
            }
        } else {
            $statusPulang = $isWfh ? 'WFH' : 'ONTIME';
            // Lembur dihitung 1 jam (60 menit) setelah jam batas kepulangan
            $diffMinutes = (int) floor(($checkTime - $threshold) / 60);
            if ($diffMinutes >= 60) {
                $pulangAkhirMenit = $diffMinutes - 60;
                $rewardPointsOut = $this->calculateProgressiveRewardPoints($pulangAkhirMenit, $setting);
            }
        }

        // Accumulate with existing check-in points
        $existingPoints = static::intVal($todayAttendance->points ?? 0);
        $totalPoints = $isDinas ? $existingPoints : ($existingPoints + $earlyPoints + $rewardPointsOut);

        // Accumulate with existing denda (Dinas never gets charged denda)
        $existingDenda = static::floatVal($todayAttendance->denda ?? 0);
        $totalDenda = $isDinas ? 0 : ($existingDenda + $earlyDenda);

        // Update keterangan denda
        $existingKeterangan = $isDinas ? null : ($todayAttendance->keterangan_denda ?? null);
        if ($keteranganDendaUpdate) {
            if ($existingKeterangan) {
                $existingKeterangan .= '; '.$keteranganDendaUpdate;
            } else {
                $existingKeterangan = $keteranganDendaUpdate;
            }
        }

        // Tegakkan cap denda bulanan pada total check-out (existing + baru).
        // Baris ini dikecualikan dari penjumlahan agar tidak dihitung ganda.
        // Seluruh baca-cap + tulis dibungkus transaksi agar dua check-out
        // paralel tidak sama-sama lolos cap.
        DB::beginTransaction();
        try {
            if (! $isDinas && $totalDenda > 0) {
                $penaltyService = new AttendancePenaltyService;
                $capped = $penaltyService->applyMonthlyCap($userId, $checkOutDate, static::floatVal($totalDenda), $setting, static::intVal($todayAttendance->id), true);
                if ($capped['capped']) {
                    $totalDenda = $capped['total'];
                    $capNote = '(dibatasi cap bulanan Rp '.number_format($totalDenda, 0, ',', '.').')';
                    $existingKeterangan = $existingKeterangan ? $existingKeterangan.' '.$capNote : $capNote;
                }
            }

            // Jangan hapus alasan/keterangan dari check-in (izin, dinas,
            // WFH) saat absen pulang tidak membawa keterangan baru.
            $ketLama = trim(static::strVal($todayAttendance->keterangan ?? ''));
            $ketBaru = trim(static::strVal($keterangan ?? ''));
            $keteranganFinal = ($ketBaru === '') ? ($ketLama !== '' ? $ketLama : null)
                : ($ketLama !== '' && strpos($ketLama, $ketBaru) === false ? $ketLama.' | Pulang: '.$ketBaru : $ketBaru);

            $updateData = [
                'jam_pulang' => $recordedTime,
                'lat_pulang' => $lat,
                'lng_pulang' => $lng,
                'lokasi_pulang_id' => $lokasiId,
                'jarak_pulang' => (int) round($validDistance === null ? 0 : $validDistance),
                'foto_pulang' => $fotoPath,
                'status_pulang' => $statusPulang,
                'pulang_cepat_menit' => $pulangCepatMenit,
                'points' => $totalPoints,
                'denda' => $totalDenda,
                'keterangan_denda' => $existingKeterangan,
                'keterangan' => $keteranganFinal,
            ];

            if (Schema::hasColumn('absensi_harian', 'pulang_akhir_menit')) {
                $updateData['pulang_akhir_menit'] = $pulangAkhirMenit;
            }
            if (Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
                // Hanya klaim yang benar-benar pulang awal yang menjadi
                // 'pending'; checkout tepat waktu/waktu melewati batas
                // membersihkan sisa flag agar tidak ada pengajuan yatim.
                $updateData['izin_pulang_status'] = $izinPulangPending ? 'pending' : null;
                $updateData['izin_pulang_keterangan'] = $izinPulangPending
                    ? mb_substr(trim(static::strVal($keterangan ?? '')), 0, 500)
                    : null;
                $updateData['izin_pulang_decided_at'] = null;
            }
            if (Schema::hasColumn('absensi_harian', 'gps_accuracy')) {
                $updateData['gps_accuracy'] = $accuracy > 0 ? $accuracy : null;
            }
            if (Schema::hasColumn('absensi_harian', 'is_mock_location')) {
                $updateData['is_mock_location'] = $isMockLocation;
            }

            // Idempoten + anti race: hanya update bila jam_pulang masih NULL.
            // Request paralel/retry kedua akan mendapat affectedRows=0 → "sudah absen pulang",
            // sehingga poin/denda tidak terakumulasi ganda.
            $checkoutBuilder = $db->table('absensi_harian');
            $checkoutBuilder->where('id', $todayAttendance->id);
            $checkoutBuilder->whereNull('jam_pulang');
            $terupdate = $checkoutBuilder->update($updateData);
            if ($terupdate === 0) {
                DB::rollBack();

                return ['ok' => false, 'message' => 'Anda sudah absen pulang', 'status_pulang' => '', 'pulang_cepat_menit' => 0, 'total_denda' => 0.0, 'existing_denda' => 0.0, 'izin_pulang_pending' => false];
            }
            DB::commit();
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $e2) {
            }
            throw $e;
        }

        // AUDIT LOG
        try {
            $auditModel = new AuditLogModel;
            $auditModel->log(
                'absensi_harian',
                $todayAttendance->id,
                'UPDATE',
                $userId,
                $userId,
                $todayAttendance,
                $updateData,
                $auditNote
            );
        } catch (\Throwable $ex) {
            Log::error('Failed to create audit log: '.$ex->getMessage());
        }

        // POIN HISTORY: Sync checkout delta to poin_history ledger (skip WFH)
        if (! $isDinas && ! $isWfh) {
            try {
                (new PoinHistoryModel)->syncAttendancePoint($todayAttendance->id);
            } catch (\Throwable $ex) {
                Log::error('Sync poin check-out gagal: '.$ex->getMessage());
            }
        }

        return [
            'ok' => true,
            'message' => '',
            'status_pulang' => $statusPulang,
            'pulang_cepat_menit' => static::intVal($pulangCepatMenit),
            'total_denda' => static::floatVal($totalDenda),
            'existing_denda' => $existingDenda,
            'izin_pulang_pending' => $izinPulangPending,
        ];
    }

    private function getRandomMotivation(): string
    {
        $quotes = [
            'Waktu adalah aset berharga. Mari hargai dengan ketepatan waktu.',
            'Ketepatan waktu mencerminkan profesionalisme dan dedikasi Anda.',
            'Menjadi teladan bagi siswa dimulai dari hal kecil seperti tepat waktu.',
            'Jangan menyerah, esok adalah kesempatan untuk lebih disiplin!',
            'Keterlambatan bukan kegagalan, tapi pengingat untuk memperbaiki diri.',
            'Satu menit sangat berharga. Mari manfaatkan setiap detik untuk pendidikan.',
            'Disiplin adalah jembatan antara tujuan dan pencapaian. Semangat!',
            'Guru yang disiplin akan melahirkan murid yang berkarakter kuat.',
        ];

        return $quotes[array_rand($quotes)];
    }
}
