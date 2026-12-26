<?php

namespace App\Services;

use App\Models\PiketJadwalModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Layanan Tahap 4 kepatuhan piket:
 * - Finalisasi status harian (MANGKIR / DIKECUALIKAN / DIGANTIKAN)
 * - Rekap kepatuhan piket bulanan per guru
 * - Sinkronisasi skor ke tabel `penilaian_guru_skor.skor_piket` (bila tersedia)
 */
final class PiketKepatuhanService
{
    /**
     * Finalisasi status pelaksanaan piket untuk satu tanggal.
     * Menandai:
     *  - DIGANTIKAN: jika ada pengganti yang disetujui
     *  - DIKECUALIKAN: jika absensi guru berstatus DINAS / IZIN / SAKIT / CUTI
     *  - MANGKIR: jika masih BELUM / BERJALAN setelah jam pulang berakhir
     *
     * @return array{tanggal:string,total:int,selesai:int,mangkir:int,dikecualikan:int,digantikan:int}
     */
    public function finalisasiHarian(string $tanggal, ?int $tpId = null, ?int $smtId = null): array
    {
        $summary = [
            'tanggal' => $tanggal,
            'total' => 0,
            'selesai' => 0,
            'mangkir' => 0,
            'dikecualikan' => 0,
            'digantikan' => 0,
        ];

        if (! PiketPelaksanaanModel::tableReady() || ! Schema::hasTable('piket_jadwal')) {
            return $summary;
        }
        if (AttendancePolicy::isLibur($tanggal)) {
            return $summary;
        }

        if ($tpId === null || $smtId === null) {
            $tpRow = DB::table('master_tp')->where('active', 1)->first();
            $smtRow = DB::table('master_smt')->where('active', 1)->first();
            if (! $tpRow || ! $smtRow) {
                return $summary;
            }
            $tpId = (int) $tpRow->id_tp;
            $smtId = (int) $smtRow->id_smt;
        }

        $model = new PiketPelaksanaanModel;
        $namaHari = AttendancePolicy::namaHariId($tanggal);
        $monitoring = $model->getMonitoringHarian($tanggal, $tpId, $smtId, $namaHari);
        $now = date('Y-m-d H:i:s');

        foreach ($monitoring as $item) {
            $summary['total']++;
            $gid = (int) ($item->id_guru ?? 0);
            if ($gid <= 0) {
                continue;
            }

            $existing = $model->getByTanggalGuru($tanggal, $gid);
            $statusSaatIni = $existing ? strtoupper(trim((string) ($existing->status ?? ''))) : PiketPelaksanaanModel::STATUS_BELUM;

            if (in_array($statusSaatIni, [PiketPelaksanaanModel::STATUS_SELESAI, PiketPelaksanaanModel::STATUS_SELESAI_TERLAMBAT], true)) {
                $summary['selesai']++;

                continue;
            }

            $target = null;
            $catatan = null;

            if (PiketPenggantiModel::sudahDigantikan($tanggal, $gid)) {
                $target = PiketPelaksanaanModel::STATUS_DIGANTIKAN;
                $catatan = 'Digantikan oleh petugas pengganti yang disetujui';
                $summary['digantikan']++;
            } elseif (PiketPelaksanaanModel::isStatusDikecualikan($item->kehadiran_status ?? null)) {
                $target = PiketPelaksanaanModel::STATUS_DIKECUALIKAN;
                $catatan = 'Dikecualikan karena status kehadiran: '.($item->kehadiran_status ?? '-');
                $summary['dikecualikan']++;
            } elseif (in_array($statusSaatIni, [PiketPelaksanaanModel::STATUS_BELUM, PiketPelaksanaanModel::STATUS_BERJALAN, ''], true)) {
                $target = PiketPelaksanaanModel::STATUS_MANGKIR;
                $catatan = $statusSaatIni === PiketPelaksanaanModel::STATUS_BERJALAN
                    ? 'Tugas dimulai namun tidak ditutup hingga akhir hari'
                    : 'Tidak melaksanakan tugas piket hingga akhir hari';
                $summary['mangkir']++;
            }

            if ($target === null) {
                continue;
            }

            if ($existing) {
                DB::table('piket_pelaksanaan')
                    ->where('id', $existing->id)
                    ->update([
                        'status' => $target,
                        'catatan_akhir' => $catatan,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('piket_pelaksanaan')->insert([
                    'tanggal' => $tanggal,
                    'id_guru' => $gid,
                    'id_tp' => $tpId,
                    'id_smt' => $smtId,
                    'status' => $target,
                    'jumlah_aksi' => (int) ($item->jumlah_aksi ?? 0),
                    'konfirmasi_nihil' => 0,
                    'catatan_akhir' => $catatan,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        return $summary;
    }

    /**
     * Rekap kepatuhan piket per guru dalam rentang tanggal.
     *
     * @return list<array{id_guru:int,nama_guru:string,total_wajib:int,selesai:int,terlambat:int,mangkir:int,belum:int,digantikan:int,dikecualikan:int,skor_persen:float}>
     */
    public function rekapRentang(string $dari, string $sampai): array
    {
        if (! PiketPelaksanaanModel::tableReady() || ! Schema::hasTable('master_guru')) {
            return [];
        }

        $rows = DB::table('piket_pelaksanaan as pp')
            ->join('master_guru as g', 'g.id_guru', '=', 'pp.id_guru')
            ->select('pp.id_guru', 'g.nama_guru', 'pp.status')
            ->whereBetween('pp.tanggal', [$dari, $sampai])
            ->get();

        $agg = [];
        foreach ($rows as $r) {
            $gid = (int) $r->id_guru;
            if (! isset($agg[$gid])) {
                $agg[$gid] = [
                    'id_guru' => $gid,
                    'nama_guru' => (string) ($r->nama_guru ?? '-'),
                    'total_wajib' => 0,
                    'selesai' => 0,
                    'terlambat' => 0,
                    'mangkir' => 0,
                    'belum' => 0,
                    'digantikan' => 0,
                    'dikecualikan' => 0,
                    'skor_persen' => 100.0,
                ];
            }

            $st = strtoupper(trim((string) ($r->status ?? '')));
            switch ($st) {
                case PiketPelaksanaanModel::STATUS_SELESAI:
                    $agg[$gid]['total_wajib']++;
                    $agg[$gid]['selesai']++;
                    break;
                case PiketPelaksanaanModel::STATUS_SELESAI_TERLAMBAT:
                    $agg[$gid]['total_wajib']++;
                    $agg[$gid]['terlambat']++;
                    break;
                case PiketPelaksanaanModel::STATUS_MANGKIR:
                    $agg[$gid]['total_wajib']++;
                    $agg[$gid]['mangkir']++;
                    break;
                case PiketPelaksanaanModel::STATUS_DIGANTIKAN:
                    $agg[$gid]['digantikan']++;
                    break;
                case PiketPelaksanaanModel::STATUS_DIKECUALIKAN:
                    $agg[$gid]['dikecualikan']++;
                    break;
                default:
                    $agg[$gid]['total_wajib']++;
                    $agg[$gid]['belum']++;
                    break;
            }
        }

        foreach ($agg as &$row) {
            if ($row['total_wajib'] > 0) {
                $nilai = $row['selesai'] + ($row['terlambat'] * 0.8);
                $row['skor_persen'] = round(($nilai / $row['total_wajib']) * 100, 2);
            } else {
                $row['skor_persen'] = 100.0;
            }
        }
        unset($row);

        usort($agg, static fn ($a, $b) => strcmp($a['nama_guru'], $b['nama_guru']));

        return array_values($agg);
    }

    /**
     * Sinkronisasi skor_piket ke tabel `penilaian_guru_skor` untuk satu periode.
     * Aman dipanggil bahkan jika tabel penilaian guru belum dibuat/dipakai.
     */
    public function sinkronSkorPenilaian(int $periodeId): int
    {
        try {
            if (! Schema::hasTable('penilaian_guru_periode') || ! Schema::hasTable('penilaian_guru_skor')) {
                return 0;
            }
            $periode = DB::table('penilaian_guru_periode')->where('id', $periodeId)->first();
            if (! $periode) {
                return 0;
            }

            $dari = (string) ($periode->tanggal_mulai ?? '');
            $sampai = (string) ($periode->tanggal_selesai ?? '');
            if ($dari === '' || $sampai === '') {
                return 0;
            }

            $rekap = $this->rekapRentang($dari, $sampai);
            $updated = 0;

            foreach ($rekap as $row) {
                $aff = DB::table('penilaian_guru_skor')
                    ->where('id_periode', $periodeId)
                    ->where('id_guru', $row['id_guru'])
                    ->update(['skor_piket' => $row['skor_persen']]);
                if ($aff > 0) {
                    $updated++;
                }
            }

            return $updated;
        } catch (\Throwable $e) {
            Log::warning('[PiketKepatuhan::sinkronSkorPenilaian] '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Daftar guru terjadwal piket pada tanggal tertentu yang belum mulai/selesai
     * dan tidak digantikan/dikecualikan — dipakai cron pengingat.
     *
     * @return list<object>
     */
    public function getPetugasBelumTuntas(string $tanggal, ?int $tpId = null, ?int $smtId = null): array
    {
        if (! Schema::hasTable('piket_jadwal')) {
            return [];
        }
        if ($tpId === null || $smtId === null) {
            $tpRow = DB::table('master_tp')->where('active', 1)->first();
            $smtRow = DB::table('master_smt')->where('active', 1)->first();
            if (! $tpRow || ! $smtRow) {
                return [];
            }
            $tpId = (int) $tpRow->id_tp;
            $smtId = (int) $smtRow->id_smt;
        }

        $monitoring = (new PiketPelaksanaanModel)->getMonitoringHarian(
            $tanggal,
            $tpId,
            $smtId,
            AttendancePolicy::namaHariId($tanggal)
        );

        return array_values(array_filter(
            $monitoring,
            static fn ($item) => ! in_array($item->status, PiketPelaksanaanModel::STATUS_TUNTAS, true)
        ));
    }
}
