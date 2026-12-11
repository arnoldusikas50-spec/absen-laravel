<?php

namespace App\Services;

use App\Models\PoinHistoryModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatat absensi guru yang dipakai semua kanal (face, QR guru, kiosk,
 * NFC): satu tempat untuk menghitung status/poin/denda check-in &
 * check-out, menegakkan cap bulanan terkunci, menulis absensi_harian,
 * dan menyinkronkan ledger poin_history.
 *
 * Rumus murni ada di AttendancePenaltyService + AttendancePolicy; kelas
 * ini yang mengorkestrasi agar kanal mana pun tidak lagi merakit
 * poin/denda versinya sendiri (yang dulu membuat NFC memakai tarif flat
 * positif dan kiosk melewatkan pengecualian DINAS/WFH).
 */
class AttendanceRecorder
{
    /**
     * Hitung hasil check-in dari waktu & jadwal efektif.
     *
     * @param  array{jam_masuk?: string, grace_menit?: int|string|null}|null  $jadwalOverride  Jadwal hasil resolusi pemanggil (shift/jadwal/setting); kosong = AttendancePolicy::jadwalGuru().
     * @return array{status_masuk: string, telat_menit: int, datang_awal_menit: int, points: int, denda: float, keterangan_denda: string|null}
     */
    public function computeCheckin(int $userId, string $tgl, string $waktu, ?object $setting, ?array $jadwalOverride = null): array
    {
        $jadwal = $jadwalOverride ?? AttendancePolicy::jadwalGuru($userId, $tgl);
        $hit = AttendancePolicy::telat($tgl, $waktu, [
            'jam_masuk' => $jadwal['jam_masuk'] ?? AttendancePolicy::DEFAULT_JAM_MASUK,
            'grace_menit' => (int) ($jadwal['grace_menit'] ?? AttendancePolicy::graceGlobal()),
        ]);

        $penaltySvc = new AttendancePenaltyService;
        $points = 0;
        $denda = 0.0;
        $keteranganDenda = null;

        if ((int) $hit['datang_awal_menit'] > 0) {
            $points += $penaltySvc->calculateReward((int) $hit['datang_awal_menit'], $setting);
        }
        if ($hit['status'] === 'LATE') {
            $calc = $penaltySvc->calculatePenalty((int) $hit['telat_menit'], $setting, 'Telat Masuk');
            $points = -1 * (int) $calc['points'];
            $denda = (float) $calc['denda'];
            $keteranganDenda = $calc['keterangan'];
        }

        return [
            'status_masuk' => $hit['status'],
            'telat_menit' => (int) $hit['telat_menit'],
            'datang_awal_menit' => (int) $hit['datang_awal_menit'],
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
        ];
    }

    /**
     * Hitung porsi pulang (status, menit, delta poin/denda) dari baris
     * absensi yang sudah ada. Aturan yang ditegakkan di satu tempat:
     *  - DINAS* tidak dinilai: status mengikuti check-in, delta 0, menit 0.
     *  - WFH mencatat pulang cepat/akhir tetapi delta 0 (netral poin).
     *  - Klaim izin pulang awal (argumen $izinPulangAwalClaim atau status
     *    tersimpan pending/approved) menahan penalti; untuk klaim baru
     *    flag izin_pulang_pending = true agar pemanggil mencatatnya.
     *  - Waktu/jadwal tidak terbaca diperlakukan tepat waktu tanpa delta,
     *    bukan selisih epoch.
     *
     * @return array{status_pulang: string, pulang_cepat_menit: int, pulang_akhir_menit: int, points_delta: int, denda_delta: float, keterangan_baru: string|null, izin_pulang_pending: bool, is_dinas: bool, is_wfh: bool}
     */
    public function computeCheckout(object $existing, string $tgl, string $jam, ?object $setting, ?string $jamPulangLimit = null, bool $izinPulangAwalClaim = false, ?bool $forceWfh = null, ?bool $forceDinas = null): array
    {
        $statusMasuk = strtoupper(trim((string) ($existing->status_masuk ?? '')));
        $statusPulangExisting = strtoupper(trim((string) ($existing->status_pulang ?? '')));
        $isDinas = $forceDinas ?? (strpos($statusMasuk, 'DINAS') === 0 || strpos($statusPulangExisting, 'DINAS') === 0);
        $isWfh = $forceWfh ?? ((! empty($existing->is_wfh) && (int) $existing->is_wfh === 1) || $statusMasuk === 'WFH' || $statusPulangExisting === 'WFH');
        $izinMenahan = $izinPulangAwalClaim
            || in_array(strtolower(trim((string) ($existing->izin_pulang_status ?? ''))), ['pending', 'approved'], true);

        // Normalkan jam: pemanggil boleh mengirim 'H:i:s' maupun datetime
        // penuh 'Y-m-d H:i:s' — pickTime() mengekstrak bagian waktunya.
        $jam = AttendancePolicy::pickTime($jam) ?? $jam;

        $penaltySvc = new AttendancePenaltyService;

        if ($isDinas) {
            return [
                'status_pulang' => $statusMasuk === 'DINAS_APPROVED' ? 'DINAS_APPROVED' : 'DINAS_OUT',
                'pulang_cepat_menit' => 0,
                'pulang_akhir_menit' => 0,
                'points_delta' => 0,
                'denda_delta' => 0.0,
                'keterangan_baru' => null,
                'izin_pulang_pending' => false,
                'is_dinas' => true,
                'is_wfh' => $isWfh,
            ];
        }

        if ($jamPulangLimit === null || $jamPulangLimit === '') {
            $jadwal = AttendancePolicy::jadwalGuru((int) ($existing->user_id ?? 0), $tgl);
            $jamPulangLimit = AttendancePolicy::pickTime($jadwal['jam_pulang'] ?? null) ?? AttendancePolicy::DEFAULT_JAM_PULANG;
        }

        $pulang = $penaltySvc->calcStatusPulang($tgl.' '.$jam, $tgl, $jamPulangLimit);
        $pulangCepat = (int) $pulang['pulang_cepat_menit'];
        $pulangAkhir = (int) $pulang['pulang_akhir_menit'];

        $pointsDelta = 0;
        $dendaDelta = 0.0;
        $keteranganBaru = null;
        $izinPending = false;

        if ($pulangCepat > 0) {
            if ($izinPulangAwalClaim && ! $isWfh) {
                $izinPending = true;
            } elseif (! $isWfh && ! $izinMenahan) {
                $calc = $penaltySvc->calculatePenalty($pulangCepat, $setting, 'Pulang Awal');
                $pointsDelta = -1 * (int) $calc['points'];
                $dendaDelta = (float) $calc['denda'];
                $keteranganBaru = $calc['keterangan'];
            }
        } elseif ($pulangAkhir > 0 && ! $isWfh) {
            $pointsDelta = $penaltySvc->calculateReward($pulangAkhir, $setting);
        }

        return [
            'status_pulang' => $isWfh ? 'WFH' : $pulang['status'],
            'pulang_cepat_menit' => $pulangCepat,
            'pulang_akhir_menit' => $pulangAkhir,
            'points_delta' => $pointsDelta,
            'denda_delta' => $dendaDelta,
            'keterangan_baru' => $keteranganBaru,
            'izin_pulang_pending' => $izinPending,
            'is_dinas' => false,
            'is_wfh' => $isWfh,
        ];
    }

    /**
     * Tulis check-in (insert baru atau update baris existing) dengan cap
     * bulanan terkunci di dalam transaksi, lalu sinkronkan ledger harian.
     *
     * @param  array<string, mixed>  $input  Kunci wajib: user_id, tgl, jam_masuk (datetime), status_masuk, points, denda, keterangan_denda. Pilihan: id_guru, telat_menit, datang_awal_menit, existing_id, setting, fields (kolom kanal: lokasi, foto, device, dsb).
     * @return array{id: int, points: int, denda: float, keterangan_denda: string|null, capped: bool}
     */
    public function recordCheckin(array $input): array
    {
        $userId = (int) ($input['user_id'] ?? 0);
        $tgl = (string) ($input['tgl'] ?? '');
        $setting = $input['setting'] ?? null;
        $existingId = (int) ($input['existing_id'] ?? 0);
        $denda = (float) ($input['denda'] ?? 0);
        $keteranganDenda = $input['keterangan_denda'] ?? null;
        $capped = false;

        DB::beginTransaction();
        try {
            if ($denda > 0) {
                $hasilCap = (new AttendancePenaltyService)->applyMonthlyCap($userId, $tgl, $denda, $setting, $existingId ?: null, true);
                $capped = (bool) $hasilCap['capped'];
                if ($capped) {
                    $denda = (float) $hasilCap['total'];
                    $keteranganDenda = trim((string) ($keteranganDenda ?? '').' '.AttendancePenaltyService::catatanCap((float) ($setting->max_denda_bulan ?? 0)));
                }
            }

            $row = array_merge([
                'user_id' => $userId,
                'id_guru' => (int) ($input['id_guru'] ?? 0),
                'tgl' => $tgl,
                'jam_masuk' => $input['jam_masuk'] ?? null,
                'status_masuk' => $input['status_masuk'] ?? 'ONTIME',
                'telat_menit' => (int) ($input['telat_menit'] ?? 0),
                'datang_awal_menit' => (int) ($input['datang_awal_menit'] ?? 0),
                'points' => (int) ($input['points'] ?? 0),
                'denda' => $denda,
                'keterangan_denda' => $keteranganDenda,
            ], is_array($input['fields'] ?? null) ? $input['fields'] : []);
            $row = $this->onlyExistingColumns($row);

            if ($existingId > 0) {
                if (! DB::table('absensi_harian')->where('id', $existingId)->exists()) {
                    throw new \RuntimeException('Baris absensi existing #'.$existingId.' tidak ditemukan saat check-in.');
                }
                DB::table('absensi_harian')->where('id', $existingId)->update($row);
                $id = $existingId;
            } else {
                if (isset($row['created_at']) || Schema::hasColumn('absensi_harian', 'created_at')) {
                    $row['created_at'] = $row['created_at'] ?? now();
                }
                $id = (int) DB::table('absensi_harian')->insertGetId($row);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        (new PoinHistoryModel)->syncAttendancePoint($id);

        return [
            'id' => $id,
            'points' => (int) ($input['points'] ?? 0),
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'capped' => $capped,
        ];
    }

    /**
     * Tulis check-out: hitung porsi pulang (bila computed belum diberikan),
     * jumlahkan ke baris existing, tegakkan cap terkunci, tulis hanya bila
     * jam_pulang masih kosong (idempoten terhadap scan paralel), lalu
     * sinkronkan ledger harian.
     *
     * @param  array<string, mixed>  $input  Kunci wajib: existing (object), tgl, jam (H:i:s), jam_pulang (datetime). Pilihan: setting, jam_pulang_limit, izin_pulang_awal (bool klaim), computed, fields, sync (default true).
     * @return array{ok: bool, computed: array<string, mixed>, points: int, denda: float}
     */
    public function recordCheckout(array $input): array
    {
        /** @var object $existing */
        $existing = $input['existing'];
        $userId = (int) ($input['user_id'] ?? $existing->user_id ?? 0);
        $tgl = (string) ($input['tgl'] ?? '');
        $setting = $input['setting'] ?? null;

        $computed = is_array($input['computed'] ?? null)
            ? $input['computed']
            : $this->computeCheckout(
                $existing,
                $tgl,
                (string) ($input['jam'] ?? ''),
                $setting,
                $input['jam_pulang_limit'] ?? null,
                (bool) ($input['izin_pulang_awal'] ?? false),
                $input['is_wfh'] ?? null,
                $input['is_dinas'] ?? null,
            );

        $isDinas = (bool) ($computed['is_dinas'] ?? false);
        $totalPoints = $isDinas
            ? (int) ($existing->points ?? 0)
            : (int) ($existing->points ?? 0) + (int) ($computed['points_delta'] ?? 0);
        $totalDenda = $isDinas
            ? (float) ($existing->denda ?? 0)
            : (float) ($existing->denda ?? 0) + (float) ($computed['denda_delta'] ?? 0);

        $keterangan = trim((string) ($existing->keterangan_denda ?? ''));
        if (! empty($computed['keterangan_baru'])) {
            $keterangan = $keterangan === '' ? (string) $computed['keterangan_baru'] : $keterangan.'; '.$computed['keterangan_baru'];
        }

        DB::beginTransaction();
        try {
            if (! $isDinas && $totalDenda > 0) {
                $hasilCap = (new AttendancePenaltyService)->applyMonthlyCap($userId, $tgl, $totalDenda, $setting, (int) $existing->id, true);
                if ($hasilCap['capped']) {
                    $totalDenda = (float) $hasilCap['total'];
                    $keterangan = trim($keterangan.' '.AttendancePenaltyService::catatanCap((float) ($setting->max_denda_bulan ?? 0)));
                }
            }

            $row = array_merge([
                'jam_pulang' => $input['jam_pulang'] ?? null,
                'status_pulang' => $computed['status_pulang'],
                'pulang_cepat_menit' => (int) ($computed['pulang_cepat_menit'] ?? 0),
                'pulang_akhir_menit' => (int) ($computed['pulang_akhir_menit'] ?? 0),
                'points' => $totalPoints,
                'denda' => $totalDenda,
                'keterangan_denda' => $keterangan === '' ? null : $keterangan,
            ], is_array($input['fields'] ?? null) ? $input['fields'] : []);
            $row = $this->onlyExistingColumns($row);

            $terupdate = DB::table('absensi_harian')
                ->where('id', (int) $existing->id)
                ->whereNull('jam_pulang')
                ->update($row);

            if ($terupdate === 0) {
                DB::rollBack();

                return [
                    'ok' => false,
                    'computed' => $computed,
                    'points' => $totalPoints,
                    'denda' => $totalDenda,
                ];
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($input['sync'] ?? true) {
            (new PoinHistoryModel)->syncAttendancePoint((int) $existing->id);
        }

        return [
            'ok' => true,
            'computed' => $computed,
            'points' => $totalPoints,
            'denda' => $totalDenda,
        ];
    }

    /** @param array<string, mixed> $row */
    private function onlyExistingColumns(array $row): array
    {
        return array_intersect_key($row, array_flip(Schema::getColumnListing('absensi_harian')));
    }
}
