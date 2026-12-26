<?php

namespace App\Services;

use App\Models\PiketJadwalModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Gerbang "wajib menyelesaikan tugas piket sebelum absen pulang".
 *
 * Mengikuti pola WajibJurnalPulangService:
 * - Satu sumber kebenaran untuk jalur wajah, QR guru, dan kiosk.
 * - Opt-in lewat absensi_setting.wajib_piket_sebelum_pulang (default 0).
 * - Mode sanksi via absensi_setting.piket_mode_sanksi: 'blokir' atau 'peringatan'.
 * - Fail-open: kegagalan infrastruktur mengembalikan null agar guru tidak terkunci.
 */
final class WajibPiketPulangService
{
    public const MODE_BLOKIR = 'blokir';

    public const MODE_PERINGATAN = 'peringatan';

    public static function isAktif(?object $setting): bool
    {
        return (bool) $setting && (int) ($setting->wajib_piket_sebelum_pulang ?? 0) === 1;
    }

    public static function modeSanksi(?object $setting): string
    {
        $mode = strtolower(trim((string) ($setting->piket_mode_sanksi ?? self::MODE_BLOKIR)));

        return $mode === self::MODE_PERINGATAN ? self::MODE_PERINGATAN : self::MODE_BLOKIR;
    }

    /**
     * Cek apakah guru memiliki kewajiban piket aktif pada tanggal tersebut
     * (terjadwal di piket_jadwal dan belum digantikan, ATAU pengganti disetujui).
     */
    public static function punyaKewajibanPiket(int $idGuru, string $tanggal, ?int $tpId = null, ?int $smtId = null): bool
    {
        if ($idGuru <= 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return false;
        }

        // Pengganti yang sudah disetujui wajib bertugas menggantikan.
        if (PiketPenggantiModel::isPenggantiAktif($tanggal, $idGuru)) {
            return true;
        }

        if (! Schema::hasTable('piket_jadwal')) {
            return false;
        }

        if ($tpId === null || $smtId === null) {
            $tpRow = DB::table('master_tp')->where('active', 1)->first();
            $smtRow = DB::table('master_smt')->where('active', 1)->first();
            if (! $tpRow || ! $smtRow) {
                return false;
            }
            $tpId = (int) $tpRow->id_tp;
            $smtId = (int) $smtRow->id_smt;
        }

        $roster = (new PiketJadwalModel)->getPiketHariIni(
            AttendancePolicy::namaHariId($tanggal),
            $tpId,
            $smtId
        );

        $terjadwal = false;
        foreach ($roster as $r) {
            if ((int) ($r->id_guru ?? 0) === $idGuru) {
                $terjadwal = true;
                break;
            }
        }

        if (! $terjadwal) {
            return false;
        }

        // Jika sudah ada pengganti resmi yang disetujui, guru asli bebas tugas.
        if (PiketPenggantiModel::sudahDigantikan($tanggal, $idGuru)) {
            return false;
        }

        return true;
    }

    /**
     * Evaluasi gerbang absen pulang untuk petugas piket.
     *
     * Return null bila absen pulang boleh dilanjutkan tanpa hambatan.
     * Return array bila guru belum menuntaskan tugas piket:
     *   - blocked: true bila mode 'blokir', false bila mode 'peringatan'
     *   - mode: 'blokir' | 'peringatan'
     *   - message: pesan lengkap untuk UI guru
     *   - message_singkat: pesan ringkas untuk layar kiosk/TTS
     *   - data: payload tambahan untuk frontend
     *
     * @return array{blocked:bool,mode:string,message:string,message_singkat:string,data:array<string,mixed>}|null
     */
    public static function gate(
        int $idGuru,
        string $tanggal,
        ?object $setting = null,
        string $namaGuru = ''
    ): ?array {
        try {
            $setting ??= AttendancePolicy::setting();
            if (! self::isAktif($setting) || $idGuru <= 0) {
                return null;
            }

            if (AttendancePolicy::isLibur($tanggal)) {
                return null;
            }

            if (! PiketPelaksanaanModel::tableReady()) {
                return null;
            }

            if (! self::punyaKewajibanPiket($idGuru, $tanggal)) {
                return null;
            }

            $pel = (new PiketPelaksanaanModel)->getByTanggalGuru($tanggal, $idGuru);
            $status = $pel ? strtoupper(trim((string) ($pel->status ?? ''))) : PiketPelaksanaanModel::STATUS_BELUM;

            if (in_array($status, PiketPelaksanaanModel::STATUS_TUNTAS, true)) {
                return null;
            }

            $mode = self::modeSanksi($setting);
            $blocked = $mode === self::MODE_BLOKIR;
            $si = $namaGuru !== '' ? $namaGuru : 'Anda';
            $statusLabel = PiketPelaksanaanModel::labelStatus($status);

            $pesan = $blocked
                ? 'Absen pulang belum bisa dilakukan karena tugas piket hari ini belum diselesaikan (status: '.$statusLabel.'). Buka menu Piket, lakukan konfirmasi/tutup tugas piket terlebih dahulu, lalu coba absen pulang lagi.'
                : 'Peringatan: tugas piket hari ini tercatat belum diselesaikan (status: '.$statusLabel.'). Mohon segera lengkapi atau tutup tugas piket di menu Piket.';

            $pesanSingkat = $blocked
                ? $si.' belum bisa absen pulang: tugas piket hari ini belum ditutup.'
                : 'Peringatan: '.$si.' belum menutup tugas piket hari ini.';

            return [
                'blocked' => $blocked,
                'mode' => $mode,
                'message' => $pesan,
                'message_singkat' => $pesanSingkat,
                'data' => [
                    'piket_belum_selesai' => true,
                    'piket_status' => $status,
                    'piket_status_label' => $statusLabel,
                    'piket_mode_sanksi' => $mode,
                    'piket_url' => url('guru/piket'),
                ],
            ];
        } catch (\Throwable $e) {
            Log::error('[wajib-piket] validasi absen pulang gagal: '.$e->getMessage());

            return null;
        }
    }
}
