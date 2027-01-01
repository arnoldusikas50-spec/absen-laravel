<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\JurnalGuruModel;
use App\Models\PiketModel;
use App\Models\User;
use App\Services\AttendancePolicy;
use App\Services\WajibJurnalPulangService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Helper jurnal untuk JurnalController (JurnalDataHelpers).
 */
trait JurnalDataHelpers
{
    /**
     * Data guru yang sedang login beserta periode aktif, atau null bila sesi berakhir.
     *
     * @return array{user: User, tp: ?\stdClass, smt: ?\stdClass, guru: ?\stdClass}|null
     */
    private function getTeacherData(): ?array
    {
        $user = $this->getUser();
        if (! $user) {
            return null;
        }

        $tpSmt = $this->getTpSmt();
        $tp = $tpSmt->tp instanceof \stdClass ? $tpSmt->tp : null;
        $smt = $tpSmt->smt instanceof \stdClass ? $tpSmt->smt : null;

        $db = DB::connection();
        $guru = $db->table('master_guru')->where('id_user', $user->id)->first();

        // Fallback untuk admin
        if (! $guru && $this->isAdmin()) {
            $guru = $db->table('master_guru')->first();
        }

        return [
            'user' => $user,
            'tp' => $tp,
            'smt' => $smt,
            'guru' => $guru,
        ];
    }

    /**
     * Opsi dropdown kelas pada periode aktif.
     *
     * $jurnal (opsional): saat mengedit jurnal periode lama, kelasnya tetap
     * disertakan sebagai arsip agar form tidak mengirim ID kosong saat disimpan.
     *
     * @return array<array-key, mixed>
     */
    private function kelasOptions(int $idTp, int $idSmt, JurnalGuruModel|\stdClass|null $jurnal = null): array
    {
        $db = DB::connection();
        $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
        if (Schema::hasColumn('master_kelas', 'id_tp')) {
            $builder->where('id_tp', $idTp);
        }
        if (Schema::hasColumn('master_kelas', 'id_smt')) {
            $builder->where('id_smt', $idSmt);
        }
        $kelases = $builder->orderBy('nama_kelas', 'asc')->get()->all();

        if (empty($kelases)) {
            $kelases = $db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                ->orderBy('nama_kelas', 'asc')->get()->all();
        }

        if ($jurnal) {
            $kelasId = static::intVal($jurnal->id_kelas);
            $ada = in_array($kelasId, array_map(
                static fn ($k): int => static::intVal($k->id_kelas),
                $kelases
            ), true);
            if (! $ada) {
                $row = $db->table('master_kelas')->select('id_kelas', 'nama_kelas')
                    ->where('id_kelas', $kelasId)->first();
                // Kelas bisa saja sudah dihapus; tetap tampilkan sebagai arsip
                // agar jurnal lama masih bisa diubah tanpa kehilangan relasi.
                $kelases[] = $row ?: (object) [
                    'id_kelas' => $kelasId,
                    'nama_kelas' => 'Kelas #'.$kelasId.' (arsip)',
                ];
            }
        }

        return $kelases;
    }

    /**
     * Dimensi Profil Pelajar Pancasila yang boleh dipilih.
     *
     * @return list<string>
     */
    private static function profilPancasilaOptions(): array
    {
        return [
            'Beriman, Bertakwa kepada Tuhan YME, & Berakhlak Mulia',
            'Berkebhinekaan Global',
            'Gotong Royong',
            'Mandiri',
            'Bernalar Kritis',
            'Kreatif',
        ];
    }

    /**
     * Model/metode pembelajaran yang boleh dipilih.
     *
     * @return list<string>
     */
    private static function modelBelajarOptions(): array
    {
        return [
            'Problem Based Learning (PBL)',
            'Project Based Learning (PjBL)',
            'Discovery Learning',
            'Inquiry Learning',
            'Contextual Teaching & Learning',
            'Cooperative Learning',
            'Ceramah Interaktif & Diskusi',
            'Demonstrasi & Praktik Langsung',
            'Diferensiasi Konten / Proses',
        ];
    }

    /**
     * Parse filter ?bulan&tahun&id_kelas&id_mapel&q yang dipakai halaman
     * riwayat dan cetak rekap bulanan.
     *
     * @return array{bulan: string, tahun: int, mulai: string, selesai: string, id_kelas: int, id_mapel: int, q: string}
     */
    private function filterPeriode(): array
    {
        $bulan = (int) ($this->request->query('bulan') ?: date('m'));
        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) date('m');
        }
        $bulan = sprintf('%02d', $bulan);

        $tahun = (int) ($this->request->query('tahun') ?: date('Y'));
        if ($tahun < 2000 || $tahun > 2100) {
            $tahun = (int) date('Y');
        }

        $mulai = $tahun.'-'.$bulan.'-01';
        $selesai = date('Y-m-t', (strtotime(static::strVal($mulai)) ?: time()));

        return [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'mulai' => $mulai,
            'selesai' => $selesai,
            'id_kelas' => (int) ($this->request->query('id_kelas') ?: 0),
            'id_mapel' => (int) ($this->request->query('id_mapel') ?: 0),
            'q' => mb_substr(trim((string) $this->request->query('q')), 0, 100),
        ];
    }

    /**
     * Status jurnal tiap sesi jadwal guru hari ini (di luar filter bulan),
     * agar guru melihat sesi mana yang belum dijurnal tanpa membuka form.
     *
     * Ikut aturan gerbang absen pulang: bila sekolah menyetujui hanya jurnal
     * yang sudah divalidasi, sesi berstatus PENDING/REJECTED dihitung belum
     * selesai agar angka di halaman ini tidak bertentangan dengan penolakan
     * absen pulang.
     *
     * @return list<array{slot: object, sudah: bool, menunggu: bool, ditolak: bool, id_jurnal: int, materi: string, absen_jumlah: int}>
     */
    private function statusJadwalHariIni(int $idGuru, int $idTp, int $idSmt): array
    {
        $hanyaTervalidasi = WajibJurnalPulangService::butuhValidasi(
            AttendancePolicy::setting()
        );

        $status = $this->jurnalModel->getStatusJurnalHarian(
            $idGuru,
            $idTp,
            $idSmt,
            (int) date('N'),
            date('Y-m-d'),
            $hanyaTervalidasi
        );
        if (empty($status)) {
            return [];
        }

        $idTerpakai = array_values(array_filter(array_map(
            static fn (array $row): int => static::intVal($row['id_jurnal']),
            $status
        )));
        $jurnalRows = $this->jurnalModel->getByIds($idTerpakai);

        $out = [];
        foreach ($status as $row) {
            $jurnalRow = $jurnalRows[static::intVal($row['id_jurnal'])] ?? null;
            $absen = $jurnalRow
                ? PiketModel::parseSiswaAbsent($jurnalRow->siswa_absent ?? null)
                : ['ids' => [], 'nama' => [], 'nihil' => true];
            $out[] = [
                'slot' => $row['slot'],
                'sudah' => (bool) $row['sudah_dijurnal'],
                'menunggu' => (bool) ($row['menunggu_validasi'] ?? false),
                'ditolak' => strtoupper(static::strVal($row['validasi_status'] ?? '')) === JurnalGuruModel::VALIDASI_REJECTED,
                'id_jurnal' => static::intVal($row['id_jurnal']),
                'materi' => $jurnalRow ? trim(static::strVal($jurnalRow->materi_pokok ?? '')) : '',
                'absen_jumlah' => $absen['nihil']
                    ? 0
                    : max(count($absen['ids']), count($absen['nama'])),
            ];
        }

        return $out;
    }
}
