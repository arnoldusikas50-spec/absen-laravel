<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use App\Services\AttendancePolicy;
use App\Services\WajibPiketPulangService;
use Illuminate\Support\Facades\DB;

/**
 * Helper piket untuk PiketController (PiketJadwalHelpers).
 */
trait PiketJadwalHelpers
{
    private function catatAksiPiket(string $tanggal, ?string $catatan = null): void
    {
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return;
        }
        PiketPelaksanaanModel::catatAksi(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            static::intVal($this->user->id ?? 0) ?: null,
            $catatan
        );
    }

    /**
     * Mulai sesi tugas piket hari ini (check-in tugas piket).
     * POST /guru/piket/mulai
     */
    public function mulaiPiket(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan']);
        }

        $tanggal = date('Y-m-d');
        $pelModel = new PiketPelaksanaanModel;
        $row = $pelModel->mulai(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            static::intVal($this->user->id ?? 0) ?: null
        );

        return $this->response->json([
            'status' => true,
            'message' => 'Tugas piket dimulai',
            'data' => $row,
        ]);
    }

    /**
     * Tutup sesi tugas piket hari ini (termasuk opsi konfirmasi nihil).
     * POST /guru/piket/selesai
     */
    public function selesaiPiket(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if ($block = $this->requireOnDuty()) {
            return $block;
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->json(['status' => false, 'message' => 'Data guru tidak ditemukan']);
        }

        $tanggal = date('Y-m-d');
        $konfirmasiNihil = (int) ($this->request->input('konfirmasi_nihil') ?? 0) === 1;
        $catatan = mb_substr(trim(static::strVal($this->request->input('catatan'))), 0, 1000);
        $userId = static::intVal($this->user->id ?? 0);

        $aktivitas = PiketPelaksanaanModel::hitungAktivitasManual($tanggal, $userId);
        if ($aktivitas['total'] <= 0 && ! $konfirmasiNihil) {
            return $this->response->statusCode(422)->json([
                'status' => false,
                'message' => 'Belum ada aktivitas piket tercatat hari ini. Centang "Konfirmasi Nihil" jika tidak ada tamu/kejadian yang perlu dicatat.',
                'need_nihil_confirmation' => true,
            ]);
        }

        // Cegah konfirmasi nihil terlalu pagi agar tugas piket tidak ditutup sebelum jam kerja berjalan.
        if ($konfirmasiNihil && $aktivitas['total'] <= 0) {
            try {
                $jamPulang = substr(AttendancePolicy::jadwalGuru($tanggal)['jam_pulang'] ?? '15:00:00', 0, 8);
                $batasNihilTs = strtotime($tanggal.' '.$jamPulang) - (60 * 60);
                if ($batasNihilTs > 0 && time() < $batasNihilTs) {
                    $jamBatas = date('H:i', $batasNihilTs);

                    return $this->response->statusCode(422)->json([
                        'status' => false,
                        'message' => 'Konfirmasi nihil baru dapat dilakukan mulai pukul '.$jamBatas.' (60 menit sebelum jam pulang).',
                    ]);
                }
            } catch (\Throwable $e) {
            }
        }

        $terlambat = false;
        try {
            $terlambat = $this->piketModel->sudahLewatJamPulang($tanggal);
        } catch (\Throwable $e) {
            $terlambat = false;
        }

        $pelModel = new PiketPelaksanaanModel;
        $row = $pelModel->selesai(
            $tanggal,
            static::intVal($this->guru->id_guru),
            static::intVal($this->tp->id_tp ?? 0),
            static::intVal($this->smt->id_smt ?? 0),
            $userId ?: null,
            $konfirmasiNihil,
            $catatan !== '' ? $catatan : null,
            $terlambat
        );

        return $this->response->json([
            'status' => true,
            'message' => $terlambat
                ? 'Tugas piket berhasil ditutup (tercatat selesai terlambat).'
                : 'Terima kasih, tugas piket hari ini telah selesai dicatat.',
            'data' => $row,
        ]);
    }

    /**
     * Pengajuan pengganti / tukar piket oleh guru.
     * POST /guru/piket/ajukan-pengganti
     */
    public function ajukanPengganti(): mixed
    {
        if (! $this->initUser()) {
            return $this->response->statusCode(401)->json(['status' => false, 'message' => 'Sesi berakhir, silakan login kembali']);
        }
        if (empty($this->guru) || empty($this->guru->id_guru)) {
            return $this->response->statusCode(403)->json(['status' => false, 'message' => 'Hanya guru yang dapat mengajukan pengganti piket']);
        }

        $tanggal = trim(static::strVal($this->request->input('tanggal')));
        $idPengganti = static::intVal($this->request->input('id_guru_pengganti'));
        $alasan = mb_substr(trim(static::strVal($this->request->input('alasan'))), 0, 500);
        $idGuruAsli = static::intVal($this->guru->id_guru);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal < date('Y-m-d')) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Tanggal pengganti harus hari ini atau yang akan datang']);
        }
        if ($idPengganti <= 0 || $idPengganti === $idGuruAsli) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Guru pengganti tidak valid']);
        }

        $model = new PiketPenggantiModel;

        $adaGuru = DB::table('master_guru')->where('id_guru', $idPengganti)->exists();
        if (! $adaGuru) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Data guru pengganti tidak ditemukan']);
        }

        $terjadwal = WajibPiketPulangService::punyaKewajibanPiket(
            $idGuruAsli,
            $tanggal,
            static::intVal($this->tp->id_tp ?? 0) ?: null,
            static::intVal($this->smt->id_smt ?? 0) ?: null
        );
        if (! $terjadwal) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Anda tidak memiliki jadwal piket aktif pada tanggal tersebut']);
        }

        $duplikat = DB::table('piket_pengganti')
            ->where('tanggal', $tanggal)
            ->where('id_guru_asli', $idGuruAsli)
            ->whereIn('status', [PiketPenggantiModel::STATUS_PENDING, PiketPenggantiModel::STATUS_DISETUJUI])
            ->exists();
        if ($duplikat) {
            return $this->response->statusCode(422)->json(['status' => false, 'message' => 'Sudah ada pengajuan atau penunjukan pengganti untuk tanggal tersebut']);
        }

        DB::table('piket_pengganti')->insert([
            'tanggal' => $tanggal,
            'id_guru_asli' => $idGuruAsli,
            'id_guru_pengganti' => $idPengganti,
            'alasan' => $alasan !== '' ? $alasan : null,
            'status' => PiketPenggantiModel::STATUS_PENDING,
            'diminta_oleh' => static::intVal($this->user->id ?? 0) ?: null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->response->json([
            'status' => true,
            'message' => 'Pengajuan pengganti piket terkirim dan menunggu persetujuan admin.',
        ]);
    }

    protected function getTpSmt(): \stdClass
    {
        return (object) [
            'tp' => DB::table('master_tp')->where('active', 1)->first(),
            'smt' => DB::table('master_smt')->where('active', 1)->first(),
        ];
    }

    private function getHariIndo(string $day): string
    {
        $days = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ];

        return $days[$day] ?? $day;
    }
}
